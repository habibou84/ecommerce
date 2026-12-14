<?php

namespace Tests\Feature\Shipping;

use App\Enums\OrderSource;
use App\Enums\OrderStatus;
use App\Enums\ShipmentStatus;
use App\Models\CarrierConnection;
use App\Models\Order;
use App\Models\Shipment;
use App\Models\Store;
use App\Services\Orders\OrderDesk;
use App\Services\Places\Places;
use App\Services\Shipping\OutsideCourses;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Jibiat\Socle\Contract\Contract;
use Jibiat\Socle\Webhooks\WebhookSignature;
use Tests\TestCase;

/**
 * Courses créées chez l'entreprise de livraison sans passer par la boutique : reprises en commande et livraison.
 */
class OutsideCoursesTest extends TestCase
{
    private const API = 'https://rapide.jibiat.com/api/public/v1';

    private Store $store;

    private CarrierConnection $connection;

    /** @var list<array<string, mixed>> Courses que la liste de l'entreprise renvoie */
    private array $listed = [];

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Http::fake(fn (HttpRequest $request) => match (true) {
            $request->url() === self::API.'/me' => Http::response(Contract::example('me')),
            $request->url() === self::API.'/zones' => Http::response(Contract::example('zones')),
            $request->url() === self::API.'/webhooks' => Http::response(['secret' => 'whsec_secret'] + Contract::example('webhook-created'), 201),
            $request->method() === 'GET' && str_starts_with($request->url(), self::API.'/orders?') => Http::response(['data' => $this->listed, 'meta' => ['last_page' => 1]]),
            default => Http::response(['message' => 'Introuvable'], 404),
        });
        $this->store = $this->createStore(['slug' => 'awa', 'name' => 'Awa Mode', 'phone' => '+2250700000001']);
        app(Places::class)->provisionDefaultZone($this->store);
        $this->actingAs($this->store->owner);
        $id = $this->storeApi($this->store, 'POST', 'carriers/delivery-app', ['address' => 'rapide.jibiat.com', 'api_key' => 'lv_abcd1234_aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa'])
            ->assertCreated()->json('data.id');
        $this->connection = CarrierConnection::findOrFail($id);
    }

    /**
     * Course saisie chez l'entreprise : l'exemple du contrat, sans référence de la boutique.
     */
    private function course(string $status = 'pending', array $extra = []): array
    {
        return array_replace_recursive(Contract::example('order-pending')['data'], [
            'tracking_code' => 'LV-AGENCE-1', 'merchant_reference' => null, 'status' => $status,
            'created_at' => now()->toIso8601String(), 'updated_at' => now()->toIso8601String(),
        ], $extra);
    }

    private function webhook(string $event, array $order, string $id): TestResponse
    {
        $body = json_encode(['id' => $id, 'event' => $event, 'created_at' => now()->toIso8601String(), 'data' => ['order' => $order]]);
        $timestamp = time();

        return $this->call('POST', 'http://api.localhost/webhooks/carriers/'.$this->connection->webhook_uuid, [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_WEBHOOK_ID' => $id,
            'HTTP_X_WEBHOOK_EVENT' => $event,
            'HTTP_X_WEBHOOK_TIMESTAMP' => (string) $timestamp,
            'HTTP_X_WEBHOOK_SIGNATURE' => WebhookSignature::sign($this->connection->webhook_secret, $timestamp, $body),
        ], $body);
    }

    public function test_a_course_created_by_the_company_becomes_an_order_followed_to_delivery(): void
    {
        $this->webhook('order.created', $this->course(), 'evt-1')->assertOk();

        $shipment = Shipment::where('carrier_tracking_code', 'LV-AGENCE-1')->with('order.items')->firstOrFail();
        $order = $shipment->order;
        $this->assertSame(OrderSource::Carrier, $order->source);
        $this->assertSame(OrderStatus::Processing, $order->status);
        $this->assertSame('Fatou Diallo', $order->customer_name);
        $this->assertSame('+2250506070809', $order->customer_phone);
        $this->assertSame('Angré', $order->place->name);
        $this->assertSame('Cité Arcades', $order->shipping_address);
        $this->assertSame(31500, $order->total);
        $this->assertSame(0, $order->shipping_fee);
        $this->assertSame(['Robe wax — S', 2, 15750], [$order->items[0]->title, $order->items[0]->quantity, $order->items[0]->unit_price]);
        $this->assertSame([ShipmentStatus::Requested, 31500, 1200, 'store', $this->connection->id],
            [$shipment->status, $shipment->cod_amount, $shipment->carrier_fee, $shipment->fee_payer, $shipment->carrier_connection_id]);
        // L'équipe est prévenue par une alerte de course, et rien n'est renvoyé à l'entreprise
        $this->assertSame(['Course créée par '.$this->connection->name.' · '.$order->reference()],
            DatabaseNotification::all()->map(fn ($n) => $n->data)->where('kind', 'shipment_requested')->pluck('title')->unique()->values()->all());
        Http::assertNotSent(fn (HttpRequest $r) => $r->method() === 'POST' && str_ends_with($r->url(), '/orders'));

        // Le même webhook relancé, puis la suite de la course : une seule commande, suivie jusqu'à la livraison
        $this->webhook('order.created', $this->course(), 'evt-1-bis')->assertOk();
        $this->webhook('order.status_changed', $this->course('out_for_delivery'), 'evt-2')->assertOk();
        $this->assertSame(OrderStatus::Shipped, $order->fresh()->status);
        $this->webhook('order.status_changed', $this->course('delivered', ['amounts' => ['collected_amount' => 31500]]), 'evt-3')->assertOk();

        $this->assertSame(1, Order::count());
        $this->assertSame(OrderStatus::Completed, $order->fresh()->status);
        $this->assertSame(31500, $order->fresh()->amount_paid);
        $this->assertSame(ShipmentStatus::Delivered, $shipment->fresh()->status);
    }

    public function test_delivery_paid_by_the_customer_is_added_to_the_order(): void
    {
        $this->webhook('order.created', $this->course('confirmed', [
            'description' => 'Un sac', 'items' => null,
            'amounts' => ['items_amount' => 20000, 'fee_payer' => 'recipient', 'cod_amount' => 21200],
            'delivery' => ['zone_id' => 999, 'zone_name' => 'Bingerville'],
        ]), 'evt-1')->assertOk();

        $shipment = Shipment::where('carrier_tracking_code', 'LV-AGENCE-1')->with('order.items')->firstOrFail();
        $order = $shipment->order;
        $this->assertSame([20000, 1200, 21200], [$order->subtotal, $order->shipping_fee, $order->total]);
        $this->assertSame(['Un sac', 1, 20000], [$order->items[0]->title, $order->items[0]->quantity, $order->items[0]->unit_price]);
        $this->assertSame([ShipmentStatus::Accepted, 21200, 'customer'], [$shipment->status, $shipment->cod_amount, $shipment->fee_payer]);
        // Zone que la boutique ne connaît pas : son nom chez l'entreprise est gardé
        $this->assertNull($order->shipping_place_id);
        $this->assertSame('Bingerville', $order->shipping_place_label);
    }

    public function test_a_course_sent_by_the_store_or_unreadable_is_not_taken_twice(): void
    {
        // Envoyée d'ici, réponse pas encore enregistrée : le webhook porte la référence de la livraison
        $order = app(OrderDesk::class)->create($this->store, [
            'source' => 'whatsapp', 'customer_name' => 'Fatou Diallo', 'customer_phone' => '+2250506070809', 'delivery_method' => 'delivery',
            'confirmed' => true, 'items' => [['title' => 'Robe', 'quantity' => 1, 'unit_price' => 15000]],
        ], $this->store->owner);
        $waiting = Shipment::create(['store_id' => $this->store->id, 'order_id' => $order->id, 'sequence' => 1, 'mode' => 'carrier',
            'status' => ShipmentStatus::Requested, 'carrier_connection_id' => $this->connection->id, 'cod_amount' => 15000, 'requested_at' => now(), 'idempotency_key' => (string) Str::uuid()]);
        $this->webhook('order.created', $this->course('pending', ['merchant_reference' => $waiting->reference()]), 'evt-1')->assertOk();

        // Statut inconnu (version plus récente de l'entreprise) ou numéro illisible : rien n'est créé à l'aveugle
        $this->webhook('order.created', $this->course('teleported', ['tracking_code' => 'LV-AGENCE-2']), 'evt-2')->assertOk();
        $this->webhook('order.created', $this->course('pending', ['tracking_code' => 'LV-AGENCE-3', 'recipient' => ['phone' => '12']]), 'evt-3')->assertOk();

        $this->assertSame(1, Order::count());
        $this->assertSame(1, Shipment::count());
    }

    public function test_the_first_sync_takes_the_courses_in_progress_but_not_the_old_finished_ones(): void
    {
        $this->listed = [
            $this->course('out_for_delivery', ['tracking_code' => 'LV-EN-COURS', 'created_at' => now()->subDays(3)->toIso8601String()]),
            $this->course('delivered', ['tracking_code' => 'LV-ANCIENNE', 'created_at' => now()->subDays(20)->toIso8601String(), 'amounts' => ['collected_amount' => 31500]]),
        ];
        $this->artisan('shipping:sync')->assertSuccessful();

        $this->assertSame(['LV-EN-COURS'], Shipment::pluck('carrier_tracking_code')->all());
        $order = Order::firstOrFail();
        $this->assertSame(OrderStatus::Shipped, $order->status);
        // Datée de sa création chez l'entreprise
        $this->assertSame(now()->subDays(3)->toDateString(), $order->created_at->toDateString());
        $this->assertNotNull($this->connection->fresh()->setting(OutsideCourses::SINCE));
        Http::assertSent(fn (HttpRequest $r) => str_contains(urldecode($r->url()), 'updated_since='.now()->subDays(OutsideCourses::OPEN_DAYS)->format('Y-m-d')));

        // Ensuite : une course créée chez l'entreprise depuis, même arrivée ici déjà livrée, est reprise avec son argent
        $this->travel(15)->minutes();
        $this->listed = [
            $this->course('delivered', ['tracking_code' => 'LV-NOUVELLE', 'amounts' => ['collected_amount' => 31500]]),
            $this->listed[1],
        ];
        $this->artisan('shipping:sync')->assertSuccessful();

        $this->assertEqualsCanonicalizing(['LV-EN-COURS', 'LV-NOUVELLE'], Shipment::pluck('carrier_tracking_code')->all());
        $new = Shipment::where('carrier_tracking_code', 'LV-NOUVELLE')->firstOrFail();
        $this->assertSame([ShipmentStatus::Delivered, OrderStatus::Completed, 31500], [$new->status, $new->order->status, $new->order->amount_paid]);
    }
}
