<?php

namespace App\Services\Shipping;

use App\Enums\Permission;
use App\Enums\StockLocationType;
use App\Enums\StockMovementType;
use App\Exceptions\BusinessRuleException;
use App\Models\CarrierArrival;
use App\Models\CarrierConnection;
use App\Models\CarrierProductMapping;
use App\Models\ProductVariant;
use App\Models\StockLevel;
use App\Models\StockLocation;
use App\Models\User;
use App\Notifications\CarrierLowStock;
use App\Services\Accounts\TeamNotifier;
use App\Services\Shipping\Drivers\DeliveryAppDriver;
use App\Services\Stock\StockKeeper;
use Illuminate\Support\Facades\DB;
use Jibiat\Socle\Contract\Contract;

/**
 * Stock déposé dans l'entrepôt d'un transporteur (docs/PLAN.md §5.5) : l'entrepôt devient un emplacement de la
 * boutique, les produits sont rapprochés par référence (SKU) et le stock du transporteur, qui fait foi, est
 * comparé au nôtre.
 */
class CarrierStock
{
    public function __construct(private readonly CarrierConnections $connections, private readonly TeamNotifier $team) {}

    /**
     * Variante déclarée chez l'entreprise avant un dépôt : même référence (SKU) des deux côtés, sans stock tant que
     * l'entreprise n'a pas reçu la marchandise.
     */
    public function declare(CarrierConnection $connection, ProductVariant $variant): CarrierProductMapping
    {
        $driver = $this->connections->driver($connection);
        if (! $driver instanceof DeliveryAppDriver) {
            throw new BusinessRuleException($connection->name.' ne tient pas de stock par l\'application.');
        }
        $sku = trim((string) $variant->sku);
        if ($sku === '') {
            throw new BusinessRuleException('Donnez d\'abord une référence (SKU) à cette variante : elle sert à la reconnaître chez '.$connection->name.'.', 'variant_id');
        }

        $remote = $driver->declareProduct($connection, [
            'name' => mb_substr($variant->fullTitle(), 0, 255),
            'sku' => mb_substr($sku, 0, 60),
            'price' => $variant->price,
            'weight_kg' => $variant->weight_g ? round($variant->weight_g / 1000, 3) : null,
        ]);

        if (! isset($remote['id'])) {
            throw CarrierException::unreachable($connection->name);
        }

        return CarrierProductMapping::updateOrCreate(
            ['connection_id' => $connection->id, 'variant_id' => $variant->id],
            ['remote_product_id' => (string) $remote['id'], 'remote_sku' => $remote['sku'] ?? $sku, 'remote_on_hand' => 0, 'synced_at' => now()],
        );
    }

    /**
     * Derniers mouvements chez l'entreprise (dépôts, retraits, inventaires, courses) ; null : elle ne les donne pas.
     *
     * @return list<array<string, mixed>>|null
     */
    public function movements(CarrierConnection $connection, ?string $remoteProductId = null): ?array
    {
        $driver = $this->connections->driver($connection);
        $hub = $this->currentLocation($connection)?->remote_hub_id;
        $filters = array_filter(['hub_id' => $hub, 'product_id' => $remoteProductId], fn ($v) => $v !== null && $v !== '');
        $movements = $driver instanceof DeliveryAppDriver ? $driver->stockMovements($connection, 50, $filters) : null;

        return $movements === null ? null : array_map(fn (array $m) => [
            'id' => $m['id'] ?? null,
            'type' => $m['type'] ?? null,
            'type_label' => $m['type_label'] ?? (Contract::STOCK_MOVEMENT_TYPES[$m['type'] ?? ''] ?? 'Mouvement'),
            'product' => $m['product']['name'] ?? null,
            'product_id' => isset($m['product']['id']) ? (string) $m['product']['id'] : null,
            'sku' => $m['product']['sku'] ?? null,
            'location' => $m['location'] ?? null,
            'change' => (int) ($m['on_hand_change'] ?? 0),
            'reserved_change' => (int) ($m['reserved_change'] ?? 0),
            'after' => $m['on_hand_after'] ?? null,
            'tracking_code' => $m['tracking_code'] ?? null,
            'note' => $m['note'] ?? null,
            'at' => $m['created_at'] ?? null,
        ], $movements);
    }

    /**
     * Webhook stock.low : le disponible d'un produit est passé sous son seuil chez l'entreprise. L'équipe est prévenue.
     *
     * @param  array<string, mixed>  $product
     */
    public function low(CarrierConnection $connection, array $product): void
    {
        $mapping = isset($product['id']) ? CarrierProductMapping::with('variant.product')->where('connection_id', $connection->id)->where('remote_product_id', (string) $product['id'])->first() : null;
        $name = $mapping?->variant?->fullTitle() ?: (string) ($product['name'] ?? 'Un produit');

        // Commandes qui attendent ce stock (envoi refusé faute de stock) : dites dans l'alerte, qui mène à l'annonce du dépôt
        $waiting = $mapping ? app(CarrierArrivals::class)->waitingOrders($connection->store_id)
            ->filter(fn ($o) => $o->items->contains('variant_id', $mapping->variant_id))->count() : 0;

        $this->team->notify($connection->store, Permission::StockManage->value, new CarrierLowStock($connection->store_id, $connection->name, $name, (int) ($product['available'] ?? 0), $connection->id, $waiting));
    }

    public function linkHub(CarrierConnection $connection, string $remoteHubId): StockLocation
    {
        $hub = collect($this->connections->driver($connection)->hubs($connection))->firstWhere('remote_id', $remoteHubId)
            ?? throw new BusinessRuleException('Entrepôt introuvable chez '.$connection->name.'.', 'remote_hub_id');

        $settings = $connection->settings ?? [];
        $settings['stock_hub'] = $remoteHubId;
        $connection->forceFill(['settings' => $settings])->save();

        return StockLocation::forStore($connection->store_id)->firstOrCreate(
            ['store_id' => $connection->store_id, 'carrier_connection_id' => $connection->id, 'remote_hub_id' => $remoteHubId],
            [
                'name' => mb_substr($connection->name.' — '.$hub['name'], 0, 120),
                'type' => StockLocationType::CarrierHub,
                'is_pickup_point' => false,
                'fulfills_online_orders' => true,
                'priority' => 50,
                'is_active' => true,
            ],
        );
    }

    /**
     * Entrepôt où la boutique dépose : celui choisi (réglage stock_hub), sinon le premier relié. Null tant qu'aucun
     * entrepôt de l'entreprise n'est relié à un emplacement de la boutique.
     */
    public function currentLocation(CarrierConnection $connection): ?StockLocation
    {
        $locations = StockLocation::forStore($connection->store_id)->where('carrier_connection_id', $connection->id)
            ->where('type', StockLocationType::CarrierHub->value)->where('is_active', true)->orderBy('priority')->orderBy('id')->get();
        $chosen = $connection->setting('stock_hub');

        return $locations->firstWhere('remote_hub_id', $chosen !== null ? (string) $chosen : null) ?? $locations->first();
    }

    /**
     * Stock chez l'entreprise, dans l'entrepôt où la boutique dépose : produits rapprochés des variantes (même SKU),
     * chiffre de l'entreprise et chiffre de la boutique pour cet entrepôt.
     *
     * @return array{hubs: list<array<string, mixed>>, hub: ?array<string, mixed>, products: list<array<string, mixed>>, to_declare: list<array<string, mixed>>}
     */
    public function sync(CarrierConnection $connection): array
    {
        if (! $connection->allows('stock:read')) {
            throw new BusinessRuleException('La clé de '.$connection->name.' n\'a pas la portée « stock:read » : créez une clé avec cette portée.');
        }

        $driver = $this->connections->driver($connection);
        $hubs = $driver->hubs($connection);
        $location = $this->currentLocation($connection);
        $locations = StockLocation::forStore($connection->store_id)->where('carrier_connection_id', $connection->id)->pluck('id', 'remote_hub_id');
        if ($location === null) {
            return [
                'hubs' => array_map(fn ($h) => $h + ['location_id' => $locations[$h['remote_id']] ?? null, 'current' => false], $hubs),
                'hub' => null, 'products' => [], 'to_declare' => [],
            ];
        }

        $remote = $driver->products($connection);
        $variants = ProductVariant::forStore($connection->store_id)->whereNotNull('sku')->with(['product.images', 'image'])->get()
            ->keyBy(fn ($v) => mb_strtolower(trim($v->sku)));
        $local = StockLevel::forStore($connection->store_id)->where('location_id', $location->id)->pluck('on_hand', 'variant_id');
        // Produits déjà reçus dans un dépôt : un produit à 0 qui n'a jamais été déposé n'est pas « épuisé »
        $deposited = CarrierArrival::where('carrier_connection_id', $connection->id)->where('status', 'received')->get()
            ->flatMap(fn (CarrierArrival $a) => collect($a->lines)->filter(fn ($l) => (int) ($l['received'] ?? 0) > 0)->pluck('remote_product_id'))
            ->map(fn ($id) => (string) $id)->flip();

        $rows = DB::transaction(function () use ($connection, $remote, $variants, $location, $local, $deposited) {
            $rows = [];
            foreach ($remote as $product) {
                $variant = $product['sku'] ? $variants->get(mb_strtolower(trim($product['sku']))) : null;
                $remoteOnHand = (int) ($product['hubs'][(string) $location->remote_hub_id]['on_hand'] ?? 0);
                $everHere = isset($product['hubs'][(string) $location->remote_hub_id]) || $deposited->has($product['remote_id']);

                if ($variant) {
                    CarrierProductMapping::updateOrCreate(
                        ['connection_id' => $connection->id, 'variant_id' => $variant->id],
                        ['remote_product_id' => $product['remote_id'], 'remote_sku' => $product['sku'], 'remote_on_hand' => $remoteOnHand, 'synced_at' => now()],
                    );
                }

                $localOnHand = $variant ? (int) ($local[$variant->id] ?? 0) : null;
                $image = $variant ? ($variant->image ?? $variant->product?->images->first()) : null;
                $rows[] = [
                    'remote_id' => $product['remote_id'],
                    'sku' => $product['sku'],
                    'name' => $product['name'],
                    'remote_on_hand' => $remoteOnHand,
                    'variant_id' => $variant?->id,
                    'variant_label' => $variant?->fullTitle(),
                    'image' => $image?->urls()['thumb'] ?? null,
                    'local_on_hand' => $localOnHand,
                    'difference' => $localOnHand === null ? null : $remoteOnHand - $localOnHand,
                    'is_low' => (bool) ($product['is_low'] ?? false),
                    'never_deposited' => $remoteOnHand === 0 && ! $everHere,
                ];
            }

            return $rows;
        });

        // Variantes avec une référence que l'entreprise ne connaît pas encore : déclarées toutes seules au dépôt
        $known = collect($remote)->pluck('sku')->filter()->map(fn ($sku) => mb_strtolower(trim($sku)))->flip();
        $toDeclare = $variants->reject(fn ($v, $sku) => $known->has($sku))->filter(fn ($v) => $v->is_active)->take(200)
            ->map(fn (ProductVariant $v) => ['variant_id' => $v->id, 'label' => $v->fullTitle(), 'sku' => $v->sku])->values()->all();

        $hubRows = array_map(fn ($h) => $h + ['location_id' => $locations[$h['remote_id']] ?? null, 'current' => $h['remote_id'] === (string) $location->remote_hub_id], $hubs);

        return [
            'hubs' => $hubRows,
            'hub' => collect($hubRows)->firstWhere('current', true) ?? ['remote_id' => (string) $location->remote_hub_id, 'name' => $location->name, 'location_id' => $location->id, 'current' => true],
            'products' => $rows,
            'to_declare' => $toDeclare,
        ];
    }

    /**
     * Le chiffre de l'entreprise fait foi : le stock de la boutique dans l'entrepôt prend ce chiffre.
     */
    public function align(CarrierConnection $connection, ProductVariant $variant, ?User $actor): int
    {
        $location = $this->currentLocation($connection)
            ?? throw new BusinessRuleException('Choisissez d\'abord l\'entrepôt de '.$connection->name.' où vous déposez.');
        $mapping = CarrierProductMapping::where('connection_id', $connection->id)->where('variant_id', $variant->id)->first()
            ?? throw new BusinessRuleException('Cet article n\'est pas chez '.$connection->name.'.', 'variant_id');
        $target = (int) $mapping->remote_on_hand;
        $current = (int) StockLevel::where('location_id', $location->id)->where('variant_id', $variant->id)->value('on_hand');
        app(StockKeeper::class)->adjust($actor, $variant, $location, $target - $current, StockMovementType::Count, 'Compté par '.$connection->name);

        return $target;
    }
}
