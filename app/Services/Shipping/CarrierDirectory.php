<?php

namespace App\Services\Shipping;

use App\Exceptions\BusinessRuleException;
use App\Models\CarrierConnection;
use App\Models\CarrierRequest;
use App\Models\Store;
use App\Models\User;
use App\Services\Billing\PlanLimits;
use App\Services\Catalog\DeliveryAppImporter;
use App\Services\Platform\JibiatLink;
use App\Services\Shipping\Drivers\DeliveryAppDriver;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Jibiat\Socle\Contract\Contract;
use Throwable;

/**
 * Annuaire des entreprises de livraison de Jibiat et connexion en un clic (contrat « directory » et
 * « connect-token » de habibou84/socle) : le marchand choisit une entreprise, autorise l'accès chez elle,
 * et la boutique reçoit sa clé d'API sans qu'il ait rien à copier.
 */
class CarrierDirectory
{
    public const CACHE_KEY = 'carrier-directory';

    /** Fiche courte d'une entreprise hors de l'annuaire (contrat 1.25), gardée 10 minutes, « inconnue » comprise */
    public const CARD_CACHE_KEY = 'carrier-directory-card:';

    private const STATE_TTL = 1800;

    public function __construct(
        private readonly DeliveryAppImporter $addresses,
        private readonly CarrierConnections $connections,
    ) {}

    /**
     * Entreprises de l'annuaire, celles déjà connectées marquées, celles de la ville de la boutique d'abord.
     *
     * @return array{companies: list<array<string, mixed>>, available: bool}
     */
    public function forStore(Store $store): array
    {
        $companies = $this->all();
        if ($companies === null) {
            return ['companies' => [], 'available' => false];
        }

        $connected = CarrierConnection::forStore($store->id)->where('driver', CarrierConnection::DELIVERY_APP)
            ->where('status', '!=', 'disabled')->pluck('base_url')
            ->map(fn (string $url) => mb_strtolower((string) parse_url($url, PHP_URL_HOST)))->all();
        $city = mb_strtolower(trim((string) $store->address));
        $requests = CarrierRequest::forStore($store->id)->whereIn('status', [...CarrierRequest::OPEN, 'declined', 'expired', 'failed'])
            ->where('updated_at', '>=', now()->subDays(30))->latest('id')->get()->unique('slug')
            ->mapWithKeys(fn (CarrierRequest $r) => [$r->slug => [
                'id' => $r->id, 'status' => $r->status, 'decide_before' => $r->decide_before?->toIso8601String(), 'reason' => $r->reason, 'created_at' => $r->created_at?->toIso8601String(),
            ]])->all();

        // Entreprise qui a invité la boutique mais absente de l'annuaire : montrée quand même (fiche courte)
        if (filled($store->referred_by) && ! collect($companies)->contains('slug', $store->referred_by)) {
            $inviting = $this->card((string) $store->referred_by);
            if ($inviting !== null) {
                $companies[] = $inviting;
            }
        }

        $list = collect($companies)->map(function (array $c) use ($connected, $city, $store, $requests) {
            $host = mb_strtolower((string) parse_url($c['url'], PHP_URL_HOST));
            $local = $city !== '' && collect($c['cities'])->contains(fn (string $name) => str_contains($city, mb_strtolower($name)));

            // partner : l'entreprise qui a invité la boutique, toujours en premier ; request : dernière demande en un clic
            return [...$c, 'connected' => in_array($host, $connected, true), 'near' => $local, 'partner' => $store->referred_by === $c['slug'], 'request' => $requests[$c['slug']] ?? null];
        })->sortByDesc(fn (array $c) => [$c['partner'] ? 1 : 0, $c['near'] ? 1 : 0, $c['stats']['deliveries_90d'] ?? 0])->values()->all();

        return ['companies' => $list, 'available' => true];
    }

    /**
     * Entreprises de l'annuaire pas encore connectées qui livrent ce lieu, avec leur prix (devis de l'annuaire,
     * contrat 1.12) : proposées dans « Qui livre ? » d'une commande. Vide si l'annuaire ne répond pas.
     *
     * @return list<array<string, mixed>>
     */
    public function quotesFor(Store $store, string $placeCode, ?string $pickupCode, bool $fragile, ?float $weightKg): array
    {
        $listed = collect($this->forStore($store)['companies'])->filter(fn (array $c) => $c['direct'] && ! $c['connected'])->keyBy('slug');
        if ($listed->isEmpty()) {
            return [];
        }

        $body = array_filter(['delivery_place' => $placeCode, 'pickup_place' => $pickupCode, 'fragile' => $fragile, 'weight_kg' => $weightKg, 'slugs' => $listed->keys()->values()->all()], fn ($v) => $v !== null);
        // Avec un point de départ, les devis portent la disponibilité en direct des livreurs (contrat 1.26) : une minute
        $ttl = $pickupCode !== null ? now()->addSeconds(Contract::AVAILABILITY_MAX_AGE_SECONDS) : now()->addMinutes(10);
        $quotes = Cache::remember('carrier-directory-quotes:'.md5(json_encode($body)), $ttl, function () use ($body) {
            try {
                $response = Http::acceptJson()->timeout(6)->post(app(JibiatLink::class)->directoryUrl().'/quotes', $body);

                return $response->successful() && is_array($response->json('data')) ? $response->json('data') : [];
            } catch (Throwable $e) {
                Log::warning('Devis de l\'annuaire Jibiat injoignables', ['error' => $e->getMessage()]);

                return [];
            }
        });

        // Gardées : celles qui livrent ce lieu, et celles qui le livreraient mais ne ramassent pas au point de départ
        // (montrées grisées, contrat 1.24)
        return collect($quotes)->filter(fn ($q) => is_array($q) && (($q['covered'] ?? false) || ($q['pickup_covered'] ?? null) === false) && $listed->has($q['slug'] ?? ''))
            ->map(function (array $q) use ($listed) {
                $c = $listed->get($q['slug']);

                return [
                    'slug' => $c['slug'], 'name' => $c['name'], 'logo_url' => $c['logo_url'], 'accepts' => $c['accepts'], 'partner' => $c['partner'],
                    'fee' => isset($q['total']) ? (int) $q['total'] : null, 'zone' => $q['zone'] ?? null, 'earliest_date' => $q['earliest_date'] ?? null,
                    'success_rate' => $c['stats']['success_rate'], 'request' => $c['request'],
                    'pickup_covered' => $q['pickup_covered'] ?? null, 'message' => ($q['covered'] ?? false) ? null : ($q['message'] ?? null),
                    'availability' => ($q['covered'] ?? false) ? CarrierAvailability::fromDeliveryApp($q['availability'] ?? null) : null,
                ];
            })->sortBy(fn (array $q) => [$q['pickup_covered'] === false ? 1 : 0, $q['partner'] ? 0 : 1, $q['availability']['rank'] ?? 9, $q['fee'] ?? PHP_INT_MAX])->values()->all();
    }

    /**
     * Entreprise de Jibiat par son adresse courte (invitation d'un e-commerçant, connexion directe) : celle de
     * l'annuaire, sinon sa fiche courte (toute entreprise active, dans l'annuaire ou non, contrat 1.25).
     * Null si inconnue ou si Jibiat ne répond pas ; ne lève jamais d'exception.
     *
     * @return array<string, mixed>|null
     */
    public function find(string $slug): ?array
    {
        try {
            return collect($this->all() ?? [])->firstWhere('slug', $slug) ?? $this->card($slug);
        } catch (Throwable $e) {
            Log::warning('Annuaire Jibiat : entreprise illisible', ['slug' => $slug, 'error' => $e->getMessage()]);

            return null;
        }
    }

    /**
     * Fiche courte d'une entreprise (GET {annuaire}/{slug}), mise à la forme d'une entreprise de l'annuaire : ce
     * qu'elle ne dit pas (villes, chiffres, prix) est vide. Un Jibiat plus ancien répond 404 : « inconnue ».
     *
     * @return array<string, mixed>|null
     */
    private function card(string $slug): ?array
    {
        if (! preg_match('/^[a-z0-9][a-z0-9-]{0,79}$/', $slug)) {
            return null;
        }
        $cached = Cache::get(self::CARD_CACHE_KEY.$slug);
        if (is_array($cached)) {
            return $cached['company'] ?? null;
        }

        try {
            $response = Http::acceptJson()->timeout(6)->connectTimeout(4)->get(app(JibiatLink::class)->directoryUrl().'/'.$slug);
        } catch (Throwable $e) {
            Log::warning('Fiche d\'entreprise Jibiat injoignable', ['slug' => $slug, 'error' => $e->getMessage()]);

            return null; // panne passagère : pas gardée en cache
        }
        if ($response->status() !== 404 && ! $response->successful()) {
            return null;
        }

        $c = $response->successful() ? $response->json('data') : null;
        $company = is_array($c) && ($c['slug'] ?? null) === $slug && isset($c['name'], $c['url'], $c['connect_url']) && $this->allowed((string) $c['connect_url'])
            ? [...$this->shape($c), 'listed' => false]
            : null;
        Cache::put(self::CARD_CACHE_KEY.$slug, ['company' => $company], now()->addMinutes(10));

        return $company;
    }

    /**
     * @return list<array<string, mixed>>|null null si l'annuaire ne répond pas
     */
    private function all(): ?array
    {
        $cached = Cache::get(self::CACHE_KEY);
        if (is_array($cached)) {
            return $cached;
        }

        try {
            $response = Http::acceptJson()->timeout(8)->get(app(JibiatLink::class)->directoryUrl());
            $data = $response->successful() ? $response->json('data') : null;
        } catch (Throwable $e) {
            Log::warning('Annuaire Jibiat injoignable', ['error' => $e->getMessage()]);
            $data = null;
        }
        if (! is_array($data)) {
            return null;
        }

        // Seules les entreprises des domaines autorisés (jibiat.com) sont gardées
        $companies = collect($data)->filter(fn ($c) => is_array($c) && isset($c['slug'], $c['name'], $c['url'], $c['connect_url']) && $this->allowed($c['connect_url']))
            ->map(fn (array $c) => $this->shape($c))->values()->all();

        Cache::put(self::CACHE_KEY, $companies, now()->addMinutes(10));

        return $companies;
    }

    /**
     * Entreprise telle que l'application la lit (annuaire ou fiche courte) : chaque champ absent a sa valeur vide.
     *
     * @param  array<string, mixed>  $c
     * @return array<string, mixed>
     */
    private function shape(array $c): array
    {
        return [
            'slug' => (string) $c['slug'],
            'name' => (string) $c['name'],
            'url' => (string) $c['url'],
            'connect_url' => (string) $c['connect_url'],
            'logo_url' => $c['logo_url'] ?? null,
            'pitch' => $c['pitch'] ?? null,
            'phone' => $c['phone'] ?? null,
            'cities' => array_values(array_filter((array) ($c['cities'] ?? []), 'is_string')),
            'zones_count' => (int) ($c['zones_count'] ?? 0),
            'ships_inland' => (bool) ($c['ships_inland'] ?? false),
            'price_from' => isset($c['price_from']) ? (int) $c['price_from'] : null,
            'accepts' => ($c['accepts'] ?? 'signup') === 'request' ? 'request' : 'signup',
            // Ouverture du compte en un clic, de serveur à serveur (contrat 1.12)
            'direct' => (bool) ($c['direct'] ?? false),
            'stats' => [
                'deliveries_90d' => (int) ($c['stats']['deliveries_90d'] ?? 0),
                'success_rate' => isset($c['stats']['success_rate']) ? (float) $c['stats']['success_rate'] : null,
                'average_delivery_hours' => isset($c['stats']['average_delivery_hours']) ? (float) $c['stats']['average_delivery_hours'] : null,
            ],
        ];
    }

    private function allowed(string $url): bool
    {
        try {
            $this->addresses->apiUrl($url);

            return true;
        } catch (BusinessRuleException) {
            return false;
        }
    }

    /**
     * Début de la connexion : adresse de la page « Connecter » de l'entreprise (défi PKCE, état mémorisé).
     */
    public function start(Store $store, User $user, string $slug): string
    {
        $company = $this->find($slug)
            ?? throw new BusinessRuleException('Entreprise introuvable dans l\'annuaire : rechargez la page.', 'slug');

        // Offre sans entreprise de livraison possible : dit avant d'envoyer le marchand chez l'entreprise
        app(PlanLimits::class)->ensureCanAdd($store, 'carrier_connections');

        $verifier = Str::random(64);
        $state = Str::random(40);
        $redirect = $store->url('/gestion/livraisons/entreprises');

        Cache::put("carrier-connect:{$state}", [
            'store_id' => $store->id, 'user_id' => $user->id, 'slug' => $company['slug'], 'url' => $company['url'],
            'verifier' => $verifier, 'redirect_uri' => $redirect,
        ], self::STATE_TTL);

        $query = http_build_query(array_filter([
            'client_id' => DeliveryAppDriver::CLIENT_APP,
            'redirect_uri' => $redirect,
            'state' => $state,
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='),
            'code_challenge_method' => 'S256',
            'business_name' => $store->name,
            'phone' => $store->phone,
        ]));

        return $company['connect_url'].(str_contains($company['connect_url'], '?') ? '&' : '?').$query;
    }

    /**
     * Retour de la page « Connecter » : le code est échangé contre une clé, puis la connexion habituelle
     * (zones, webhook) est faite avec elle.
     */
    public function finish(Store $store, User $user, string $state, string $code): CarrierConnection
    {
        $pending = Cache::pull("carrier-connect:{$state}");
        if (! is_array($pending) || $pending['store_id'] !== $store->id || $pending['user_id'] !== $user->id) {
            throw new BusinessRuleException('Connexion expirée : touchez de nouveau « Connecter ».');
        }

        $tokenUrl = Str::beforeLast($this->addresses->apiUrl($pending['url']), '/v1').'/connect/token';

        try {
            $response = Http::acceptJson()->timeout(15)->withHeaders(['X-Client-App' => DeliveryAppDriver::CLIENT_APP])->post($tokenUrl, [
                'grant_type' => 'authorization_code',
                'client_id' => DeliveryAppDriver::CLIENT_APP,
                'code' => $code,
                'code_verifier' => $pending['verifier'],
                'redirect_uri' => $pending['redirect_uri'],
            ]);
        } catch (Throwable $e) {
            throw new BusinessRuleException('L\'entreprise de livraison ne répond pas : réessayez dans un instant.');
        }

        $key = $response->json('data.api_key');
        if (! $response->successful() || ! is_string($key)) {
            throw new BusinessRuleException($response->json('message') ?: 'Connexion refusée par l\'entreprise de livraison : recommencez.');
        }

        return $this->connections->connectDeliveryApp($store, $pending['url'], $key);
    }
}
