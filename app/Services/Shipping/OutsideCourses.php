<?php

namespace App\Services\Shipping;

use App\Enums\OrderSource;
use App\Enums\Permission;
use App\Exceptions\BusinessRuleException;
use App\Models\CarrierConnection;
use App\Models\CarrierZone;
use App\Models\CarrierZoneMapping;
use App\Models\Order;
use App\Models\Place;
use App\Models\Shipment;
use App\Notifications\ShipmentAlert;
use App\Services\Accounts\TeamNotifier;
use App\Services\Orders\OrderDesk;
use App\Services\Places\PlaceMatcher;
use App\Services\Places\Places;
use App\Services\Shipping\Drivers\DeliveryAppDriver;
use App\Services\Shipping\Drivers\RemoteShipment;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Jibiat\Socle\PhoneNumber;

/**
 * Courses créées chez l'entreprise de livraison sans passer par la boutique (saisies par l'entreprise pour le
 * marchand, ou par le marchand dans son espace chez elle) : reprises ici en commande confirmée avec sa livraison,
 * pour que la boutique les voie et les suive comme les siennes. Rien n'est renvoyé à l'entreprise.
 *
 * Reprises : les courses créées depuis que la reprise est active pour la connexion, et celles encore en cours à ce
 * moment-là. Les anciennes courses terminées ne le sont pas (elles compteraient dans l'argent à recevoir alors que
 * l'entreprise les a déjà reversées).
 */
class OutsideCourses
{
    /** Réglage de la connexion : heure depuis laquelle les courses créées chez l'entreprise sont reprises */
    public const SINCE = 'outside_courses_since';

    /** Première reprise : les courses encore en cours modifiées depuis ce nombre de jours */
    public const OPEN_DAYS = 60;

    public function __construct(
        private readonly OrderDesk $orders,
        private readonly ShipmentDesk $shipments,
        private readonly CarrierConnections $connections,
        private readonly Places $places,
        private readonly TeamNotifier $notifier,
    ) {}

    /** La reprise a-t-elle commencé pour cette connexion (première synchronisation faite) ? */
    public function started(CarrierConnection $connection): bool
    {
        return $connection->setting(self::SINCE) !== null;
    }

    /**
     * Début de la reprise, noté une fois les courses en cours cherchées (open) : à partir de là, toute course créée
     * chez l'entreprise est reprise, même si elle arrive ici déjà terminée.
     */
    public function start(CarrierConnection $connection): void
    {
        $connection->forceFill(['settings' => [...($connection->settings ?? []), self::SINCE => now()->toIso8601String()]])->save();
    }

    /**
     * Courses encore en cours chez l'entreprise au moment où la reprise commence.
     *
     * @return list<RemoteShipment>
     */
    public function open(CarrierConnection $connection): array
    {
        $driver = $this->connections->driver($connection);

        return $driver instanceof DeliveryAppDriver
            ? array_values(array_filter($driver->changedSince($connection, now()->subDays(self::OPEN_DAYS)), fn (RemoteShipment $r) => $r->status !== null && ! $r->status->isFinal()))
            : [];
    }

    /**
     * Course inconnue de la boutique : reprise si elle n'a pas été envoyée d'ici et qu'elle est récente ou en cours.
     */
    public function adopt(CarrierConnection $connection, RemoteShipment $remote): ?Shipment
    {
        if (! $connection->isApi() || ! $connection->isActive() || $remote->trackingCode === '' || $remote->status === null) {
            return null; // statut inconnu (version plus récente de l'entreprise) : rien n'est créé à l'aveugle
        }
        $phone = PhoneNumber::normalize((string) ($remote->editable['recipient_phone'] ?? ''));
        if ($phone === null || $this->sentFromHere($connection, $remote) || ! $this->wanted($connection, $remote)) {
            return null;
        }

        try {
            $shipment = DB::transaction(function () use ($connection, $remote, $phone) {
                $order = $this->order($connection, $remote, $phone);

                return $this->shipments->adopt($order, $connection, $remote);
            });
        } catch (UniqueConstraintViolationException) {
            return null; // reprise au même moment par un autre webhook
        } catch (BusinessRuleException $e) {
            Log::warning("Course {$remote->trackingCode} de {$connection->name} pas reprise : ".$e->getMessage(), ['store_id' => $connection->store_id]);

            return null;
        }

        $this->notifier->notify($connection->store, Permission::OrdersView->value, new ShipmentAlert($shipment, 'Course créée par '.$connection->name,
            trim(($shipment->order->shipping_name ?: 'client').' · '.($shipment->order->shipping_place_label ?: 'lieu à préciser'))));

        return $shipment;
    }

    /**
     * Récente (créée depuis le début de la reprise) ou encore en cours.
     */
    private function wanted(CarrierConnection $connection, RemoteShipment $remote): bool
    {
        if (! $remote->status->isFinal()) {
            return true;
        }
        $since = $connection->setting(self::SINCE);
        $created = $remote->content['created_at'] ?? null;

        return $since !== null && $created !== null && Carbon::parse($created)->gte(Carbon::parse($since));
    }

    /**
     * Course envoyée par la boutique dont la réponse n'est pas encore enregistrée (le webhook arrive parfois avant),
     * ou dont la création a été considérée comme manquée : elle porte la référence d'une livraison d'ici.
     */
    private function sentFromHere(CarrierConnection $connection, RemoteShipment $remote): bool
    {
        if ($remote->merchantReference === null) {
            return false;
        }

        return Shipment::forStore($connection->store_id)->where('carrier_connection_id', $connection->id)
            ->whereNull('carrier_tracking_code')->where('created_at', '>=', now()->subDays(2))
            ->with('order.store')->get()
            ->contains(fn (Shipment $s) => $s->reference() === $remote->merchantReference);
    }

    private function order(CarrierConnection $connection, RemoteShipment $remote, string $phone): Order
    {
        $store = $connection->store;
        $place = $this->place($connection, $remote);
        $recipientPays = ($remote->content['fee_payer'] ?? null) === 'recipient';
        $amount = max(0, (int) ($remote->editable['items_amount'] ?? 0));
        $lines = collect($remote->content['items'] ?? []);
        // Le détail des articles n'est gardé que s'il fait bien le montant des articles
        $items = $lines->isNotEmpty() && (int) $lines->sum(fn ($l) => $l['quantity'] * $l['unit_price']) === $amount
            ? $lines->map(fn ($l) => ['title' => mb_substr($l['label'], 0, 255), 'quantity' => $l['quantity'], 'unit_price' => $l['unit_price']])->all()
            : [['title' => mb_substr(($remote->content['description'] ?? '') ?: 'Colis', 0, 255), 'quantity' => 1, 'unit_price' => $amount]];

        $order = $this->orders->create($store, [
            'adopted' => true,
            'source' => OrderSource::Carrier->value,
            'customer_phone' => $phone,
            'customer_name' => $remote->editable['recipient_name'] ?? null,
            'delivery_method' => 'delivery',
            'shipping_phone2' => PhoneNumber::normalize((string) ($remote->editable['recipient_phone2'] ?? '')),
            'shipping_place_id' => $place?->id,
            'shipping_address' => $remote->editable['delivery_address'] ?? null,
            'shipping_landmark' => $remote->editable['delivery_landmark'] ?? null,
            'scheduled_date' => $remote->scheduledDate,
            'internal_note' => 'Course '.$remote->trackingCode.' créée chez '.$connection->name,
            'external_reference' => $remote->merchantReference !== null ? mb_substr($remote->merchantReference, 0, 100) : null,
            // Livraison payée par le client : le livreur encaisse les articles et son tarif
            'shipping_fee' => $recipientPays ? (int) ($remote->fee ?? 0) : 0,
            'confirmed' => true,
            'items' => $items,
        ], null, 'carrier');

        $created = isset($remote->content['created_at']) ? Carbon::parse($remote->content['created_at']) : null;
        $order->forceFill(array_filter([
            // Lieu inconnu de la boutique : au moins le nom de la zone de l'entreprise
            'shipping_place_label' => $place === null ? ($remote->content['zone_name'] ?? null) : null,
            // Créée chez l'entreprise avant d'arriver ici (course en cours reprise, webhook en retard)
            'created_at' => $created?->lt($order->created_at) ? $created : null,
        ], fn ($v) => $v !== null))->save();

        return $order;
    }

    /**
     * Lieu de la boutique pour la zone de l'entreprise : celui qui porte son code (liste commune), sinon celui qui lui
     * correspond et porte son nom, sinon le plus large de ceux qui lui correspondent (la commune avant ses quartiers).
     */
    private function place(CarrierConnection $connection, RemoteShipment $remote): ?Place
    {
        $zone = isset($remote->editable['delivery_zone_id'])
            ? CarrierZone::where('connection_id', $connection->id)->where('remote_id', (string) $remote->editable['delivery_zone_id'])->first()
            : null;
        if ($zone === null) {
            return null;
        }

        $places = $this->places->forStore($connection->store);
        if ($zone->place_code !== null && ($byCode = $places->firstWhere('code', $zone->place_code))) {
            return $byCode;
        }

        $mapped = $places->whereIn('id', CarrierZoneMapping::where('connection_id', $connection->id)->where('carrier_zone_id', $zone->id)->pluck('place_id'));
        $name = PlaceMatcher::normalize($zone->name);

        return $mapped->first(fn (Place $p) => PlaceMatcher::normalize($p->name) === $name)
            ?? $mapped->sortBy(fn (Place $p) => $mapped->contains('id', $p->parent_id) ? 1 : 0)->first();
    }
}
