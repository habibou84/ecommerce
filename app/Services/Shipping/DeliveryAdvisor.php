<?php

namespace App\Services\Shipping;

use App\Enums\OrderStatus;
use App\Enums\Permission;
use App\Enums\StockLocationType;
use App\Models\CarrierConnection;
use App\Models\Courier;
use App\Models\CourierAssignment;
use App\Models\Order;
use App\Models\Shipment;
use App\Models\ShippingRule;
use App\Models\StockLevel;
use App\Models\StockLocation;
use App\Notifications\OrderAlertNotice;
use App\Services\Accounts\TeamNotifier;
use App\Services\Orders\OrderDesk;
use App\Services\WhatsApp\CustomerMessenger;
use Illuminate\Support\Collection;
use Throwable;

/**
 * Comparateur des façons de livrer une commande (mes livreurs, transporteurs connectés) avec leur historique,
 * et règles d'affectation : la première règle qui correspond désigne qui livre ; en mode automatique,
 * l'expédition est créée dès la confirmation.
 */
class DeliveryAdvisor
{
    /** Historique pris en compte pour les taux de réussite et délais */
    public const HISTORY_DAYS = 90;

    /** En dessous, l'historique de la zone est jugé trop maigre : on prend celui de toutes les zones */
    private const MIN_ZONE_SAMPLE = 3;

    /** Livreur choisi automatiquement : personne de libre pour livrer */
    public const NOBODY = 'aucun livreur ni entreprise de livraison libre pour ce lieu';

    /** Envoi à l'entreprise qui a le stock : aucun entrepôt n'a tous les articles (on ne coupe pas une commande) */
    public const NO_STOCK = 'stock insuffisant : aucun entrepôt n\'a tous les articles de la commande';

    /** Qui livre quand aucun cas particulier ne correspond */
    public const DEFAULTS = ['own_courier', 'stock_holder', 'cheapest'];

    public function __construct(private readonly ShipmentDesk $shipments, private readonly OrderDesk $orders) {}

    /**
     * @return array{couriers: list<array<string, mixed>>, carriers: list<array<string, mixed>>}
     */
    public function options(Order $order): array
    {
        $order->loadMissing(['items.product', 'place.parent', 'store']);
        $zoneId = $order->delivery_zone_id;

        // Livreurs qui ont déjà refusé cette commande : on ne la leur propose plus
        $declined = CourierAssignment::forStore($order->store_id)->where('status', 'declined')
            ->whereIn('shipment_id', Shipment::forStore($order->store_id)->where('order_id', $order->id)->select('id'))->pluck('courier_id')->all();

        $couriers = Courier::forStore($order->store_id)->whereIn('status', ['active', 'invited'])->with(['places:id', 'payRule'])
            ->withCount(['shipments as active_missions' => fn ($q) => $q->whereIn('status', ['awaiting_pickup', 'in_transit', 'out_for_delivery'])])
            ->withMax('assignments as last_assigned_at', 'assigned_at')
            ->get()
            ->map(fn (Courier $c) => [
                'id' => $c->id,
                'name' => $c->name,
                'is_available' => $c->is_available,
                'last_assigned_at' => $c->last_assigned_at,
                // Créé mais pas encore connecté : proposé à la main, jamais choisi par les règles automatiques
                'connected' => $c->status === 'active',
                'active_missions' => $c->active_missions,
                'covers_zone' => $c->coversPlace($order->place),
                'all_zones' => $c->places->isEmpty(),
                'declined' => in_array($c->id, $declined, true),
                'cost' => $c->payRule?->amountFor($zoneId, false, (int) $order->shipping_fee),
                'stats' => $this->stats($order->store_id, 'courier_id', $c->id, $zoneId),
            ])
            // Parmi ceux qui couvrent le lieu et sont disponibles : « chacun son tour » (celui qui a reçu une course il y a
            // le plus longtemps), sinon celui du quartier avant celui qui livre partout, puis le moins occupé
            ->sortBy(fn ($c) => $order->store->courier_dispatch === 'round_robin'
                ? [$c['covers_zone'] ? 0 : 1, $c['is_available'] ? 0 : 1, (string) $c['last_assigned_at']]
                : [$c['covers_zone'] ? 0 : 1, $c['is_available'] ? 0 : 1, $c['all_zones'] ? 1 : 0, $c['active_missions']])->values()->all();

        $connections = CarrierConnection::forStore($order->store_id)->where('status', 'active')->get()->keyBy('id');
        $carriers = array_map(fn (array $q) => $q + [
            'cost' => $q['fee'],
            'stats' => $this->stats($order->store_id, 'carrier_connection_id', $q['connection_id'], $zoneId),
            'is_api' => $connections->get($q['connection_id'])?->isApi() ?? false,
        ], $this->shipments->quotes($order));

        return ['couriers' => $couriers, 'carriers' => $carriers];
    }

    /**
     * Qui devrait livrer, d'après les règles de la boutique (ou, sans règle qui corresponde, la suggestion par défaut).
     *
     * @param  array{couriers: list<array<string, mixed>>, carriers: list<array<string, mixed>>}|null  $options
     * @return array{type: string, id: int, name: string, reason: string, rule_id: ?int}|null
     */
    public function suggest(Order $order, ?array $options = null): ?array
    {
        if ($order->delivery_method === 'pickup') {
            return null;
        }
        $options ??= $this->options($order);

        foreach (ShippingRule::forStore($order->store_id)->where('is_active', true)->orderBy('priority')->orderBy('id')->get() as $rule) {
            if (! $this->matches($rule, $order)) {
                continue;
            }
            if ($rule->action === 'manual') {
                return null;
            }
            $choice = $this->pick($rule->action, $options, $rule->carrier_connection_id, $order);
            if ($choice !== null) {
                return $choice + ['reason' => 'Règle « '.$rule->name.' »', 'rule_id' => $rule->id];
            }
        }

        // Par défaut : un de mes livreurs du quartier, sinon le transporteur le moins cher ; ou l'entreprise qui garde le
        // stock (le stock chez moi : mes livreurs, puis le moins cher ; un entrepôt seulement : rien d'autre)
        $mine = fn () => $this->pick('own_courier', $options) ?? $this->pick('cheapest', $options);
        $choice = match ($order->store->dispatch_default) {
            'stock_holder' => $this->pick('stock_holder', $options, null, $order) ?? ($this->stockIsMine($order) ? $mine() : null),
            'cheapest' => $this->pick('cheapest', $options),
            default => $mine(),
        };

        return $choice ? $choice + ['reason' => 'Suggestion par défaut', 'rule_id' => null] : null;
    }

    /**
     * Dès la confirmation, ou quand le livreur est choisi sur une commande déjà confirmée : expédition confiée à qui a
     * été choisi, sinon (mode automatique) à qui désignent les règles. Un échec est noté au journal de la commande.
     */
    public function autoAssign(Order $order): ?Shipment
    {
        $order = $order->fresh(['store', 'items.product', 'shipments', 'plannedCourier', 'plannedCarrier']);
        if (! in_array($order->status, [OrderStatus::Confirmed, OrderStatus::Processing], true) || $order->delivery_method === 'pickup'
            || $order->shipments->contains(fn (Shipment $s) => ! $s->status->isFinal())) {
            return null;
        }

        // Compte en cours d'ouverture chez l'entreprise choisie : la commande l'attend, pas de règle automatique
        if ($order->planned_carrier_request_id !== null) {
            return null;
        }

        $suggestion = $this->planned($order);
        if ($suggestion === null && $order->store->assignment_mode === 'auto') {
            $suggestion = $this->suggest($order);
            // Personne ne convient (et aucun cas « je choisis moi-même ») : noté au journal, la commande attend
            if ($suggestion === null && ! $this->manualCase($order)) {
                $missing = $order->store->dispatch_default === 'stock_holder' && ! $this->stockIsMine($order) && ! $this->atHub($order);
                $this->orders->log($order, 'auto_assignment_failed', ['to' => 'personne', 'error' => $missing ? self::NO_STOCK : self::NOBODY], null, 'system');
                if ($missing) {
                    $this->stockMissing($order, self::NO_STOCK);
                }
            }
        }
        if ($suggestion === null) {
            return null;
        }

        try {
            // L'entrepôt d'une entreprise a tout : la commande y part, le stock réservé la suit
            if (! empty($suggestion['move'])) {
                $order = $this->orders->update($order, ['location_id' => $suggestion['origin_location_id']], null)
                    ->fresh(['store', 'items.product', 'shipments', 'location']);
            }
            $options = isset($suggestion['origin_location_id']) ? ['origin_location_id' => $suggestion['origin_location_id']] : [];
            $shipment = $suggestion['type'] === 'courier'
                ? $this->shipments->assignCourier($order, Courier::forStore($order->store_id)->findOrFail($suggestion['id']), ['note' => null], null)
                : $this->shipments->create($order, CarrierConnection::forStore($order->store_id)->findOrFail($suggestion['id']), $options, null);
        } catch (Throwable $e) {
            $error = mb_substr($e->getMessage(), 0, 200);
            $this->orders->log($order, 'auto_assignment_failed', ['to' => $suggestion['name'], 'error' => $error], null, 'system');
            // L'entreprise refuse la course faute de stock chez elle : l'équipe est prévenue (et le client, si voulu)
            if ($suggestion['type'] === 'carrier' && str_contains(mb_strtolower($error), 'stock')) {
                $this->stockMissing($order, $suggestion['name'].' : '.$error);
            }

            return null;
        }
        $this->orders->log($order->fresh(), 'auto_assigned', ['to' => $suggestion['name'], 'reason' => $suggestion['reason']], null, 'system');

        // Jour de livraison donné par l'entreprise (heure limite, jours de passage) : dit au client dans sa conversation
        if ($suggestion['type'] === 'carrier' && $order->store->announce_delivery_day) {
            rescue(fn () => app(CustomerMessenger::class)->deliveryDay($shipment->fresh(['order', 'connection'])), report: true);
        }

        return $shipment;
    }

    /**
     * Stock manquant à l'envoi automatique : l'équipe est prévenue, la commande reste « À faire livrer » ; le client
     * est prévenu du retard si la boutique l'a voulu.
     */
    private function stockMissing(Order $order, string $detail): void
    {
        rescue(fn () => app(TeamNotifier::class)->notify($order->store, Permission::OrdersManage->value, new OrderAlertNotice(
            $order->store_id, 'stock_missing', 'Stock manquant · '.$order->reference(), ucfirst($detail).'. La commande attend dans « À faire livrer ».', '/gestion/commandes/'.$order->id,
        )), report: true);
        if ($order->store->stock_delay_notice) {
            rescue(fn () => app(CustomerMessenger::class)->stockDelay($order), report: true);
        }
    }

    /**
     * Choix fait à la saisie de la commande (seulement à la première expédition : après un échec, on choisit à nouveau).
     *
     * @return array{type: string, id: int, name: string, reason: string, rule_id: null}|null
     */
    private function planned(Order $order): ?array
    {
        if ($order->shipments->isNotEmpty()) {
            return null;
        }
        if ($order->plannedCourier) {
            return ['type' => 'courier', 'id' => $order->plannedCourier->id, 'name' => $order->plannedCourier->name, 'reason' => 'Choisi à la saisie', 'rule_id' => null];
        }
        if ($order->plannedCarrier) {
            return ['type' => 'carrier', 'id' => $order->plannedCarrier->id, 'name' => $order->plannedCarrier->name, 'reason' => 'Choisi à la saisie', 'rule_id' => null];
        }

        return null;
    }

    /**
     * @param  array{couriers: list<array<string, mixed>>, carriers: list<array<string, mixed>>}  $options
     * @return array{type: string, id: int, name: string}|null
     */
    private function pick(string $action, array $options, ?int $connectionId = null, ?Order $order = null): ?array
    {
        $couriers = array_values(array_filter($options['couriers'], fn ($c) => $c['covers_zone'] && $c['is_available'] && ($c['connected'] ?? true) && ! ($c['declined'] ?? false)));
        // Transporteur utilisable : devis obtenu (ou transporteur sans API, prévenu par WhatsApp)
        $carriers = array_values(array_filter($options['carriers'], fn ($c) => $c['error'] === null && ($c['fee'] !== null || ! $c['is_api'])));
        $courier = fn ($c) => ['type' => 'courier', 'id' => $c['id'], 'name' => $c['name'], 'cost' => $c['cost'], 'hours' => $c['stats']['avg_hours']];
        $carrier = fn ($c) => ['type' => 'carrier', 'id' => $c['connection_id'], 'name' => $c['name'], 'cost' => $c['fee'], 'hours' => $c['stats']['avg_hours']];
        $all = [...array_map($courier, $couriers), ...array_map($carrier, $carriers)];

        $choice = match ($action) {
            'own_courier' => isset($couriers[0]) ? $courier($couriers[0]) : null,
            'carrier' => ($c = collect($carriers)->firstWhere('connection_id', $connectionId)) ? $carrier($c) : null,
            'cheapest' => collect($all)->filter(fn ($o) => $o['cost'] !== null)->sortBy('cost')->first() ?? ($all[0] ?? null),
            'fastest' => collect($all)->filter(fn ($o) => $o['hours'] !== null)->sortBy('hours')->first()
                ?? collect($all)->filter(fn ($o) => $o['cost'] !== null)->sortBy('cost')->first(),
            'stock_holder' => $order ? $this->stockHolder($order, $carriers) : null,
            default => null,
        };

        return $choice ? array_intersect_key($choice, array_flip(['type', 'id', 'name', 'origin_location_id', 'move'])) : null;
    }

    /**
     * L'entreprise de livraison qui garde le stock de la commande dans son entrepôt : celle du point de départ s'il est
     * chez elle, sinon la première dont l'entrepôt a tous les articles (une commande n'est jamais coupée en deux).
     * Rien quand le stock est chez moi.
     *
     * @param  list<array<string, mixed>>  $carriers  entreprises utilisables pour ce lieu
     * @return array{type: string, id: int, name: string, origin_location_id: int, move: bool}|null
     */
    private function stockHolder(Order $order, array $carriers): ?array
    {
        $order->loadMissing(['location', 'items']);
        $usable = collect($carriers)->keyBy('connection_id');
        $hold = fn (StockLocation $hub) => ($c = $usable->get($hub->carrier_connection_id))
            ? ['type' => 'carrier', 'id' => $c['connection_id'], 'name' => $c['name'], 'origin_location_id' => $hub->id, 'move' => $hub->id !== $order->location_id]
            : null;

        if ($this->atHub($order)) {
            return $hold($order->location);
        }
        if ($this->stockIsMine($order)) {
            return null;
        }
        foreach ($this->hubs($order->store_id) as $hub) {
            if ($this->covers($hub, $order, reservedHere: false) && ($choice = $hold($hub))) {
                return $choice;
            }
        }

        return null;
    }

    /** Le point de départ de la commande est l'entrepôt d'une entreprise de livraison */
    private function atHub(Order $order): bool
    {
        $order->loadMissing('location');

        return $order->location?->type === StockLocationType::CarrierHub && $order->location->carrier_connection_id !== null;
    }

    /**
     * Le stock de la commande est chez moi (boutique, entrepôt, domicile), au complet ; ou la boutique n'a confié de
     * stock à aucune entreprise.
     */
    private function stockIsMine(Order $order): bool
    {
        if ($this->atHub($order)) {
            return false;
        }

        return $this->hubs($order->store_id)->isEmpty() || $this->covers($order->location, $order, reservedHere: true);
    }

    /**
     * @return Collection<int, StockLocation>
     */
    private function hubs(int $storeId)
    {
        return StockLocation::forStore($storeId)->where('type', StockLocationType::CarrierHub->value)->where('is_active', true)
            ->whereNotNull('carrier_connection_id')->orderBy('priority')->orderBy('id')->get();
    }

    /**
     * Ce lieu a tous les articles de la commande (ceux dont le stock est suivi). À son point de départ, la commande y est déjà réservée : il suffit que
     * rien n'y manque.
     */
    private function covers(?StockLocation $location, Order $order, bool $reservedHere): bool
    {
        if ($location === null) {
            return false;
        }
        // Article dont le stock n'est pas suivi : il ne bloque rien
        $order->loadMissing('items.product');
        $needs = $order->items->filter(fn ($i) => $i->variant_id !== null && ($i->product?->track_inventory ?? true))->groupBy('variant_id')->map(fn ($items) => (int) $items->sum('quantity'));
        if ($needs->isEmpty()) {
            return true;
        }
        $levels = StockLevel::forStore($order->store_id)->where('location_id', $location->id)->whereIn('variant_id', $needs->keys())->get()->keyBy('variant_id');
        foreach ($needs as $variantId => $quantity) {
            $level = $levels->get($variantId);
            if ($level === null || $level->available() < ($reservedHere ? 0 : $quantity)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Un cas particulier « je choisis moi-même » correspond à la commande : pas d'envoi automatique, voulu.
     */
    private function manualCase(Order $order): bool
    {
        return ShippingRule::forStore($order->store_id)->where('is_active', true)->where('action', 'manual')->get()
            ->contains(fn (ShippingRule $rule) => $this->matches($rule, $order));
    }

    private function matches(ShippingRule $rule, Order $order): bool
    {
        $c = $rule->conditions ?? [];
        $fragile = $order->items->contains(fn ($i) => $i->product?->is_fragile);
        $weight = (int) $order->items->sum(fn ($i) => ($i->weight_g ?? 0) * $i->quantity);

        // Lieux : la commande va dans un des lieux du cas (Angré est dans Cocody, dans Abidjan)
        $order->loadMissing('place.parent');
        $inPlaces = empty($c['place_ids']) || ($order->place !== null && array_intersect($order->place->lineageIds(), array_map('intval', $c['place_ids'])) !== []);

        return $inPlaces
            && (! isset($c['is_fragile']) || $c['is_fragile'] === null || (bool) $c['is_fragile'] === $fragile)
            && (! isset($c['min_amount']) || $c['min_amount'] === null || $order->total >= $c['min_amount'])
            && (! isset($c['max_amount']) || $c['max_amount'] === null || $order->total <= $c['max_amount'])
            && (! isset($c['max_weight_g']) || $c['max_weight_g'] === null || $weight <= $c['max_weight_g']);
    }

    /**
     * Taux de réussite et délai moyen (demande → livraison) d'un livreur ou d'un transporteur, dans la zone si
     * l'historique y est suffisant.
     *
     * @return array{shipments: int, success_rate: ?float, avg_hours: ?float, scope: string}
     */
    public function stats(int $storeId, string $column, int $id, ?int $zoneId): array
    {
        $query = fn (?int $zone) => Shipment::forStore($storeId)->where("shipments.{$column}", $id)
            ->where('shipments.created_at', '>=', now()->subDays(self::HISTORY_DAYS))
            ->whereIn('shipments.status', ['delivered', 'returned', 'lost'])
            ->when($zone, fn ($q) => $q->join('orders', 'orders.id', '=', 'shipments.order_id')->where('orders.delivery_zone_id', $zone))
            ->selectRaw("COUNT(*) AS total, SUM(CASE WHEN shipments.status = 'delivered' THEN 1 ELSE 0 END) AS delivered")
            ->selectRaw("AVG(CASE WHEN shipments.status = 'delivered' THEN EXTRACT(EPOCH FROM (shipments.delivered_at - shipments.requested_at)) / 3600 END) AS hours")
            ->first();

        $scope = 'zone';
        $row = $zoneId ? $query($zoneId) : null;
        if ($row === null || (int) $row->total < self::MIN_ZONE_SAMPLE) {
            $row = $query(null);
            $scope = 'all';
        }
        $total = (int) $row->total;

        return [
            'shipments' => $total,
            'success_rate' => $total > 0 ? round((int) $row->delivered / $total * 100, 1) : null,
            'avg_hours' => $row->hours !== null ? round((float) $row->hours, 1) : null,
            'scope' => $scope,
        ];
    }
}
