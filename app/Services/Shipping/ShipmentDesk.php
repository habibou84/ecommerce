<?php

namespace App\Services\Shipping;

use App\Enums\OrderStatus;
use App\Enums\PaymentKind;
use App\Enums\PaymentMethod;
use App\Enums\Permission;
use App\Enums\ShipmentStatus;
use App\Enums\StockLocationType;
use App\Exceptions\BusinessRuleException;
use App\Models\CarrierConnection;
use App\Models\CarrierProductMapping;
use App\Models\CarrierZone;
use App\Models\Courier;
use App\Models\Order;
use App\Models\Place;
use App\Models\Shipment;
use App\Models\ShipmentEvent;
use App\Models\StockLocation;
use App\Models\User;
use App\Notifications\MissionResponse;
use App\Notifications\ShipmentAlert;
use App\Services\Accounts\TeamNotifier;
use App\Services\Couriers\CourierDays;
use App\Services\Couriers\CourierMissions;
use App\Services\Orders\Expeditions;
use App\Services\Orders\OrderDesk;
use App\Services\Shipping\Drivers\DeliveryAppDriver;
use App\Services\Shipping\Drivers\RemoteShipment;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Jibiat\Socle\Contract\Contract;
use Jibiat\Socle\Money;
use Jibiat\Socle\PhoneNumber;
use Throwable;

/**
 * Expéditions : demande de course au transporteur, annulation, et répercussion de ses statuts sur la commande
 * (sortie de stock au ramassage, encaissement à la livraison, remise en stock au retour).
 */
class ShipmentDesk
{
    public function __construct(
        private readonly CarrierConnections $connections,
        private readonly OrderDesk $orders,
        private readonly TeamNotifier $notifier,
        private readonly CourierMissions $couriers,
    ) {}

    /**
     * Devis de chaque transporteur connecté pour une commande (null : pas de devis, zone non couverte).
     *
     * @return list<array{connection_id: int, name: string, driver: string, fee: ?int, zone: ?string, earliest_date: ?string, day_message: ?string, error: ?string}>
     */
    public function quotes(Order $order): array
    {
        $fragile = $order->items->contains(fn ($i) => $i->product?->is_fragile);

        return $this->quotesFor($order->store_id, $order->shipping_place_id, $fragile, $this->weightKg($order));
    }

    /**
     * Devis de chaque transporteur connecté pour un lieu de livraison, avant même que la commande existe
     * (formulaire de saisie). Entreprise sans API : son tarif pour la zone, saisi par le marchand.
     *
     * @return list<array{connection_id: int, name: string, driver: string, fee: ?int, zone: ?string, earliest_date: ?string, day_message: ?string, error: ?string}>
     */
    public function quotesFor(int $storeId, ?int $placeId, bool $fragile, ?float $weightKg, ?string $pickupCode = null): array
    {
        $quotes = [];
        foreach (CarrierConnection::forStore($storeId)->where('status', 'active')->orderBy('name')->get() as $connection) {
            $zone = $this->connections->zoneForPlace($connection, $placeId);
            $quote = ['connection_id' => $connection->id, 'name' => $connection->name, 'driver' => $connection->driver, 'fee' => $zone?->fee, 'zone' => $zone?->label(), 'earliest_date' => null, 'day_message' => null, 'error' => null, 'availability' => null];

            // Entreprise sans API et sans grille de zones : elle livre partout, à un prix non renseigné
            $hasZones = $connection->isApi() || CarrierZone::where('connection_id', $connection->id)->where('is_active', true)->exists();
            if ($zone === null) {
                $quote['error'] = $placeId === null || ! $hasZones ? null : 'Quartier non couvert (ou sans correspondance de zone).';
            } elseif ($connection->isApi()) {
                try {
                    $quote['fee'] = $this->remoteQuote($connection, $zone->remote_id, $fragile, $weightKg, $pickupCode) ?? $zone->fee;
                    $quote['pickup_covered'] = $pickupCode !== null ? true : null;
                } catch (CarrierException $e) {
                    if (in_array($e->refusedField, ['pickup_place', 'pickup_zone_id'], true)) {
                        // L'entreprise ne ramasse pas au point de départ : elle ne peut pas être choisie
                        $quote = [...$quote, 'fee' => null, 'pickup_covered' => false, 'error' => $e->getMessage()];
                    } else {
                        $quote['error'] = $quote['fee'] === null ? $e->getMessage() : null;
                    }
                }
                $day = $this->deliveryDay($connection);
                $quote['earliest_date'] = $day['earliest_delivery_date'] ?? null;
                $quote['day_message'] = $day['message'] ?? null;
                // Jibiat (contrat 1.26) : qui peut ramasser tout de suite, pour ce trajet
                if (($quote['pickup_covered'] ?? null) !== false) {
                    $quote['availability'] = $this->tripAvailability($connection, $pickupCode, $placeId);
                }
            }
            $quotes[] = $quote;
        }

        return $quotes;
    }

    /** Durée de vie d'un devis transporteur : le formulaire de commande en redemande un à chaque ouverture */
    private const QUOTE_CACHE_MINUTES = 10;

    /**
     * Prix demandé à l'entreprise de livraison, gardé quelques minutes par zone, fragilité et poids : chaque ouverture
     * du formulaire n'attend plus un appel par transporteur. Les erreurs ne sont pas gardées (nouvel essai au
     * prochain affichage). Le prix facturé reste celui de la course créée.
     */
    private function remoteQuote(CarrierConnection $connection, int|string|null $zoneId, bool $fragile, ?float $weightKg, ?string $pickupCode = null): ?int
    {
        $key = 'carrier-quote:'.$connection->id.':'.md5(json_encode([$zoneId, $fragile, $weightKg, $pickupCode]));
        $cached = Cache::get($key);
        if (is_int($cached)) {
            return $cached;
        }

        $driver = $this->connections->driver($connection);
        $draft = ['zone_id' => $zoneId, 'is_fragile' => $fragile, 'weight_kg' => $weightKg, 'pickup_place' => $pickupCode];
        if ($driver instanceof DeliveryAppDriver) {
            // Le devis de Jibiat porte aussi sa disponibilité en direct (contrat 1.26) : gardée à part, une minute
            $details = $driver->quoteWithAvailability($connection, $draft);
            $fee = $details['total'];
            $this->keepAvailability($connection, $pickupCode, $zoneId, $details['availability']);
        } else {
            $fee = $driver->quote($connection, $draft);
        }
        if (is_int($fee)) {
            Cache::put($key, $fee, now()->addMinutes(self::QUOTE_CACHE_MINUTES));
        }

        return $fee;
    }

    /**
     * Disponibilité en direct des entreprises Jibiat connectées, depuis le lieu de ramassage de la boutique (bandeau
     * de la page des commandes). Gardée une minute ; le webhook « availability.changed » la remplace aussitôt.
     *
     * @return list<array{connection_id: int, name: string, availability: array<string, mixed>}>
     */
    public function liveAvailability(int $storeId): array
    {
        return CarrierConnection::forStore($storeId)->where('status', 'active')->where('driver', CarrierConnection::DELIVERY_APP)
            ->orderBy('name')->get()
            ->map(function (CarrierConnection $connection) {
                $availability = Cache::remember(self::availabilityKey($connection->id), now()->addSeconds(Contract::AVAILABILITY_MAX_AGE_SECONDS), function () use ($connection) {
                    try {
                        // false : rien à montrer (gardé aussi, pour ne pas redemander à chaque page)
                        return app(DeliveryAppDriver::class)->availability($connection) ?? false;
                    } catch (CarrierException) {
                        return false;
                    }
                });

                return $availability ? ['connection_id' => $connection->id, 'name' => $connection->name, 'availability' => $availability] : null;
            })
            ->filter()
            ->sortBy(fn (array $c) => $c['availability']['rank'])
            ->values()->all();
    }

    public static function availabilityKey(int $connectionId): string
    {
        return "carrier-availability:{$connectionId}";
    }

    /**
     * Disponibilité en direct d'une entreprise Jibiat pour un trajet (point de départ, quartier de livraison), gardée
     * une minute. null : elle ne la partage pas, ou sa version ne la connaît pas.
     *
     * @return array<string, mixed>|null
     */
    private function tripAvailability(CarrierConnection $connection, ?string $pickupCode, ?int $placeId): ?array
    {
        if ($connection->driver !== CarrierConnection::DELIVERY_APP) {
            return null;
        }
        $zoneId = $this->connections->zoneForPlace($connection, $placeId)?->remote_id;
        $cached = Cache::get($this->tripKey($connection, $pickupCode, $zoneId));
        if ($cached !== null) {
            return $cached ?: null;
        }

        try {
            $place = $placeId ? Place::find($placeId)?->commonCode() : null;
            $availability = app(DeliveryAppDriver::class)->availability($connection, $pickupCode, $place);
        } catch (CarrierException) {
            return null; // pas d'erreur gardée : nouvel essai au prochain affichage
        }
        $this->keepAvailability($connection, $pickupCode, $zoneId, $availability);

        return $availability;
    }

    /**
     * @param  array<string, mixed>|null  $availability
     */
    private function keepAvailability(CarrierConnection $connection, ?string $pickupCode, int|string|null $zoneId, ?array $availability): void
    {
        Cache::put($this->tripKey($connection, $pickupCode, $zoneId), $availability ?? false, now()->addSeconds(Contract::AVAILABILITY_MAX_AGE_SECONDS));
    }

    private function tripKey(CarrierConnection $connection, ?string $pickupCode, int|string|null $zoneId): string
    {
        return 'carrier-availability:'.$connection->id.':'.md5(json_encode([$pickupCode, $zoneId]));
    }

    /**
     * Journée de livraison du transporteur (heure limite, jours fermés), gardée cinq minutes : un devis par commande
     * ne relance pas la question à chaque fois.
     *
     * @return array{earliest_delivery_date: ?string, closed: bool, message: ?string}|null
     */
    public function deliveryDay(CarrierConnection $connection): ?array
    {
        return Cache::remember("carrier-day:{$connection->id}", now()->addMinutes(5), function () use ($connection) {
            try {
                return app(DeliveryAppDriver::class)->deliveryDay($connection);
            } catch (CarrierException) {
                return null;
            }
        });
    }

    /**
     * Colis en retour chez cette entreprise qui contiennent un article de la commande : l'un d'eux peut partir chez
     * ce client au lieu de revenir à la boutique (pas de ramassage, pas de frais de retour).
     *
     * @return list<array{tracking_code: string, reference: ?string, content: ?string, recipient_name: ?string, zone: ?string, status_label: ?string}>
     */
    public function returningParcels(Order $order, CarrierConnection $connection): array
    {
        $driver = $this->connections->driver($connection);
        if (! $driver instanceof DeliveryAppDriver || $connection->store_id !== $order->store_id) {
            return [];
        }
        $labels = $order->items->map(fn ($i) => Str::limit($i->label(), 250))->unique()->values()->all();
        if ($labels === []) {
            return [];
        }

        return collect($driver->returningParcels($connection, $labels))
            ->filter(fn ($p) => is_array($p) && is_string($p['tracking_code'] ?? null) && $p['tracking_code'] !== '')
            ->map(fn (array $p) => [
                'tracking_code' => $p['tracking_code'],
                'reference' => $p['merchant_reference'] ?? null,
                'content' => $p['content'] ?? null,
                'recipient_name' => $p['recipient_name'] ?? null,
                'zone' => $p['zone'] ?? null,
                'status_label' => $p['status_label'] ?? null,
            ])->values()->all();
    }

    /**
     * @param  array{origin_location_id?: ?int, note?: ?string, fee_payer?: ?string, reuse_tracking_code?: ?string}  $options
     */
    public function create(Order $order, CarrierConnection $connection, array $options, ?User $actor): Shipment
    {
        $this->ensureShippable($order);
        if (! $connection->isActive() || $connection->store_id !== $order->store_id) {
            throw new BusinessRuleException('Cette entreprise de livraison n\'est pas connectée.', 'carrier_connection_id');
        }

        $origin = $this->origin($order, $connection, $options['origin_location_id'] ?? null);
        $feePayer = in_array($options['fee_payer'] ?? null, ['store', 'customer'], true) ? $options['fee_payer'] : $connection->setting('fee_payer', 'store');
        $due = $order->amountDue();
        $reuse = $connection->isApi() && filled($options['reuse_tracking_code'] ?? null) ? mb_strtoupper(trim($options['reuse_tracking_code'])) : null;

        $shipment = Shipment::create([
            'store_id' => $order->store_id,
            'order_id' => $order->id,
            'sequence' => (int) $order->shipments->max('sequence') + 1,
            'mode' => $connection->isApi() ? 'carrier' : 'manual_carrier',
            'status' => ShipmentStatus::Requested,
            'origin_location_id' => $origin?->id,
            'carrier_connection_id' => $connection->id,
            'idempotency_key' => (string) Str::uuid(),
            'cod_amount' => $due,
            'fee_payer' => $feePayer,
            'weight_g' => $this->weightG($order),
            'is_fragile' => $order->items->contains(fn ($i) => $i->product?->is_fragile),
            'note' => $options['note'] ?? null,
            'requested_at' => now(),
            'created_by' => $actor?->id,
        ]);
        $shipment->setRelation('order', $order)->setRelation('connection', $connection);

        try {
            $payload = $this->payload($shipment, $order, $connection, $origin, $feePayer, $due);
            // Colis en retour réutilisé (contrat 1.19) : la course part avec lui, sans ramassage
            if ($reuse !== null) {
                $payload['reuse_tracking_code'] = $reuse;
            }
            $remote = $this->connections->driver($connection)->create($connection, $shipment, $payload);
        } catch (CarrierException $e) {
            if (! $e->uncertain || ! $connection->isApi()) {
                $shipment->delete();

                throw $e;
            }
            // Pas de réponse claire : la course est peut-être créée chez l'entreprise. La livraison est gardée « à
            // confirmer » (sinon un nouvel envoi ferait une deuxième course) et retrouvée par sa référence.
            $shipment->forceFill(['carrier_status' => self::UNCONFIRMED])->save();
            $this->event($shipment, ShipmentStatus::Requested, null, 'user', $connection->name.' n\'a pas confirmé la création de la course : vérification automatique dans quelques minutes', $actor);

            return $shipment->fresh(['order', 'connection']);
        } catch (Throwable $e) {
            $shipment->delete();

            throw $e instanceof BusinessRuleException ? $e : CarrierException::unreachable($connection->name);
        }

        $this->created($shipment, $order, $remote, $actor, $connection, 'Course créée chez '.$connection->name.($reuse !== null ? " avec le colis en retour {$reuse} (pas de ramassage)" : ''));

        return $shipment->fresh(['order', 'connection']);
    }

    /**
     * Course créée chez l'entreprise sans passer par la boutique (OutsideCourses) : la livraison est enregistrée
     * avec son code de suivi et son statut du moment, sans rien envoyer à l'entreprise.
     */
    public function adopt(Order $order, CarrierConnection $connection, RemoteShipment $remote): Shipment
    {
        $recipientPays = ($remote->content['fee_payer'] ?? null) === 'recipient';
        $shipment = Shipment::create([
            'store_id' => $order->store_id,
            'order_id' => $order->id,
            'sequence' => 1,
            'mode' => 'carrier',
            'status' => ShipmentStatus::Requested,
            'carrier_connection_id' => $connection->id,
            'idempotency_key' => (string) Str::uuid(),
            'cod_amount' => $remote->codAmount ?? $order->amountDue(),
            'fee_payer' => $recipientPays ? 'customer' : 'store',
            'scheduled_date' => $remote->scheduledDate,
            'requested_at' => isset($remote->content['created_at']) ? Carbon::parse($remote->content['created_at']) : now(),
        ]);
        $shipment->setRelation('order', $order)->setRelation('connection', $connection);
        $this->created($shipment, $order, $remote, null, $connection, 'Course créée chez '.$connection->name.' (pas depuis la boutique), reprise ici');

        return $shipment->fresh(['order', 'connection']);
    }

    /** Création envoyée sans réponse claire (carrier_status) : à retrouver chez l'entreprise par sa référence */
    public const UNCONFIRMED = 'unconfirmed';

    /** Après ce délai sans course retrouvée chez l'entreprise, la création est considérée comme manquée */
    public const UNCONFIRMED_GIVE_UP_MINUTES = 10;

    /**
     * Course créée chez l'entreprise (réponse à la création, ou retrouvée après une création sans réponse) : code de
     * suivi, historique, commande « en préparation », statut déjà pris chez l'entreprise.
     */
    private function created(Shipment $shipment, Order $order, RemoteShipment $remote, ?User $actor, CarrierConnection $connection, string $note): void
    {
        DB::transaction(function () use ($shipment, $order, $remote, $actor, $connection, $note) {
            $shipment->forceFill([
                'carrier_tracking_code' => $remote->trackingCode !== '' ? $remote->trackingCode : null,
                'carrier_tracking_url' => $remote->trackingUrl,
                'carrier_label_url' => $remote->labelUrl,
                'carrier_status' => $remote->rawStatus,
                'carrier_fee' => $remote->fee,
                'delivery_code' => $remote->deliveryCode,
            ])->save();
            $this->event($shipment, ShipmentStatus::Requested, $remote->rawStatus, 'user', $connection->isApi() ? $note : 'À demander à '.$connection->name, $actor);

            $order = $order->fresh();
            if ($order->status === OrderStatus::Confirmed) {
                $this->orders->transition($order, OrderStatus::Processing, $actor, ['note' => 'Livraison '.$shipment->reference()]);
            }
            $this->orders->log($order, 'shipment_created', ['shipment_id' => $shipment->id, 'carrier' => $connection->name, 'tracking_code' => $shipment->carrier_tracking_code], $actor);
        });

        // Le statut renvoyé à la création (acceptée d'office, par exemple) est appliqué aussitôt
        if ($remote->status !== null && $remote->status !== ShipmentStatus::Requested) {
            $this->apply($shipment, $remote, 'carrier_sync');
        }
    }

    /**
     * Création restée sans réponse : la course est retrouvée chez l'entreprise par sa référence (rattachée), ou, passé
     * le délai, considérée comme pas créée (livraison annulée, la boutique peut la renvoyer). $found : course déjà
     * reçue (webhook, synchronisation) avec cette référence.
     *
     * @return bool la livraison est réglée (rattachée ou close)
     */
    public function confirmUnconfirmed(Shipment $shipment, ?RemoteShipment $found = null): bool
    {
        $shipment->loadMissing(['order', 'connection']);
        $connection = $shipment->connection;
        if ($shipment->carrier_status !== self::UNCONFIRMED || $shipment->carrier_tracking_code !== null || $connection === null) {
            return false;
        }

        $driver = $this->connections->driver($connection);
        try {
            $found ??= $driver instanceof DeliveryAppDriver ? $driver->findByReference($connection, $shipment->reference()) : null;
        } catch (CarrierException) {
            return false; // entreprise injoignable : nouvel essai à la prochaine synchronisation
        }

        $taken = $found && Shipment::forStore($shipment->store_id)->where('carrier_connection_id', $connection->id)
            ->where('carrier_tracking_code', $found->trackingCode)->exists();
        if ($found !== null && ! $taken) {
            $this->created($shipment, $shipment->order, $found, null, $connection, 'Course retrouvée chez '.$connection->name.' (création confirmée après coup)');

            return true;
        }

        if ($shipment->requested_at === null || $shipment->requested_at->gt(now()->subMinutes(self::UNCONFIRMED_GIVE_UP_MINUTES))) {
            return false;
        }

        $shipment->forceFill(['status' => ShipmentStatus::Cancelled, 'cancelled_at' => now(), 'carrier_status' => null])->save();
        $text = 'course pas créée chez '.$connection->name.' (pas de réponse) : renvoyez la livraison';
        $this->event($shipment, ShipmentStatus::Cancelled, null, 'carrier_sync', ucfirst($text), null);
        $this->notifier->notify($shipment->store, Permission::OrdersView->value, new ShipmentAlert($shipment, 'Livraison à renvoyer', $text));

        return true;
    }

    /**
     * Livraison par un livreur de la boutique : la mission apparaît dans son application.
     *
     * @param  array{origin_location_id?: ?int, note?: ?string}  $options
     */
    public function assignCourier(Order $order, Courier $courier, array $options, ?User $actor): Shipment
    {
        $this->ensureShippable($order);
        // Livreur pas encore connecté : la course l'attend, il la voit en ouvrant son lien d'accès
        if (! in_array($courier->status, ['active', 'invited'], true) || $courier->store_id !== $order->store_id) {
            throw new BusinessRuleException('Ce livreur est désactivé.', 'courier_id');
        }

        $locationId = $options['origin_location_id'] ?? $order->location_id;
        $shipment = DB::transaction(function () use ($order, $courier, $options, $actor, $locationId) {
            $shipment = Shipment::create([
                'store_id' => $order->store_id,
                'order_id' => $order->id,
                'sequence' => (int) $order->shipments->max('sequence') + 1,
                'mode' => 'own_courier',
                'status' => ShipmentStatus::AwaitingPickup,
                'origin_location_id' => $locationId ? StockLocation::forStore($order->store_id)->find($locationId)?->id : null,
                'courier_id' => $courier->id,
                'idempotency_key' => (string) Str::uuid(),
                'cod_amount' => $order->amountDue(),
                'fee_payer' => 'customer',
                'weight_g' => $this->weightG($order),
                'is_fragile' => $order->items->contains(fn ($i) => $i->product?->is_fragile),
                // Code remis au client (page de suivi), demandé par le livreur à la remise du colis
                'delivery_code' => $order->store->require_delivery_code ? (string) random_int(1000, 9999) : null,
                'note' => $options['note'] ?? null,
                'requested_at' => now(),
                'created_by' => $actor?->id,
            ]);
            $shipment->setRelation('order', $order);

            $this->couriers->assign($shipment, $courier, $actor);
            $this->event($shipment, ShipmentStatus::AwaitingPickup, null, 'user', 'Confiée à '.$courier->name, $actor);
            if ($order->status === OrderStatus::Confirmed) {
                $this->orders->transition($order, OrderStatus::Processing, $actor, ['note' => 'Livraison '.$shipment->reference()]);
            }
            $this->orders->log($order, 'shipment_created', ['shipment_id' => $shipment->id, 'carrier' => $courier->name], $actor);

            return $shipment;
        });

        return $shipment->fresh(['order', 'courier']);
    }

    /**
     * Autre livreur pour une mission pas encore livrée.
     */
    public function reassign(Shipment $shipment, Courier $courier, ?User $actor): Shipment
    {
        if (! $shipment->isOwnCourier() || $shipment->status->isFinal() || in_array($shipment->status, [ShipmentStatus::Returning], true)) {
            throw new BusinessRuleException('Cette livraison ne peut plus changer de livreur.');
        }
        if (! in_array($courier->status, ['active', 'invited'], true) || $courier->store_id !== $shipment->store_id) {
            throw new BusinessRuleException('Ce livreur est désactivé.', 'courier_id');
        }

        DB::transaction(function () use ($shipment, $courier, $actor) {
            $this->couriers->assign($shipment, $courier, $actor);
            $this->event($shipment, $shipment->status, null, 'user', 'Confiée à '.$courier->name, $actor);
        });

        return $shipment->fresh(['courier']);
    }

    private function ensureShippable(Order $order): void
    {
        $order->loadMissing(['items.product', 'store', 'shipments']);

        if (! in_array($order->status, [OrderStatus::Confirmed, OrderStatus::Processing], true)) {
            throw new BusinessRuleException('Seule une commande confirmée peut être confiée à la livraison.');
        }
        if ($order->delivery_method !== 'delivery') {
            throw new BusinessRuleException('Cette commande est à retirer en boutique.');
        }
        if ($order->shipments->contains(fn (Shipment $s) => ! in_array($s->status, [ShipmentStatus::Cancelled, ShipmentStatus::Rejected], true))) {
            throw new BusinessRuleException('Cette commande a déjà une livraison en cours.');
        }
        // Expédition payée d'avance : le livreur ne part à la gare qu'une fois les articles et la livraison payés
        if (($due = Expeditions::blockingDue($order)) > 0) {
            throw new BusinessRuleException(($order->isExpedition() && $order->expedition_prepay ? 'Paiement avant expédition' : 'Acompte attendu')
                .' : le client doit encore payer '.Money::format($due).'. Envoyez-lui le lien de paiement.');
        }
    }

    /**
     * Message WhatsApp à envoyer à un transporteur sans API.
     */
    public function requestMessage(Shipment $shipment): string
    {
        $order = $shipment->order->loadMissing('items');
        $lines = [
            "Bonjour, nouvelle course pour {$order->store->name} ({$shipment->reference()}) :",
            'Client : '.trim(($order->shipping_name ?? $order->customer_name).' '.PhoneNumber::display($order->shipping_phone ?? $order->customer_phone)),
            'Livraison : '.collect([$order->shipping_place_label, $order->shipping_address, $order->shipping_landmark])->filter()->implode(', '),
            'Articles : '.$order->items->map(fn ($i) => $i->quantity.' × '.$i->label())->implode(', '),
            'À encaisser : '.Money::format($shipment->cod_amount),
        ];
        if ($shipment->origin) {
            $lines[] = 'Ramassage : '.collect([$shipment->origin->name, $shipment->origin->address])->filter()->implode(', ');
        }

        return implode("\n", $lines);
    }

    public function cancel(Shipment $shipment, ?string $reason, ?User $actor, ?string $reasonCode = null): Shipment
    {
        if (! $shipment->status->isCancellable()) {
            throw new BusinessRuleException(match ($shipment->status) {
                ShipmentStatus::Cancelled => 'Cette livraison est déjà annulée.',
                ShipmentStatus::Rejected => 'Cette livraison a été refusée par l\'entreprise de livraison : rien à annuler.',
                ShipmentStatus::Delivered => 'Cette livraison est déjà faite : elle ne peut plus être annulée.',
                default => 'Le colis est déjà parti : la livraison ne peut plus être annulée.',
            });
        }

        $connection = $shipment->connection;
        // Entreprise de livraison (contrat 1.9) : un motif est obligatoire
        if ($connection?->isApi() && $shipment->carrier_tracking_code && $reasonCode === null && blank($reason)) {
            throw new BusinessRuleException('Indiquez pourquoi vous annulez la livraison.', 'reason_code');
        }
        // Envoyé : le code du motif et la précision ; noté ici : « Motif · précision »
        $remote = $connection
            ? $this->connections->driver($connection)->cancel($connection, $shipment, filled($reason) ? $reason : null, $reasonCode)
            : new RemoteShipment(trackingCode: '', status: ShipmentStatus::Cancelled, rawStatus: 'cancelled');
        $label = $reasonCode !== null ? (Contract::CANCEL_REASONS_MERCHANT[$reasonCode] ?? null) : null;
        $note = collect([$reasonCode === 'other' ? null : $label, filled($reason) ? $reason : null])->filter()->implode(' · ');
        $this->apply($shipment, $remote, 'user', $note !== '' ? $note : null, $actor);

        return $shipment->fresh();
    }

    /** Champs de la course envoyés à l'entreprise, avec leur nom pour l'historique */
    private const CARRIER_FIELDS = [
        'recipient_name' => 'nom du client', 'recipient_phone' => 'téléphone', 'recipient_phone2' => 'second téléphone',
        'delivery_zone_id' => 'quartier', 'delivery_address' => 'adresse', 'delivery_landmark' => 'repère',
        'delivery_scheduled_date' => 'date de livraison', 'items_amount' => 'montant à encaisser', 'is_fragile' => 'colis fragile',
    ];

    /** Une fois le colis récupéré, seule la livraison se modifie */
    private const DELIVERY_ONLY = ['recipient_name', 'recipient_phone', 'recipient_phone2', 'delivery_zone_id', 'delivery_address', 'delivery_landmark', 'delivery_scheduled_date'];

    /**
     * Modifie la course chez l'entreprise de livraison (adresse, téléphones, date, montant avant le ramassage).
     *
     * @param  array<string, mixed>  $fields
     */
    public function updateAtCarrier(Shipment $shipment, array $fields, ?User $actor): Shipment
    {
        [$connection, $driver] = $this->carrierLink($shipment);
        $fields = $this->editableFields($shipment, $fields);

        $remote = $driver->update($connection, $shipment, $fields);
        $changed = implode(', ', array_map(fn (string $k) => self::CARRIER_FIELDS[$k], array_keys($fields)));
        $this->apply($shipment, $remote, 'user', null, $actor);

        // L'entreprise peut faire valider la modification par son agence (réglage « prix » par défaut) : elle répond
        // alors avec la course inchangée. Rien n'est changé ici tant qu'elle n'est pas acceptée.
        // Elle le dit elle-même depuis le contrat 1.18 (« pending_change ») ; une version plus ancienne se devine.
        $waiting = $remote->pendingChange !== null ? is_array($remote->pendingChange) : ! $remote->reflects($fields);
        if ($waiting) {
            $shipment->refresh()->forceFill(['carrier_pending_change' => [
                'fields' => $fields, 'labels' => $changed, 'requested_at' => now()->toIso8601String(),
                'fees' => is_array($remote->pendingChange) ? ($remote->pendingChange['fees'] ?? null) : null,
                'cod' => is_array($remote->pendingChange) ? ($remote->pendingChange['cod'] ?? null) : null,
            ]])->save();
            $this->event($shipment, $shipment->status, $remote->rawStatus, 'user', 'Modification envoyée à '.$connection->name.', en attente de validation par l\'entreprise : '.$changed, $actor);

            return $shipment->fresh();
        }

        $this->changeApplied($shipment->refresh(), $remote, $fields);
        $this->event($shipment->fresh(), $shipment->fresh()->status, $remote->rawStatus, 'user', 'Course modifiée chez '.$connection->name.' : '.$changed, $actor);

        return $shipment->fresh();
    }

    /**
     * Ce que la modification changerait chez l'entreprise, sans rien enregistrer : tarif, montant à encaisser et
     * validation par son agence. Null : l'entreprise ne sait pas le dire (version plus ancienne).
     *
     * @param  array<string, mixed>  $fields
     * @return array<string, mixed>|null
     */
    public function previewAtCarrier(Shipment $shipment, array $fields): ?array
    {
        [$connection, $driver] = $this->carrierLink($shipment);

        return $driver->previewUpdate($connection, $shipment, $this->editableFields($shipment, $fields));
    }

    /**
     * Champs encore modifiables chez l'entreprise selon l'avancement de la course.
     *
     * @param  array<string, mixed>  $fields
     * @return array<string, mixed>
     */
    private function editableFields(Shipment $shipment, array $fields): array
    {
        if ($shipment->status === ShipmentStatus::OutForDelivery) {
            throw new BusinessRuleException('Le livreur est en route vers le client : la course ne se modifie plus.');
        }
        $fields = array_intersect_key($fields, $shipment->status->hasLeft() ? array_flip(self::DELIVERY_ONLY) : self::CARRIER_FIELDS);
        if ($fields === []) {
            throw new BusinessRuleException('Rien à modifier : le colis est déjà récupéré, seule la livraison se modifie.');
        }

        return $fields;
    }

    /**
     * Modification appliquée chez l'entreprise : plus rien en attente, et le montant à encaisser est le sien
     * (articles, plus son tarif si le client le paie).
     *
     * @param  array<string, mixed>  $fields
     */
    private function changeApplied(Shipment $shipment, RemoteShipment $remote, array $fields): void
    {
        $shipment->forceFill(['carrier_pending_change' => null]);
        if (array_key_exists('items_amount', $fields)) {
            $shipment->cod_amount = $remote->codAmount
                ?? (int) $fields['items_amount'] + ($shipment->fee_payer === 'customer' ? (int) $shipment->carrier_fee : 0);
        }
        $shipment->save();
    }

    /**
     * Modification en attente tranchée par l'entreprise : acceptée (la course reprend les valeurs demandées) ou refusée
     * (webhook order.updated avec « change_request » : la course reste comme avant). La boutique est prévenue.
     */
    private function settlePendingChange(Shipment $shipment, RemoteShipment $remote, bool $refused, ?string $note, Carbon $at): void
    {
        $pending = $shipment->carrier_pending_change;
        if (! is_array($pending)) {
            return;
        }
        $carrier = $shipment->connection?->name ?? 'L\'entreprise de livraison';
        // Contrat 1.18 : l'entreprise dit qu'il n'y a plus rien en attente et la course n'a pas changé : refusée
        // (rattrape un webhook de refus perdu)
        $refused = $refused || ($remote->pendingChange === false && ! $remote->reflects($pending['fields'] ?? []));
        if ($refused) {
            $shipment->forceFill(['carrier_pending_change' => null])->save();
            $text = 'Modification refusée par '.$carrier.' ('.$pending['labels'].')'.($note ? ' : '.$note : '');
        } elseif ($remote->reflects($pending['fields'] ?? [])) {
            $this->changeApplied($shipment, $remote, $pending['fields'] ?? []);
            $text = 'Modification acceptée par '.$carrier.' : '.$pending['labels'];
        } else {
            return;
        }

        $this->event($shipment, $shipment->status, $remote->rawStatus, 'carrier_webhook', $text, null, $at);
        $this->notifier->notify($shipment->store, Permission::OrdersView->value, new ShipmentAlert($shipment, $refused ? 'Modification refusée' : 'Modification acceptée', lcfirst($text)));
    }

    /**
     * Commande modifiée dans la boutique : la course reprend son adresse, ses téléphones, sa date (et son montant avant
     * le ramassage).
     */
    public function syncOrderToCarrier(Shipment $shipment, ?User $actor): Shipment
    {
        [$connection] = $this->carrierLink($shipment);
        $order = $shipment->order()->with(['items', 'store'])->firstOrFail();
        $payload = $this->payload($shipment, $order, $connection, $shipment->origin, $shipment->fee_payer ?? 'store', $order->amountDue());

        return $this->updateAtCarrier($shipment, array_intersect_key($payload, self::CARRIER_FIELDS), $actor);
    }

    /**
     * Livraison échouée, l'entreprise attend la décision de la boutique : relivrer à une date, ou faire revenir le colis.
     */
    public function decideAtCarrier(Shipment $shipment, string $decision, ?string $date, ?string $note, ?User $actor): Shipment
    {
        $fresh = $shipment->isOwnCourier()
            ? $this->decideForCourier($shipment, $decision, $date, $note, $actor)
            : $this->decideWithCarrier($shipment, $decision, $date, $note, $actor);
        // Relivraison : la commande prend la nouvelle date (elle apparaît ce jour-là dans les commandes du jour)
        if ($decision === 'redeliver' && $date !== null) {
            $fresh->order?->forceFill(['scheduled_date' => Carbon::parse($date)->toDateString()])->save();
        }

        return $fresh;
    }

    private function decideWithCarrier(Shipment $shipment, string $decision, ?string $date, ?string $note, ?User $actor): Shipment
    {
        [$connection, $driver] = $this->carrierLink($shipment);
        if (! $shipment->needs_decision) {
            throw new BusinessRuleException('Aucune décision n\'est attendue pour cette livraison.');
        }

        $remote = $driver->decide($connection, $shipment, $decision, $date, $note);
        $label = $decision === 'redeliver' ? 'Relivraison demandée pour le '.Carbon::parse($date)->format('d/m/Y') : 'Retour du colis demandé';
        $this->apply($shipment, $remote, 'user', trim($label.($note ? ' : '.$note : '')), $actor);
        $this->eventIfUnchanged($shipment, $remote, $label, $note, $actor);

        return $shipment->fresh();
    }

    /**
     * Colis pas ramassé à sa date (contrat 1.10) : la boutique choisit la nouvelle date de livraison.
     */
    public function rescheduleAtCarrier(Shipment $shipment, string $date, ?User $actor): Shipment
    {
        if ($shipment->isOwnCourier()) {
            return $this->rescheduleForCourier($shipment, $date, $actor);
        }
        [$connection, $driver] = $this->carrierLink($shipment);
        if ($shipment->carrier_reschedule === null) {
            throw new BusinessRuleException('Aucune nouvelle date n\'est demandée pour cette livraison.');
        }

        $remote = $driver->reschedule($connection, $shipment, $date);
        $label = 'Nouvelle date de livraison choisie : '.Carbon::parse($date)->format('d/m/Y');
        $this->apply($shipment, $remote, 'user', $label, $actor);
        $this->eventIfUnchanged($shipment, $remote, $label, null, $actor);

        return $shipment->fresh();
    }

    /**
     * Livreur de la boutique, échec sans nouvelle date : la boutique décide. Relivrer à une date (la course revient
     * dans son application ce jour-là, colis en main) ou faire revenir le colis (onglet « À retourner »).
     */
    private function decideForCourier(Shipment $shipment, string $decision, ?string $date, ?string $note, ?User $actor): Shipment
    {
        if ($shipment->status !== ShipmentStatus::Failed) {
            throw new BusinessRuleException('Aucune décision n\'est attendue pour cette livraison.');
        }
        $redeliver = $decision === 'redeliver';
        $label = $redeliver ? 'Relivraison le '.Carbon::parse($date)->format('d/m/Y') : 'Retour du colis à la boutique demandé';
        $this->apply($shipment, new RemoteShipment(
            trackingCode: '',
            status: $redeliver ? ShipmentStatus::Rescheduled : ShipmentStatus::Returning,
            rawStatus: $redeliver ? 'rescheduled' : 'returning',
            rescheduledTo: $redeliver ? $date : null,
            needsDecision: false,
        ), 'user', trim($label.($note ? ' : '.$note : '')), $actor);

        $fresh = $shipment->fresh(['order', 'courier.user']);
        $this->tellCourier($fresh, $redeliver ? 'Course à relivrer '.self::courierDay($date) : 'Colis à rapporter à la boutique', $note);

        return $fresh;
    }

    /**
     * Livreur de la boutique, date de livraison passée sans livraison : la boutique choisit une nouvelle date. La course
     * revient dans l'application du livreur ce jour-là, et il est prévenu.
     */
    private function rescheduleForCourier(Shipment $shipment, string $date, ?User $actor): Shipment
    {
        $shipment->loadMissing('order');
        if (! CourierDays::isOverdue($shipment)) {
            throw new BusinessRuleException('La date de cette livraison n\'est pas passée : modifiez-la depuis la commande.');
        }

        return $this->newCourierDate($shipment, $date, $actor);
    }

    /**
     * Nouvelle date de livraison d'une course confiée à un livreur de la boutique : date de la commande, ou date de
     * report quand la course était déjà reportée. Le livreur est prévenu (« faire signe au livreur »).
     */
    public function newCourierDate(Shipment $shipment, string $date, ?User $actor): Shipment
    {
        $shipment->loadMissing('order');
        $day = Carbon::parse($date)->startOfDay();
        if ($day->lt(today())) {
            throw new BusinessRuleException('Choisissez aujourd\'hui ou plus tard.', 'date');
        }
        DB::transaction(function () use ($shipment, $day, $actor) {
            if ($shipment->rescheduled_to !== null) {
                $shipment->forceFill(['rescheduled_to' => $day->toDateString()])->save();
            }
            $shipment->order->forceFill(['scheduled_date' => $day->toDateString()])->save();
            $this->event($shipment, $shipment->status, $shipment->carrier_status, 'user', 'Nouvelle date de livraison : '.$day->format('d/m/Y'), $actor);
        });

        $fresh = $shipment->fresh(['order', 'courier.user']);
        $this->tellCourier($fresh, 'Course reportée '.self::courierDay($day->toDateString()), null);

        return $fresh;
    }

    /** Alerte dans l'application du livreur de la boutique */
    private function tellCourier(Shipment $shipment, string $title, ?string $note): void
    {
        $shipment->courier?->user?->notify(new MissionResponse($shipment, $title, $note, '/livreur/missions/'.$shipment->id));
    }

    /** « à aujourd'hui », « à demain », « au 20/11 » */
    private static function courierDay(string $date): string
    {
        $day = Carbon::parse($date);

        return match (true) {
            $day->isToday() => 'à aujourd\'hui',
            $day->isTomorrow() => 'à demain',
            default => 'au '.$day->format('d/m'),
        };
    }

    public function requestReturnAtCarrier(Shipment $shipment, ?string $note, ?User $actor): Shipment
    {
        [$connection, $driver] = $this->carrierLink($shipment);
        if (! $shipment->status->hasLeft()) {
            throw new BusinessRuleException('Le colis n\'est pas encore récupéré : annulez plutôt la livraison.');
        }

        $remote = $driver->requestReturn($connection, $shipment, $note);
        $this->apply($shipment, $remote, 'user', null, $actor);
        $this->eventIfUnchanged($shipment, $remote, 'Retour du colis demandé', $note, $actor);

        return $shipment->fresh();
    }

    public function noteToCarrier(Shipment $shipment, string $note, ?User $actor): Shipment
    {
        [$connection, $driver] = $this->carrierLink($shipment);
        $driver->note($connection, $shipment, $note);
        $this->event($shipment, $shipment->status, $shipment->carrier_status, 'user', 'Note envoyée à '.$connection->name.' : '.$note, $actor);

        return $shipment->fresh();
    }

    /**
     * La boutique note le livreur qui a livré le colis (course livrée, 7 jours au plus, une fois) : la note part chez
     * l'entreprise de livraison, qui renvoie la course avec ses notes.
     *
     * @param  list<string>  $tags
     */
    public function rateCourier(Shipment $shipment, int $score, array $tags, ?string $comment, ?User $actor): Shipment
    {
        $connection = $shipment->connection;
        if (! $connection?->isApi() || ! $shipment->carrier_tracking_code) {
            throw new BusinessRuleException('Cette livraison ne passe pas par une entreprise de livraison reliée à votre espace marchand.');
        }
        if (! ($shipment->carrier_ratings['can_rate'] ?? false)) {
            throw new BusinessRuleException('Ce livreur ne peut plus être noté pour cette livraison.');
        }

        $remote = app(DeliveryAppDriver::class)->rate($connection, $shipment, $score, $tags, $comment);
        $this->apply($shipment, $remote, 'user', null, $actor);
        $this->event($shipment->fresh(), $shipment->status, $remote->rawStatus, 'user', "Livreur noté {$score}/5".($comment ? ' : '.$comment : ''), $actor);

        return $shipment->fresh();
    }

    /**
     * Livraison suivie par une entreprise reliée à la boutique (Delivery App), pas encore terminée.
     *
     * @return array{0: CarrierConnection, 1: DeliveryAppDriver}
     */
    private function carrierLink(Shipment $shipment): array
    {
        $connection = $shipment->connection;
        if (! $connection?->isApi() || ! $shipment->carrier_tracking_code) {
            throw new BusinessRuleException('Cette livraison ne passe pas par une entreprise de livraison reliée à votre espace marchand.');
        }
        if ($shipment->status->isFinal()) {
            throw new BusinessRuleException('Cette livraison est terminée.');
        }

        return [$connection, app(DeliveryAppDriver::class)];
    }

    /** Ligne d'historique quand l'action n'a pas changé le statut (le changement de statut a déjà la sienne) */
    private function eventIfUnchanged(Shipment $before, RemoteShipment $remote, string $label, ?string $note, ?User $actor): void
    {
        $after = $before->fresh();
        if ($after->status === $before->status) {
            $this->event($after, $after->status, $remote->rawStatus, 'user', trim($label.($note ? ' : '.$note : '')), $actor);
        }
    }

    /**
     * Statut saisi à la main (transporteur sans API, ou livreur de la boutique : réception d'un colis retourné…).
     */
    public function updateManually(Shipment $shipment, ShipmentStatus $status, ?string $note, ?int $collected, ?User $actor): Shipment
    {
        if ($shipment->connection?->isApi()) {
            throw new BusinessRuleException('Le statut de cette livraison est donné par l\'entreprise de livraison.');
        }
        if (! in_array($status, ShipmentStatus::manual(), true) || $shipment->status->isFinal()) {
            throw new BusinessRuleException('Statut impossible pour cette livraison.', 'status');
        }

        $this->apply($shipment, new RemoteShipment(
            trackingCode: (string) $shipment->carrier_tracking_code,
            status: $status,
            rawStatus: $status->value,
            collected: $status === ShipmentStatus::Delivered ? ($collected ?? $shipment->cod_amount) : null,
            incident: $status === ShipmentStatus::Failed ? $note : null,
        ), 'user', $note, $actor);

        return $shipment->fresh();
    }

    public function refresh(Shipment $shipment): Shipment
    {
        $connection = $shipment->connection ?? throw new BusinessRuleException('Cette livraison est suivie par votre livreur.');
        $this->apply($shipment, $this->connections->driver($connection)->fetch($connection, $shipment), 'carrier_sync');

        return $shipment->fresh();
    }

    /**
     * Applique l'état donné par le transporteur (webhook, synchronisation, saisie). Sans effet si rien ne change ;
     * un statut plus ancien que le dernier connu (webhook en retard) ne revient pas en arrière.
     */
    public function apply(Shipment $shipment, RemoteShipment $remote, string $source, ?string $note = null, ?User $actor = null, bool $changeRefused = false): void
    {
        DB::transaction(function () use ($shipment, $remote, $source, $note, $actor, $changeRefused) {
            $shipment = Shipment::forStore($shipment->store_id)->lockForUpdate()->with(['order', 'connection'])->findOrFail($shipment->id);
            $occurredAt = $remote->occurredAt ? Carbon::parse($remote->occurredAt) : now();
            // Heure du transporteur comparée aux seules heures du transporteur : l'horloge de son serveur peut différer
            // de la nôtre, et la réponse à la création arrive après l'heure qu'elle porte
            $lastEventAt = ShipmentEvent::where('shipment_id', $shipment->id)->whereIn('source', ['carrier_webhook', 'carrier_sync'])->max('occurred_at');
            $stale = $source !== 'user' && $lastEventAt !== null && $occurredAt->lt(Carbon::parse($lastEventAt));
            $previousDate = $shipment->scheduled_date?->toDateString();
            $askedBefore = $shipment->carrier_reschedule !== null;

            $shipment->forceFill(array_filter([
                'carrier_status' => $stale ? null : $remote->rawStatus,
                'carrier_tracking_url' => $remote->trackingUrl,
                // Étiquette : le dernier lien reçu (une ancienne version de l'entreprise n'en envoie pas)
                'carrier_label_url' => $remote->labelUrl ?? $shipment->carrier_label_url,
                'carrier_fee' => $remote->fee,
                'collected_amount' => $remote->collected,
                'delivery_code' => $remote->deliveryCode,
                'proof_photo_url' => $remote->proofPhotoUrl,
                'proof_photo_path' => $remote->proofPhotoPath,
                'attempts_count' => $remote->attempts ?: null,
                'failure_reason' => $remote->incident,
                'rescheduled_to' => $remote->rescheduledTo,
                'scheduled_date' => $stale ? null : $remote->scheduledDate,
                'needs_decision' => $stale ? null : $remote->needsDecision,
                'return_requested' => $stale ? null : $remote->returnRequested,
                'return_cause' => $stale ? null : $remote->returnCause,
                'carrier_ratings' => $remote->ratings,
                'carrier_cancellation' => $remote->cancellation,
            ], fn ($v) => $v !== null))
                // Nouvelle date demandée : remise à zéro quand l'entreprise dit qu'il n'y en a plus
                ->forceFill($remote->reschedule === null || $stale ? [] : ['carrier_reschedule' => $remote->reschedule ?: null]);
            // Pas ramassé à sa date : la boutique doit choisir une nouvelle date (ou annuler)
            if ($remote->reschedule && ! $askedBefore && $source !== 'user') {
                $this->notifier->notify($shipment->store, Permission::OrdersView->value, new ShipmentAlert($shipment, 'Colis à reporter',
                    'pas ramassé à sa date : choisissez une nouvelle date'));
            }
            $shipment->forceFill(['last_synced_at' => $source === 'user' ? $shipment->last_synced_at : now()]);
            // Modification en attente de validation : acceptée ou refusée par l'entreprise
            if (! $stale && $source !== 'user' && $shipment->carrier_pending_change) {
                $this->settlePendingChange($shipment, $remote, $changeRefused, $note, $occurredAt);
            }
            $newDate = $shipment->scheduled_date?->toDateString();

            $to = $remote->status;
            if ($to === null || $to === $shipment->status || $stale) {
                $shipment->save();
                // Même statut, autre date (course reportée de nouveau, livraison décalée) : la boutique est prévenue
                if ($previousDate !== null && $newDate !== $previousDate && ! $stale && $source !== 'user') {
                    $this->event($shipment, $shipment->status, $remote->rawStatus, $source, 'Livraison prévue le '.$shipment->scheduled_date->format('d/m/Y'), $actor, $occurredAt);
                    $this->notifier->notify($shipment->store, Permission::OrdersView->value, new ShipmentAlert($shipment, 'Date de livraison changée', 'livraison prévue le '.$shipment->scheduled_date->format('d/m/Y')));
                }

                return;
            }

            $shipment->status = $to;
            match ($to) {
                ShipmentStatus::InTransit => $shipment->picked_up_at ??= $occurredAt,
                ShipmentStatus::Delivered => $shipment->delivered_at = $occurredAt,
                ShipmentStatus::Returned => $shipment->returned_at = $occurredAt,
                ShipmentStatus::Cancelled => $shipment->cancelled_at = $occurredAt,
                default => null,
            };
            $shipment->picked_up_at ??= $to->hasLeft() ? $occurredAt : null;
            $shipment->save();

            // Annulée ou refusée chez l'entreprise : qui et pourquoi dans l'historique
            $why = in_array($to, [ShipmentStatus::Cancelled, ShipmentStatus::Rejected], true)
                ? RemoteShipment::cancellationText($remote->cancellation, $shipment->connection?->name ?? 'l\'entreprise') : null;
            $this->event($shipment, $to, $remote->rawStatus, $source, $note ?? $why ?? $remote->incident, $actor, $occurredAt);
            $this->updateOrder($shipment, $to, $actor, $source, $remote);
        });
    }

    private function updateOrder(Shipment $shipment, ShipmentStatus $to, ?User $actor, string $source, RemoteShipment $remote): void
    {
        $order = $shipment->order->fresh();
        $label = 'Livraison '.$shipment->reference();

        // Le colis est parti : sortie de stock
        if ($to->hasLeft() && $order->status->holdsStock()) {
            $order = $this->orders->transition($order, OrderStatus::Shipped, $actor, ['note' => $label.' : ramassée']);
        }

        match ($to) {
            ShipmentStatus::Delivered => $this->delivered($shipment, $order, $actor, $remote),
            ShipmentStatus::Returned => $order->status->canTransitionTo(OrderStatus::Returned)
                ? $this->orders->transition($order, OrderStatus::Returned, $actor, ['note' => $label.' : colis retourné', 'restock' => true]) : null,
            // Colis parti avec une autre course (même article) : pour le stock, comme un retour (la nouvelle commande
            // sort l'article à son tour) ; la note dit où il est parti
            ShipmentStatus::Reassigned => $order->status->canTransitionTo(OrderStatus::Returned)
                ? $this->orders->transition($order, OrderStatus::Returned, $actor, ['note' => $label.' : colis réaffecté à '.($remote->reassignedTo ?? 'une autre course').' (parti chez un autre client du même article)', 'restock' => true]) : null,
            // Course refusée ou annulée avant le ramassage : la commande revient à « Confirmée »
            ShipmentStatus::Cancelled, ShipmentStatus::Rejected => $order->status === OrderStatus::Processing
                ? $this->orders->transition($order, OrderStatus::Confirmed, $actor, ['note' => $label.' : '.$to->label()]) : null,
            default => null,
        };

        $alert = match ($to) {
            ShipmentStatus::Rejected => 'Course refusée',
            // Annulée par l'entreprise de livraison (pas par la boutique elle-même)
            ShipmentStatus::Cancelled => ($remote->cancellation['by'] ?? null) === 'company' ? 'Livraison annulée' : null,
            ShipmentStatus::Failed => 'Échec de livraison',
            ShipmentStatus::Rescheduled => 'Livraison reportée',
            ShipmentStatus::Lost => 'Colis perdu',
            ShipmentStatus::Returned => 'Colis retourné',
            ShipmentStatus::Reassigned => 'Colis réaffecté',
            default => null,
        };
        // Alerte quand l'information vient du terrain (transporteur ou livreur), pas d'une saisie dans la gestion
        if ($alert && ($actor === null || $source === 'courier')) {
            $detail = match (true) {
                $to === ShipmentStatus::Rescheduled && $shipment->rescheduled_to !== null => trim(($shipment->failure_reason ? $shipment->failure_reason.', ' : '').'nouvelle date le '.$shipment->rescheduled_to->format('d/m/Y')),
                in_array($to, [ShipmentStatus::Cancelled, ShipmentStatus::Rejected], true) && $remote->cancellation !== null => RemoteShipment::cancellationText($remote->cancellation, $shipment->connection?->name ?? 'l\'entreprise'),
                $to === ShipmentStatus::Reassigned => 'parti chez un autre client qui avait commandé le même article'.($remote->reassignedTo ? " ({$remote->reassignedTo})" : ''),
                default => $shipment->failure_reason,
            };
            $this->notifier->notify($shipment->store, Permission::OrdersView->value, new ShipmentAlert($shipment, $alert, $detail));
        }

        if ($shipment->isOwnCourier()) {
            $this->couriers->afterStatus($shipment, $to);
        }
    }

    /**
     * Livrée : la commande est terminée et l'argent encaissé est noté : par le transporteur (il le reversera) ou par
     * le livreur de la boutique (il le détient jusqu'à son versement à la caisse).
     */
    private function delivered(Shipment $shipment, Order $order, ?User $actor, RemoteShipment $remote): void
    {
        // Expédition : déposée à la gare, la commande reste « expédiée » jusqu'à ce que le client récupère le colis
        if ($order->isExpedition()) {
            // L'entreprise dit avec quelle compagnie le colis est parti (contrat 1.17) : le dépôt à la gare est noté
            // et le client prévenu, comme quand la boutique le saisit ; ces frais sont retenus sur son reversement
            if ($order->expedition_dropped_at === null && filled($remote->shipping['carrier'] ?? null)) {
                $order = app(Expeditions::class)->record($order, [
                    'company' => (string) $remote->shipping['carrier'], 'fee' => (int) ($remote->shippingFee ?? 0),
                    'ticket' => $remote->shipping['reference'] ?? null, 'by_carrier' => true,
                ], null, $actor);
            }
            if ($order->status->canTransitionTo(OrderStatus::Shipped)) {
                $this->orders->transition($order, OrderStatus::Shipped, $actor, ['note' => 'Livraison '.$shipment->reference().' : déposée à la gare']);
            }
        } elseif ($order->status->canTransitionTo(OrderStatus::Completed)) {
            $order = $this->orders->transition($order, OrderStatus::Completed, $actor, ['note' => 'Livraison '.$shipment->reference().' terminée']);
        }

        $collected = min($shipment->collected_amount ?? $shipment->cod_amount, $order->amountDue());
        if ($collected > 0 && $shipment->isOwnCourier()) {
            $method = PaymentMethod::tryFrom((string) $remote->paymentMethod) ?? PaymentMethod::Cash;
            $payment = $this->orders->recordPayment($order, [
                'amount' => $collected,
                'method' => $method,
                'kind' => $method === PaymentMethod::Cash ? PaymentKind::CodCash : PaymentKind::CodMobile,
                'reference' => $shipment->reference(),
                'note' => 'Encaissé par '.$shipment->courier?->name,
            ], $actor);
            $this->couriers->collected($shipment, $payment, $method);
        } elseif ($collected > 0) {
            $this->orders->recordPayment($order, [
                'amount' => $collected,
                'method' => PaymentMethod::Cash,
                'kind' => PaymentKind::CarrierCod,
                'reference' => $shipment->carrier_tracking_code,
                'note' => 'Encaissé par '.($shipment->connection?->name ?? 'l\'entreprise de livraison'),
            ], $actor);
        }
    }

    private function event(Shipment $shipment, ShipmentStatus $status, ?string $raw, string $source, ?string $note, ?User $actor, ?Carbon $at = null): void
    {
        ShipmentEvent::create([
            'store_id' => $shipment->store_id,
            'shipment_id' => $shipment->id,
            'status' => $status,
            'raw_status' => $raw,
            'source' => $source,
            'note' => $note ? Str::limit($note, 490) : null,
            'user_id' => $actor?->id,
            'occurred_at' => $at ?? now(),
        ]);
    }

    /**
     * Emplacement de départ : choisi, sinon celui de la commande, sinon l'entrepôt du transporteur s'il a tout.
     */
    private function origin(Order $order, CarrierConnection $connection, ?int $locationId): ?StockLocation
    {
        $id = $locationId ?? $order->location_id ?? $connection->setting('pickup_location_id');

        return $id ? StockLocation::forStore($order->store_id)->find($id) : null;
    }

    /**
     * Champs NewOrder de Delivery App (docs/PLAN.md §5.3).
     *
     * @return array<string, mixed>
     */
    private function payload(Shipment $shipment, Order $order, CarrierConnection $connection, ?StockLocation $origin, string $feePayer, int $due): array
    {
        $zone = $this->connections->zoneForPlace($connection, $order->shipping_place_id);
        $fromHub = $origin && $origin->type === StockLocationType::CarrierHub && $origin->carrier_connection_id === $connection->id;
        $remoteProducts = $fromHub
            ? CarrierProductMapping::where('connection_id', $connection->id)->whereIn('variant_id', $order->items->pluck('variant_id'))->pluck('remote_product_id', 'variant_id')
            : collect();

        // Livraison payée par la boutique : le client paie exactement le reste dû de la commande, frais compris ;
        // payée par le client : il paie les articles et le tarif du transporteur.
        $itemsAmount = $feePayer === 'store' ? $due : max(0, $due - (int) $order->shipping_fee);

        return array_filter([
            'merchant_reference' => $shipment->reference(),
            'recipient_name' => $order->shipping_name ?? $order->customer_name,
            'recipient_phone' => $order->shipping_phone ?? $order->customer_phone,
            'recipient_phone2' => $order->shipping_phone2,
            'delivery_zone_id' => $zone ? (int) $zone->remote_id : null,
            'delivery_zone' => $zone ? null : $order->shipping_place_label,
            // Code du lieu (liste commune) : Jibiat trouve la zone exacte, même sans correspondance enregistrée ici
            'delivery_place' => $zone ? null : $order->place?->commonCode(),
            'delivery_address' => $order->shipping_address,
            'delivery_landmark' => $order->shipping_landmark,
            // Expédition (contrat 1.17) : ville de destination, la course s'arrête à la gare
            'shipping_city' => $zone?->is_shipping && $order->isExpedition() ? $order->expeditionCity?->name : null,
            'delivery_scheduled_date' => $order->scheduled_date && $order->scheduled_date->isFuture() ? $order->scheduled_date->toDateString() : null,
            'delivery_time_slot' => $order->time_slot,
            'pickup_hub_id' => $fromHub && $origin->remote_hub_id ? (int) $origin->remote_hub_id : null,
            // Quartier du point de départ (contrat 1.24) : prix du vrai trajet ; l'entreprise refuse si elle n'y ramasse pas
            'pickup_place' => ! $fromHub ? app(Departures::class)->code($origin?->loadMissing('place.parent.parent')) : null,
            'pickup_address' => ! $fromHub && $origin ? ($origin->address ?: $order->store->address) : null,
            'pickup_landmark' => ! $fromHub && $origin ? $origin->landmark : null,
            'pickup_contact_name' => ! $fromHub ? $order->store->name : null,
            'pickup_phone' => ! $fromHub ? ($origin?->phone ?: $order->store->phone) : null,
            'description' => Str::limit($order->items->map(fn ($i) => $i->quantity.' × '.$i->label())->implode(', '), 990),
            'weight_kg' => $this->weightKg($order),
            'is_fragile' => $shipment->is_fragile,
            'merchant_note' => $shipment->note,
            'items_amount' => $itemsAmount,
            'fee_payer' => $feePayer === 'store' ? 'merchant' : 'recipient',
            // Jibiat Marchand prévient déjà l'équipe : pas d'alertes en double de l'entreprise de livraison
            'notify_merchant' => false,
            'items' => $order->items->map(fn ($item) => array_filter([
                'product_id' => isset($remoteProducts[$item->variant_id]) ? (int) $remoteProducts[$item->variant_id] : null,
                'label' => Str::limit($item->label(), 250),
                'quantity' => $item->quantity,
                'unit_price' => $item->unit_price,
            ], fn ($v) => $v !== null))->values()->all(),
        ], fn ($v) => $v !== null && $v !== '');
    }

    private function weightG(Order $order): ?int
    {
        $total = $order->items->sum(fn ($i) => (int) $i->weight_g * $i->quantity);

        return $total > 0 ? $total : null;
    }

    private function weightKg(Order $order): ?float
    {
        $grams = $this->weightG($order);

        return $grams ? round($grams / 1000, 2) : null;
    }
}
