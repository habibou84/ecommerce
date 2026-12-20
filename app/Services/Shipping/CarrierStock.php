<?php

namespace App\Services\Shipping;

use App\Enums\Permission;
use App\Enums\StockLocationType;
use App\Exceptions\BusinessRuleException;
use App\Models\CarrierConnection;
use App\Models\CarrierProductMapping;
use App\Models\ProductVariant;
use App\Models\StockLevel;
use App\Models\StockLocation;
use App\Notifications\CarrierLowStock;
use App\Services\Accounts\TeamNotifier;
use App\Services\Shipping\Drivers\DeliveryAppDriver;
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
    public function movements(CarrierConnection $connection): ?array
    {
        $driver = $this->connections->driver($connection);
        $movements = $driver instanceof DeliveryAppDriver ? $driver->stockMovements($connection) : null;

        return $movements === null ? null : array_map(fn (array $m) => [
            'id' => $m['id'] ?? null,
            'type' => $m['type'] ?? null,
            'type_label' => $m['type_label'] ?? (Contract::STOCK_MOVEMENT_TYPES[$m['type'] ?? ''] ?? 'Mouvement'),
            'product' => $m['product']['name'] ?? null,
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
     * Rapprochement des produits du transporteur avec les variantes (même SKU) et comparaison des stocks.
     *
     * @return array{hubs: list<array{remote_id: string, name: string, location_id: ?int}>, products: list<array<string, mixed>>, to_declare: list<array{variant_id: int, label: string, sku: string}>}
     */
    public function sync(CarrierConnection $connection): array
    {
        if (! $connection->allows('stock:read')) {
            throw new BusinessRuleException('La clé de '.$connection->name.' n\'a pas la portée « stock:read » : créez une clé avec cette portée.');
        }

        $driver = $this->connections->driver($connection);
        $hubs = $driver->hubs($connection);
        $remote = $driver->products($connection);
        $locations = StockLocation::forStore($connection->store_id)->where('carrier_connection_id', $connection->id)->pluck('id', 'remote_hub_id');
        $variants = ProductVariant::forStore($connection->store_id)->whereNotNull('sku')->with('product')->get()
            ->keyBy(fn ($v) => mb_strtolower(trim($v->sku)));
        $local = StockLevel::forStore($connection->store_id)->whereIn('location_id', $locations->values())->get()
            ->groupBy('variant_id')->map(fn ($levels) => (int) $levels->sum('on_hand'));

        $rows = DB::transaction(function () use ($connection, $remote, $variants, $locations, $local) {
            $rows = [];
            foreach ($remote as $product) {
                $variant = $product['sku'] ? $variants->get(mb_strtolower(trim($product['sku']))) : null;
                // Seuls les entrepôts reliés à un emplacement de la boutique comptent
                $remoteOnHand = (int) collect($product['hubs'])->only($locations->keys()->map(fn ($k) => (string) $k)->all())->sum('on_hand');

                if ($variant) {
                    CarrierProductMapping::updateOrCreate(
                        ['connection_id' => $connection->id, 'variant_id' => $variant->id],
                        ['remote_product_id' => $product['remote_id'], 'remote_sku' => $product['sku'], 'remote_on_hand' => $remoteOnHand, 'synced_at' => now()],
                    );
                }

                $localOnHand = $variant ? ($local[$variant->id] ?? 0) : null;
                $rows[] = [
                    'remote_id' => $product['remote_id'],
                    'sku' => $product['sku'],
                    'name' => $product['name'],
                    'remote_on_hand' => $remoteOnHand,
                    'variant_id' => $variant?->id,
                    'variant_label' => $variant?->fullTitle(),
                    'local_on_hand' => $localOnHand,
                    'difference' => $localOnHand === null ? null : $remoteOnHand - $localOnHand,
                    'is_low' => (bool) ($product['is_low'] ?? false),
                ];
            }

            return $rows;
        });

        // Variantes avec une référence que l'entreprise ne connaît pas encore : à déclarer avant de les déposer
        $known = collect($remote)->pluck('sku')->filter()->map(fn ($sku) => mb_strtolower(trim($sku)))->flip();
        $toDeclare = $variants->reject(fn ($v, $sku) => $known->has($sku))->filter(fn ($v) => $v->is_active)->take(200)
            ->map(fn (ProductVariant $v) => ['variant_id' => $v->id, 'label' => $v->fullTitle(), 'sku' => $v->sku])->values()->all();

        return [
            'hubs' => array_map(fn ($h) => $h + ['location_id' => $locations[$h['remote_id']] ?? null], $hubs),
            'products' => $rows,
            'to_declare' => $toDeclare,
        ];
    }
}
