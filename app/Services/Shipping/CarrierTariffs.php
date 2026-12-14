<?php

namespace App\Services\Shipping;

use App\Enums\Permission;
use App\Exceptions\BusinessRuleException;
use App\Models\CarrierConnection;
use App\Models\CarrierTariffRequest;
use App\Models\Store;
use App\Models\User;
use App\Notifications\CarrierRequestNotice;
use App\Services\Accounts\TeamNotifier;
use App\Services\Platform\JibiatLink;
use App\Services\Shipping\Drivers\DeliveryAppDriver;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Tarifs d'une entreprise de Jibiat depuis un point de départ (contrat socle 1.24) : lus tels quels chez elle, avant
 * la connexion (annuaire, grille d'un nouveau marchand) comme après (prix de la boutique). Rien n'est saisi ici.
 * Une entreprise qui n'a rien défini peut recevoir une demande de tarifs ; le marchand est prévenu quand ils arrivent.
 */
class CarrierTariffs
{
    public function __construct(
        private readonly CarrierDirectory $directory,
        private readonly CarrierDirectConnect $direct,
        private readonly DeliveryAppDriver $driver,
    ) {}

    /**
     * @return array{defined: bool, pickup: array<string, mixed>|null, lines: list<array<string, mixed>>}|null null si l'entreprise ne répond pas
     */
    public function ofDirectory(string $slug, ?string $pickupCode): ?array
    {
        $key = 'carrier-tariffs:dir:'.md5($slug.'|'.$pickupCode);
        $cached = Cache::get($key);
        if (is_array($cached)) {
            return $cached;
        }

        try {
            $response = Http::acceptJson()->timeout(8)->get(app(JibiatLink::class)->directoryUrl().'/'.rawurlencode($slug).'/tariffs', array_filter(['pickup_place' => $pickupCode]));
            $data = $response->successful() ? $this->clean($response->json('data')) : null;
        } catch (Throwable $e) {
            Log::warning('Tarifs de l\'annuaire Jibiat injoignables', ['slug' => $slug, 'error' => $e->getMessage()]);
            $data = null;
        }
        if ($data !== null) {
            Cache::put($key, $data, now()->addMinutes(5));
        }

        return $data;
    }

    /**
     * @return array{defined: bool, pickup: array<string, mixed>|null, lines: list<array<string, mixed>>}|null
     */
    public function ofConnection(CarrierConnection $connection, ?string $pickupCode): ?array
    {
        $key = "carrier-tariffs:{$connection->id}:".md5((string) $pickupCode);
        $cached = Cache::get($key);
        if (is_array($cached)) {
            return $cached;
        }

        try {
            $data = $this->clean($this->driver->tariffs($connection, $pickupCode));
        } catch (CarrierException) {
            $data = null;
        }
        if ($data !== null) {
            Cache::put($key, $data, now()->addMinutes(5));
        }

        return $data;
    }

    /** Dernière demande de tarifs de la boutique à cette entreprise, encore suivie */
    public function pending(Store $store, string $slug): ?CarrierTariffRequest
    {
        return CarrierTariffRequest::forStore($store->id)->where('slug', $slug)->whereNull('defined_at')
            ->where('created_at', '>=', now()->subDays(CarrierTariffRequest::WATCH_DAYS))->latest('id')->first();
    }

    /**
     * « Demander les tarifs » : l'entreprise est prévenue (appel signé) ; une demande déjà en cours est rendue telle quelle.
     */
    public function request(Store $store, User $user, string $slug, ?string $pickupCode): CarrierTariffRequest
    {
        $company = $this->directory->find($slug)
            ?? throw new BusinessRuleException('Entreprise introuvable dans l\'annuaire : rechargez la page.', 'slug');

        $pending = $this->pending($store, $slug);
        if ($pending !== null) {
            return $pending;
        }
        $phone = $user->phone ?: $store->phone;
        if (! filled($phone)) {
            throw new BusinessRuleException('Ajoutez d\'abord votre numéro de téléphone (Mon compte) : l\'entreprise vous répond à ce numéro.');
        }
        if (CarrierDirectConnect::secret() === '') {
            throw new BusinessRuleException("Demande impossible pour le moment : appelez {$company['name']}".(filled($company['phone'] ?? null) ? " au {$company['phone']}." : '.'));
        }

        $response = $this->direct->signedPost($company['url'], '/tariff-requests', [
            'client_id' => CarrierDirectConnect::CLIENT,
            'store' => ['reference' => (string) $store->id, 'name' => $store->name, 'city' => null],
            'phone' => $phone,
            'pickup_place' => $pickupCode,
            'message' => null,
        ]);
        if ($response === null || ! $response->successful()) {
            $message = $response?->json('message');

            throw new BusinessRuleException(is_string($message) && $message !== '' && $response?->status() === 422 ? $message : "{$company['name']} ne répond pas : réessayez dans un instant.");
        }

        return CarrierTariffRequest::create([
            'store_id' => $store->id, 'user_id' => $user->id, 'slug' => $company['slug'], 'name' => $company['name'], 'pickup_place' => $pickupCode,
        ]);
    }

    /**
     * Demandes en attente : les tarifs sont relus chez l'entreprise ; dès qu'ils existent, l'équipe est prévenue.
     */
    public function watch(): int
    {
        $told = 0;
        CarrierTariffRequest::withoutGlobalScopes()->whereNull('defined_at')
            ->where('created_at', '>=', now()->subDays(CarrierTariffRequest::WATCH_DAYS))->orderBy('id')
            ->each(function (CarrierTariffRequest $request) use (&$told) {
                Cache::forget('carrier-tariffs:dir:'.md5($request->slug.'|'.$request->pickup_place));
                $tariffs = $this->ofDirectory($request->slug, $request->pickup_place);
                $store = Store::find($request->store_id);
                if ($store === null || ! ($tariffs['defined'] ?? false)) {
                    return;
                }
                $request->forceFill(['defined_at' => now()])->save();
                app(TeamNotifier::class)->notify($store, Permission::CarriersManage->value, new CarrierRequestNotice(
                    $store->id, "{$request->name} a défini ses tarifs", 'Vous pouvez voir ses prix depuis votre point de départ et vous connecter.',
                    '/gestion/livraisons/entreprises',
                ));
                $told++;
            });

        return $told;
    }

    /**
     * Réponse « tariffs » ramenée à ce que l'écran lit ; une réponse d'une autre forme est ignorée.
     *
     * @return array{defined: bool, pickup: array<string, mixed>|null, lines: list<array<string, mixed>>}|null
     */
    private function clean(mixed $data): ?array
    {
        if (! is_array($data) || ! array_key_exists('defined', $data)) {
            return null;
        }
        $pickup = is_array($data['pickup'] ?? null) ? $data['pickup'] : null;

        return [
            'defined' => (bool) $data['defined'],
            'pickup' => $pickup ? [
                'place' => $pickup['place'] ?? null, 'zone' => $pickup['zone'] ?? null,
                'covered' => (bool) ($pickup['covered'] ?? false), 'message' => $pickup['message'] ?? null,
            ] : null,
            'lines' => collect($data['lines'] ?? [])->filter(fn ($l) => is_array($l) && isset($l['zone']))
                ->map(fn (array $l) => ['zone' => (string) $l['zone'], 'price' => isset($l['price']) ? (int) $l['price'] : null, 'is_shipping' => (bool) ($l['is_shipping'] ?? false)])
                ->values()->all(),
        ];
    }
}
