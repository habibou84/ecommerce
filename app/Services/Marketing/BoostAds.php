<?php

namespace App\Services\Marketing;

use App\Enums\OrderSource;
use App\Enums\OrderStatus;
use App\Enums\Permission;
use App\Exceptions\BusinessRuleException;
use App\Models\Boost;
use App\Models\Collection;
use App\Models\DeliveryZone;
use App\Models\Order;
use App\Models\Product;
use App\Models\SocialAccount;
use App\Models\Store;
use App\Models\User;
use App\Models\WhatsappAccount;
use App\Models\WhatsappLink;
use App\Notifications\BoostNotice;
use App\Services\Accounts\TeamNotifier;
use App\Services\Billing\Credits;
use App\Services\WhatsApp\WhatsAppCloud;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Jibiat\Socle\Money;
use RuntimeException;

/**
 * Assistant Boost : la pub Facebook et Instagram créée depuis l'application, sur le compte publicitaire du marchand
 * (payée à Meta par sa carte). Un produit (une photo), plusieurs (carrousel de 2 à 10) ou le catalogue (tout ou une
 * collection : Meta choisit les produits pour chacun). Public : communes ou villes livrées (cercle autour de chacune)
 * ou tout le pays, âge, femmes ou hommes. La pub ouvre la boutique ou une discussion WhatsApp (sur le numéro relié à la
 * page Facebook) : le client arrivé par la pub est reconnu dans la conversation, puis sa commande.
 * Contenu déjà prêt (BoostMedia) : une publication de la page Facebook ou une vidéo du téléphone, vers un article ou la boutique.
 * Public plus précis (BoostAudiences) : faire revenir les visiteurs, sans les acheteurs récents, centres d'intérêt.
 * Chaque lien porte utm_content « b{id} » : les commandes venues de la pub sont
 * comptées et retirées du solde de la boutique (1 commande chacune, réglable dans la console). Départ tout de suite ou
 * programmé, budget par jour modifiable en cours de route, clics par âge, sexe et emplacement. Conseils : pause si
 * la pub coûte plus que la marge, prolonger si elle rapporte.
 */
class BoostAds
{
    /**
     * Centres des communes d'Abidjan et des grandes villes (pour cibler un cercle autour), rayon en km.
     *
     * @var array<string, array{0: float, 1: float, 2: int}>
     */
    public const LOCATIONS = [
        'abidjan' => [5.3600, -4.0083, 20], 'abobo' => [5.4180, -4.0200, 4], 'adjame' => [5.3670, -4.0200, 3],
        'attecoube' => [5.3370, -4.0430, 3], 'cocody' => [5.3600, -3.9800, 5], 'koumassi' => [5.2970, -3.9480, 3],
        'marcory' => [5.3030, -3.9830, 3], 'plateau' => [5.3230, -4.0190, 2], 'port-bouet' => [5.2560, -3.9260, 4],
        'treichville' => [5.2950, -4.0080, 2], 'yopougon' => [5.3450, -4.0800, 5], 'bingerville' => [5.3550, -3.8850, 5],
        'songon' => [5.3200, -4.2600, 6], 'anyama' => [5.4940, -4.0520, 5], 'grand-bassam' => [5.2110, -3.7390, 6],
        'bouake' => [7.6900, -5.0300, 12], 'yamoussoukro' => [6.8200, -5.2770, 12], 'san-pedro' => [4.7480, -6.6360, 10],
        'daloa' => [6.8770, -6.4500, 10], 'korhogo' => [9.4580, -5.6290, 10], 'man' => [7.4120, -7.5540, 10],
        'gagnoa' => [6.1310, -5.9510, 10], 'divo' => [5.8370, -5.3570, 10], 'abengourou' => [6.7300, -3.4960, 10],
        'soubre' => [5.7850, -6.6080, 10], 'agboville' => [5.9280, -4.2130, 10], 'dabou' => [5.3250, -4.3770, 8],
        'bondoukou' => [8.0400, -2.8000, 10], 'odienne' => [9.5100, -7.5690, 10], 'seguela' => [7.9610, -6.6730, 10],
        'aboisso' => [5.4670, -3.2070, 8],
    ];

    /**
     * Devises des comptes publicitaires : FCFA pour une unité, et unités par devise (budgets envoyés à Meta en
     * centimes pour l'euro et le dollar). Taux du dollar approché.
     *
     * @var array<string, array{0: float, 1: int}>
     */
    public const CURRENCIES = ['XOF' => [1, 1], 'XAF' => [1, 1], 'EUR' => [655.957, 100], 'USD' => [600, 100]];

    public const BUDGETS = [1000, 2500, 5000];

    public const DAYS = [3, 7, 14];

    /**
     * Commandes livrées et encaissées envoyées à Meta en 30 jours à partir desquelles un boost les vise, plutôt que
     * les commandes : en dessous, Meta n'a pas assez d'exemples pour apprendre et la pub se diffuse mal.
     */
    public const DELIVERED_MIN = 50;

    /** Lien d'une pub WhatsApp : Meta y met le numéro relié à la page */
    private const WHATSAPP_LINK = 'https://api.whatsapp.com/send';

    /** Départ programmé : au plus tard dans ce nombre de jours */
    public const START_MAX_DAYS = 60;

    /** Clics à partir desquels on dit quel public ressort */
    public const INSIGHTS_MIN = 30;

    public function __construct(
        private readonly WhatsAppCloud $graph,
        private readonly MetaAds $meta,
        private readonly Credits $credits,
        private readonly TeamNotifier $notifier,
        private readonly BoostAudiences $audiences,
        private readonly BoostMedia $media,
    ) {}

    private function token(Store $store): string
    {
        $account = $this->meta->account($store);
        if (! $account || $account->status !== 'active' || $account->token_expires_at?->isPast()) {
            throw new BusinessRuleException('Connecte d\'abord ton compte Facebook (menu Boost › Connecter mon Facebook).');
        }

        return (string) $account->access_token;
    }

    /**
     * Ce qu'il faut pour lancer un boost : compte publicitaire avec une carte, page Facebook, pixel, catalogue ;
     * et les choix de l'assistant (lieux livrés, collections, prix).
     *
     * @return array<string, mixed>
     */
    public function setup(Store $store): array
    {
        $account = $this->meta->account($store);
        $connected = $account !== null && $account->status === 'active' && ! $account->token_expires_at?->isPast();
        $adAccounts = $pages = [];
        $error = null;
        if ($connected) {
            try {
                $adAccounts = $this->adAccounts($store);
                $pages = $this->pages($store);
            } catch (RuntimeException $e) {
                $error = $e->getMessage();
            }
        }
        $s = $this->credits->settings();

        return [
            'connected' => $connected,
            'error' => $error,
            'ad_accounts' => $adAccounts,
            'pages' => $pages,
            'pixel_id' => $store->marketingId('meta_pixel_id'),
            'catalog_id' => $store->marketingId('meta_catalog_id'),
            'zones' => $this->zones($store),
            'collections' => Collection::query()->withCount('products')->orderBy('title')->get()
                ->filter(fn ($c) => $c->products_count > 0)->map(fn ($c) => ['id' => $c->id, 'name' => $c->title, 'products' => $c->products_count])->values()->all(),
            'catalog_products' => Product::where('status', 'active')->count(),
            // Ce que la pub cherche : les ventes encaissées dès que la boutique en envoie assez à Meta
            'goal' => ['delivered' => $this->aimsAtDelivered($store), 'sent' => $this->deliveredSent($store), 'needed' => self::DELIVERED_MIN],
            // Numéro WhatsApp de la boutique dans l'application : celui à relier à la page Facebook
            'whatsapp' => $this->whatsappNumber($store),
            'budgets' => self::BUDGETS,
            'days' => self::DAYS,
            // Solde : commandes venues des boosts retirées du solde (sauf illimité ou commandes gratuites)
            'fee' => ['counted' => $this->credits->counting($store), 'weight' => $s['boost_weight'], 'orders' => (int) $store->order_credits],
        ];
    }

    /** Numéro WhatsApp de la boutique relié à l'application (officiel d'abord, sinon par QR code), ou null */
    private function whatsappNumber(Store $store): ?string
    {
        $phone = WhatsappAccount::forStore($store->id)->where('status', 'active')->value('display_phone')
            ?: WhatsappLink::connectedFor($store->id)?->phone;
        $digits = preg_replace('/\D/', '', (string) $phone);

        return $digits === '' ? null : '+'.$digits;
    }

    /**
     * Commandes livrées et encaissées envoyées à Meta ces 30 derniers jours.
     */
    public function deliveredSent(Store $store): int
    {
        return Order::forStore($store->id)->where('delivered_conversion_sent_at', '>=', now()->subDays(30))->count();
    }

    public function aimsAtDelivered(Store $store): bool
    {
        return $store->marketingId('meta_pixel_id') !== null && $this->deliveredSent($store) >= self::DELIVERED_MIN;
    }

    /**
     * Comptes publicitaires du compte Business relié (et ceux de la personne), avec leur devise et leur carte.
     *
     * @return list<array{id: string, name: string, currency: string, usable: bool, card: bool}>
     */
    public function adAccounts(Store $store): array
    {
        $token = $this->token($store);
        $business = (string) ($store->marketing['meta_business_id'] ?? '');
        $rows = [];
        foreach (array_filter([$business ? $business.'/owned_ad_accounts' : null, $business ? $business.'/client_ad_accounts' : null, 'me/adaccounts']) as $edge) {
            try {
                $rows = array_merge($rows, $this->graph->graph('GET', $edge, $token, ['fields' => 'id,name,account_status,currency,funding_source', 'limit' => 50])['data'] ?? []);
            } catch (RuntimeException) {
                // suivant
            }
        }

        return collect($rows)->unique('id')->map(fn ($a) => [
            'id' => (string) $a['id'],
            'name' => (string) ($a['name'] ?? $a['id']),
            'currency' => (string) ($a['currency'] ?? ''),
            'usable' => (int) ($a['account_status'] ?? 0) === 1 && isset(self::CURRENCIES[$a['currency'] ?? '']),
            'card' => ! empty($a['funding_source']),
        ])->sortByDesc(fn ($a) => ($a['usable'] ? 2 : 0) + ($a['card'] ? 1 : 0))->values()->all();
    }

    /**
     * Pages Facebook utilisables pour la pub : la page déjà reliée à la boutique d'abord.
     *
     * @return list<array{id: string, name: string}>
     */
    public function pages(Store $store): array
    {
        $token = $this->token($store);
        $business = (string) ($store->marketing['meta_business_id'] ?? '');
        $rows = [];
        $linked = SocialAccount::forStore($store->id)->where('network', 'facebook')->where('status', 'active')->first();
        if ($linked) {
            $rows[] = ['id' => (string) $linked->external_id, 'name' => (string) $linked->name];
        }
        foreach (array_filter([$business ? $business.'/owned_pages' : null, $business ? $business.'/client_pages' : null, 'me/accounts']) as $edge) {
            try {
                $rows = array_merge($rows, $this->graph->graph('GET', $edge, $token, ['fields' => 'id,name', 'limit' => 50])['data'] ?? []);
            } catch (RuntimeException) {
                // suivant
            }
        }

        return collect($rows)->unique('id')->map(fn ($p) => ['id' => (string) $p['id'], 'name' => (string) ($p['name'] ?? $p['id'])])->values()->all();
    }

    /**
     * Lieux proposés : les communes et villes livrées dont on connaît le centre (sinon Abidjan et ses communes).
     *
     * @return list<array{key: string, name: string, city: bool}>
     */
    public function zones(Store $store): array
    {
        $keys = [];
        $places = DeliveryZone::forStore($store->id)->where('is_active', true)->with('places.parent.parent')->get()->flatMap->places;
        foreach ($places as $place) {
            for ($p = $place; $p !== null; $p = $p->parent) {
                $key = Str::slug($p->name);
                if (isset(self::LOCATIONS[$key])) {
                    $keys[$key] = $p->name;
                    break;
                }
            }
        }
        if ($keys === []) {
            $keys = ['abidjan' => 'Abidjan', 'abobo' => 'Abobo', 'adjame' => 'Adjamé', 'cocody' => 'Cocody', 'koumassi' => 'Koumassi',
                'marcory' => 'Marcory', 'plateau' => 'Plateau', 'port-bouet' => 'Port-Bouët', 'treichville' => 'Treichville', 'yopougon' => 'Yopougon'];
        }
        // Une commune livrée d'Abidjan : on propose aussi tout Abidjan
        if (array_intersect(array_keys($keys), ['abobo', 'adjame', 'attecoube', 'cocody', 'koumassi', 'marcory', 'plateau', 'port-bouet', 'treichville', 'yopougon']) && ! isset($keys['abidjan'])) {
            $keys = ['abidjan' => 'Abidjan'] + $keys;
        }

        return collect($keys)->map(fn ($name, $key) => ['key' => $key, 'name' => $key === 'abidjan' ? 'Abidjan (toutes communes)' : $name, 'city' => self::LOCATIONS[$key][2] >= 8])
            ->sortBy(fn ($z) => ($z['key'] === 'abidjan' ? '0' : '1').$z['name'])->values()->all();
    }

    /**
     * Public de la pub pour Meta : cercles autour des lieux choisis (ou tout le pays), âge, sexe.
     *
     * @param  list<string>  $zones
     * @param  list<array{id: string, name: string}>  $interests
     * @return array<string, mixed>
     */
    public function targeting(Store $store, array $zones, int $ageMin, int $ageMax, string $gender, array $interests = []): array
    {
        $circles = collect($zones)->filter(fn ($k) => isset(self::LOCATIONS[$k]))->map(fn ($k) => [
            'latitude' => self::LOCATIONS[$k][0], 'longitude' => self::LOCATIONS[$k][1], 'radius' => self::LOCATIONS[$k][2], 'distance_unit' => 'kilometer',
        ])->values()->all();
        $targeting = [
            'geo_locations' => $circles !== [] ? ['custom_locations' => $circles] : ['countries' => [$store->country ?: 'CI']],
            'age_min' => $ageMin,
            'age_max' => $ageMax,
            'targeting_automation' => ['advantage_audience' => 0],
        ];
        if ($gender !== 'all') {
            $targeting['genders'] = [$gender === 'men' ? 1 : 2];
        }
        if ($interests !== []) {
            $targeting['flexible_spec'] = [['interests' => $interests]];
        }

        return $targeting;
    }

    /**
     * Personnes à faire revenir : le public est préparé chez Meta dès ce moment, pour se remplir avant le lancement.
     *
     * @return array{lower: int, upper: int, small: bool}
     */
    public function returning(Store $store, string $adAccount, string $source, int $days): array
    {
        $token = $this->token($store);
        $this->ensureAdAccount($store, $adAccount);
        try {
            return $this->audiences->size($token, $this->audiences->id($token, $adAccount, $this->pixel($store), $source, $days));
        } catch (RuntimeException $e) {
            throw new BusinessRuleException($this->audienceError($e));
        }
    }

    /** @return list<array{id: string, name: string}> */
    public function interests(Store $store, string $words): array
    {
        try {
            return $this->audiences->interests($this->token($store), $words);
        } catch (RuntimeException $e) {
            throw new BusinessRuleException($e->getMessage());
        }
    }

    /** @return list<array<string, mixed>> */
    public function posts(Store $store, string $page): array
    {
        $token = $this->token($store);
        if (! collect($this->pages($store))->contains('id', $page)) {
            throw new BusinessRuleException('Choisissez une page Facebook de votre compte Business.');
        }

        return $this->said(fn () => $this->media->posts($store, $token, $page));
    }

    /** @return array{session: string, video_id: string, from: int, to: int} */
    public function startVideo(Store $store, string $adAccount, int $bytes): array
    {
        $this->ensureAdAccount($store, $adAccount);

        return $this->said(fn () => $this->media->start($store, $this->token($store), $adAccount, $bytes));
    }

    /** @return array{from: int, to: int} */
    public function sendVideoPart(Store $store, string $session, int $from, UploadedFile $part): array
    {
        return $this->said(fn () => $this->media->transfer($store, $this->token($store), $session, $from, $part));
    }

    /** @return array{id: string, ready: bool, cover: ?string} */
    public function video(Store $store, string $id): array
    {
        return $this->said(fn () => $this->media->videoState($this->token($store), $id));
    }

    /** Refus de Meta rendu lisible à l'écran */
    private function said(callable $call): array
    {
        try {
            return $call();
        } catch (BusinessRuleException $e) {
            throw $e;
        } catch (RuntimeException $e) {
            throw new BusinessRuleException($e->getMessage());
        }
    }

    private function ensureAdAccount(Store $store, string $id): void
    {
        if (! (collect($this->adAccounts($store))->firstWhere('id', $id)['usable'] ?? false)) {
            throw new BusinessRuleException('Ce compte publicitaire ne peut pas être utilisé (compte inactif ou devise non prise en charge).');
        }
    }

    private function pixel(Store $store): string
    {
        return $store->marketingId('meta_pixel_id')
            ?? throw new BusinessRuleException('Il faut le pixel pour reconnaître vos visiteurs (menu Boost › Connecter mon Facebook).');
    }

    /** Refus d'un public : le plus courant est une règle de Meta que le marchand doit accepter une fois */
    private function audienceError(RuntimeException $e): string
    {
        return $e->getMessage().' Vérifiez que les conditions des publics de Meta sont acceptées.';
    }

    /**
     * Taille du public estimée par Meta (personnes), ou null si Meta ne répond pas.
     *
     * @return array{lower: int, upper: int}|null
     */
    public function audience(Store $store, string $adAccount, array $targeting): ?array
    {
        return Cache::remember('boost-audience:'.md5($adAccount.json_encode($targeting)), now()->addHours(6), function () use ($store, $adAccount, $targeting) {
            try {
                $row = $this->graph->graph('GET', $adAccount.'/delivery_estimate', $this->token($store), [
                    'targeting_spec' => json_encode($targeting), 'optimization_goal' => 'LINK_CLICKS',
                ])['data'][0] ?? [];
            } catch (RuntimeException|BusinessRuleException) {
                return null;
            }
            $lower = (int) ($row['estimate_mau_lower_bound'] ?? $row['estimate_dau'] ?? 0);
            $upper = (int) ($row['estimate_mau_upper_bound'] ?? $lower);

            return $upper > 0 ? ['lower' => $lower, 'upper' => $upper] : null;
        });
    }

    /**
     * Crée la pub chez Meta et la lance : campagne, ensemble (budget, durée, public), visuel (photo, carrousel ou
     * catalogue), pub. En cas d'échec, ce qui a été créé est supprimé et le boost est marqué « échoué ».
     *
     * @param  array<string, mixed>  $data
     */
    public function launch(Store $store, User $user, array $data): Boost
    {
        $token = $this->token($store);
        if ($this->credits->counting($store)) {
            $this->credits->welcome($store);
            if ((int) $store->order_credits <= 0) {
                throw new BusinessRuleException('Ton solde de commandes est vide : recharge-le pour lancer un boost.', 'payment');
            }
        }
        $account = collect($this->adAccounts($store))->firstWhere('id', $data['ad_account_id']);
        if (! $account || ! $account['usable']) {
            throw new BusinessRuleException('Ce compte publicitaire ne peut pas être utilisé (compte inactif ou devise non prise en charge).');
        }
        if (! collect($this->pages($store))->contains('id', $data['page_id'])) {
            throw new BusinessRuleException('Choisis une page Facebook de ton compte Business.');
        }
        $pixel = $store->marketingId('meta_pixel_id');
        $catalog = $store->marketingId('meta_catalog_id');
        if ($data['kind'] === 'catalog' && (! $catalog || ! $pixel)) {
            throw new BusinessRuleException('Pour booster le catalogue, branche d\'abord le pixel et le catalogue (menu Boost › Connecter mon Facebook).');
        }

        // Visiteurs à faire revenir et acheteurs à exclure : reconnus par le pixel
        $audience = $data['audience'] ?? null;
        $exclude = $audience !== null || ($data['exclude_buyers'] ?? false);
        if ($exclude) {
            $this->pixel($store);
        }

        $products = collect();
        if ($data['kind'] !== 'catalog') {
            $products = Product::with('images', 'variants')->whereIn('id', $data['product_ids'])->where('status', 'active')->get()
                ->sortBy(fn (Product $p) => array_search($p->id, $data['product_ids']))->values();
            if ($products->count() !== count($data['product_ids']) || $products->contains(fn (Product $p) => $p->images->isEmpty())) {
                throw new BusinessRuleException('Chaque produit boosté doit être en ligne et avoir une photo.');
            }
        }
        // Contenu déjà prêt : relu chez Meta avant de créer quoi que ce soit
        $content = match ($data['kind']) {
            'post' => $this->said(fn () => $this->media->post($store, $token, $data['page_id'], $data['content_id'])),
            'video' => $this->video($store, $data['content_id']),
            default => null,
        };
        if ($data['kind'] === 'video' && ! $content['ready']) {
            throw new BusinessRuleException('Meta prépare encore votre vidéo : réessayez dans une minute.');
        }
        // Départ programmé : heure de la boutique
        $start = empty($data['starts_at']) ? null : CarbonImmutable::createFromFormat('!Y-m-d\TH:i', $data['starts_at'], $store->timezone ?: 'Africa/Abidjan')->utc();
        if ($start && ($start->isPast() || $start->gt(now()->addDays(self::START_MAX_DAYS)))) {
            throw new BusinessRuleException('Choisissez un départ à venir, dans les '.self::START_MAX_DAYS.' prochains jours.');
        }
        $collection = $data['kind'] === 'catalog' && ! empty($data['collection_id']) ? Collection::findOrFail($data['collection_id']) : null;

        $name = match ($data['kind']) {
            'product' => $products->first()->title,
            'post' => 'Publication · '.(Str::squish($content['message'] ?? '') ?: ($products->first()->title ?? 'ma page')),
            'video' => 'Vidéo · '.($products->first()->title ?? 'toute la boutique'),
            'products' => $products->count().' produits : '.$products->pluck('title')->take(3)->implode(', '),
            default => 'Catalogue · '.($collection?->title ?? 'tout'),
        };
        $boost = Boost::create([
            'store_id' => $store->id, 'kind' => $data['kind'], 'destination' => $data['destination'] ?? 'shop', 'product_ids' => $products->pluck('id')->all() ?: null, 'collection_id' => $collection?->id,
            'name' => Str::limit($name, 180, '…'), 'daily_budget' => $data['daily_budget'], 'days' => $data['days'], 'zones' => $data['zones'] ?: null,
            'age_min' => $data['age_min'], 'age_max' => $data['age_max'], 'gender' => $data['gender'],
            'message' => $data['kind'] === 'post' ? $content['message'] : $data['message'], 'content' => $content ? ['id' => $content['id'], 'copied' => false] : null,
            'status' => 'review', 'ad_account_id' => $account['id'], 'currency' => $account['currency'], 'page_id' => $data['page_id'], 'starts_at' => $start, 'ends_at' => ($start ?? now())->addDays((int) $data['days']),
            'audience' => $audience, 'audience_days' => $audience ? ($data['audience_days'] ?? 30) : null, 'exclude_buyers' => $exclude,
            'interests' => $audience ? null : (($data['interests'] ?? []) ?: null),
            'created_by' => $user->id,
        ]);

        try {
            $this->createAd($store, $boost, $token, $products, $pixel, $catalog, $collection, $content);
        } catch (RuntimeException $e) {
            if ($boost->campaign_id) {
                try {
                    $this->graph->graph('POST', $boost->campaign_id, $token, ['status' => 'DELETED']);
                } catch (RuntimeException) {
                    // déjà supprimée ou injoignable
                }
            }
            // Pub WhatsApp : le refus le plus courant est une page sans numéro WhatsApp relié
            $reason = $e->getMessage().($boost->opensWhatsApp() ? ' Vérifiez que votre page Facebook est reliée à votre numéro WhatsApp.' : '').($this->step !== '' ? ' (étape : '.$this->step.')' : '');
            $boost->update(['status' => 'failed', 'error' => Str::limit($reason, 480)]);
            throw new BusinessRuleException('Meta n\'a pas créé la pub : '.$reason);
        }

        return $boost->fresh();
    }

    /** Étape en cours chez Meta, pour dire où une pub est refusée */
    private string $step = '';

    private function createAd(Store $store, Boost $boost, string $token, $products, ?string $pixel, ?string $catalog, ?Collection $collection, ?array $content): void
    {
        $act = $boost->ad_account_id;
        $tags = ['utm_source' => 'facebook', 'utm_medium' => 'boost', 'utm_content' => $boost->tag()];
        $link = fn (Product $p) => $store->url('/produits/'.$p->slug).'?'.http_build_query($tags + ['utm_campaign' => 'boost-'.$p->id]);
        $whatsapp = $boost->opensWhatsApp();
        $sales = $pixel !== null && ! $whatsapp;

        // Publics de visiteurs avant tout le reste : un refus ne laisse rien chez Meta
        $this->step = 'public';
        $targeting = $this->targeting($store, $boost->zones ?? [], $boost->age_min, $boost->age_max, $boost->gender, $boost->interests ?? []);
        try {
            if ($boost->audience !== null) {
                $targeting['custom_audiences'] = [['id' => $this->audiences->id($token, $act, $this->pixel($store), $boost->audience, $boost->audience_days)]];
            }
            if ($boost->exclude_buyers) {
                $targeting['excluded_custom_audiences'] = [['id' => $this->audiences->id($token, $act, $this->pixel($store), 'buyers', BoostAudiences::BUYER_DAYS)]];
            }
        } catch (RuntimeException $e) {
            throw new RuntimeException($this->audienceError($e));
        }

        // Catalogue : un ensemble de produits (en stock ; une collection ou tout)
        $this->step = 'ensemble de produits';
        if ($boost->kind === 'catalog') {
            $filter = ['availability' => ['eq' => 'in stock']];
            if ($collection) {
                $ids = $collection->products()->with('variants')->get()->flatMap(fn (Product $p) => $p->variants->map(fn ($v) => CatalogFeed::itemId($v->sku, $v->id)))->values()->all();
                $filter = ['and' => [$filter, ['retailer_id' => ['is_any' => $ids]]]];
            }
            $set = $this->productSet($catalog, $token, Str::limit('Boost '.$boost->id.' · '.($collection?->title ?? 'tout le catalogue'), 90, ''), $filter);
            $boost->update(['product_set_id' => $set]);
        }

        $this->step = 'campagne';
        $campaign = ['name' => 'Boost · '.$boost->name, 'objective' => $whatsapp ? 'OUTCOME_ENGAGEMENT' : ($sales ? 'OUTCOME_SALES' : 'OUTCOME_TRAFFIC'), 'status' => 'PAUSED',
            'special_ad_categories' => [], 'is_adset_budget_sharing_enabled' => false];
        if ($boost->kind === 'catalog') {
            $campaign['promoted_object'] = ['product_catalog_id' => $catalog];
        }
        $boost->update(['campaign_id' => (string) ($this->graph->graph('POST', $act.'/campaigns', $token, $campaign)['id'] ?? '')]);

        $this->step = 'groupe de publicités';
        $adset = [
            'name' => 'Boost '.$boost->id, 'campaign_id' => $boost->campaign_id, 'status' => 'ACTIVE',
            'daily_budget' => $this->metaBudget($boost->currency, $boost->daily_budget),
            'billing_event' => 'IMPRESSIONS', 'bid_strategy' => 'LOWEST_COST_WITHOUT_CAP',
            'optimization_goal' => $sales ? 'OFFSITE_CONVERSIONS' : 'LINK_CLICKS',
            'start_time' => ($boost->starts_at ?? now())->toIso8601String(), 'end_time' => $boost->ends_at->toIso8601String(),
            'targeting' => $targeting,
        ];
        // Instagram demande un compte Instagram lié à la Page ; sans lui (beaucoup de boutiques n'en ont pas), la pub reste sur Facebook
        $instagram = $this->instagramOf($boost->page_id, $token);
        if ($instagram === null) {
            $adset['targeting']['publisher_platforms'] = ['facebook'];
        }
        if ($whatsapp) {
            $adset = ['optimization_goal' => 'CONVERSATIONS', 'destination_type' => 'WHATSAPP', 'promoted_object' => ['page_id' => $boost->page_id]] + $adset;
        } elseif ($boost->kind === 'catalog') {
            $adset['promoted_object'] = ['product_set_id' => $boost->product_set_id, 'custom_event_type' => 'PURCHASE'];
        } elseif ($sales) {
            $adset['promoted_object'] = ['pixel_id' => $pixel, 'custom_event_type' => 'PURCHASE'];
        }
        // Produits (hors catalogue) : la pub vise les ventes encaissées quand Meta en reçoit assez ; s'il refuse cet
        // événement personnalisé, elle est créée sur les commandes comme avant
        $adsetId = null;
        if ($sales && $boost->kind !== 'catalog' && $this->aimsAtDelivered($store)) {
            try {
                $delivered = ['promoted_object' => ['pixel_id' => $pixel, 'custom_event_type' => 'OTHER', 'custom_event_str' => Conversions::DELIVERED]];
                $adsetId = (string) ($this->graph->graph('POST', $act.'/adsets', $token, $delivered + $adset)['id'] ?? '');
                $boost->update(['goal' => 'delivered']);
            } catch (RuntimeException $e) {
                Log::info('Boost : Meta refuse de viser les ventes encaissées', ['boost' => $boost->id, 'error' => $e->getMessage()]);
            }
        }
        // WhatsApp : le numéro de la boutique, quand la page en a plusieurs ; s'il n'est pas accepté, celui de la page
        $number = $whatsapp ? $this->whatsappNumber($store) : null;
        if ($number !== null) {
            $adsetId = $this->attempt($boost, $act.'/adsets', $token, ['promoted_object' => ['page_id' => $boost->page_id, 'whatsapp_phone_number' => ltrim($number, '+')]] + $adset);
        }
        $boost->update(['adset_id' => $adsetId ?? (string) ($this->graph->graph('POST', $act.'/adsets', $token, $adset)['id'] ?? '')]);

        $this->step = 'visuel de la pub';
        $shop = ['type' => 'SHOP_NOW'];
        $button = fn (string $url) => $shop + ['value' => ['link' => $url]];
        $home = $store->url('/').'?'.http_build_query($tags + ['utm_campaign' => 'boost-selection']);
        if ($whatsapp) {
            $link = fn (Product $p) => self::WHATSAPP_LINK;
            $home = self::WHATSAPP_LINK;
            $button = fn (string $url) => ['type' => 'WHATSAPP_MESSAGE', 'value' => ['app_destination' => 'WHATSAPP']];
        }
        $creative = ['name' => 'Boost '.$boost->id];
        if ($boost->kind === 'catalog') {
            $creative['product_set_id'] = $boost->product_set_id;
            $creative['url_tags'] = http_build_query($tags + ['utm_campaign' => 'boost-catalogue']);
            $creative['object_story_spec'] = ['page_id' => $boost->page_id, 'template_data' => [
                'link' => $store->url('/'), 'message' => $boost->message, 'name' => '{{product.name}}', 'description' => '{{product.price}}',
                'call_to_action' => $shop, 'multi_share_end_card' => false,
            ]];
        } elseif ($boost->kind === 'video') {
            $p = $products->first();
            $creative['object_story_spec'] = ['page_id' => $boost->page_id, 'video_data' => [
                'video_id' => $content['id'], 'image_url' => $content['cover'], 'message' => $boost->message, 'title' => $p->title ?? $store->name,
                'call_to_action' => $button($p ? $link($p) : $home),
            ]];
        } elseif ($boost->kind === 'post') {
            // Copie de la publication (même image, même texte), si Meta refuse l'originale
            $target = $products->isEmpty() ? $home : $link($products->first());
            $creative['object_story_spec'] = ['page_id' => $boost->page_id, 'link_data' => [
                'link' => $target, 'message' => $boost->message, 'picture' => $content['picture'], 'name' => $products->first()->title ?? $store->name,
                'call_to_action' => $button($target),
            ]];
        } elseif ($boost->kind === 'product') {
            $p = $products->first();
            $creative['object_story_spec'] = ['page_id' => $boost->page_id, 'link_data' => [
                'link' => $link($p), 'message' => $boost->message, 'picture' => $p->images->first()->urls()['large'], 'name' => $p->title,
                'description' => Money::format((int) $p->variants->min('price')), 'call_to_action' => $button($link($p)),
            ]];
        } else {
            $creative['object_story_spec'] = ['page_id' => $boost->page_id, 'link_data' => [
                'link' => $home, 'message' => $boost->message,
                'multi_share_optimized' => true, 'multi_share_end_card' => false,
                'child_attachments' => $products->map(fn (Product $p) => [
                    'link' => $link($p), 'picture' => $p->images->first()->urls()['large'], 'name' => Str::limit($p->title, 40, ''),
                    'description' => Money::format((int) $p->variants->min('price')), 'call_to_action' => $button($link($p)),
                ])->all(),
            ] + ($whatsapp ? ['call_to_action' => $button('')] : [])];
        }
        if ($instagram !== null) {
            $creative['instagram_user_id'] = $instagram;
        }
        $publish = fn (string $id) => ['name' => 'Boost '.$boost->id, 'adset_id' => $boost->adset_id, 'creative' => ['creative_id' => $id], 'status' => 'ACTIVE'];
        // La publication d'origine garde ses « j'aime » et commentaires ; le bouton mène à la boutique ou à WhatsApp
        if ($boost->kind === 'post') {
            $original = ['object_story_id' => $content['id'], 'call_to_action' => $button(Str::before($target, '?'))] + $creative;
            unset($original['object_story_spec']);
            if (! $whatsapp) {
                $original['url_tags'] = Str::after($target, '?');
            }
            $id = $this->attempt($boost, $act.'/adcreatives', $token, $original);
            $ad = $id === null ? null : $this->attempt($boost, $act.'/ads', $token, $publish($id));
            if ($ad !== null) {
                $boost->update(['ad_id' => $ad]);
                $this->activate($boost, $token);

                return;
            }
            $boost->update(['content' => ['copied' => true] + $boost->content]);
        }
        $creativeId = null;
        if ($whatsapp) {
            // Premier message déjà écrit pour le client : il nomme l'article ; s'il n'est pas accepté, celui de Meta
            $hello = $boost->kind !== 'products' && $products->isNotEmpty() ? 'Bonjour, je suis intéressé(e) par : '.$products->first()->title : 'Bonjour, je voudrais voir vos modèles';
            $welcome = $creative;
            $welcome['object_story_spec'][$boost->kind === 'video' ? 'video_data' : 'link_data']['page_welcome_message'] = json_encode(['type' => 'VISUAL_EDITOR', 'version' => 2, 'landing_screen_type' => 'welcome_message',
                'media_type' => 'text', 'text_format' => ['customer_action_type' => 'autofill_message', 'message' => ['autofill_message' => ['content' => $hello], 'text' => 'Bienvenue chez '.$store->name.' !']]]);
            $creativeId = $this->attempt($boost, $act.'/adcreatives', $token, $welcome);
        }
        $creativeId ??= (string) ($this->graph->graph('POST', $act.'/adcreatives', $token, $creative)['id'] ?? '');
        $this->step = 'pub';
        $boost->update(['ad_id' => (string) ($this->graph->graph('POST', $act.'/ads', $token, $publish($creativeId))['id'] ?? '')]);
        $this->activate($boost, $token);
    }

    private function activate(Boost $boost, string $token): void
    {
        $this->step = 'activation';
        $this->graph->graph('POST', $boost->campaign_id, $token, ['status' => 'ACTIVE']);
    }

    /**
     * Création avec un réglage facultatif : son identifiant, ou null si Meta refuse (l'appelant crée alors sans lui).
     *
     * @param  array<string, mixed>  $data
     */
    private function attempt(Boost $boost, string $path, string $token, array $data): ?string
    {
        try {
            return ((string) ($this->graph->graph('POST', $path, $token, $data)['id'] ?? '')) ?: null;
        } catch (RuntimeException $e) {
            Log::info('Boost : réglage facultatif refusé par Meta', ['boost' => $boost->id, 'path' => $path, 'error' => $e->getMessage()]);

            return null;
        }
    }

    /**
     * Ensemble de produits du boost. Meta refuse d'en créer un deuxième avec le même filtre (« ensemble de produits
     * doublon », par exemple après une pub refusée ou un boost précédent) : on reprend alors celui qui existe.
     *
     * @param  array<string, mixed>  $filter
     */
    private function productSet(string $catalog, string $token, string $name, array $filter): string
    {
        try {
            return (string) ($this->graph->graph('POST', $catalog.'/product_sets', $token, ['name' => $name, 'filter' => json_encode($filter)])['id'] ?? '');
        } catch (RuntimeException $e) {
            $wanted = $this->normalized($filter);
            $rows = $this->graph->graph('GET', $catalog.'/product_sets', $token, ['fields' => 'id,name,filter', 'limit' => 200])['data'] ?? [];
            foreach ($rows as $row) {
                $existing = is_string($row['filter'] ?? null) ? json_decode($row['filter'], true) : ($row['filter'] ?? null);
                if (is_array($existing) && $this->normalized($existing) === $wanted) {
                    return (string) $row['id'];
                }
            }

            throw $e;
        }
    }

    /** Filtre comparable : clés triées, listes triées (Meta peut renvoyer le même filtre dans un autre ordre) */
    private function normalized(array $value): array
    {
        foreach ($value as $key => $item) {
            if (is_array($item)) {
                $value[$key] = $this->normalized($item);
            }
        }
        array_is_list($value) ? sort($value) : ksort($value);

        return $value;
    }

    /**
     * Compte Instagram professionnel lié à la Page Facebook, ou null (pas de compte lié, ou Meta ne le donne pas).
     */
    private function instagramOf(string $pageId, string $token): ?string
    {
        try {
            $page = $this->graph->graph('GET', $pageId, $token, ['fields' => 'instagram_business_account{id},connected_instagram_account{id}']);
        } catch (RuntimeException) {
            return null;
        }
        $id = (string) ($page['instagram_business_account']['id'] ?? $page['connected_instagram_account']['id'] ?? '');

        return $id !== '' ? $id : null;
    }

    /** Pause, reprise ou arrêt définitif */
    public function setStatus(Boost $boost, string $action): Boost
    {
        if (! in_array($boost->status, Boost::LIVE, true)) {
            throw new BusinessRuleException('Ce boost est terminé.');
        }
        $token = $this->token($boost->store);
        try {
            $this->graph->graph('POST', $boost->campaign_id, $token, ['status' => $action === 'resume' ? 'ACTIVE' : 'PAUSED']);
        } catch (RuntimeException $e) {
            throw new BusinessRuleException($e->getMessage());
        }
        $boost->update(['status' => match ($action) {
            'resume' => $boost->startsLater() ? 'scheduled' : 'active', 'pause' => 'paused', default => 'ended'
        }]);

        return $this->sync($boost);
    }

    /** Prolonger : la fin recule du nombre de jours (et repart de maintenant si le boost était fini) */
    public function extend(Boost $boost, int $days): Boost
    {
        if (! in_array($boost->status, [...Boost::LIVE, 'ended'], true)) {
            throw new BusinessRuleException('Ce boost ne peut pas être prolongé.');
        }
        $token = $this->token($boost->store);
        $end = ($boost->ends_at->isPast() ? now() : $boost->ends_at)->copy()->addDays($days);
        try {
            $this->graph->graph('POST', $boost->adset_id, $token, ['end_time' => $end->toIso8601String()]);
            if (in_array($boost->status, ['paused', 'ended'], true)) {
                $this->graph->graph('POST', $boost->campaign_id, $token, ['status' => 'ACTIVE']);
            }
        } catch (RuntimeException $e) {
            throw new BusinessRuleException($e->getMessage());
        }
        $boost->update([
            'ends_at' => $end, 'days' => $boost->days + $days,
            'budget_max' => $boost->budget_max === null ? null : $boost->budget_max + $boost->daily_budget * $days,
            'status' => match (true) {
                $boost->status === 'review' => 'review',
                $boost->startsLater() => 'scheduled',
                default => 'active',
            },
        ]);

        return $this->sync($boost);
    }

    /**
     * Change le budget par jour sans relancer la pub. Le total maximum devient : déjà dépensé, plus le nouveau budget
     * pour chaque jour restant.
     */
    public function changeBudget(Boost $boost, int $daily): Boost
    {
        if (! in_array($boost->status, Boost::LIVE, true) || $boost->ends_at->isPast()) {
            throw new BusinessRuleException('Ce boost est terminé.');
        }
        if ($daily === $boost->daily_budget) {
            return $boost;
        }
        $token = $this->token($boost->store);
        try {
            $this->graph->graph('POST', $boost->adset_id, $token, ['daily_budget' => $this->metaBudget($boost->currency, $daily)]);
        } catch (RuntimeException $e) {
            throw new BusinessRuleException($e->getMessage());
        }
        $boost->update(['daily_budget' => $daily]);
        $boost = $this->sync($boost);
        $boost->update(['budget_max' => $boost->spend + $daily * $this->daysLeft($boost)]);

        return $boost;
    }

    /** Jours de pub encore à venir, celui en cours compris */
    private function daysLeft(Boost $boost): int
    {
        $from = $boost->startsLater() ? $boost->starts_at : now();

        return $boost->ends_at->lte($from) ? 0 : min($boost->days, (int) ceil($from->diffInSeconds($boost->ends_at) / 86400));
    }

    /** Montant en FCFA dans l'unité attendue par Meta (centimes pour l'euro et le dollar) */
    private function metaBudget(string $currency, int $amount): int
    {
        [$rate, $minor] = self::CURRENCIES[$currency];

        return max(1, (int) round($amount / $rate * $minor));
    }

    /**
     * Qui réagit à la pub : clics par âge, femmes ou hommes, et endroit où elle a été vue, avec le public qui ressort
     * (pour relancer vers lui). « available » est faux quand Meta ne donne pas ces détails pour ce compte.
     *
     * @return array{available: bool, clicks: int, ages: list<array{key: string, clicks: int}>, genders: list<array{key: string, clicks: int}>, places: list<array{key: string, clicks: int}>, best: ?array{gender: string, age: ?array{0: int, 1: int}}}
     */
    public function insights(Boost $boost): array
    {
        if (! $boost->campaign_id) {
            throw new BusinessRuleException('Cette pub n\'a pas été créée chez Meta.');
        }
        $token = $this->token($boost->store);
        try {
            return Cache::remember('boost-insights:'.$boost->id, now()->addMinutes(30), function () use ($boost, $token) {
                $read = fn (string $breakdowns) => $this->graph->graph('GET', $boost->campaign_id.'/insights', $token, [
                    'fields' => 'clicks', 'breakdowns' => $breakdowns, 'date_preset' => 'maximum', 'limit' => 200,
                ])['data'] ?? [];

                return $this->reactions($read('age,gender'), $read('publisher_platform,platform_position'));
            });
        } catch (RuntimeException $e) {
            throw new BusinessRuleException($e->getMessage());
        }
    }

    /**
     * @param  list<array<string, mixed>>  $people  clics par âge et sexe
     * @param  list<array<string, mixed>>  $positions  clics par emplacement
     * @return array<string, mixed>
     */
    private function reactions(array $people, array $positions): array
    {
        $sum = fn (array $rows, callable $key) => collect($rows)->groupBy($key)->map(fn ($g) => (int) $g->sum(fn ($r) => (int) ($r['clicks'] ?? 0)));
        $list = fn ($totals, array $keys) => collect($keys)->map(fn ($k) => ['key' => $k, 'clicks' => (int) ($totals[$k] ?? 0)])->values()->all();
        $age = fn (array $r) => in_array($r['age'] ?? '', ['45-54', '55-64', '65+'], true) ? '45+' : ($r['age'] ?? '');
        $ageRanges = ['18-24' => [18, 24], '25-34' => [25, 34], '35-44' => [35, 44], '45+' => [45, 65]];

        $byGender = $sum($people, fn ($r) => $r['gender'] ?? '');
        $byAge = $sum($people, $age);
        $places = $sum($positions, fn ($r) => match (true) {
            Str::contains($r['platform_position'] ?? '', ['reel', 'stor']) => 'stories',
            in_array($r['publisher_platform'] ?? '', ['facebook', 'instagram'], true) => $r['publisher_platform'],
            default => 'other',
        });

        // Le public qui ressort : un sexe à 60 % des clics, puis la tranche d'âge qui en fait au moins 35 %
        $total = (int) $byAge->sum();
        $best = null;
        if ($total >= self::INSIGHTS_MIN) {
            $gender = collect(['female' => 'women', 'male' => 'men'])->first(fn ($g, $k) => ($byGender[$k] ?? 0) >= 0.6 * $total) ?? 'all';
            $meta = ['women' => 'female', 'men' => 'male'][$gender] ?? null;
            $within = $sum(array_filter($people, fn ($r) => $meta === null || ($r['gender'] ?? '') === $meta), $age);
            $top = collect($ageRanges)->keys()->sortByDesc(fn ($k) => $within[$k] ?? 0)->first();
            $range = ($within[$top] ?? 0) >= 0.35 * $within->sum() ? $ageRanges[$top] : null;
            $best = $gender === 'all' && $range === null ? null : ['gender' => $gender, 'age' => $range];
        }

        return [
            'available' => $people !== [] || $positions !== [],
            'clicks' => $total,
            'ages' => $list($byAge, array_keys($ageRanges)),
            'genders' => [['key' => 'women', 'clicks' => (int) ($byGender['female'] ?? 0)], ['key' => 'men', 'clicks' => (int) ($byGender['male'] ?? 0)]],
            'places' => array_values(array_filter($list($places, ['facebook', 'instagram', 'stories', 'other']), fn ($p) => $p['clicks'] > 0)),
            'best' => $best,
        ];
    }

    /**
     * Relit chez Meta l'état de la pub et ses chiffres, compte les commandes venues de la pub et retire le prix de
     * l'assistant du crédit pour les nouvelles commandes. Prévient l'équipe quand la pub commence ou est refusée.
     */
    public function sync(Boost $boost): Boost
    {
        $store = $boost->store;
        $before = $boost->status;
        if ($boost->campaign_id && $boost->status !== 'failed') {
            try {
                $token = $this->token($store);
                [$rate] = self::CURRENCIES[$boost->currency] ?? [1];
                $stats = $this->graph->graph('GET', $boost->campaign_id.'/insights', $token, ['fields' => 'spend,clicks,impressions'.($boost->opensWhatsApp() ? ',actions' : ''), 'date_preset' => 'maximum'])['data'][0] ?? [];
                $boost->fill(['spend' => (int) round((float) ($stats['spend'] ?? 0) * $rate), 'clicks' => (int) ($stats['clicks'] ?? 0), 'impressions' => (int) ($stats['impressions'] ?? 0)]);
                if ($boost->opensWhatsApp()) {
                    $boost->messages = (int) (collect($stats['actions'] ?? [])->firstWhere('action_type', 'onsite_conversion.messaging_conversation_started_7d')['value'] ?? 0);
                }
                if (in_array($boost->status, Boost::LIVE, true) && $boost->ad_id) {
                    $ad = $this->graph->graph('GET', $boost->ad_id, $token, ['fields' => 'effective_status,ad_review_feedback,campaign{effective_status}']);
                    // Supprimé ou archivé chez Meta (la pub ou sa campagne) : le boost est fini, ses chiffres restent
                    $goneAtMeta = array_intersect([$ad['effective_status'] ?? '', $ad['campaign']['effective_status'] ?? ''], ['DELETED', 'ARCHIVED']) !== [];
                    $boost->status = match (true) {
                        $boost->ends_at->isPast(), $goneAtMeta => 'ended',
                        ($ad['effective_status'] ?? '') === 'DISAPPROVED' => 'refused',
                        in_array($ad['effective_status'] ?? '', ['PENDING_REVIEW', 'IN_PROCESS'], true) => 'review',
                        in_array($ad['effective_status'] ?? '', ['PAUSED', 'CAMPAIGN_PAUSED', 'ADSET_PAUSED'], true) => 'paused',
                        ($ad['effective_status'] ?? '') === 'ACTIVE' => $boost->startsLater() ? 'scheduled' : 'active',
                        default => $boost->status,
                    };
                    if ($boost->status === 'refused') {
                        $boost->error = Str::limit(collect($ad['ad_review_feedback']['global'] ?? [])->implode(' '), 480) ?: 'Pub refusée par Meta.';
                    }
                }
            } catch (RuntimeException|BusinessRuleException) {
                // Meta injoignable : on garde les derniers chiffres
            }
        }

        // Commandes venues de la pub (sans les annulées) ; les nouvelles sont retirées du solde
        $orders = Order::forStore($store->id)->where('utm->utm_content', $boost->tag())
            ->whereNotIn('status', [OrderStatus::Cancelled->value, OrderStatus::Returned->value]);
        $boost->orders = (clone $orders)->count();
        $boost->sales = (int) (clone $orders)->sum('total');
        // Déjà payantes par ailleurs (live, récap, panier ou modèles WhatsApp) : pas comptées une deuxième fois
        $new = max(0, (clone $orders)->whereNull('credit_channel')->where('source', '<>', OrderSource::Live->value)->count() - $boost->billed_orders);
        DB::transaction(function () use ($boost, $store, $new) {
            if ($new > 0) {
                $used = $this->credits->counting($store) ? $new * $this->credits->settings()['boost_weight'] : 0;
                $this->credits->debit($store, $used);
                $boost->billed_orders += $new;
                $boost->credits_used += $used;
            }
            $boost->synced_at = now();
            $boost->save();
        });

        if ($before !== $boost->status) {
            match ($boost->status) {
                'active' => $this->notify($store, 'Ton boost a commencé', '« '.$boost->name.' » est en ligne sur Facebook et Instagram.'),
                'refused' => $this->notify($store, 'Boost refusé par Meta', '« '.$boost->name.' » : '.$boost->error),
                'ended' => $this->notify($store, 'Boost terminé', '« '.$boost->name.' » : '.$boost->orders.' commande'.($boost->orders > 1 ? 's' : '').' pour '.Money::format($boost->spend).' de pub.'.($boost->messages > 0 ? ' Discussions WhatsApp ouvertes : '.$boost->messages.'.' : '')),
                default => null,
            };
        }

        return $boost;
    }

    private function notify(Store $store, string $title, string $body): void
    {
        $this->notifier->notify($store, Permission::StoreManage->value, new BoostNotice($store->id, $title, $body));
    }

    /**
     * Marge par commande des produits boostés (prix moins prix d'achat), ou null si le prix d'achat n'est pas saisi.
     * Catalogue, ou contenu sans article précis : la marge moyenne des produits en ligne.
     */
    public function margin(Boost $boost): ?int
    {
        $products = Product::with('variants')->where('status', 'active')
            ->when($boost->kind !== 'catalog' && ($boost->content === null || $boost->product_ids), fn ($q) => $q->whereIn('id', $boost->product_ids ?? []))->limit(200)->get();
        $margins = $products->map(function (Product $p) {
            $v = $p->variants->filter(fn ($v) => $v->is_active && (int) $v->cost_price > 0)->sortBy('price')->first();

            return $v ? (int) $v->price - (int) $v->cost_price : null;
        })->filter(fn ($m) => $m !== null);

        return $margins->isEmpty() ? null : (int) round($margins->avg());
    }

    /**
     * Conseil sur un boost en cours : pause si la pub coûte plus que la marge par commande (ou aucune commande après
     * deux jours de budget), prolonger si elle coûte moins de 60 % de la marge. Sans prix d'achat : demander de le
     * saisir. Rien tant que la pub n'a pas assez tourné.
     *
     * @return array{kind: string, margin: ?int}|null
     */
    public function advice(Boost $boost): ?array
    {
        if (! in_array($boost->status, ['active', 'paused'], true) || ($boost->orders < 2 && $boost->spend < 2 * $boost->daily_budget)) {
            return null;
        }
        $margin = $this->margin($boost);
        // Pub WhatsApp : des clients ont écrit, la vente se fait peut-être sans être saisie ici
        if ($boost->orders === 0 && $boost->messages > 0) {
            return null;
        }
        if ($boost->orders === 0) {
            return ['kind' => 'stop', 'margin' => $margin];
        }
        if ($margin === null) {
            return ['kind' => 'cost', 'margin' => null];
        }
        $cost = $boost->spend / $boost->orders;

        return match (true) {
            $cost > $margin => ['kind' => 'stop', 'margin' => $margin],
            $cost <= 0.6 * $margin && $boost->status === 'active' => ['kind' => 'go', 'margin' => $margin],
            default => null,
        };
    }

    /**
     * Résultat réel d'un boost : parmi les commandes venues de la pub, celles livrées et payées en entier, celles
     * perdues (annulées ou retournées) et celles encore en cours. Bilan : marge des ventes encaissées (comme dans les
     * statistiques : articles moins remises moins prix d'achat) moins la pub ; null tant qu'un prix d'achat manque.
     *
     * @return array{paid: int, paid_sales: int, lost: int, pending: int, cost_per_paid: ?int, profit: ?int, final: bool}
     */
    public function outcome(Boost $boost): array
    {
        $paid = "status = 'completed' AND payment_status = 'paid'";
        $row = Order::forStore($boost->store_id)->where('utm->utm_content', $boost->tag())->toBase()->selectRaw("
            COUNT(*) AS total,
            COALESCE(SUM(CASE WHEN {$paid} THEN 1 ELSE 0 END), 0) AS paid,
            COALESCE(SUM(CASE WHEN {$paid} THEN total ELSE 0 END), 0) AS paid_sales,
            COALESCE(SUM(CASE WHEN {$paid} AND cost_total IS NOT NULL THEN subtotal - discount_total - points_discount - referral_discount - cost_total ELSE 0 END), 0) AS margin,
            COALESCE(SUM(CASE WHEN {$paid} AND cost_total IS NULL THEN 1 ELSE 0 END), 0) AS without_cost,
            COALESCE(SUM(CASE WHEN status IN ('cancelled', 'returned') THEN 1 ELSE 0 END), 0) AS lost
        ")->first();
        $count = (int) $row->paid;
        $pending = (int) $row->total - $count - (int) $row->lost;

        return [
            'paid' => $count, 'paid_sales' => (int) $row->paid_sales, 'lost' => (int) $row->lost, 'pending' => $pending,
            'cost_per_paid' => $count > 0 ? (int) round($boost->spend / $count) : null,
            'profit' => (int) $row->without_cost === 0 && ($count > 0 || $boost->spend > 0) ? (int) $row->margin - $boost->spend : null,
            // Définitif : la pub ne dépense plus et plus aucune commande n'attend d'être livrée
            'final' => $pending === 0 && ! in_array($boost->status, Boost::LIVE, true),
        ];
    }

    /** @return array<string, mixed> */
    public function present(Boost $boost): array
    {
        return [
            'id' => $boost->id, 'kind' => $boost->kind, 'destination' => $boost->destination, 'name' => $boost->name, 'status' => $boost->status, 'error' => $boost->error,
            'product_ids' => $boost->product_ids ?? [], 'collection_id' => $boost->collection_id, 'content' => $boost->content,
            // Pour relancer le même boost : produits avec leur photo
            'products' => $boost->product_ids ? Product::with('images', 'variants')->whereIn('id', $boost->product_ids)->get()->map(fn (Product $p) => [
                'id' => $p->id, 'title' => $p->title, 'image' => $p->images->first()?->urls()['medium'] ?? null, 'price' => (int) $p->variants->min('price'), 'sold' => 0,
            ])->values()->all() : [],
            'daily_budget' => $boost->daily_budget, 'days' => $boost->days, 'days_left' => $this->daysLeft($boost), 'zones' => $boost->zones ?? [], 'age_min' => $boost->age_min,
            'audience' => $boost->audience, 'audience_days' => $boost->audience_days, 'exclude_buyers' => $boost->exclude_buyers, 'interests' => $boost->interests ?? [],
            'age_max' => $boost->age_max, 'gender' => $boost->gender, 'message' => $boost->message,
            'ad_account_id' => $boost->ad_account_id, 'page_id' => $boost->page_id, 'goal' => $boost->goal ?? 'purchase',
            'budget_total' => $boost->budgetTotal(), 'spend' => $boost->spend, 'clicks' => $boost->clicks, 'messages' => $boost->messages,
            'cost_per_message' => $boost->messages > 0 ? (int) round($boost->spend / $boost->messages) : null,
            'impressions' => $boost->impressions, 'orders' => $boost->orders, 'sales' => $boost->sales, 'credits_used' => $boost->credits_used,
            'cost_per_order' => $boost->orders > 0 ? (int) round($boost->spend / $boost->orders) : null,
            'advice' => $this->advice($boost),
            'outcome' => $this->outcome($boost),
            'day' => max(1, min($boost->days, (int) floor(($boost->starts_at ?? $boost->created_at)->diffInDays(now())) + 1)),
            'starts_at' => $boost->starts_at?->toIso8601String(),
            'ends_at' => $boost->ends_at->toIso8601String(), 'created_at' => $boost->created_at->toIso8601String(),
        ];
    }
}
