<?php

namespace App\Services\Shipping\Drivers;

use App\Models\CarrierConnection;
use App\Models\Shipment;
use App\Services\Shipping\CarrierAvailability;
use App\Services\Shipping\CarrierException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

/**
 * Entreprise de livraison qui utilise Delivery App : API publique /api/public/v1 avec la clé du marchand.
 */
class DeliveryAppDriver implements CarrierDriver
{
    public const CLIENT_APP = 'jibiat-marchand';

    /** Portées demandées à la clé du marchand */
    public const SCOPES = ['orders:read', 'orders:write', 'webhooks:write', 'payouts:read', 'payouts:write', 'stock:read', 'stock:write'];

    public function account(CarrierConnection $connection): array
    {
        return $this->send($connection, fn (PendingRequest $http) => $http->get('me'))->json('data');
    }

    public function zones(CarrierConnection $connection): array
    {
        $zones = $this->send($connection, fn (PendingRequest $http) => $http->get('zones'))->json('data') ?? [];
        $names = collect($zones)->pluck('name', 'id');

        return array_map(fn (array $z) => [
            'remote_id' => (string) $z['id'],
            'name' => (string) $z['name'],
            'parent_name' => $z['parent_id'] ? ($names[$z['parent_id']] ?? null) : null,
            // Code du lieu de la liste commune (Jibiat 1.7), null pour une zone propre à l'entreprise
            'place_code' => $z['place'] ?? null,
            'is_shipping' => (bool) ($z['is_shipping'] ?? false),
            'is_active' => (bool) ($z['is_active'] ?? true),
        ], $zones);
    }

    public function hubs(CarrierConnection $connection): array
    {
        return array_map(fn (array $h) => ['remote_id' => (string) $h['id'], 'name' => (string) $h['name']],
            $this->send($connection, fn (PendingRequest $http) => $http->get('hubs'))->json('data') ?? []);
    }

    public function products(CarrierConnection $connection): array
    {
        $products = [];
        for ($page = 1; $page <= 50; $page++) {
            $response = $this->send($connection, fn (PendingRequest $http) => $http->get('products', ['per_page' => 200, 'page' => $page]));
            foreach ($response->json('data') ?? [] as $p) {
                $hubs = [];
                foreach ($p['levels'] ?? [] as $level) {
                    if (($level['hub_id'] ?? null) !== null) {
                        $key = (string) $level['hub_id'];
                        $hubs[$key] = [
                            'on_hand' => ($hubs[$key]['on_hand'] ?? 0) + (int) $level['on_hand'],
                            'available' => ($hubs[$key]['available'] ?? 0) + (int) $level['available'],
                        ];
                    }
                }
                $products[] = ['remote_id' => (string) $p['id'], 'sku' => $p['sku'] ?? null, 'name' => (string) $p['name'], 'hubs' => $hubs, 'is_low' => (bool) ($p['is_low'] ?? false)];
            }
            if ($page >= (int) $response->json('meta.last_page', 1)) {
                break;
            }
        }

        return $products;
    }

    /**
     * Statistiques du marchand chez l'entreprise (contrat 1.21) : point de la période et qualité des livraisons.
     * Entreprise plus ancienne, sans la qualité (404) : « deliveries » est null.
     *
     * @return array{summary: array<string, mixed>, deliveries: array<string, mixed>|null}
     */
    public function reports(CarrierConnection $connection, string $from, string $to): array
    {
        $period = ['from' => $from, 'to' => $to];
        $summary = $this->send($connection, fn (PendingRequest $http) => $http->get('reports/summary', $period));
        $deliveries = $this->send($connection, fn (PendingRequest $http) => $http->get('reports/deliveries', $period), allowMissing: true);

        return [
            'summary' => (array) $summary->json('data'),
            'deliveries' => $deliveries->status() === 404 ? null : (array) $deliveries->json('data'),
        ];
    }

    /**
     * Produit déclaré chez l'entreprise (contrat 1.20) : créé sans stock, elle enregistre le dépôt à la réception.
     *
     * @param  array{name: string, sku: string, price?: ?int, weight_kg?: ?float}  $data
     * @return array<string, mixed>
     */
    public function declareProduct(CarrierConnection $connection, array $data): array
    {
        return (array) $this->send($connection, fn (PendingRequest $http) => $http->post('products', array_filter($data, fn ($v) => $v !== null)))->json('data');
    }

    /**
     * Arrivages annoncés à l'entreprise (contrat 1.27). Entreprise plus ancienne (404) : null.
     *
     * @return list<array<string, mixed>>|null
     */
    public function arrivals(CarrierConnection $connection): ?array
    {
        $response = $this->send($connection, fn (PendingRequest $http) => $http->get('stock/arrivals', ['per_page' => 30]), allowMissing: true);

        return $response->status() === 404 ? null : array_values((array) $response->json('data', []));
    }

    /**
     * Annonce un dépôt (contrat 1.27) : jour, produits déclarés chez l'entreprise et quantités.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function announceArrival(CarrierConnection $connection, array $data): array
    {
        $response = $this->send($connection, fn (PendingRequest $http) => $http->post('stock/arrivals', array_filter($data, fn ($v) => $v !== null)), allowMissing: true);
        if ($response->status() === 404) {
            throw new CarrierException($connection->name.' ne reçoit pas encore les annonces de dépôt : prévenez-la directement.');
        }

        return (array) $response->json('data');
    }

    /**
     * @return array<string, mixed>
     */
    /**
     * Dépôt encore attendu modifié (contrat 1.27, stock-arrival-update) : jour, note, articles.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function updateArrival(CarrierConnection $connection, string $remoteId, array $data): array
    {
        return (array) $this->send($connection, fn (PendingRequest $http) => $http->patch('stock/arrivals/'.rawurlencode($remoteId), $data))->json('data');
    }

    public function cancelArrival(CarrierConnection $connection, string $remoteId): array
    {
        return (array) $this->send($connection, fn (PendingRequest $http) => $http->post('stock/arrivals/'.rawurlencode($remoteId).'/cancel'))->json('data');
    }

    /**
     * Derniers mouvements du stock chez l'entreprise (contrat 1.20). Entreprise plus ancienne (404) : null.
     *
     * @return list<array<string, mixed>>|null
     */
    public function stockMovements(CarrierConnection $connection, int $limit = 50, array $filters = []): ?array
    {
        $response = $this->send($connection, fn (PendingRequest $http) => $http->get('stock/movements', ['per_page' => $limit] + $filters), allowMissing: true);

        return $response->status() === 404 ? null : array_values((array) $response->json('data', []));
    }

    /**
     * Réglages du marchand chez l'entreprise (contrat 1.22) : lieu de ramassage par défaut et rythme du point.
     * Entreprise plus ancienne (404) : la partie manquante est null.
     *
     * @return array{pickup: array<string, mixed>|null, schedule: array<string, mixed>|null}
     */
    public function companySettings(CarrierConnection $connection): array
    {
        $pickup = $this->send($connection, fn (PendingRequest $http) => $http->get('pickup-location'), allowMissing: true);
        $schedule = $this->send($connection, fn (PendingRequest $http) => $http->get('report-schedule'), allowMissing: true);

        return [
            'pickup' => $pickup->status() === 404 ? null : (array) $pickup->json('data'),
            'schedule' => $schedule->status() === 404 ? null : (array) $schedule->json('data'),
        ];
    }

    /**
     * Lieu de ramassage par défaut chez l'entreprise. La zone ne change que si « zone_id » reprend la zone détectée.
     *
     * @param  array{address?: ?string, landmark?: ?string, lat?: ?float, lng?: ?float, accuracy?: ?int, zone_id?: ?int}  $data
     * @return array<string, mixed>
     */
    public function savePickupLocation(CarrierConnection $connection, array $data): array
    {
        return (array) $this->send($connection, fn (PendingRequest $http) => $http->put('pickup-location', array_filter($data, fn ($v) => $v !== null)))->json('data');
    }

    /**
     * Rythme du point envoyé par l'entreprise (quotidien, hebdomadaire) et numéro WhatsApp qui le reçoit.
     *
     * @param  array{phone?: ?string, reports?: array<string, array<string, mixed>>}  $data
     * @return array<string, mixed>
     */
    public function saveReportSchedule(CarrierConnection $connection, array $data): array
    {
        return (array) $this->send($connection, fn (PendingRequest $http) => $http->put('report-schedule', array_filter($data, fn ($v) => $v !== null)))->json('data');
    }

    /**
     * Étiquettes de plusieurs courses sur une seule page de l'entreprise (contrat 1.22, 100 codes au plus).
     * Entreprise plus ancienne (404) : null.
     *
     * @param  list<string>  $trackingCodes
     * @return array{url: ?string, count: int, missing: list<string>}|null
     */
    public function labelBatch(CarrierConnection $connection, array $trackingCodes): ?array
    {
        $response = $this->send($connection, fn (PendingRequest $http) => $http->post('labels', ['tracking_codes' => array_values($trackingCodes)]), allowMissing: true);
        if ($response->status() === 404) {
            return null;
        }

        return [
            'url' => Shipment::webUrl($response->json('data.url')),
            'count' => (int) $response->json('data.count', 0),
            'missing' => array_values((array) $response->json('data.missing', [])),
        ];
    }

    public function quote(CarrierConnection $connection, array $draft): ?int
    {
        return $this->quoteWithAvailability($connection, $draft)['total'];
    }

    /**
     * Devis et, depuis le contrat 1.26, disponibilité en direct des livreurs pour ce trajet (null quand l'entreprise
     * ne la partage pas ou qu'elle est d'une version plus ancienne).
     *
     * @param  array<string, mixed>  $draft
     * @return array{total: ?int, availability: ?array<string, mixed>}
     */
    public function quoteWithAvailability(CarrierConnection $connection, array $draft): array
    {
        $response = $this->send($connection, fn (PendingRequest $http) => $http->post('quotes', array_filter([
            'delivery_zone_id' => (int) $draft['zone_id'],
            'pickup_zone_id' => isset($draft['pickup_zone_id']) ? (int) $draft['pickup_zone_id'] : null,
            // Point de départ (contrat 1.24) : prix du vrai trajet, refus si l'entreprise ne ramasse pas là
            'pickup_place' => $draft['pickup_place'] ?? null,
            'is_fragile' => $draft['is_fragile'] ?? false,
            'weight_kg' => $draft['weight_kg'] ?? null,
        ], fn ($v) => $v !== null)));

        return [
            'total' => $response->json('data.total'),
            'availability' => CarrierAvailability::fromDeliveryApp($response->json('data.availability')),
        ];
    }

    /**
     * Disponibilité en direct (contrat 1.26) depuis un point de départ (par défaut le lieu de ramassage habituel de la
     * boutique chez l'entreprise), vers un quartier de livraison quand il est donné (codes de la liste commune).
     * null : elle ne la partage pas, ou sa version ne la connaît pas encore.
     *
     * @return array<string, mixed>|null
     */
    public function availability(CarrierConnection $connection, ?string $pickupPlace = null, ?string $deliveryPlace = null): ?array
    {
        $query = array_filter(['pickup_place' => $pickupPlace, 'delivery_place' => $deliveryPlace]);
        $response = $this->send($connection, fn (PendingRequest $http) => $http->get('availability', $query), allowMissing: true);

        return $response->status() === 404 ? null : CarrierAvailability::fromDeliveryApp($response->json('data'));
    }

    /**
     * Prix de la boutique depuis un point de départ (contrat 1.24, schéma « tariffs ») ; sans lui, depuis son lieu de
     * ramassage habituel chez l'entreprise.
     *
     * @return array<string, mixed>|null
     */
    public function tariffs(CarrierConnection $connection, ?string $pickupPlace): ?array
    {
        $response = $this->send($connection, fn (PendingRequest $http) => $http->get('tariffs', array_filter(['pickup_place' => $pickupPlace])), allowMissing: true);

        // Entreprise pas encore à jour (avant 1.24) : pas de liste
        return $response->status() === 404 ? null : $response->json('data');
    }

    /** Essais de la création avec la même clé quand la réponse ne dit pas si la course est créée */
    public const CREATE_ATTEMPTS = 3;

    public function create(CarrierConnection $connection, Shipment $shipment, array $payload): RemoteShipment
    {
        // Même clé d'idempotence et même contenu à chaque essai : Jibiat renvoie la course déjà créée, jamais une
        // deuxième (une clé reprise avec un autre contenu serait refusée)
        for ($attempt = 1; ; $attempt++) {
            try {
                $response = $this->send($connection, fn (PendingRequest $http) => $http
                    ->withHeaders(['Idempotency-Key' => $shipment->idempotency_key])
                    ->post('orders', $payload));

                return RemoteShipment::fromDeliveryApp($response->json('data'));
            } catch (CarrierException $e) {
                if (! $e->uncertain || $attempt >= self::CREATE_ATTEMPTS) {
                    throw $e;
                }
                Sleep::sleep(2 * $attempt);
            }
        }
    }

    /**
     * Course créée pour cette référence (la plus récente), ou null : retrouve une course dont la création n'a pas eu
     * de réponse.
     */
    public function findByReference(CarrierConnection $connection, string $reference): ?RemoteShipment
    {
        $order = $this->send($connection, fn (PendingRequest $http) => $http->get('orders', ['merchant_reference' => $reference, 'per_page' => 5]))
            ->json('data.0');

        return is_array($order) && isset($order['tracking_code']) ? RemoteShipment::fromDeliveryApp($order) : null;
    }

    public function cancel(CarrierConnection $connection, Shipment $shipment, ?string $reason, ?string $reasonCode = null): RemoteShipment
    {
        // Contrat 1.9 : motif de la liste (reason_code) et précision ; un texte seul vaut « Autre » chez l'entreprise
        $response = $this->send($connection, fn (PendingRequest $http) => $http
            ->post('orders/'.rawurlencode($shipment->carrier_tracking_code).'/cancel', array_filter(['reason_code' => $reasonCode, 'reason' => $reason], fn ($v) => $v !== null)));

        return RemoteShipment::fromDeliveryApp($response->json('data'));
    }

    /**
     * Modification de la course par le marchand (règles de l'entreprise : tout avant le ramassage, la livraison ensuite).
     *
     * @param  array<string, mixed>  $fields
     */
    public function update(CarrierConnection $connection, Shipment $shipment, array $fields): RemoteShipment
    {
        $response = $this->send($connection, fn (PendingRequest $http) => $http->patch($this->orderPath($shipment), $fields));

        return RemoteShipment::fromDeliveryApp($response->json('data'));
    }

    /**
     * Aperçu d'une modification chez l'entreprise, sans rien enregistrer (contrat 1.18) : changements, tarif et montant
     * à encaisser avant et après, validation nécessaire. Une entreprise plus ancienne répond 404 : null.
     *
     * @param  array<string, mixed>  $fields
     * @return array{changes: list<array<string, mixed>>, fees: array{from: int, to: int}, cod: array{from: int, to: int}, needs_approval: bool}|null
     */
    public function previewUpdate(CarrierConnection $connection, Shipment $shipment, array $fields): ?array
    {
        $response = $this->send($connection, fn (PendingRequest $http) => $http->post($this->orderPath($shipment).'/edit-preview', $fields), allowMissing: true);
        $data = $response->json('data');

        return $response->status() === 404 || ! is_array($data) || ! isset($data['fees'], $data['cod']) ? null : $data;
    }

    /**
     * Suite d'une livraison échouée : « redeliver » à une date, ou « return ».
     */
    public function decide(CarrierConnection $connection, Shipment $shipment, string $decision, ?string $date, ?string $note): RemoteShipment
    {
        $response = $this->send($connection, fn (PendingRequest $http) => $http->post($this->orderPath($shipment).'/decision', array_filter([
            'decision' => $decision, 'date' => $date, 'note' => $note,
        ], fn ($v) => $v !== null && $v !== '')));

        return RemoteShipment::fromDeliveryApp($response->json('data'));
    }

    /** Contrat 1.10 : nouvelle date d'un colis pas ramassé à sa date */
    public function reschedule(CarrierConnection $connection, Shipment $shipment, string $date): RemoteShipment
    {
        $response = $this->send($connection, fn (PendingRequest $http) => $http->post($this->orderPath($shipment).'/reschedule', ['date' => $date]));

        return RemoteShipment::fromDeliveryApp($response->json('data'));
    }

    public function requestReturn(CarrierConnection $connection, Shipment $shipment, ?string $note): RemoteShipment
    {
        $response = $this->send($connection, fn (PendingRequest $http) => $http->post($this->orderPath($shipment).'/return-request', array_filter(['note' => $note])));

        return RemoteShipment::fromDeliveryApp($response->json('data'));
    }

    /**
     * Note du livreur par la boutique (contrat 1.3).
     *
     * @param  list<string>  $tags
     */
    public function rate(CarrierConnection $connection, Shipment $shipment, int $score, array $tags, ?string $comment): RemoteShipment
    {
        $response = $this->send($connection, fn (PendingRequest $http) => $http->post($this->orderPath($shipment).'/rating', array_filter([
            'score' => $score, 'tags' => $tags, 'comment' => $comment,
        ], fn ($v) => $v !== null && $v !== '' && $v !== [])));

        return RemoteShipment::fromDeliveryApp($response->json('data'));
    }

    public function note(CarrierConnection $connection, Shipment $shipment, string $note): void
    {
        $this->send($connection, fn (PendingRequest $http) => $http->post($this->orderPath($shipment).'/notes', ['note' => $note]));
    }

    private function orderPath(Shipment $shipment): string
    {
        return 'orders/'.rawurlencode((string) $shipment->carrier_tracking_code);
    }

    public function fetch(CarrierConnection $connection, Shipment $shipment): RemoteShipment
    {
        $response = $this->send($connection, fn (PendingRequest $http) => $http->get('orders/'.rawurlencode($shipment->carrier_tracking_code)));

        return RemoteShipment::fromDeliveryApp($response->json('data'));
    }

    public function changedSince(CarrierConnection $connection, \DateTimeInterface $since): array
    {
        $changed = [];
        for ($page = 1; $page <= 20; $page++) {
            $response = $this->send($connection, fn (PendingRequest $http) => $http->get('orders', [
                'updated_since' => $since->format(DATE_ATOM), 'per_page' => 100, 'page' => $page,
            ]));
            foreach ($response->json('data') ?? [] as $order) {
                $changed[] = RemoteShipment::fromDeliveryApp($order);
            }
            if ($page >= (int) $response->json('meta.last_page', 1)) {
                break;
            }
        }

        return $changed;
    }

    public function registerWebhook(CarrierConnection $connection, string $url, array $events): array
    {
        $response = $this->send($connection, fn (PendingRequest $http) => $http->post('webhooks', [
            'url' => $url,
            'events' => $events,
            'description' => 'Jibiat Marchand',
        ]));

        return ['id' => (string) $response->json('data.id'), 'secret' => (string) $response->json('secret')];
    }

    public function removeWebhook(CarrierConnection $connection): void
    {
        if ($connection->remote_webhook_id === null) {
            return;
        }

        $this->send($connection, fn (PendingRequest $http) => $http->delete('webhooks/'.rawurlencode($connection->remote_webhook_id)), allowMissing: true);
    }

    /**
     * Remises des retours que le marchand peut confirmer (contrat 1.14). Une entreprise plus ancienne, sans cette
     * adresse, répond 404 : aucune remise.
     *
     * @return list<array<string, mixed>>
     */
    public function returnHandovers(CarrierConnection $connection): array
    {
        $response = $this->send($connection, fn (PendingRequest $http) => $http->get('return-handovers'), allowMissing: true);

        return $response->status() === 404 ? [] : (array) $response->json('data', []);
    }

    /**
     * Colis en retour chez l'entreprise, pas encore rendus, qui contiennent ces articles (contrat 1.19) : l'un d'eux
     * peut partir avec une nouvelle course (reuse_tracking_code). Entreprise plus ancienne (404) : aucun.
     *
     * @param  list<string>  $labels
     * @return list<array<string, mixed>>
     */
    public function returningParcels(CarrierConnection $connection, array $labels): array
    {
        $query = ['items' => array_map(fn (string $label) => ['label' => $label], array_values($labels))];
        $response = $this->send($connection, fn (PendingRequest $http) => $http->get('returning-parcels', $query), allowMissing: true);

        return $response->status() === 404 ? [] : array_values((array) $response->json('data', []));
    }

    /**
     * « Tout reçu » (confirm) ou « Il en manque » (dispute).
     *
     * @return array<string, mixed>
     */
    public function answerReturnHandover(CarrierConnection $connection, string $reference, bool $allReceived): array
    {
        $action = $allReceived ? 'confirm' : 'dispute';

        return (array) $this->send($connection, fn (PendingRequest $http) => $http->post('return-handovers/'.rawurlencode($reference).'/'.$action))->json('data');
    }

    /**
     * Ce que l'entreprise doit au marchand d'après son propre relevé (contrat 1.16) : solde, mouvements pas encore
     * reversés et moyens de paiement. Une entreprise plus ancienne, sans ces adresses, répond 404 : null.
     *
     * @return array{balance: array<string, mixed>, entries: list<array<string, mixed>>, methods: list<array<string, mixed>>, max: int}|null
     */
    public function money(CarrierConnection $connection): ?array
    {
        $balance = $this->send($connection, fn (PendingRequest $http) => $http->get('balance'), allowMissing: true);
        if ($balance->status() === 404) {
            return null;
        }
        $entries = $this->send($connection, fn (PendingRequest $http) => $http->get('balance/entries', ['unpaid' => 1, 'per_page' => 100]), allowMissing: true);
        $methods = $this->send($connection, fn (PendingRequest $http) => $http->get('payment-methods'), allowMissing: true);

        return [
            'balance' => (array) $balance->json('data'),
            'entries' => array_values((array) $entries->json('data', [])),
            'methods' => array_values((array) $methods->json('data', [])),
            'max' => (int) $methods->json('meta.max', 6),
        ];
    }

    /**
     * Ajoute (sans identifiant) ou modifie un moyen de paiement chez l'entreprise.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function savePaymentMethod(CarrierConnection $connection, ?int $id, array $data): array
    {
        return (array) $this->send($connection, fn (PendingRequest $http) => $id === null
            ? $http->post('payment-methods', $data)
            : $http->patch("payment-methods/{$id}", $data))->json('data');
    }

    /**
     * @return array<string, mixed>
     */
    public function preferPaymentMethod(CarrierConnection $connection, int $id): array
    {
        return (array) $this->send($connection, fn (PendingRequest $http) => $http->post("payment-methods/{$id}/preferred"))->json('data');
    }

    public function removePaymentMethod(CarrierConnection $connection, int $id): void
    {
        $this->send($connection, fn (PendingRequest $http) => $http->delete("payment-methods/{$id}"));
    }

    public function paidPayouts(CarrierConnection $connection, ?\DateTimeInterface $since = null): array
    {
        $references = [];
        for ($page = 1; $page <= 10; $page++) {
            $response = $this->send($connection, fn (PendingRequest $http) => $http->get('payouts', array_filter([
                'status' => 'paid', 'paid_since' => $since?->format(DATE_ATOM), 'per_page' => 100, 'page' => $page,
            ])), allowMissing: true);
            $data = $response->json('data');
            foreach (is_array($data) ? $data : [] as $payout) {
                if (! empty($payout['reference'])) {
                    $references[] = (string) $payout['reference'];
                }
            }
            if ($page >= (int) $response->json('meta.last_page', 1)) {
                break;
            }
        }

        return $references;
    }

    /**
     * Journée de livraison chez le transporteur : premier jour où une nouvelle course peut être livrée, et pourquoi
     * (heure limite passée, jour fermé).
     *
     * @return array{earliest_delivery_date: ?string, closed: bool, message: ?string}|null
     */
    public function deliveryDay(CarrierConnection $connection): ?array
    {
        $data = $this->send($connection, fn (PendingRequest $http) => $http->get('delivery-day'), allowMissing: true)->json('data');
        if (! is_array($data) || ! isset($data['earliest_delivery_date'])) {
            return null; // version de Delivery App sans journée de livraison
        }

        return ['earliest_delivery_date' => (string) $data['earliest_delivery_date'], 'closed' => (bool) ($data['closed'] ?? false), 'message' => $data['message'] ?? null];
    }

    public function payout(CarrierConnection $connection, string $reference): array
    {
        $data = $this->send($connection, fn (PendingRequest $http) => $http->get('payouts/'.rawurlencode($reference)))->json('data');

        // Une ligne par course : encaissements (positifs) et frais retenus (négatifs)
        $lines = collect($data['entries'] ?? [])->filter(fn ($e) => isset($e['order']['tracking_code']))
            ->groupBy(fn ($e) => $e['order']['tracking_code'])
            ->map(fn ($entries, $code) => [
                'tracking_code' => (string) $code,
                'collected' => (int) $entries->where('amount', '>', 0)->sum('amount'),
                'fees' => (int) -$entries->where('amount', '<', 0)->sum('amount'),
            ])->values()->all();

        return [
            'remote_id' => (string) $data['reference'],
            'amount' => (int) $data['net_amount'],
            'total_collected' => (int) ($data['total_collected'] ?? 0),
            'total_fees' => (int) ($data['total_fees'] ?? 0),
            'method' => $data['method'] ?? null,
            'transaction_ref' => $data['transaction_ref'] ?? null,
            'paid_at' => $data['paid_at'] ?? null,
            'lines' => $lines,
            'raw' => $data,
        ];
    }

    /**
     * @param  callable(PendingRequest): Response  $call
     */
    private function send(CarrierConnection $connection, callable $call, bool $allowMissing = false): Response
    {
        $http = Http::baseUrl(rtrim((string) $connection->base_url, '/').'/')
            ->withToken((string) $connection->api_key)
            ->acceptJson()
            ->asJson()
            ->withHeaders(['X-Client-App' => self::CLIENT_APP])
            ->timeout(15)
            ->connectTimeout(5)
            ->withoutRedirecting();

        try {
            $response = $call($http);
        } catch (ConnectionException) {
            throw CarrierException::unreachable($connection->name);
        }

        if ($response->successful() || ($allowMissing && $response->status() === 404)) {
            return $response;
        }

        // Erreur du serveur ou requête identique encore en cours : on ne sait pas si l'action est faite
        if ($response->serverError() || $response->status() === 409) {
            throw CarrierException::uncertain($response->status() === 409
                ? $connection->name.' traite encore cette demande. Réessayez dans un instant.'
                : CarrierException::unreachable($connection->name)->getMessage());
        }

        $message = match ($response->status()) {
            401 => 'Clé API refusée par '.$connection->name.' : vérifiez-la ou créez-en une nouvelle.',
            403 => $response->json('message') ?? 'Accès refusé par '.$connection->name.'.',
            404 => 'Introuvable chez '.$connection->name.'.',
            422 => $this->firstError($response) ?? 'Demande refusée par '.$connection->name.'.',
            429 => $connection->name.' reçoit trop de demandes : réessayez dans une minute.',
            default => $response->serverError() ? CarrierException::unreachable($connection->name)->getMessage() : ($response->json('message') ?? 'Erreur '.$response->status()),
        };

        $exception = new CarrierException($message);
        if ($response->status() === 422 && is_array($response->json('errors'))) {
            $exception->refusedField = (string) array_key_first($response->json('errors'));
        }

        throw $exception;
    }

    private function firstError(Response $response): ?string
    {
        $errors = $response->json('errors');
        $first = is_array($errors) ? collect($errors)->flatten()->first() : null;

        return is_string($first) ? $first : $response->json('message');
    }
}
