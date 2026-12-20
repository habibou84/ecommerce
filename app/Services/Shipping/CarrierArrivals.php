<?php

namespace App\Services\Shipping;

use App\Enums\OrderStatus;
use App\Enums\Permission;
use App\Enums\ShipmentStatus;
use App\Enums\StockLocationType;
use App\Enums\StockMovementType;
use App\Exceptions\BusinessRuleException;
use App\Jobs\AutoAssignOrder;
use App\Models\CarrierArrival;
use App\Models\CarrierConnection;
use App\Models\CarrierProductMapping;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\ProductVariant;
use App\Models\StockLevel;
use App\Models\StockLocation;
use App\Models\User;
use App\Notifications\CarrierArrivalNotice;
use App\Services\Accounts\TeamNotifier;
use App\Services\Shipping\Drivers\DeliveryAppDriver;
use App\Services\Stock\StockKeeper;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Arrivages chez une entreprise de Jibiat (contrat 1.27) : la boutique annonce son dépôt (quantités proposées d'après
 * les ventes), l'entreprise le compte. À la réception, le stock de l'entrepôt suit le compte de l'entreprise (qui fait
 * foi), l'équipe voit l'écart et les commandes qui attendaient ce stock repartent toutes seules.
 */
class CarrierArrivals
{
    /** Ventes prises en compte pour proposer les quantités */
    public const SALES_DAYS = 14;

    public function __construct(
        private readonly CarrierConnections $connections,
        private readonly CarrierStock $stock,
        private readonly StockKeeper $keeper,
        private readonly TeamNotifier $team,
    ) {}

    /**
     * Arrivages de la boutique chez l'entreprise, relus chez elle quand elle répond.
     *
     * @return Collection<int, CarrierArrival>
     */
    public function list(CarrierConnection $connection): Collection
    {
        try {
            foreach ($this->driver($connection)->arrivals($connection) ?? [] as $remote) {
                $this->keep($connection, (array) $remote);
            }
        } catch (Throwable) {
            // Entreprise injoignable : la copie locale suffit pour l'affichage
        }

        return CarrierArrival::where('carrier_connection_id', $connection->id)->latest('expected_date')->latest('id')->limit(30)->get();
    }

    /**
     * Articles à déposer : ceux déjà chez l'entreprise et ceux vendus ces derniers jours. Quantité proposée : ventes
     * des 14 derniers jours et commandes qui attendent ce stock, moins ce qui reste à l'entrepôt.
     *
     * @return list<array{variant_id: int, label: string, sku: ?string, declared: bool, available: int, sold: int, waiting: int, proposed: int}>
     */
    public function suggestions(CarrierConnection $connection): array
    {
        // L'entrepôt où la boutique dépose (le premier : celui choisi)
        $hubs = $this->hubs($connection)->take(1)->pluck('id');
        $mapped = CarrierProductMapping::where('connection_id', $connection->id)->pluck('variant_id');
        $sold = OrderItem::query()->whereNotNull('variant_id')
            ->whereIn('order_id', Order::withoutGlobalScopes()->where('store_id', $connection->store_id)
                ->where('created_at', '>=', now()->subDays(self::SALES_DAYS))->where('status', '!=', OrderStatus::Cancelled->value)->select('id'))
            ->selectRaw('variant_id, sum(quantity) as qty')->groupBy('variant_id')->pluck('qty', 'variant_id');
        $waiting = $this->waitingOrders($connection->store_id)->flatMap->items->whereNotNull('variant_id')->groupBy('variant_id')->map(fn ($items) => (int) $items->sum('quantity'));
        $available = StockLevel::whereIn('location_id', $hubs)->get()->groupBy('variant_id')->map(fn ($levels) => (int) $levels->sum(fn ($l) => $l->available()));

        $ids = $mapped->merge($sold->keys())->merge($waiting->keys())->unique()->values();

        return ProductVariant::with(['product.images', 'image'])->whereIn('id', $ids)->get()
            ->filter(fn (ProductVariant $v) => $v->product?->track_inventory ?? true)
            ->map(function (ProductVariant $v) use ($mapped, $sold, $waiting, $available) {
                $atHub = (int) ($available[$v->id] ?? 0);
                $need = (int) ($sold[$v->id] ?? 0) + (int) ($waiting[$v->id] ?? 0);

                return [
                    'variant_id' => $v->id,
                    'label' => $v->fullTitle(),
                    'sku' => $v->sku,
                    'image' => ($v->image ?? $v->product?->images->first())?->urls()['thumb'] ?? null,
                    'declared' => $mapped->contains($v->id),
                    'available' => $atHub,
                    'sold' => (int) ($sold[$v->id] ?? 0),
                    'waiting' => (int) ($waiting[$v->id] ?? 0),
                    'proposed' => max(0, $need - max(0, $atHub)),
                ];
            })
            ->sortByDesc(fn ($row) => [$row['waiting'], $row['proposed']])->values()->all();
    }

    /**
     * Annonce le dépôt. Un article inconnu de l'entreprise y est d'abord déclaré (même référence des deux côtés).
     *
     * @param  array{location_id?: ?int, expected_date: string, note?: ?string, lines: list<array{variant_id: int, quantity: int}>}  $data
     */
    public function announce(CarrierConnection $connection, array $data, ?User $actor): CarrierArrival
    {
        $hubs = $this->hubs($connection);
        $location = isset($data['location_id']) ? $hubs->firstWhere('id', (int) $data['location_id']) : $hubs->first();
        if ($location === null) {
            throw new BusinessRuleException('Choisissez d\'abord l\'entrepôt de '.$connection->name.' où vous déposez (Stock chez l\'entreprise).', 'location_id');
        }

        $lines = $this->remoteLines($connection, $data['lines']);

        $remote = $this->driver($connection)->announceArrival($connection, [
            'hub_id' => $location->remote_hub_id !== null ? (int) $location->remote_hub_id : null,
            'expected_date' => $data['expected_date'],
            'method' => 'drop_off',
            'note' => $data['note'] ?? null,
            'lines' => $lines,
        ]);
        if (! isset($remote['id'])) {
            throw CarrierException::unreachable($connection->name);
        }

        return $this->keep($connection, $remote, $actor);
    }

    /**
     * Dépôt encore attendu modifié : jour, note, articles (un article nouveau est déclaré chez l'entreprise).
     *
     * @param  array{expected_date?: string, note?: ?string, lines?: list<array{variant_id: int, quantity: int}>}  $data
     */
    public function change(CarrierArrival $arrival, array $data): CarrierArrival
    {
        if ($arrival->status !== 'announced') {
            throw new BusinessRuleException('Ce dépôt est déjà '.($arrival->status === 'received' ? 'reçu' : 'annulé').' : il ne peut plus changer.');
        }
        $connection = $arrival->connection;
        $body = array_filter([
            'expected_date' => $data['expected_date'] ?? null,
            'lines' => isset($data['lines']) ? $this->remoteLines($connection, $data['lines']) : null,
        ], fn ($v) => $v !== null);
        if (array_key_exists('note', $data)) {
            $body['note'] = $data['note'];
        }

        return $this->keep($connection, $this->driver($connection)->updateArrival($connection, $arrival->remote_id, $body));
    }

    /**
     * Articles de la boutique traduits en produits de l'entreprise ; un article qu'elle ne connaît pas y est déclaré.
     *
     * @param  list<array{variant_id: int, quantity: int}>  $lines
     * @return list<array{product_id: int, quantity: int}>
     */
    private function remoteLines(CarrierConnection $connection, array $lines): array
    {
        $out = [];
        foreach ($lines as $line) {
            $variant = ProductVariant::with('product')->findOrFail($line['variant_id']);
            $mapping = CarrierProductMapping::where('connection_id', $connection->id)->where('variant_id', $variant->id)->first()
                ?? $this->stock->declare($connection, $variant);
            $out[] = ['product_id' => (int) $mapping->remote_product_id, 'quantity' => (int) $line['quantity']];
        }

        return $out;
    }

    public function cancel(CarrierArrival $arrival): CarrierArrival
    {
        if ($arrival->status !== 'announced') {
            throw new BusinessRuleException('Cet arrivage est déjà '.($arrival->status === 'received' ? 'reçu' : 'annulé').'.');
        }
        $connection = $arrival->connection;

        return $this->keep($connection, $this->driver($connection)->cancelArrival($connection, $arrival->remote_id));
    }

    /**
     * Webhook stock.arrival_received : l'entreprise a compté. Les quantités comptées entrent dans le stock de
     * l'entrepôt ici aussi (une seule fois), l'équipe est prévenue et les commandes qui attendaient repartent.
     *
     * @param  array<string, mixed>  $remote
     * @return int commandes reparties
     */
    public function received(CarrierConnection $connection, array $remote): int
    {
        $before = CarrierArrival::where('carrier_connection_id', $connection->id)->where('remote_id', (string) ($remote['id'] ?? ''))->value('status');
        $arrival = $this->keep($connection, $remote);
        if ($arrival->status !== 'received' || $before === 'received') {
            return 0;
        }

        DB::transaction(function () use ($arrival) {
            foreach ($arrival->lines as $line) {
                $variant = isset($line['variant_id']) ? ProductVariant::find($line['variant_id']) : null;
                if ($variant !== null && $arrival->location !== null && (int) $line['received'] > 0) {
                    $this->keeper->adjust(null, $variant, $arrival->location, (int) $line['received'], StockMovementType::Receipt, 'Arrivage '.$arrival->reference.' compté par '.$arrival->connection->name);
                }
            }
        });

        $relaunched = $this->relaunch($connection->store_id, collect($arrival->lines)->pluck('variant_id')->filter()->all());

        $missing = collect($arrival->lines)->filter(fn ($l) => $l['received'] !== null && $l['received'] < $l['announced'])
            ->map(fn ($l) => $l['name'].' : '.$l['received'].' sur '.$l['announced'])->implode(', ');
        $body = $arrival->received_total.' compté(s) sur '.$arrival->announced_total.' annoncé(s)'
            .($missing !== '' ? '. '.$missing.($arrival->difference_note ? ' (« '.$arrival->difference_note.' »)' : '') : '')
            .($relaunched > 0 ? '. '.$relaunched.' commande(s) qui attendaient ce stock sont reparties.' : '.');
        rescue(fn () => $this->team->notify($connection->store, Permission::StockManage->value, new CarrierArrivalNotice(
            $connection->store_id, 'received', 'Arrivage reçu chez '.$connection->name, $body, $connection->id,
        )), report: true);

        return $relaunched;
    }

    /**
     * Commandes confirmées qui attendent faute de stock (dernier essai d'envoi automatique refusé pour le stock).
     *
     * @return Collection<int, Order>
     */
    public function waitingOrders(int $storeId): Collection
    {
        return Order::withoutGlobalScopes()->where('store_id', $storeId)
            ->whereIn('status', [OrderStatus::Confirmed->value, OrderStatus::Processing->value])
            ->where('delivery_method', 'delivery')
            ->whereDoesntHave('shipments', fn ($q) => $q->whereNotIn('status', $this->finalStatuses()))
            ->whereHas('events', fn ($q) => $q->where('type', 'auto_assignment_failed')->where('created_at', '>=', now()->subDays(30)))
            ->with(['items', 'events' => fn ($q) => $q->whereIn('type', ['auto_assigned', 'auto_assignment_failed', 'shipment_created'])->latest('id')])
            ->limit(200)->get()
            ->filter(function (Order $o) {
                $last = $o->events->first();

                return $last?->type === 'auto_assignment_failed' && str_contains(mb_strtolower((string) ($last->data['error'] ?? '')), 'stock');
            })->values();
    }

    /**
     * Arrivages annoncés pour un jour passé, pas encore reçus : l'équipe est prévenue une fois.
     */
    public function notifyLate(): int
    {
        $late = CarrierArrival::withoutGlobalScopes()->with(['connection.store'])->where('status', 'announced')
            ->whereDate('expected_date', '<', today())->whereNull('late_notified_at')->get();
        foreach ($late as $arrival) {
            $arrival->forceFill(['late_notified_at' => now()])->save();
            if ($arrival->connection?->store) {
                rescue(fn () => $this->team->notify($arrival->connection->store, Permission::StockManage->value, new CarrierArrivalNotice(
                    $arrival->store_id, 'late', 'Arrivage en retard chez '.$arrival->connection->name,
                    'Annoncé pour le '.$arrival->expected_date->format('d/m').' ('.$arrival->announced_total.' article(s)), pas encore reçu par l\'entreprise.',
                    $arrival->carrier_connection_id,
                )), report: true);
            }
        }

        return $late->count();
    }

    /**
     * @param  list<int>  $variantIds
     */
    private function relaunch(int $storeId, array $variantIds): int
    {
        $orders = $this->waitingOrders($storeId)->filter(fn (Order $o) => $o->items->pluck('variant_id')->intersect($variantIds)->isNotEmpty());
        foreach ($orders as $order) {
            AutoAssignOrder::dispatch($order->id);
        }

        return $orders->count();
    }

    /**
     * Copie locale de l'arrivage renvoyé par l'entreprise (schéma stock-arrival).
     *
     * @param  array<string, mixed>  $remote
     */
    private function keep(CarrierConnection $connection, array $remote, ?User $actor = null): CarrierArrival
    {
        $variants = CarrierProductMapping::where('connection_id', $connection->id)->pluck('variant_id', 'remote_product_id');
        $location = StockLocation::forStore($connection->store_id)->where('carrier_connection_id', $connection->id)
            ->where('remote_hub_id', (string) ($remote['hub']['id'] ?? ''))->first();
        $lines = array_map(fn (array $l) => [
            'remote_product_id' => (string) ($l['product']['id'] ?? ''),
            'variant_id' => $variants[(string) ($l['product']['id'] ?? '')] ?? null,
            'name' => (string) ($l['product']['name'] ?? ''),
            'announced' => (int) ($l['announced'] ?? 0),
            'received' => isset($l['received']) ? (int) $l['received'] : null,
        ], (array) ($remote['lines'] ?? []));

        $arrival = CarrierArrival::withoutGlobalScopes()->firstOrNew(['carrier_connection_id' => $connection->id, 'remote_id' => (string) $remote['id']]);
        $arrival->fill([
            'store_id' => $connection->store_id,
            'location_id' => $location?->id ?? $arrival->location_id,
            'reference' => (string) ($remote['reference'] ?? $remote['id']),
            'status' => (string) ($remote['status'] ?? 'announced'),
            'expected_date' => $remote['expected_date'] ?? today()->toDateString(),
            'note' => $remote['note'] ?? null,
            'lines' => $lines,
            'announced_total' => (int) ($remote['announced_total'] ?? array_sum(array_column($lines, 'announced'))),
            'received_total' => isset($remote['received_total']) ? (int) $remote['received_total'] : null,
            'difference_note' => $remote['difference_note'] ?? null,
            'received_at' => $remote['received_at'] ?? null,
        ]);
        if (! $arrival->exists) {
            $arrival->created_by = $actor?->id;
        }
        $arrival->save();

        return $arrival->setRelation('connection', $connection);
    }

    /**
     * Entrepôts de l'entreprise reliés à un emplacement de la boutique.
     *
     * @return Collection<int, StockLocation>
     */
    private function hubs(CarrierConnection $connection): Collection
    {
        $hubs = StockLocation::forStore($connection->store_id)->where('carrier_connection_id', $connection->id)
            ->where('type', StockLocationType::CarrierHub->value)->where('is_active', true)->orderBy('priority')->orderBy('id')->get();
        $current = $this->stock->currentLocation($connection);

        return $current ? $hubs->sortByDesc(fn (StockLocation $l) => $l->id === $current->id)->values() : $hubs;
    }

    /** @return list<string> */
    private function finalStatuses(): array
    {
        return array_values(array_filter(array_map(fn ($s) => $s->isFinal() ? $s->value : null, ShipmentStatus::cases())));
    }

    private function driver(CarrierConnection $connection): DeliveryAppDriver
    {
        $driver = $this->connections->driver($connection);
        if (! $driver instanceof DeliveryAppDriver) {
            throw new BusinessRuleException($connection->name.' ne tient pas de stock par l\'application.');
        }

        return $driver;
    }
}
