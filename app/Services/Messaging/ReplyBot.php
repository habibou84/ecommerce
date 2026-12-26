<?php

namespace App\Services\Messaging;

use App\Enums\OrderSource;
use App\Enums\Permission;
use App\Models\Boost;
use App\Models\Conversation;
use App\Models\ConversationMessage;
use App\Models\Order;
use App\Models\ReplyScenario;
use App\Models\Store;
use App\Notifications\CustomerMessage;
use App\Services\Accounts\TeamNotifier;
use App\Services\Billing\ProOrders;
use App\Services\Live\LiveCheckout;
use App\Services\Platform\Features;
use App\Services\Storefront\StorefrontCatalog;
use App\Services\WhatsApp\DeliveryFeesOnWhatsApp;
use App\Services\WhatsApp\Inbox;
use App\Services\WhatsApp\ModelsOnWhatsApp;
use App\Services\WhatsApp\WhatsAppCloud;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Jibiat\Socle\Money;
use Throwable;

/**
 * Bot de réponses, sans IA : il répond aux clients WhatsApp avec les scénarios de la boutique (texte, photos de
 * l'article, boutons). Le prix et les tailles sont lus dans la fiche produit, jamais écrits à la main.
 *
 * Il passe après les assistants qui existent (live, récap, modèles, prix de livraison) et avant l'assistant IA :
 * - bouton du bot touché (« bot:… »), ou numéro tapé sur le WhatsApp relié par QR code ;
 * - client arrivé par une pub du boost : la fiche de l'article de la pub ;
 * - mots du client (« prix », « livraison », « ma commande »…) : le scénario qui les porte ;
 * - premier message : l'accueil ;
 * - message pas compris : l'assistant IA s'il est allumé, sinon le menu, puis la main au vendeur.
 *
 * « Commander » ouvre la commande des modèles (taille, quartier, récapitulatif). Garde-fous : silence de 30 min après
 * une réponse de l'équipe, de 6 h après « Parler au vendeur », et au plus 20 messages par conversation et par jour.
 */
class ReplyBot
{
    public const FEATURE = 'reply_bot';

    public const HUMAN_PAUSE_MINUTES = 30;

    public const SILENCE_HOURS = 6;

    public const PER_CONVERSATION_DAY = 20;

    public const MAX_BUTTONS = 3;

    /** Ce qu'un bouton fait (le libellé est celui du marchand) */
    public const ACTIONS = [
        'order' => 'Commander',
        'models' => 'Voir nos modèles',
        'delivery' => 'Prix de livraison',
        'status' => 'Où est ma commande',
        'seller' => 'Parler au vendeur',
    ];

    /** Mots remplacés dans le texte d'une réponse */
    public const VARIABLES = ['boutique', 'article', 'prix', 'tailles', 'lien', 'commande', 'statut'];

    /**
     * Scénarios tout prêts, dans l'ordre de l'écran ; « custom » : ceux que le marchand ajoute.
     *
     * @var array<string, array{title: string, hint: string, keywords: list<string>, body: ?string, with_photos: bool, buttons: list<array{label: string, action: string}>, enabled: bool}>
     */
    public const KINDS = [
        'welcome' => ['title' => 'Accueil', 'hint' => 'Premier message : le menu', 'keywords' => [], 'enabled' => true, 'with_photos' => false,
            'body' => "Bonjour 👋 Bienvenue chez {boutique} !\nQue voulez-vous faire ?",
            'buttons' => [['label' => '👗 Nos modèles', 'action' => 'models'], ['label' => '🛵 Livraison', 'action' => 'delivery'], ['label' => '📞 Le vendeur', 'action' => 'seller']]],
        'ad' => ['title' => 'Arrivée par une pub', 'hint' => 'La fiche de l\'article du boost', 'keywords' => [], 'enabled' => true, 'with_photos' => true,
            'body' => "Merci pour votre message 😍\n*{article}* : {prix}\n{tailles}",
            'buttons' => [['label' => '🛍️ Commander', 'action' => 'order'], ['label' => '🛵 Livraison', 'action' => 'delivery'], ['label' => '📞 Le vendeur', 'action' => 'seller']]],
        'models' => ['title' => 'Nos modèles', 'hint' => 'Catégories et photos, « Je prends »', 'enabled' => true, 'with_photos' => true,
            'keywords' => ['modeles', 'catalogue', 'vous avez quoi', 'photos', 'nouveautes'],
            'body' => 'Bonjour 👋 Voici nos catégories. Touchez pour voir les photos :', 'buttons' => []],
        'price' => ['title' => 'Prix d\'un article', 'hint' => '« prix », « combien »…', 'enabled' => true, 'with_photos' => true,
            'keywords' => ['prix', 'combien', 'c est combien', 'tarif', 'ca coute'],
            'body' => "*{article}* est à {prix}.\n{tailles}",
            'buttons' => [['label' => '🛍️ Commander', 'action' => 'order'], ['label' => '🛵 Livraison', 'action' => 'delivery'], ['label' => '📞 Le vendeur', 'action' => 'seller']]],
        'delivery' => ['title' => 'Livraison et frais', 'hint' => 'Les communes et leurs prix', 'enabled' => true, 'with_photos' => false,
            'keywords' => ['livraison', 'livrer', 'livrez', 'frais de livraison'], 'body' => null, 'buttons' => []],
        'order_status' => ['title' => 'Où est ma commande ?', 'hint' => 'Le statut de sa dernière commande', 'enabled' => true, 'with_photos' => false,
            'keywords' => ['ma commande', 'mon colis', 'suivi', 'pas encore recu', 'toujours pas recu', 'pas recu'],
            'body' => '📦 Votre commande {commande} : *{statut}*.',
            'buttons' => [['label' => '📞 Le vendeur', 'action' => 'seller']]],
        'hours' => ['title' => 'Horaires', 'hint' => 'Vos heures d\'ouverture', 'enabled' => false, 'with_photos' => false,
            'keywords' => ['horaire', 'horaires', 'ouvert', 'ouverture', 'fermez', 'ferme'],
            'body' => 'Nous sommes ouverts du lundi au samedi, de 8 h à 20 h.', 'buttons' => []],
        'fallback' => ['title' => 'Message pas compris', 'hint' => 'Le menu, puis la main au vendeur', 'keywords' => [], 'enabled' => true, 'with_photos' => false,
            'body' => "Je n'ai pas bien compris 🙏 Touchez un bouton :",
            'buttons' => [['label' => '👗 Nos modèles', 'action' => 'models'], ['label' => '🛵 Livraison', 'action' => 'delivery'], ['label' => '📞 Le vendeur', 'action' => 'seller']]],
    ];

    /** Scénarios cherchés par les mots du client, dans cet ordre (les ajoutés par le marchand d'abord) */
    private const BY_WORDS = ['custom', 'order_status', 'hours', 'delivery', 'models', 'price'];

    private const STOP_WORDS = ['les', 'des', 'une', 'pour', 'avec', 'sans', 'est', 'c est', 'vous', 'nous', 'votre', 'cette', 'ces', 'svp', 'bonjour', 'bonsoir', 'combien', 'prix'];

    public function __construct(
        private readonly Inbox $inbox,
        private readonly ModelsOnWhatsApp $models,
        private readonly DeliveryFeesOnWhatsApp $fees,
        private readonly StorefrontCatalog $catalog,
        private readonly TeamNotifier $team,
    ) {}

    /** Le bot répond pour cette boutique : fonction ouverte par la console et allumée par le marchand */
    public static function on(Store $store): bool
    {
        return (bool) ($store->auto_replies['bot'] ?? false) && app(Features::class)->enabled(self::FEATURE, $store);
    }

    /**
     * Scénarios de la boutique, ceux tout prêts créés au premier appel.
     *
     * @return Collection<int, ReplyScenario>
     */
    public function scenarios(Store $store): Collection
    {
        $existing = ReplyScenario::forStore($store->id)->pluck('kind')->all();
        $position = 0;
        foreach (self::KINDS as $kind => $default) {
            $position++;
            if (! in_array($kind, $existing, true)) {
                // « Nos modèles » reprend l'interrupteur des modèles d'avant le bot
                $enabled = $kind === 'models' ? (bool) $store->whatsapp_models : $default['enabled'];
                ReplyScenario::create(['store_id' => $store->id, 'kind' => $kind, 'title' => $default['title'], 'enabled' => $enabled,
                    'keywords' => $default['keywords'], 'body' => $default['body'], 'with_photos' => $default['with_photos'],
                    'buttons' => $default['buttons'], 'sort_order' => $position * 10]);
            }
        }

        // Ordre du parcours du client (KINDS), puis ceux ajoutés par le marchand
        $order = array_flip(array_keys(self::KINDS));

        return ReplyScenario::forStore($store->id)->orderBy('sort_order')->orderBy('id')->get()
            ->sortBy(fn (ReplyScenario $s) => $order[$s->kind] ?? count($order), SORT_NUMERIC)->values();
    }

    /**
     * Message reçu : le bot répond s'il le peut. Vrai si le message a été traité (l'assistant IA ne répond pas).
     */
    public function handle(Conversation $conversation, ConversationMessage $message, ?string $payload = null, ?string $adId = null): bool
    {
        if ($conversation->channel !== 'whatsapp' || $message->direction !== 'in') {
            return false;
        }
        $store = $conversation->store ?? Store::find($conversation->store_id);
        if ($store === null || ! self::on($store) || Cache::has(self::key('silent', $conversation)) || ! app(ProOrders::class)->open($store)) {
            return false;
        }
        // WhatsApp relié par QR code : numéro tapé en réponse aux choix du bot
        if ($payload === null && $message->type === 'text' && preg_match('/^\s*(\d)\s*$/', (string) $message->body, $m) === 1) {
            $payload = Cache::get(self::key('options', $conversation))[(int) $m[1]] ?? null;
        }
        if ($payload !== null && str_starts_with($payload, 'bot:')) {
            Cache::forget(self::key('options', $conversation));

            return $this->act($store, $conversation, $payload);
        }
        if ($this->paused($conversation)) {
            return false;
        }
        $scenarios = $this->scenarios($store)->where('enabled', true);

        // Client arrivé par une pub du boost : la fiche de l'article de la pub
        $ad = $scenarios->firstWhere('kind', 'ad');
        if ($adId !== null && $ad !== null && ($product = $this->adProduct($store, $adId)) !== null) {
            return $this->product($store, $conversation, $ad, $product);
        }

        $text = in_array($message->type, ['text', 'button', 'interactive'], true) ? self::words((string) $message->body) : '';
        if ($text !== '') {
            foreach (self::BY_WORDS as $kind) {
                foreach ($scenarios->where('kind', $kind) as $scenario) {
                    if (self::matches($text, $scenario->keywords ?? [])) {
                        return $this->run($store, $conversation, $scenario, $text);
                    }
                }
            }
        }

        // Premier message (rien depuis 12 h) : l'accueil
        $welcome = $scenarios->firstWhere('kind', 'welcome');
        if ($welcome !== null && $this->firstMessage($conversation, $message)) {
            return $this->send($store, $conversation, $welcome);
        }

        // Pas compris : l'assistant IA s'il est allumé, sinon le menu, puis le vendeur
        if (AutoReplier::settings($store)['enabled']) {
            return false;
        }
        $fallback = $scenarios->firstWhere('kind', 'fallback');
        if ($fallback === null) {
            return false;
        }
        $misses = (int) Cache::get(self::key('miss', $conversation), 0);
        Cache::put(self::key('miss', $conversation), $misses + 1, now()->addHours(self::SILENCE_HOURS));

        return $misses === 0 ? $this->send($store, $conversation, $fallback) : $this->handOff($store, $conversation);
    }

    /**
     * Chiffres du jour pour l'onglet WhatsApp : clients servis par le bot, commandes prises dans WhatsApp, clients
     * passés au vendeur.
     *
     * @return array{served: int, orders: int, handoffs: int}
     */
    public function today(Store $store): array
    {
        $day = now()->toDateString();

        return [
            'served' => (int) Cache::get("reply-bot:served:{$store->id}:{$day}", 0),
            'orders' => Order::forStore($store->id)->where('source', OrderSource::Whatsapp->value)->where('created_at', '>=', now()->startOfDay())->count(),
            'handoffs' => (int) Cache::get("reply-bot:handoffs:{$store->id}:{$day}", 0),
        ];
    }

    /**
     * Texte d'une réponse, mots remplacés, lignes vides en trop retirées.
     *
     * @param  array<string, string>  $values
     */
    public static function fill(?string $body, array $values): string
    {
        $text = (string) preg_replace_callback('/\{(\w+)\}/u', fn ($m) => array_key_exists($m[1], $values) ? $values[$m[1]] : $m[0], (string) $body);

        return trim((string) preg_replace("/\n{3,}/", "\n\n", (string) preg_replace('/[ \t]+\n/', "\n", $text)));
    }

    /** Message du client en mots simples : minuscules, sans accents ni ponctuation */
    public static function words(string $text): string
    {
        return Str::of(Str::ascii(mb_strtolower($text)))->replaceMatches('/[^a-z0-9]+/', ' ')->squish()->value();
    }

    /**
     * Un des mots (ou groupes de mots) du scénario est dans le message.
     *
     * @param  list<string>  $keywords
     */
    public static function matches(string $words, array $keywords): bool
    {
        foreach ($keywords as $keyword) {
            $keyword = self::words((string) $keyword);
            if ($keyword !== '' && preg_match('/(?<![a-z0-9])'.preg_quote($keyword, '/').'s?(?![a-z0-9])/', $words) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * Bouton du bot touché : « bot:s:12 » (un scénario), « bot:order:5 » (commander l'article 5), « bot:models »,
     * « bot:delivery », « bot:status », « bot:seller ».
     */
    private function act(Store $store, Conversation $conversation, string $payload): bool
    {
        $parts = explode(':', $payload);
        $this->served($store, $conversation);

        return match ($parts[1] ?? '') {
            's' => ($scenario = ReplyScenario::forStore($store->id)->where('enabled', true)->find((int) ($parts[2] ?? 0))) !== null
                ? $this->run($store, $conversation, $scenario, '')
                : $this->models->categories($conversation),
            'order' => (int) ($parts[2] ?? 0) > 0 ? $this->models->take($conversation, (int) $parts[2]) : $this->models->categories($conversation),
            'models' => $this->models->categories($conversation),
            'delivery' => $this->fees->list($conversation),
            'status' => $this->status($store, $conversation, $this->scenarios($store)->firstWhere('kind', 'order_status')),
            'seller' => $this->handOff($store, $conversation),
            default => false,
        };
    }

    private function run(Store $store, Conversation $conversation, ReplyScenario $scenario, string $text): bool
    {
        return match ($scenario->kind) {
            'price', 'ad' => ($id = $this->findProduct($store, $text) ?? Cache::get(self::key('product', $conversation))) !== null
                ? $this->product($store, $conversation, $scenario, (int) $id)
                : $this->models->categories($conversation),
            'delivery' => $this->sent($store, $conversation, $scenario, $this->fees->list($conversation)),
            'models' => $this->sent($store, $conversation, $scenario, $this->models->categories($conversation)),
            'order_status' => $this->status($store, $conversation, $scenario),
            default => $this->send($store, $conversation, $scenario),
        };
    }

    /** Fiche d'un article : texte du scénario avec son nom, son prix et ses tailles en stock, sa photo, ses boutons */
    private function product(Store $store, Conversation $conversation, ReplyScenario $scenario, int $productId): bool
    {
        $card = $this->models->card($store, $productId);
        if ($card === null) {
            Cache::forget(self::key('product', $conversation));

            return $this->models->categories($conversation);
        }
        Cache::put(self::key('product', $conversation), $productId, now()->addHours(12));
        $sizes = $card['in_stock'] ? ($card['sizes'] !== '' ? 'Tailles disponibles : '.$card['sizes'] : '') : 'Il n\'y en a plus en stock pour le moment 😔';

        return $this->send($store, $conversation, $scenario, [
            'article' => $card['title'], 'prix' => Money::format($card['price']), 'tailles' => $sizes,
        ], $scenario->with_photos ? $card['image'] : null, $card['in_stock'] ? $productId : null);
    }

    /** Dernière commande du client (60 jours) et son statut */
    private function status(Store $store, Conversation $conversation, ?ReplyScenario $scenario): bool
    {
        $order = Order::forStore($store->id)->where('customer_phone', $conversation->contact)->where('created_at', '>=', now()->subDays(60))->latest('id')->first();
        if ($order === null) {
            $missing = new ReplyScenario(['kind' => 'order_status', 'title' => 'Où est ma commande ?', 'body' => 'Je ne trouve pas de commande récente à ce numéro 🙏',
                'buttons' => [['label' => '📞 Le vendeur', 'action' => 'seller']], 'with_photos' => false]);

            return $this->send($store, $conversation, $missing);
        }
        $scenario ??= new ReplyScenario(['kind' => 'order_status', 'body' => self::KINDS['order_status']['body'], 'buttons' => self::KINDS['order_status']['buttons'], 'with_photos' => false]);

        return $this->send($store, $conversation, $scenario, ['commande' => $order->reference(), 'statut' => $order->status->label()]);
    }

    /** « Parler au vendeur » : le bot se tait 6 h et l'équipe est prévenue */
    private function handOff(Store $store, Conversation $conversation): bool
    {
        Cache::put(self::key('silent', $conversation), true, now()->addHours(self::SILENCE_HOURS));
        Cache::forget(self::key('miss', $conversation));
        $this->count("reply-bot:handoffs:{$store->id}:".now()->toDateString());
        $this->text($conversation, "Merci 🙏 Quelqu'un de {$store->name} vous répond ici très vite.");
        $this->team->notify($store, Permission::OrdersConfirm->value, new CustomerMessage($conversation, '📞 Le client demande à parler au vendeur'));

        return true;
    }

    /**
     * Envoie la réponse d'un scénario : photo et boutons sur le numéro officiel ; texte et choix numérotés sur le
     * WhatsApp relié par QR code (le numéro tapé revient ici).
     *
     * @param  array<string, string>  $values
     */
    private function send(Store $store, Conversation $conversation, ReplyScenario $scenario, array $values = [], ?string $image = null, ?int $productId = null): bool
    {
        $text = self::fill($scenario->body, $values + ['boutique' => $store->name, 'lien' => rtrim($store->url('/'), '/'), 'article' => '', 'prix' => '', 'tailles' => '', 'commande' => '', 'statut' => '']);
        $buttons = $this->buttons($scenario, $productId);
        if ($text === '') {
            $text = $store->name;
        }
        try {
            if ($this->inbox->officialFor($conversation) !== null) {
                $sent = $buttons !== []
                    ? $this->inbox->replyRich($conversation, $text, fn (WhatsAppCloud $cloud, $account, string $to) => $cloud->sendButtons($account, $to, Str::limit($text, 1000), $buttons, $image))
                    : ($image !== null
                        ? $this->inbox->replyRich($conversation, $text, fn (WhatsAppCloud $cloud, $account, string $to) => $cloud->sendImage($account, $to, $image, Str::limit($text, 1000)))
                        : $this->inbox->replyAutomatically($conversation, $text));

                return $this->sent($store, $conversation, $scenario, $sent !== null);
            }
            if ($buttons !== []) {
                $labels = array_values($buttons);
                $text .= "\n\n".collect($labels)->map(fn (string $label, int $i) => '*'.($i + 1).'* '.$label)->implode("\n")."\n\n👉 Écrivez *le numéro*.";
                Cache::put(self::key('options', $conversation), array_combine(range(1, count($buttons)), array_keys($buttons)), now()->addHours(12));
            }
            if (! app(LiveCheckout::class)->picture($conversation, $image, $text)) {
                $this->inbox->replyAutomatically($conversation, $text);
            }

            return $this->sent($store, $conversation, $scenario, true);
        } catch (Throwable $e) {
            Log::info('Bot de réponses : message non envoyé', ['conversation' => $conversation->id, 'scenario' => $scenario->kind, 'error' => $e->getMessage()]);

            return true;
        }
    }

    /**
     * Boutons d'un scénario : identifiant → libellé (20 caractères, la limite de WhatsApp).
     *
     * @return array<string, string>
     */
    private function buttons(ReplyScenario $scenario, ?int $productId): array
    {
        $buttons = [];
        foreach (array_slice($scenario->buttons ?? [], 0, self::MAX_BUTTONS) as $button) {
            $action = (string) ($button['action'] ?? '');
            $id = match (true) {
                $action === 'order' => $productId !== null ? 'bot:order:'.$productId : 'bot:models',
                str_starts_with($action, 'scenario:') => 'bot:s:'.(int) substr($action, 9),
                array_key_exists($action, self::ACTIONS) => 'bot:'.$action,
                default => null,
            };
            $label = Str::limit(trim((string) ($button['label'] ?? '')), 20, '');
            if ($id !== null && ! isset($buttons[$id])) {
                $buttons[$id] = $label !== '' ? $label : Str::limit(self::ACTIONS[$action] ?? 'Voir', 20, '');
            }
        }

        return $buttons;
    }

    private function sent(Store $store, Conversation $conversation, ReplyScenario $scenario, bool $sent): bool
    {
        if ($scenario->exists) {
            $scenario->forceFill(['uses' => $scenario->uses + 1, 'last_used_at' => now()])->save();
        }
        $this->served($store, $conversation);

        // Même si WhatsApp a refusé l'envoi, le message est traité : pas de seconde réponse de l'assistant IA
        return true;
    }

    /** Un client servi par le bot aujourd'hui (compté une fois) */
    private function served(Store $store, Conversation $conversation): void
    {
        $day = now()->toDateString();
        if (Cache::add("reply-bot:served-conv:{$conversation->id}:{$day}", true, now()->addDay())) {
            $this->count("reply-bot:served:{$store->id}:{$day}");
        }
    }

    private function count(string $key): void
    {
        Cache::add($key, 0, now()->addDays(2));
        Cache::increment($key);
    }

    /** Quelqu'un de l'équipe a répondu depuis peu, ou le bot a assez écrit aujourd'hui dans cette conversation */
    private function paused(Conversation $conversation): bool
    {
        $messages = ConversationMessage::forStore($conversation->store_id)->where('conversation_id', $conversation->id)->where('direction', 'out');
        if ((clone $messages)->whereNotIn('type', ['auto', 'template'])->where('sent_at', '>=', now()->subMinutes(self::HUMAN_PAUSE_MINUTES))->exists()) {
            return true;
        }

        return (clone $messages)->where('type', 'auto')->where('sent_at', '>=', now()->subDay())->count() >= self::PER_CONVERSATION_DAY;
    }

    /** Premier message du client depuis 12 h (une seule fois l'accueil) */
    private function firstMessage(Conversation $conversation, ConversationMessage $message): bool
    {
        $earlier = ConversationMessage::forStore($conversation->store_id)->where('conversation_id', $conversation->id)
            ->where('id', '<>', $message->id)->where('sent_at', '>=', now()->subHours(12))->exists();

        return ! $earlier && Cache::add(self::key('welcome', $conversation), true, now()->addHours(12));
    }

    /** Article d'une pub du boost ; une pub de plusieurs articles ne dit pas lequel : le bot suit alors le message */
    private function adProduct(Store $store, string $adId): ?int
    {
        $ids = Boost::forStore($store->id)->where('ad_id', $adId)->value('product_ids');
        $ids = is_string($ids) ? json_decode($ids, true) : $ids;

        return is_array($ids) && count($ids) === 1 ? (int) $ids[0] : null;
    }

    /**
     * Article nommé dans le message : celui dont le plus de mots du nom sont dans le message (un seul en tête).
     */
    private function findProduct(Store $store, string $words): ?int
    {
        $said = collect(explode(' ', $words))->map(fn (string $w) => rtrim($w, 's'))->filter(fn (string $w) => mb_strlen($w) >= 3)->flip();
        if ($said->isEmpty()) {
            return null;
        }
        $scores = $this->catalog->products($store)->limit(500)->get(['products.id', 'products.title'])
            ->mapWithKeys(fn ($p) => [$p->id => collect(explode(' ', self::words((string) $p->title)))
                ->map(fn (string $w) => rtrim($w, 's'))->filter(fn (string $w) => mb_strlen($w) >= 3 && ! in_array($w, self::STOP_WORDS, true))
                ->unique()->filter(fn (string $w) => $said->has($w))->count()])
            ->filter()->sortDesc();
        $best = $scores->first();
        if ($best === null || $scores->values()->get(1) === $best) {
            return null;
        }

        return (int) $scores->keys()->first();
    }

    private function text(Conversation $conversation, string $text): void
    {
        try {
            $this->inbox->replyAutomatically($conversation, $text);
        } catch (Throwable $e) {
            Log::info('Bot de réponses : réponse non envoyée', ['conversation' => $conversation->id, 'error' => $e->getMessage()]);
        }
    }

    private static function key(string $what, Conversation $conversation): string
    {
        return "reply-bot:{$what}:{$conversation->id}";
    }
}
