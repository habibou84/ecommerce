<?php

namespace Tests\Feature\Shipping;

use App\Enums\OrderStatus;
use App\Enums\Role;
use App\Enums\ShipmentStatus;
use App\Enums\StockLocationType;
use App\Jobs\AutoAssignOrder;
use App\Models\CarrierArrival;
use App\Models\CarrierConnection;
use App\Models\CarrierPayout;
use App\Models\CarrierProductMapping;
use App\Models\CarrierReturnHandover;
use App\Models\CarrierZone;
use App\Models\CashMovement;
use App\Models\Order;
use App\Models\Place;
use App\Models\Product;
use App\Models\Shipment;
use App\Models\StockLevel;
use App\Models\StockLocation;
use App\Models\Store;
use App\Models\User;
use App\Services\Catalog\CatalogWriter;
use App\Services\Orders\OrderDesk;
use App\Services\Places\Places;
use App\Services\Reports\DailyReport;
use App\Services\Shipping\CarrierArrivals;
use App\Services\Shipping\CarrierConnections;
use App\Services\Shipping\CarrierEvents;
use App\Services\Shipping\DeliveryAdvisor;
use App\Services\Shipping\Drivers\RemoteShipment;
use App\Services\Shipping\ShipmentDesk;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Jibiat\Socle\Contract\Contract;
use Jibiat\Socle\Webhooks\WebhookSignature;
use Tests\TestCase;

class ShippingTest extends TestCase
{
    private const API = 'https://rapide.jibiat.com/api/public/v1';

    private const KEY = 'lv_abcd1234_aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    private Store $store;

    private Product $robe;

    /** @var array<string, \Closure> Réponses de l'instance Delivery App simulée, la plus récente d'abord */
    private array $remote = [];

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Http::fake(function (HttpRequest $request) {
            foreach ($this->remote as $pattern => $response) {
                [$method, $url] = str_contains($pattern, ' ') ? explode(' ', $pattern, 2) : [null, $pattern];
                if (($method === null || $method === $request->method()) && Str::is($url, $request->url())) {
                    return $response($request);
                }
            }

            return Http::response(['message' => 'Introuvable'], 404);
        });
        $this->store = $this->createStore(['slug' => 'awa', 'name' => 'Awa Mode', 'phone' => '+2250700000001']);
        app(Places::class)->provisionDefaultZone($this->store);
        $this->robe = app(CatalogWriter::class)->save($this->store, null, [
            'title' => 'Robe wax',
            'options' => [['name' => 'Taille', 'values' => ['S', 'M']]],
            'variants' => [['options' => ['S'], 'price' => 15000, 'on_hand' => 5], ['options' => ['M'], 'price' => 15000, 'on_hand' => 5]],
        ]);
        $this->actingAs($this->store->owner);
    }

    /**
     * Course telle que Jibiat l'envoie : l'exemple du contrat partagé (habibou84/socle), au statut voulu.
     */
    private function remoteOrder(string $status, array $extra = []): array
    {
        return array_replace_recursive(Contract::example('order-pending')['data'], ['status' => $status, 'updated_at' => now()->toIso8601String()], $extra);
    }

    /**
     * Course après un PATCH appliqué par Jibiat : les champs envoyés repris dans la course renvoyée.
     */
    private function edited(HttpRequest $request, string $status = 'pending', array $extra = []): array
    {
        $f = $request->data();
        $map = [
            'recipient_name' => ['recipient' => ['name' => $f['recipient_name'] ?? null]],
            'delivery_address' => ['delivery' => ['address' => $f['delivery_address'] ?? null]],
            'delivery_landmark' => ['delivery' => ['landmark' => $f['delivery_landmark'] ?? null]],
            'delivery_scheduled_date' => ['delivery' => ['scheduled_date' => $f['delivery_scheduled_date'] ?? null]],
            'items_amount' => ['amounts' => ['items_amount' => $f['items_amount'] ?? null, 'cod_amount' => $f['items_amount'] ?? null]],
        ];
        $changes = array_replace_recursive([], ...array_values(array_intersect_key($map, $f)));

        return $this->remoteOrder($status, array_replace_recursive($changes, $extra));
    }

    /**
     * @param  array<string, mixed>  $routes  « [MÉTHODE ]url » => réponse
     */
    private function stub(array $routes): void
    {
        foreach (array_reverse($routes, true) as $pattern => $response) {
            unset($this->remote[$pattern]);
            $this->remote = [$pattern => fn (HttpRequest $request) => $response instanceof \Closure ? $response($request) : $response] + $this->remote;
        }
    }

    private function fakeDeliveryApp(): void
    {
        $this->stub([
            self::API.'/me' => Http::response(Contract::example('me')),
            self::API.'/zones' => Http::response(Contract::example('zones')),
            self::API.'/webhooks' => Http::response(['secret' => 'whsec_secret'] + Contract::example('webhook-created'), 201),
            self::API.'/quotes' => Http::response(Contract::example('quote')),
            self::API.'/orders' => Http::response(['data' => $this->remoteOrder('pending')], 201),
        ]);
    }

    private function connect(): CarrierConnection
    {
        $this->fakeDeliveryApp();
        $id = $this->storeApi($this->store, 'POST', 'carriers/delivery-app', ['address' => 'rapide.jibiat.com', 'api_key' => self::KEY])
            ->assertCreated()->json('data.id');

        return CarrierConnection::findOrFail($id);
    }

    private function place(string $name): Place
    {
        return Place::whereNull('store_id')->where('name', $name)->firstOrFail();
    }

    private function confirmedOrder(string $placeName = 'Angré'): Order
    {
        return app(OrderDesk::class)->create($this->store, [
            'source' => 'whatsapp', 'customer_name' => 'Fatou Diallo', 'customer_phone' => '+2250506070809',
            'delivery_method' => 'delivery', 'shipping_place_id' => $this->place($placeName)->id,
            'shipping_address' => 'Cité Arcades', 'shipping_landmark' => 'Face pharmacie', 'confirmed' => true,
            'items' => [['variant_id' => $this->robe->variants[0]->id, 'quantity' => 2]],
        ], $this->store->owner);
    }

    private function ship(Order $order, CarrierConnection $connection): Shipment
    {
        $id = $this->storeApi($this->store, 'POST', "orders/{$order->id}/shipments", ['carrier_connection_id' => $connection->id])
            ->assertCreated()->json('data.id');

        return Shipment::findOrFail($id);
    }

    private function webhook(CarrierConnection $connection, string $event, array $data, string $id = 'evt-1', ?string $secret = null): TestResponse
    {
        $body = json_encode(['id' => $id, 'event' => $event, 'created_at' => now()->toIso8601String(), 'data' => $data]);
        $timestamp = time();

        return $this->call('POST', 'http://api.localhost/webhooks/carriers/'.$connection->webhook_uuid, [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_WEBHOOK_ID' => $id,
            'HTTP_X_WEBHOOK_EVENT' => $event,
            'HTTP_X_WEBHOOK_TIMESTAMP' => (string) $timestamp,
            'HTTP_X_WEBHOOK_SIGNATURE' => WebhookSignature::sign($secret ?? $connection->webhook_secret, $timestamp, $body),
        ], $body);
    }

    /**
     * Webhook réel du contrat partagé (corps exact de Jibiat, signé).
     */
    private function contractWebhook(CarrierConnection $connection, string $example): TestResponse
    {
        $payload = Contract::example($example);

        return $this->webhook($connection, $payload['event'], $payload['data'], $payload['id'].'-'.Str::random(4));
    }

    private function stock(int $variantIndex = 0): array
    {
        $level = StockLevel::where('variant_id', $this->robe->variants[$variantIndex]->id)->first();

        return [$level->on_hand, $level->reserved];
    }

    public function test_connecting_a_delivery_app_company_by_key(): void
    {
        $connection = $this->connect();

        $this->assertSame(['active', 'Rapide Express', '77', 'whsec_secret'], [$connection->status, $connection->name, $connection->remote_webhook_id, $connection->webhook_secret]);
        $this->assertSame(3, CarrierZone::where('connection_id', $connection->id)->count());
        Http::assertSent(fn (HttpRequest $r) => $r->url() === self::API.'/webhooks'
            && $r['url'] === 'http://api.localhost/webhooks/carriers/'.$connection->webhook_uuid
            && $r->hasHeader('Authorization', 'Bearer '.self::KEY)
            && $r->hasHeader('X-Client-App', 'jibiat-marchand'));

        // Correspondance automatique : Angré → Angré, Siporex → sa commune Yopougon, Plateau non couvert
        $zones = collect($this->storeApi($this->store, 'GET', "carriers/{$connection->id}/zones")->assertOk()->json('data.places'))->keyBy('label');
        $byName = CarrierZone::where('connection_id', $connection->id)->pluck('id', 'name');
        $this->assertSame($byName['Angré'], $zones['Angré, Cocody']['carrier_zone_id']);
        $this->assertSame($byName['Yopougon'], $zones['Siporex, Yopougon']['carrier_zone_id']);
        $this->assertNull($zones['Plateau']['carrier_zone_id']);

        $this->storeApi($this->store, 'GET', 'carriers')->assertOk()
            ->assertJsonPath('data.0.webhook_auto', true)->assertJsonPath('data.0.merchant_name', 'Awa Mode')->assertJsonMissingPath('data.0.api_key');

        // Même entreprise, même compte : refusé
        $this->storeApi($this->store, 'POST', 'carriers/delivery-app', ['address' => 'rapide.jibiat.com', 'api_key' => self::KEY])->assertStatus(422);
    }

    public function test_carrier_zones_are_matched_by_place_code_before_names(): void
    {
        $connection = $this->connect();
        // Zone de Jibiat au nom différent, mais avec le code du lieu de la liste commune
        $zones = Contract::example('zones');
        $zones['data'][] = ['id' => 9, 'parent_id' => null, 'name' => 'Plateau centre affaires', 'place' => 'abidjan-plateau', 'is_shipping' => false, 'is_active' => true];
        $this->stub([self::API.'/zones' => Http::response($zones)]);
        app(CarrierConnections::class)->syncZones($connection);

        $byPlace = collect($this->storeApi($this->store, 'GET', "carriers/{$connection->id}/zones")->json('data.places'))->keyBy('label');
        $plateau = CarrierZone::where('connection_id', $connection->id)->where('remote_id', '9')->firstOrFail();
        $this->assertSame('abidjan-plateau', $plateau->place_code);
        $this->assertSame($plateau->id, $byPlace['Plateau']['carrier_zone_id']);
        $this->assertSame($plateau->id, $byPlace['Indénié, Plateau']['carrier_zone_id']);

        // Lieu ajouté par la boutique sous un quartier : le code de ce quartier
        $own = Place::create(['country' => 'CI', 'parent_id' => $this->place('Angré')->id, 'type' => 'neighborhood', 'name' => 'Angré 8e tranche', 'slug' => 'angre-8e-tranche', 'store_id' => $this->store->id]);
        $this->assertSame('abidjan-cocody-angre', $own->commonCode());
    }

    public function test_connecting_a_company_from_the_directory_in_one_click(): void
    {
        $this->fakeDeliveryApp();
        $this->stub([
            'https://jibiat.com/api/public/directory' => Http::response(Contract::example('directory')),
            'POST https://rapide.jibiat.com/api/public/connect/token' => Http::response(['data' => [...Contract::example('connect-token')['data'], 'api_key' => self::KEY]]),
        ]);

        // Annuaire : entreprises avec leurs vrais chiffres ; aucune n'est encore connectée
        $list = $this->storeApi($this->store, 'GET', 'carriers/directory')->assertOk()->assertJsonPath('available', true);
        $this->assertSame(['rapide', 'awa-coursier'], array_column($list->json('data'), 'slug'));
        $this->assertSame(0.93, $list->json('data.0.stats.success_rate'));
        $this->assertFalse($list->json('data.0.connected'));

        // « Connecter » : page de l'entreprise avec le défi PKCE et l'adresse de retour de la boutique
        $url = $this->storeApi($this->store, 'POST', 'carriers/connect/start', ['slug' => 'rapide'])->assertOk()->json('data.url');
        $this->assertStringStartsWith('https://rapide.jibiat.com/marchand/connecter?', $url);
        parse_str(parse_url($url, PHP_URL_QUERY), $query);
        $this->assertSame('jibiat-marchand', $query['client_id']);
        $this->assertSame('S256', $query['code_challenge_method']);
        $this->assertSame('Awa Mode', $query['business_name']);
        $this->assertStringEndsWith('/gestion/livraisons/entreprises', $query['redirect_uri']);

        // Retour avec le code : échangé contre la clé, puis connexion habituelle (zones, webhook)
        $this->storeApi($this->store, 'POST', 'carriers/connect/finish', ['state' => $query['state'], 'code' => 'code-recu'])
            ->assertCreated()->assertJsonPath('data.name', 'Rapide Express')->assertJsonPath('data.webhook_auto', true);
        Http::assertSent(function (HttpRequest $r) use ($query) {
            if ($r->url() !== 'https://rapide.jibiat.com/api/public/connect/token') {
                return false;
            }
            $challenge = rtrim(strtr(base64_encode(hash('sha256', $r['code_verifier'], true)), '+/', '-_'), '=');

            return $r['code'] === 'code-recu' && $r['redirect_uri'] === $query['redirect_uri'] && $challenge === $query['code_challenge'];
        });
        $this->assertTrue($this->storeApi($this->store, 'GET', 'carriers/directory')->json('data.0.connected'));

        // L'état ne sert qu'une fois ; entreprise hors annuaire refusée
        $this->storeApi($this->store, 'POST', 'carriers/connect/finish', ['state' => $query['state'], 'code' => 'code-recu'])->assertStatus(422);
        $this->storeApi($this->store, 'POST', 'carriers/connect/start', ['slug' => 'inconnue'])->assertStatus(422);
    }

    public function test_directory_down_is_said_plainly(): void
    {
        $this->stub(['https://jibiat.com/api/public/directory' => Http::response('Erreur', 500)]);

        $this->storeApi($this->store, 'GET', 'carriers/directory')->assertOk()->assertJsonPath('available', false)->assertJsonPath('data', []);
    }

    public function test_connection_errors_are_explained(): void
    {
        $this->storeApi($this->store, 'POST', 'carriers/delivery-app', ['address' => 'evil.example.com', 'api_key' => self::KEY])
            ->assertStatus(422)->assertJsonValidationErrors('address');
        $this->storeApi($this->store, 'POST', 'carriers/delivery-app', ['address' => 'rapide.jibiat.com', 'api_key' => 'abc'])
            ->assertStatus(422)->assertJsonValidationErrors('api_key');

        $this->stub([self::API.'/me' => Http::response(['message' => 'Clé API manquante, invalide, expirée ou révoquée.'], 401)]);
        $this->storeApi($this->store, 'POST', 'carriers/delivery-app', ['address' => 'rapide.jibiat.com', 'api_key' => self::KEY])
            ->assertStatus(422)->assertJsonPath('message', 'Clé API refusée par rapide.jibiat.com : vérifiez-la ou créez-en une nouvelle.');

        $this->stub([self::API.'/me' => Http::response(['data' => ['merchant' => ['id' => 1], 'company' => ['name' => 'X'], 'key' => ['scopes' => ['orders:read']]]])]);
        $this->storeApi($this->store, 'POST', 'carriers/delivery-app', ['address' => 'rapide.jibiat.com', 'api_key' => self::KEY])
            ->assertStatus(422)->assertJsonPath('message', 'Cette clé n\'a pas les droits nécessaires (orders:write) : créez-en une avec toutes les portées.');
        $this->assertSame(0, CarrierConnection::count());
    }

    public function test_shipping_an_order_creates_the_course_and_follows_it_to_delivery(): void
    {
        $connection = $this->connect();
        $order = $this->confirmedOrder();

        $this->storeApi($this->store, 'GET', "orders/{$order->id}/shipping-quotes")->assertOk()
            ->assertJsonPath('data.0.fee', 1200)->assertJsonPath('data.0.zone', 'Angré (Cocody)');

        $shipment = $this->ship($order, $connection);
        $this->assertSame(['LV-7K2M-QX9P', 'requested', 1200, '4821'], [$shipment->carrier_tracking_code, $shipment->status->value, $shipment->carrier_fee, $shipment->delivery_code]);
        $this->assertSame(OrderStatus::Processing, $order->fresh()->status);

        $angre = CarrierZone::where('connection_id', $connection->id)->where('name', 'Angré')->value('remote_id');
        Http::assertSent(fn (HttpRequest $r) => $r->url() === self::API.'/orders' && $r->method() === 'POST'
            && $r['merchant_reference'] === '#1001-1'
            && $r['delivery_zone_id'] === (int) $angre
            && $r['recipient_phone'] === '+2250506070809'
            && $r['items_amount'] === 31500 && $r['fee_payer'] === 'merchant'
            && $r['items'][0] === ['label' => 'Robe wax — S', 'quantity' => 2, 'unit_price' => 15000]
            && $r['pickup_contact_name'] === 'Awa Mode'
            && $r->hasHeader('Idempotency-Key', $shipment->idempotency_key));

        // Ramassage : le stock sort
        $this->webhook($connection, 'order.status_changed', ['order' => $this->remoteOrder('picked_up')], 'evt-1')->assertOk();
        $this->assertSame([OrderStatus::Shipped, 'in_transit'], [$order->fresh()->status, $shipment->fresh()->status->value]);
        $this->assertSame([3, 0], $this->stock());

        // Même webhook reçu deux fois : ignoré ; signature fausse : refusée
        $this->webhook($connection, 'order.status_changed', ['order' => $this->remoteOrder('picked_up')], 'evt-1')->assertOk();
        $this->webhook($connection, 'order.status_changed', ['order' => $this->remoteOrder('delivered')], 'evt-x', 'whsec_faux')->assertStatus(401);
        $this->assertSame(1, $shipment->events()->where('status', 'in_transit')->count());

        // Livrée : commande terminée, encaissement du transporteur noté
        $this->webhook($connection, 'order.status_changed', ['order' => $this->remoteOrder('delivered', [
            'amounts' => ['collected_amount' => 31500],
            'proof' => ['photos' => [['type' => 'photo_delivery', 'url' => 'https://rapide.jibiat.com/photo?signature=x']]],
        ])], 'evt-2')->assertOk();

        $order->refresh();
        $this->assertSame([OrderStatus::Completed, 'paid', 0], [$order->status, $order->payment_status->value, $order->amountDue()]);
        $this->assertSame('carrier_cod', $order->payments()->first()->kind->value);
        $this->assertSame('https://rapide.jibiat.com/photo?signature=x', $shipment->fresh()->proof_photo_url);

        $detail = $this->storeApi($this->store, 'GET', "orders/{$order->id}")->assertOk();
        $detail->assertJsonPath('data.shipments.0.status', 'delivered')->assertJsonPath('data.shipments.0.carrier.name', 'Rapide Express');
        $this->assertSame(['requested', 'in_transit', 'delivered'], array_column($detail->json('data.shipments.0.events'), 'status'));

        // Page de suivi du client : lien du transporteur
        $this->get($this->storeUrl($this->store, '/suivi/'.$order->tracking_token))->assertOk()->assertSee('Rapide Express')->assertSee('LV-7K2M-QX9P');
    }

    public function test_an_online_order_delivered_by_the_carrier_is_sent_to_meta_as_a_paid_sale(): void
    {
        $this->store->forceFill(['marketing' => ['meta_pixel_id' => '123456789012345'], 'meta_capi_token' => 'EAAB-secret-0123456789abcdefghijklmnopqrstuvwxyz'])->save();
        $this->stub(['https://graph.facebook.com/*' => Http::response(['events_received' => 1])]);
        $connection = $this->connect();
        $order = $this->confirmedOrder();
        $order->forceFill(['source' => 'online_store', 'conversion_context' => ['fbp' => 'fb.1.1700000000000.42', 'user_agent' => 'Mozilla/5.0 Test']])->save();
        $this->ship($order, $connection);
        $delivered = fn (HttpRequest $r) => str_contains($r->url(), 'graph.facebook.com') && $r['data'][0]['event_name'] === 'PurchaseDelivered';

        // En route, puis échec : rien n'est envoyé
        $this->webhook($connection, 'order.status_changed', ['order' => $this->remoteOrder('picked_up')], 'evt-1')->assertOk();
        $this->webhook($connection, 'order.status_changed', ['order' => $this->remoteOrder('failed')], 'evt-2')->assertOk();
        Http::assertNotSent($delivered);

        // Livrée et encaissée par l'entreprise de livraison : la vente part, une seule fois
        $payload = ['order' => $this->remoteOrder('delivered', ['amounts' => ['collected_amount' => 31500]])];
        $this->webhook($connection, 'order.status_changed', $payload, 'evt-3')->assertOk();
        $this->webhook($connection, 'order.status_changed', $payload, 'evt-4')->assertOk();
        $this->assertCount(1, Http::recorded(fn (HttpRequest $r) => $delivered($r)));
        Http::assertSent(fn (HttpRequest $r) => $delivered($r) && $r['data'][0]['event_id'] === 'delivered-'.$order->id
            && $r['data'][0]['custom_data']['value'] === $order->total && $r['data'][0]['user_data']['fbp'] === 'fb.1.1700000000000.42');
        $this->assertNotNull($order->fresh()->delivered_conversion_sent_at);
    }

    public function test_cancel_reject_failure_and_return(): void
    {
        $connection = $this->connect();
        $order = $this->confirmedOrder();
        $shipment = $this->ship($order, $connection);

        $this->stub([self::API.'/orders/LV-7K2M-QX9P/cancel' => Http::response(['data' => $this->remoteOrder('cancelled')])]);
        $this->storeApi($this->store, 'POST', "shipments/{$shipment->id}/cancel", ['reason' => 'Client absent'])->assertOk()->assertJsonPath('data.status', 'cancelled');
        // Deuxième clic : la livraison est déjà annulée (et non « le colis est déjà parti »)
        $this->storeApi($this->store, 'POST', "shipments/{$shipment->id}/cancel", ['reason' => 'Client absent'])
            ->assertStatus(422)->assertJsonPath('message', 'Cette livraison est déjà annulée.');
        $this->assertSame(OrderStatus::Confirmed, $order->fresh()->status);
        $this->assertSame([5, 2], $this->stock());

        // Nouvelle course, refusée par le transporteur : alerte, commande de nouveau à expédier
        $this->stub([self::API.'/orders' => Http::response(['data' => $this->remoteOrder('pending', ['tracking_code' => 'LV-2'])], 201)]);
        $second = $this->ship($order, $connection);
        $this->assertSame(2, $second->sequence);
        $this->webhook($connection, 'order.status_changed', ['order' => $this->remoteOrder('rejected', ['tracking_code' => 'LV-2'])], 'evt-r')->assertOk();
        $this->assertSame(OrderStatus::Confirmed, $order->fresh()->status);
        $this->assertContains('shipment_rejected', DatabaseNotification::all()->pluck('data.kind'));

        // Troisième : échec, puis retour → remise en stock
        $this->stub([self::API.'/orders' => Http::response(['data' => $this->remoteOrder('pending', ['tracking_code' => 'LV-3'])], 201)]);
        $third = $this->ship($order, $connection);
        $this->webhook($connection, 'order.incident', ['order' => $this->remoteOrder('delivery_failed', ['tracking_code' => 'LV-3', 'last_incident' => 'Client injoignable', 'attempts_count' => 1])], 'evt-f')->assertOk();
        $this->assertSame(['failed', 'Client injoignable', 1], [$third->fresh()->status->value, $third->fresh()->failure_reason, $third->fresh()->attempts_count]);
        $this->assertSame(OrderStatus::Shipped, $order->fresh()->status);
        $this->assertSame([3, 0], $this->stock());

        $this->storeApi($this->store, 'POST', "shipments/{$third->id}/cancel")->assertStatus(422);

        $this->webhook($connection, 'order.status_changed', ['order' => $this->remoteOrder('returned', ['tracking_code' => 'LV-3'])], 'evt-ret')->assertOk();
        $this->assertSame(OrderStatus::Returned, $order->fresh()->status);
        $this->assertSame([5, 0], $this->stock());
    }

    public function test_a_reassigned_parcel_leaves_the_order_like_a_return_with_where_it_went(): void
    {
        $connection = $this->connect();
        $order = $this->confirmedOrder();
        $shipment = $this->ship($order, $connection);
        $this->webhook($connection, 'order.incident', ['order' => $this->remoteOrder('delivery_failed', ['last_incident' => 'Colis refusé par le client', 'attempts_count' => 1])], 'evt-f')->assertOk();
        $before = $this->stock();

        // Contrat 1.15 : le colis part avec une autre course du même article ; pour le stock, comme un retour
        $this->webhook($connection, 'order.status_changed', ['order' => $this->remoteOrder('reassigned', ['reassigned_to' => 'LV-4HRW-91KD'])], 'evt-ra')->assertOk();
        $this->assertSame('reassigned', $shipment->fresh()->status->value);
        $this->assertTrue($shipment->fresh()->status->isFinal());
        $this->assertSame(OrderStatus::Returned, $order->fresh()->status);
        $this->assertSame($before[0] + 2, $this->stock()[0]);
        $this->assertStringContainsString('LV-4HRW-91KD', json_encode($order->fresh()->events()->latest('id')->value('data'), JSON_UNESCAPED_UNICODE));
        $this->assertContains('Colis réaffecté', DatabaseNotification::all()->pluck('data.title')->map(fn ($t) => explode(' · ', (string) $t)[0])->all());

        $read = RemoteShipment::fromDeliveryApp(Contract::example('order-reassigned')['data']);
        $this->assertSame([ShipmentStatus::Reassigned, 'LV-4HRW-91KD'], [$read->status, $read->reassignedTo]);
    }

    public function test_cancellations_say_who_and_why(): void
    {
        $connection = $this->connect();
        $order = $this->confirmedOrder();
        $shipment = $this->ship($order, $connection);

        // Annulée par l'entreprise (contrat 1.9) : qui et pourquoi, alerte de la boutique
        $cancelled = Contract::example('order-cancelled')['data'];
        $this->webhook($connection, 'order.status_changed', ['order' => $cancelled], 'evt-c')->assertOk();
        $shipment->refresh();
        $this->assertSame('cancelled', $shipment->status->value);
        $this->assertSame('recipient_unreachable', $shipment->carrier_cancellation['reason']);
        $text = 'Annulée par Koné (Dispatch) : Client injoignable avant le ramassage · Client appelé 3 fois à 9 h, 10 h et 11 h, sans réponse.';
        $this->assertSame($text, $shipment->events()->reorder()->latest('id')->first()->note);
        $this->assertContains('shipment_cancelled', DatabaseNotification::all()->pluck('data.kind'));
        $this->storeApi($this->store, 'GET', "orders/{$order->id}")->assertOk()->assertJsonPath('data.shipments.0.cancellation_text', $text);

        // Annulée par la boutique : motif de la liste envoyé à l'entreprise, obligatoire
        $this->stub([self::API.'/orders' => Http::response(['data' => $this->remoteOrder('pending', ['tracking_code' => 'LV-2'])], 201)]);
        $second = $this->ship($order->fresh(), $connection);
        $this->storeApi($this->store, 'POST', "shipments/{$second->id}/cancel")->assertStatus(422);
        $this->storeApi($this->store, 'POST', "shipments/{$second->id}/cancel", ['reason_code' => 'duplicate'])->assertStatus(422);
        $this->stub([self::API.'/orders/LV-2/cancel' => Http::response(['data' => $this->remoteOrder('cancelled', ['tracking_code' => 'LV-2'])])]);
        $this->storeApi($this->store, 'POST', "shipments/{$second->id}/cancel", ['reason_code' => 'out_of_stock', 'reason' => 'Dernière pièce vendue'])
            ->assertOk()->assertJsonPath('data.status', 'cancelled');
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/orders/LV-2/cancel')
            && $request['reason_code'] === 'out_of_stock' && $request['reason'] === 'Dernière pièce vendue');
        $this->assertSame('Produit en rupture · Dernière pièce vendue', $second->events()->reorder()->latest('id')->first()->note);
    }

    public function test_a_course_not_picked_up_on_its_day_asks_the_store_for_a_new_date(): void
    {
        $connection = $this->connect();
        $order = $this->confirmedOrder();
        $shipment = $this->ship($order, $connection);
        $this->storeApi($this->store, 'POST', "shipments/{$shipment->id}/reschedule", ['date' => now()->toDateString()])->assertStatus(422);

        // Contrat 1.10 : Jibiat demande une nouvelle date, la boutique est prévenue
        $asked = Contract::example('order-reschedule-requested')['data'];
        $asked['tracking_code'] = 'LV-7K2M-QX9P';
        $this->webhook($connection, 'order.updated', ['order' => $asked, 'updated_fields' => ['reschedule']], 'evt-r')->assertOk();
        $this->assertSame(now()->addDays(14)->toDateString(), $shipment->fresh()->carrier_reschedule['max_date']);
        $this->assertTrue(DatabaseNotification::all()->contains(fn ($n) => str_starts_with($n->data['title'], 'Colis à reporter')));
        $this->storeApi($this->store, 'GET', "orders/{$order->id}")->assertJsonPath('data.shipments.0.carrier_reschedule.missed_day', now()->subDay()->toDateString());

        // La boutique choisit la date : envoyée à Jibiat, la demande disparaît
        $date = now()->addDays(2)->toDateString();
        $answered = [...$asked, 'reschedule' => null, 'delivery' => [...$asked['delivery'], 'scheduled_date' => $date]];
        $this->stub(['POST '.self::API.'/orders/LV-7K2M-QX9P/reschedule' => Http::response(['data' => $answered])]);
        $this->storeApi($this->store, 'POST', "shipments/{$shipment->id}/reschedule", ['date' => now()->subDay()->toDateString()])->assertJsonValidationErrors('date');
        $this->storeApi($this->store, 'POST', "shipments/{$shipment->id}/reschedule", ['date' => $date])->assertOk()
            ->assertJsonPath('data.carrier_reschedule', null)->assertJsonPath('data.scheduled_date', $date);
        Http::assertSent(fn (HttpRequest $r) => str_ends_with($r->url(), '/orders/LV-7K2M-QX9P/reschedule') && $r['date'] === $date);
        $this->assertNull($shipment->fresh()->carrier_reschedule);
    }

    public function test_a_late_webhook_does_not_move_the_status_backwards(): void
    {
        $connection = $this->connect();
        $shipment = $this->ship($this->confirmedOrder(), $connection);

        $this->webhook($connection, 'order.status_changed', ['order' => $this->remoteOrder('out_for_delivery')], 'evt-2')->assertOk();
        $this->webhook($connection, 'order.status_changed', ['order' => $this->remoteOrder('confirmed', ['updated_at' => now()->subHour()->toIso8601String()])], 'evt-1')->assertOk();

        $this->assertSame('out_for_delivery', $shipment->fresh()->status->value);
    }

    public function test_carrier_times_are_only_compared_with_carrier_times(): void
    {
        $connection = $this->connect();

        // Horloge du serveur de Delivery App en retard de 10 minutes sur la nôtre ; course acceptée d'office à la création
        $this->stub([self::API.'/orders' => Http::response(['data' => $this->remoteOrder('confirmed', ['updated_at' => now()->subMinutes(10)->subSeconds(30)->toIso8601String()])], 201)]);
        $shipment = $this->ship($this->confirmedOrder(), $connection);
        $this->assertSame(['accepted', 'confirmed'], [$shipment->status->value, $shipment->carrier_status]);

        // Le changement suivant, à son heure à lui, passe aussi
        $this->webhook($connection, 'order.status_changed', ['order' => $this->remoteOrder('picked_up', ['updated_at' => now()->subMinutes(10)->toIso8601String()])], 'evt-2')->assertOk();
        $this->assertSame('in_transit', $shipment->fresh()->status->value);

        // Mais un webhook plus ancien que le dernier reçu reste ignoré
        $this->webhook($connection, 'order.status_changed', ['order' => $this->remoteOrder('confirmed', ['updated_at' => now()->subMinutes(11)->toIso8601String()])], 'evt-3')->assertOk();
        $this->assertSame('in_transit', $shipment->fresh()->status->value);
    }

    public function test_periodic_sync_catches_up_lost_webhooks(): void
    {
        $connection = $this->connect();
        $order = $this->confirmedOrder();
        $this->ship($order, $connection);

        $this->stub([self::API.'/orders*' => Http::response(['data' => [
            $this->remoteOrder('delivered', ['amounts' => ['collected_amount' => 31500]]),
            $this->remoteOrder('delivered', ['tracking_code' => 'LV-INCONNU']),
        ], 'meta' => ['last_page' => 1]])]);

        $this->artisan('shipping:sync')->assertSuccessful();

        $this->assertSame(OrderStatus::Completed, $order->fresh()->status);
        Http::assertSent(fn (HttpRequest $r) => str_starts_with($r->url(), self::API.'/orders?updated_since='));
        $this->assertNotNull($connection->fresh()->last_synced_at);
    }

    public function test_payouts_are_reconciled_with_shipments(): void
    {
        $connection = $this->connect();
        $order = $this->confirmedOrder();
        $shipment = $this->ship($order, $connection);
        $this->webhook($connection, 'order.status_changed', ['order' => $this->remoteOrder('delivered', ['amounts' => ['collected_amount' => 31500]])], 'evt-d')->assertOk();

        $this->stub([self::API.'/payouts/RV-261011-00001' => Http::response(['data' => [
            'reference' => 'RV-261011-00001', 'net_amount' => 30300, 'total_collected' => 31500, 'total_fees' => 1200, 'method' => 'wave', 'paid_at' => now()->toIso8601String(),
            'entries' => [
                ['type' => 'cod_credit', 'amount' => 31500, 'order' => ['tracking_code' => 'LV-7K2M-QX9P']],
                ['type' => 'delivery_fee', 'amount' => -1200, 'order' => ['tracking_code' => 'LV-7K2M-QX9P']],
            ],
        ]])]);
        $this->webhook($connection, 'payout.paid', ['payout' => ['reference' => 'RV-261011-00001']], 'evt-p')->assertOk();

        $payout = CarrierPayout::with('lines')->sole();
        $this->assertSame(['matched', 0, 30300], [$payout->reconciliation_status, $payout->difference, $payout->amount]);
        $this->assertSame([$shipment->id, 30300, 30300], [$payout->lines[0]->shipment_id, $payout->lines[0]->net, $payout->lines[0]->expected_net]);

        // Frais retenus plus élevés que le tarif annoncé : écart signalé
        $this->stub([self::API.'/payouts/RV-2' => Http::response(['data' => [
            'reference' => 'RV-2', 'net_amount' => 29500, 'total_collected' => 31500, 'total_fees' => 2000,
            'entries' => [['type' => 'cod_credit', 'amount' => 31500, 'order' => ['tracking_code' => 'LV-7K2M-QX9P']], ['type' => 'delivery_fee', 'amount' => -2000, 'order' => ['tracking_code' => 'LV-7K2M-QX9P']]],
        ]])]);
        $this->webhook($connection, 'payout.paid', ['payout' => ['reference' => 'RV-2']], 'evt-p2')->assertOk();
        $this->storeApi($this->store, 'GET', 'carrier-payouts')->assertOk()
            ->assertJsonPath('data.0.reference', 'RV-2')->assertJsonPath('data.0.status', 'discrepancy')->assertJsonPath('data.0.difference', -800)
            ->assertJsonPath('data.0.lines.0.order_reference', '#1001');
    }

    public function test_balance_owed_by_each_carrier(): void
    {
        $connection = $this->connect();
        $order = $this->confirmedOrder();
        $shipment = $this->ship($order, $connection);

        // Rien de livré : rien à recevoir
        $this->storeApi($this->store, 'GET', 'carrier-balances')->assertOk()
            ->assertJsonPath('total', 0)->assertJsonPath('data.0.carrier', 'Rapide Express')->assertJsonPath('data.0.count', 0);

        $this->webhook($connection, 'order.status_changed', ['order' => $this->remoteOrder('delivered', ['amounts' => ['collected_amount' => 31500]])], 'evt-d')->assertOk();
        $this->travel(8)->days();

        $this->storeApi($this->store, 'GET', 'carrier-balances')->assertOk()
            ->assertJsonPath('total', 30300)->assertJsonPath('overdue_days', 7)
            ->assertJsonPath('data.0.amount', 30300)->assertJsonPath('data.0.count', 1)
            ->assertJsonPath('data.0.overdue_count', 1)->assertJsonPath('data.0.is_api', true);
        $this->storeApi($this->store, 'GET', "carrier-balances/{$connection->id}")->assertOk()
            ->assertJsonPath('data.0.order_reference', '#1001-1')->assertJsonPath('data.0.collected', 31500)
            ->assertJsonPath('data.0.fees', 1200)->assertJsonPath('data.0.net', 30300)->assertJsonPath('data.0.days', 8);

        $csv = $this->withCredentials()->get($this->storeUrl($this->store, "/api/v1/carrier-balances/{$connection->id}/export"))->assertOk();
        $this->assertStringContainsString('#1001-1;LV-7K2M-QX9P;', $csv->getContent());
        $this->assertStringContainsString('Total;;;;31500;1200;30300', $csv->getContent());

        $report = app(DailyReport::class);
        $this->assertStringContainsString('À recevoir des entreprises de livraison : 30 300 F (dont 30 300 F en retard)', $report->text($this->store, $report->figures($this->store, CarbonImmutable::now())));

        // Les reversements d'un transporteur avec API ne se saisissent pas à la main
        $this->storeApi($this->store, 'POST', "carriers/{$connection->id}/payouts", ['shipment_ids' => [$shipment->id], 'amount' => 30300])->assertStatus(422);

        // Reversement reçu : la course n'est plus à recevoir
        $this->stub([self::API.'/payouts/RV-1' => Http::response(['data' => [
            'reference' => 'RV-1', 'net_amount' => 30300, 'total_collected' => 31500, 'total_fees' => 1200,
            'entries' => [['type' => 'cod_credit', 'amount' => 31500, 'order' => ['tracking_code' => 'LV-7K2M-QX9P']], ['type' => 'delivery_fee', 'amount' => -1200, 'order' => ['tracking_code' => 'LV-7K2M-QX9P']]],
        ]])]);
        $this->webhook($connection, 'payout.paid', ['payout' => ['reference' => 'RV-1']], 'evt-p')->assertOk();
        $this->storeApi($this->store, 'GET', 'carrier-balances')->assertJsonPath('total', 0)->assertJsonPath('data.0.count', 0);

        // Commande déjà payée : la boutique doit la livraison au transporteur
        $shipment->payoutLines()->delete();
        $shipment->forceFill(['collected_amount' => 0])->save();
        $this->storeApi($this->store, 'GET', 'carrier-balances')->assertJsonPath('total', -1200);
    }

    public function test_paid_payouts_missed_by_webhook_are_caught_up_by_sync(): void
    {
        $connection = $this->connect();
        $this->ship($this->confirmedOrder(), $connection);
        $this->webhook($connection, 'order.status_changed', ['order' => $this->remoteOrder('delivered', ['amounts' => ['collected_amount' => 31500]])], 'evt-d')->assertOk();

        $this->stub([
            self::API.'/payouts/RV-9' => Http::response(['data' => [
                'reference' => 'RV-9', 'net_amount' => 30300, 'total_collected' => 31500, 'total_fees' => 1200, 'paid_at' => now()->toIso8601String(),
                'entries' => [['type' => 'cod_credit', 'amount' => 31500, 'order' => ['tracking_code' => 'LV-7K2M-QX9P']], ['type' => 'delivery_fee', 'amount' => -1200, 'order' => ['tracking_code' => 'LV-7K2M-QX9P']]],
            ]]),
            self::API.'/payouts?*' => Http::response(['data' => [['reference' => 'RV-9', 'status' => 'paid']]]),
            self::API.'/orders?*' => Http::response(['data' => [], 'meta' => ['last_page' => 1]]),
        ]);

        $this->artisan('shipping:sync')->assertSuccessful();
        $this->artisan('shipping:sync')->assertSuccessful();

        $this->assertSame(['RV-9', 'matched'], [CarrierPayout::sole()->remote_id, CarrierPayout::sole()->reconciliation_status]);
        Http::assertSent(fn (HttpRequest $r) => $r->url() === self::API.'/payouts?status=paid&per_page=100&page=1');
        // Une fois un reversement reçu : seulement ceux payés depuis (marge de deux jours)
        Http::assertSent(fn (HttpRequest $r) => str_starts_with($r->url(), self::API.'/payouts?status=paid&paid_since='));
        $this->storeApi($this->store, 'GET', 'carrier-balances')->assertJsonPath('total', 0);
    }

    public function test_every_status_and_order_of_the_contract_is_understood(): void
    {
        foreach (Contract::ORDER_STATUSES as $status) {
            $this->assertNotNull(ShipmentStatus::fromDeliveryApp($status), "Statut Jibiat « {$status} » sans équivalent");
        }

        $read = fn (string $example) => RemoteShipment::fromDeliveryApp(Contract::example($example)['data']);
        $tomorrow = now()->addDay()->toDateString();
        $in2 = now()->addDays(2)->toDateString();

        $pending = $read('order-pending');
        $this->assertSame(['LV-7K2M-QX9P', ShipmentStatus::Requested, 1200, '4821', null, false, false], [$pending->trackingCode, $pending->status, $pending->fee, $pending->deliveryCode, $pending->scheduledDate, $pending->needsDecision, $pending->returnRequested]);
        $this->assertSame([ShipmentStatus::Accepted, $tomorrow, null], [$read('order-scheduled-tomorrow')->status, $read('order-scheduled-tomorrow')->scheduledDate, $read('order-scheduled-tomorrow')->rescheduledTo]);
        $this->assertSame(ShipmentStatus::InTransit, $read('order-picked-up')->status);
        $failed = $read('order-failed-needs-decision');
        $this->assertSame([ShipmentStatus::Failed, true, 'Client absent', 1], [$failed->status, $failed->needsDecision, $failed->incident, $failed->attempts]);
        $this->assertSame([ShipmentStatus::Rescheduled, $in2, $in2], [$read('order-rescheduled')->status, $read('order-rescheduled')->rescheduledTo, $read('order-rescheduled')->scheduledDate]);
        $this->assertSame([true, false], [$read('order-return-requested')->returnRequested, $read('order-return-requested')->needsDecision]);
        // Contrat 1.11 : pourquoi le colis revient ; « demandé » seulement quand c'est la boutique
        $this->assertSame(['merchant', 'refused', null], [$read('order-return-requested')->returnCause, $read('order-refused')->returnCause, $pending->returnCause]);
        $this->assertSame('Refusé par le client : le colis vous sera retourné', RemoteShipment::returnText('refused'));
        $this->assertSame('Le colis vous sera retourné', RemoteShipment::returnText('lost'));
        $this->assertSame('Le colis vous sera retourné', RemoteShipment::returnText(null));
        $delivered = $read('order-delivered');
        $this->assertSame([ShipmentStatus::Delivered, 31500], [$delivered->status, $delivered->collected]);
        $this->assertStringStartsWith('https://', (string) $delivered->proofPhotoUrl);
        // Contrat 1.3 : notes du livreur ; absentes avec une version plus ancienne de Jibiat
        $this->assertSame([true, null], [$delivered->ratings['can_rate'], $delivered->ratings['merchant']]);
        $rated = $read('order-delivered-rated');
        $this->assertSame([false, 4, 5], [$rated->ratings['can_rate'], $rated->ratings['merchant']['score'], $rated->ratings['recipient']['score']]);
        $this->assertNull($pending->ratings);
    }

    public function test_the_store_rates_the_courier_at_the_carrier(): void
    {
        $connection = $this->connect();
        $shipment = $this->ship($this->confirmedOrder(), $connection);

        // Pas encore livrée : rien à noter
        $this->storeApi($this->store, 'GET', "orders/{$shipment->order_id}")->assertJsonPath('data.shipments.0.can_rate_courier', false);
        $this->storeApi($this->store, 'POST', "shipments/{$shipment->id}/rating", ['score' => 4])->assertUnprocessable();

        $delivered = Contract::example('order-delivered')['data'];
        $this->webhook($connection, 'order.status_changed', ['order' => $delivered], 'evt-d')->assertOk();
        $this->storeApi($this->store, 'GET', "orders/{$shipment->order_id}")->assertOk()
            ->assertJsonPath('data.shipments.0.status', 'delivered')
            ->assertJsonPath('data.shipments.0.can_rate_courier', true);

        $this->stub([self::API.'/orders/LV-7K2M-QX9P/rating' => Http::response(Contract::example('order-delivered-rated'))]);
        $this->storeApi($this->store, 'POST', "shipments/{$shipment->id}/rating", ['score' => 4, 'tags' => ['pickup_on_time', 'careful'], 'comment' => 'Appeler avant'])->assertOk()
            ->assertJsonPath('data.can_rate_courier', false)
            ->assertJsonPath('data.carrier_ratings.merchant.score', 4)
            ->assertJsonPath('data.carrier_ratings.recipient.score', 5);
        Http::assertSent(fn (HttpRequest $r) => $r->url() === self::API.'/orders/LV-7K2M-QX9P/rating' && $r['score'] === 4 && $r['tags'] === ['pickup_on_time', 'careful'] && $r['comment'] === 'Appeler avant');
        $this->assertSame('Livreur noté 4/5 : Appeler avant', $shipment->events()->reorder('id', 'desc')->first()->note);
        $this->assertSame('delivered', $shipment->fresh()->status->value);

        // Une seule fois, et seulement avec les remarques du contrat
        $this->storeApi($this->store, 'POST', "shipments/{$shipment->id}/rating", ['score' => 5])->assertUnprocessable();
        $this->storeApi($this->store, 'POST', "shipments/{$shipment->id}/rating", ['score' => 5, 'tags' => ['inconnue']])->assertJsonValidationErrors('tags.0');
    }

    public function test_every_webhook_of_the_contract_is_understood(): void
    {
        $connection = $this->connect();
        $shipment = $this->ship($this->confirmedOrder(), $connection);

        $this->contractWebhook($connection, 'webhook-order-status-changed')->assertOk();
        $this->assertSame('in_transit', $shipment->fresh()->status->value);

        $this->contractWebhook($connection, 'webhook-order-incident')->assertOk();
        $this->assertSame(['failed', true], [$shipment->fresh()->status->value, $shipment->fresh()->needs_decision]);

        $this->contractWebhook($connection, 'webhook-order-updated')->assertOk();
        $this->assertSame(['rescheduled', now()->addDays(2)->toDateString()], [$shipment->fresh()->status->value, $shipment->fresh()->scheduled_date->toDateString()]);

        $this->stub([self::API.'/payouts/RV-261020-00001' => Http::response(Contract::example('payout'))]);
        $this->contractWebhook($connection, 'webhook-payout-paid')->assertOk();
        $this->assertSame(['RV-261020-00001', 30300], [CarrierPayout::sole()->remote_id, CarrierPayout::sole()->amount]);
    }

    public function test_dates_decisions_and_returns_follow_the_carrier_without_status_change(): void
    {
        $connection = $this->connect();
        $shipment = $this->ship($this->confirmedOrder(), $connection);
        // La boutique prévient elle-même son équipe : l'entreprise de livraison n'envoie pas ses alertes en double
        Http::assertSent(fn (HttpRequest $r) => $r->url() === self::API.'/orders' && $r->method() === 'POST' && $r['notify_merchant'] === false);

        $in2 = now()->addDays(2)->toDateString();
        $in3 = now()->addDays(3)->toDateString();
        $this->webhook($connection, 'order.status_changed', ['order' => $this->remoteOrder('rescheduled', ['delivery' => ['scheduled_date' => $in2], 'last_incident' => 'Client absent'])], 'evt-1')->assertOk();
        $shipment->refresh();
        $this->assertSame(['rescheduled', $in2, $in2], [$shipment->status->value, $shipment->rescheduled_to->toDateString(), $shipment->scheduled_date->toDateString()]);
        $this->assertStringContainsString('nouvelle date le '.now()->addDays(2)->format('d/m/Y'), DatabaseNotification::all()->firstWhere('data.kind', 'shipment_rescheduled')->data['body']);

        // Reportée de nouveau, sans changement de statut : date suivie, équipe prévenue, ligne dans l'historique
        $this->webhook($connection, 'order.updated', ['order' => $this->remoteOrder('rescheduled', ['delivery' => ['scheduled_date' => $in3]]), 'change' => ['fields' => ['delivery_scheduled_date']]], 'evt-2')->assertOk();
        $shipment->refresh();
        $this->assertSame([$in3, $in3], [$shipment->scheduled_date->toDateString(), $shipment->rescheduled_to->toDateString()]);
        $this->assertSame(1, DatabaseNotification::all()->filter(fn ($n) => str_starts_with($n->data['title'], 'Date de livraison changée'))->count());
        $this->assertStringContainsString('Livraison prévue le', $shipment->events()->reorder('id', 'desc')->first()->note);

        // Décision attendue, puis retour demandé : affichés sur la fiche
        $this->webhook($connection, 'order.updated', ['order' => $this->remoteOrder('rescheduled', ['delivery' => ['scheduled_date' => $in3], 'needs_decision' => true])], 'evt-3')->assertOk();
        $this->assertTrue($shipment->fresh()->needs_decision);
        $this->webhook($connection, 'order.updated', ['order' => $this->remoteOrder('rescheduled', ['delivery' => ['scheduled_date' => $in3], 'needs_decision' => false, 'return_requested' => true, 'return_cause' => 'refused'])], 'evt-4')->assertOk();
        $this->storeApi($this->store, 'GET', "orders/{$shipment->order_id}")->assertOk()
            ->assertJsonPath('data.shipments.0.needs_decision', false)
            ->assertJsonPath('data.shipments.0.return_requested', true)
            ->assertJsonPath('data.shipments.0.return_cause', 'refused')
            ->assertJsonPath('data.shipments.0.return_text', 'Refusé par le client : le colis vous sera retourné')
            ->assertJsonPath('data.shipments.0.scheduled_date', $in3);
        $this->assertSame(1, DatabaseNotification::all()->filter(fn ($n) => str_starts_with($n->data['title'], 'Date de livraison changée'))->count());
    }

    public function test_a_webhook_created_before_order_updated_is_recreated_once(): void
    {
        $connection = $this->connect();
        $this->assertSame(CarrierConnections::WEBHOOK_EVENTS, $connection->setting('webhook_events'));
        $connection->forceFill(['settings' => ['fee_payer' => 'store']])->save(); // connexion d'avant order.updated

        $this->stub([self::API.'/orders?*' => Http::response(['data' => [], 'meta' => ['last_page' => 1]])]);
        $this->artisan('shipping:sync')->assertSuccessful();
        $this->artisan('shipping:sync')->assertSuccessful();

        $created = Http::recorded(fn (HttpRequest $r) => $r->url() === self::API.'/webhooks' && $r->method() === 'POST');
        $this->assertCount(2, $created); // connexion, puis une seule recréation
        $this->assertContains('order.updated', $created->last()[0]['events']);
        $this->assertSame(['store', CarrierConnections::WEBHOOK_EVENTS], [$connection->fresh()->setting('fee_payer'), $connection->fresh()->setting('webhook_events')]);
    }

    public function test_quotes_are_kept_a_few_minutes(): void
    {
        $this->connect();
        $order = $this->confirmedOrder();
        $asked = fn () => collect(Http::recorded())->filter(fn ($pair) => $pair[0]->url() === self::API.'/quotes')->count();

        $this->storeApi($this->store, 'GET', "orders/{$order->id}/shipping-quotes")->assertOk()->assertJsonPath('data.0.fee', 1200);
        $this->storeApi($this->store, 'GET', "orders/{$order->id}/shipping-quotes")->assertOk()->assertJsonPath('data.0.fee', 1200);
        $this->assertSame(1, $asked());

        $this->travel(11)->minutes();
        $this->storeApi($this->store, 'GET', "orders/{$order->id}/shipping-quotes")->assertOk();
        $this->assertSame(2, $asked());
    }

    public function test_quotes_say_when_the_carrier_can_deliver(): void
    {
        $this->connect();
        $order = $this->confirmedOrder();
        $tomorrow = now()->addDay()->toDateString();
        $this->stub([self::API.'/delivery-day' => Http::response(['data' => ['closed' => true, 'message' => 'Heure limite passée : livraison demain.', 'earliest_delivery_date' => $tomorrow]])]);

        $this->storeApi($this->store, 'GET', "orders/{$order->id}/shipping-quotes")->assertOk()
            ->assertJsonPath('data.0.earliest_date', $tomorrow)
            ->assertJsonPath('data.0.day_message', 'Heure limite passée : livraison demain.');
    }

    public function test_while_entering_an_order_the_company_whose_couriers_can_pick_up_now_is_suggested(): void
    {
        $this->connect();
        $angre = $this->place('Angré')->id;
        CarrierConnection::create(['store_id' => $this->store->id, 'driver' => 'manual', 'name' => 'Aaa Coursiers', 'status' => 'active']);

        // Jibiat (formule Pro) : trois livreurs libres près de la boutique
        $this->stub([self::API.'/quotes' => Http::response(Contract::example('quote-with-availability'))]);
        $carriers = $this->storeApi($this->store, 'POST', 'orders/delivery-options', ['place_id' => $angre])->assertOk()->json('data.carriers');
        $this->assertSame('Rapide Express', $carriers[0]['name']);
        $this->assertTrue($carriers[0]['suggested']);
        $this->assertSame('available', $carriers[0]['availability']['level']);
        $this->assertSame('Livreurs disponibles', $carriers[0]['availability']['label']);
        $this->assertSame(3, $carriers[0]['availability']['couriers_free']);
        $this->assertStringContainsString('3 livreurs libres', $carriers[0]['availability']['message']);
        $this->assertFalse($carriers[1]['suggested']);
        $this->assertNull($carriers[1]['availability']);

        // Le prix reste gardé ; la disponibilité, elle, ne vaut qu'une minute : redemandée pour ce trajet
        $options = fn () => $this->storeApi($this->store, 'POST', 'orders/delivery-options', ['place_id' => $angre])->assertOk()->json('data.carriers');
        $rapide = fn () => collect($options())->firstWhere('name', 'Rapide Express');

        // Un livreur rentre par ce quartier : suggéré aussi, avec son chemin retour
        $returning = Contract::example('availability');
        $this->travel(2)->minutes();
        $this->stub([self::API.'/availability*' => Http::response($returning)]);
        $first = $options()[0];
        $this->assertSame('Rapide Express', $first['name']);
        $this->assertTrue($first['suggested']);
        $this->assertSame(1500, $first['fee']);
        $this->assertSame(['Adjamé', 'Yopougon'], $first['availability']['return_trips'][0]['heads_to']);
        $asked = Http::recorded(fn (HttpRequest $r) => str_starts_with($r->url(), self::API.'/availability'))->last()[0]->url();
        $this->assertStringContainsString('delivery_place=', $asked);

        // Livreurs occupés : affiché, mais pas suggéré
        $this->travel(2)->minutes();
        $this->stub([self::API.'/availability*' => Http::response(['data' => Contract::example('webhook-availability-changed')['data']['availability']])]);
        $this->assertSame('busy', $rapide()['availability']['level']);
        $this->assertFalse($rapide()['suggested']);

        // Entreprise qui ne partage pas, version plus ancienne, niveau inconnu : rien d'affiché, rien de cassé
        $this->stub([self::API.'/quotes' => Http::response(Contract::example('quote'))]);
        foreach ([Http::response(Contract::example('availability-not-shared')), Http::response(['message' => 'Introuvable'], 404),
            Http::response(['data' => [...$returning['data'], 'level' => 'teleport']])] as $response) {
            $this->travel(2)->minutes();
            $this->stub([self::API.'/availability*' => $response]);
            $this->assertNull($rapide()['availability']);
            $this->assertFalse($rapide()['suggested']);
        }
    }

    public function test_the_orders_page_shows_the_couriers_available_now_and_the_webhook_refreshes_it(): void
    {
        $connection = $this->connect();
        $this->stub([self::API.'/availability' => Http::response(Contract::example('availability'))]);

        $data = $this->storeApi($this->store, 'GET', 'orders/carrier-availability')->assertOk()->json('data');
        $this->assertCount(1, $data);
        $this->assertSame('Rapide Express', $data[0]['name']);
        $this->assertSame('return_trip', $data[0]['availability']['level']);
        $this->assertTrue($data[0]['availability']['return_trips'][0]['in_progress']);

        // Gardée une minute : une seule question à Jibiat
        $this->storeApi($this->store, 'GET', 'orders/carrier-availability')->assertOk();
        $this->assertCount(1, Http::recorded(fn (HttpRequest $r) => $r->url() === self::API.'/availability'));

        // Webhook : la nouvelle disponibilité remplace aussitôt l'ancienne
        $hook = Contract::example('webhook-availability-changed');
        $this->webhook($connection, 'availability.changed', $hook['data'], 'evt-live')->assertOk();
        $this->storeApi($this->store, 'GET', 'orders/carrier-availability')->assertOk()->assertJsonPath('data.0.availability.level', 'busy');

        // L'entreprise ne partage plus (ou version sans disponibilité) : bandeau vide
        $this->travel(2)->minutes();
        $this->stub([self::API.'/availability' => Http::response(Contract::example('availability-not-shared'))]);
        $this->storeApi($this->store, 'GET', 'orders/carrier-availability')->assertOk()->assertJsonCount(0, 'data');
        $this->travel(2)->minutes();
        $this->stub([self::API.'/availability' => Http::response(['message' => 'Introuvable'], 404)]);
        $this->storeApi($this->store, 'GET', 'orders/carrier-availability')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_an_expired_proof_photo_link_is_asked_again(): void
    {
        $connection = $this->connect();
        $shipment = $this->ship($this->confirmedOrder(), $connection);
        $old = 'https://rapide.jibiat.com/photo?expires='.now()->subHour()->timestamp.'&signature=x';
        $fresh = 'https://rapide.jibiat.com/photo?expires='.now()->addDay()->timestamp.'&signature=y';
        $this->webhook($connection, 'order.status_changed', ['order' => $this->remoteOrder('delivered', ['amounts' => ['collected_amount' => 31500], 'proof' => ['photos' => [['type' => 'photo_delivery', 'url' => $old]]]])], 'evt-1')->assertOk();

        $this->storeApi($this->store, 'GET', "orders/{$shipment->order_id}")->assertJsonPath('data.shipments.0.proof_photo_url', '/api/v1/shipments/'.$shipment->id.'/proof');
        $this->stub([self::API.'/orders/LV-7K2M-QX9P' => Http::response(['data' => $this->remoteOrder('delivered', ['amounts' => ['collected_amount' => 31500], 'proof' => ['photos' => [['type' => 'photo_delivery', 'url' => $fresh]]]])])]);

        $this->storeApi($this->store, 'GET', "shipments/{$shipment->id}/proof")->assertRedirect($fresh);
        $this->assertSame($fresh, $shipment->fresh()->proof_photo_url);
    }

    public function test_the_carrier_label_is_printed_from_the_store_and_asked_again_when_expired(): void
    {
        $connection = $this->connect();
        $shipment = $this->ship($this->confirmedOrder(), $connection);
        $link = fn (int $expires, string $token) => "https://rapide.jibiat.com/etiquette-partagee/12/{$expires}/{$token}";
        $old = $link(now()->subHour()->timestamp, str_repeat('a', 40));
        $fresh = $link(now()->addDays(7)->timestamp, str_repeat('b', 40));
        $this->webhook($connection, 'order.status_changed', ['order' => $this->remoteOrder('confirmed', ['label_url' => $old])], 'evt-1')->assertOk();
        $this->storeApi($this->store, 'GET', "orders/{$shipment->order_id}")->assertJsonPath('data.shipments.0.label_url', '/api/v1/shipments/'.$shipment->id.'/label');

        // Lien expiré : redemandé à l'entreprise ; une course sans label_url (ancienne version) garde le dernier lien
        $this->stub([self::API.'/orders/LV-7K2M-QX9P' => Http::response(['data' => $this->remoteOrder('confirmed', ['label_url' => $fresh])])]);
        $this->storeApi($this->store, 'GET', "shipments/{$shipment->id}/label")->assertRedirect($fresh);
        $this->storeApi($this->store, 'GET', "shipments/{$shipment->id}/label")->assertRedirect($fresh);
        $without = $this->remoteOrder('picked_up');
        unset($without['label_url']);
        $this->webhook($connection, 'order.status_changed', ['order' => $without], 'evt-2')->assertOk();
        $this->assertSame($fresh, $shipment->fresh()->carrier_label_url);
    }

    public function test_carrier_zones_are_read_again_every_night(): void
    {
        $connection = $this->connect();
        $this->stub([self::API.'/zones' => Http::response(['data' => [
            ['id' => 1, 'parent_id' => null, 'name' => 'Cocody', 'is_shipping' => false, 'is_active' => true],
            ['id' => 2, 'parent_id' => 1, 'name' => 'Angré', 'is_shipping' => false, 'is_active' => true],
            ['id' => 4, 'parent_id' => null, 'name' => 'Plateau', 'is_shipping' => false, 'is_active' => true],
        ]])]);

        $this->artisan('shipping:zones')->assertSuccessful();

        $zones = CarrierZone::where('connection_id', $connection->id)->pluck('is_active', 'name');
        $this->assertSame([true, false], [$zones['Plateau'], $zones['Yopougon']]);
    }

    public function test_a_change_waiting_for_the_agency_is_applied_only_once_accepted(): void
    {
        $connection = $this->connect();
        $shipment = $this->ship($this->confirmedOrder(), $connection);
        $cod = $shipment->fresh()->cod_amount;
        $code = self::API.'/orders/LV-7K2M-QX9P';
        // L'entreprise fait valider les changements de prix : elle répond avec la course inchangée
        $this->stub(["PATCH {$code}" => fn () => Http::response(['data' => $this->remoteOrder('pending')])]);

        $this->storeApi($this->store, 'PATCH', "shipments/{$shipment->id}/carrier", ['items_amount' => 30000])->assertOk();
        $this->assertSame($cod, $shipment->fresh()->cod_amount);
        $this->assertStringContainsString('en attente de validation par l\'entreprise : montant à encaisser', $shipment->events()->reorder('id', 'desc')->first()->note);
        $this->storeApi($this->store, 'GET', "orders/{$shipment->order_id}")
            ->assertJsonPath('data.shipments.0.carrier_pending_change.labels', 'montant à encaisser');

        // Refusée par l'agence (webhook order.updated, « change_request ») : rien ne change, la boutique le sait
        $this->travel(1)->minutes();
        $this->webhook($connection, 'order.updated', ['order' => $this->remoteOrder('pending'), 'change' => [
            'type' => 'note', 'from_status' => null, 'to_status' => null, 'note' => 'Modification refusée par l\'agence : Appelez-nous', 'fields' => ['change_request'],
        ]], 'evt-refus')->assertOk();
        $this->assertNull($shipment->fresh()->carrier_pending_change);
        $this->assertSame($cod, $shipment->fresh()->cod_amount);
        $this->assertStringContainsString('Modification refusée par Rapide Express (montant à encaisser)', $shipment->events()->reorder('id', 'desc')->first()->note);
        $this->storeApi($this->store, 'GET', "orders/{$shipment->order_id}")->assertJsonPath('data.shipments.0.carrier_pending_change', null);

        // Nouvelle demande, acceptée : la course reprend le montant, celui de l'entreprise fait foi
        $this->storeApi($this->store, 'PATCH', "shipments/{$shipment->id}/carrier", ['items_amount' => 30000])->assertOk();
        $this->assertNotNull($shipment->fresh()->carrier_pending_change);
        $this->travel(1)->minutes();
        $this->webhook($connection, 'order.updated', ['order' => $this->remoteOrder('pending', ['amounts' => ['items_amount' => 30000, 'cod_amount' => 30000]]), 'change' => [
            'type' => 'edited', 'from_status' => null, 'to_status' => null, 'note' => null, 'fields' => ['items_amount', 'cod_amount'],
        ]], 'evt-ok')->assertOk();
        $this->assertNull($shipment->fresh()->carrier_pending_change);
        $this->assertSame(30000, $shipment->fresh()->cod_amount);
        $this->assertStringContainsString('Modification acceptée par Rapide Express : montant à encaisser', $shipment->events()->reorder('id', 'desc')->first()->note);
    }

    public function test_a_creation_without_clear_answer_is_sent_again_with_the_same_key(): void
    {
        Sleep::fake();
        $connection = $this->connect();
        $calls = 0;
        $this->stub(['POST '.self::API.'/orders' => function () use (&$calls) {
            return ++$calls === 1 ? Http::response(['message' => 'Erreur'], 502) : Http::response(['data' => $this->remoteOrder('pending')], 201);
        }]);

        $shipment = $this->ship($this->confirmedOrder(), $connection);
        $this->assertSame([2, 'LV-7K2M-QX9P'], [$calls, $shipment->carrier_tracking_code]);
        $keys = collect(Http::recorded())->map(fn ($pair) => $pair[0])->filter(fn (HttpRequest $r) => $r->method() === 'POST' && $r->url() === self::API.'/orders')
            ->map(fn (HttpRequest $r) => $r->header('Idempotency-Key')[0] ?? null)->unique()->values()->all();
        $this->assertSame([$shipment->idempotency_key], $keys);
    }

    public function test_a_creation_still_unanswered_is_kept_then_found_or_closed(): void
    {
        Sleep::fake();
        $connection = $this->connect();
        $found = [];
        $this->stub([
            'POST '.self::API.'/orders' => Http::response(['message' => 'Erreur'], 504),
            // Liste des courses : par référence (création sans réponse), sinon rien de modifié
            'GET '.self::API.'/orders*' => function (HttpRequest $r) use (&$found) {
                $ref = $r->data()['merchant_reference'] ?? null;

                return Http::response(['data' => $ref !== null && isset($found[$ref]) ? [$found[$ref]] : [], 'meta' => ['last_page' => 1]]);
            },
        ]);

        StockLevel::where('variant_id', $this->robe->variants[0]->id)->update(['on_hand' => 50]);

        // Pas de réponse après trois essais : la livraison reste « à confirmer », sans deuxième envoi possible
        $order = $this->confirmedOrder();
        $shipment = $this->ship($order, $connection);
        $this->assertSame([ShipmentDesk::UNCONFIRMED, null, ShipmentStatus::Requested], [$shipment->carrier_status, $shipment->carrier_tracking_code, $shipment->status]);
        $this->storeApi($this->store, 'GET', "orders/{$order->id}")->assertJsonPath('data.shipments.0.creation_unconfirmed', true);
        $this->storeApi($this->store, 'POST', "orders/{$order->id}/shipments", ['carrier_connection_id' => $connection->id])->assertStatus(422);
        $this->assertSame(OrderStatus::Confirmed, $order->fresh()->status);

        // La course existait bien chez l'entreprise : retrouvée par sa référence à la synchronisation
        $found[$shipment->reference()] = $this->remoteOrder('confirmed', ['tracking_code' => 'LV-AAAA-0001', 'merchant_reference' => $shipment->reference()]);
        app(CarrierEvents::class)->sync($connection->fresh());
        $this->assertSame(['LV-AAAA-0001', ShipmentStatus::Accepted], [$shipment->fresh()->carrier_tracking_code, $shipment->fresh()->status]);
        $this->assertSame(OrderStatus::Processing, $order->fresh()->status);
        $this->assertStringContainsString('Course retrouvée chez Rapide Express', $shipment->events()->where('note', 'like', 'Course retrouvée%')->sole()->note);

        // Retrouvée par un webhook qui porte sa référence
        $second = $this->ship($this->confirmedOrder(), $connection);
        $this->webhook($connection, 'order.status_changed', ['order' => $this->remoteOrder('pickup_assigned', ['tracking_code' => 'LV-BBBB-0002', 'merchant_reference' => $second->reference()])], 'evt-b')->assertOk();
        $this->assertSame(['LV-BBBB-0002', ShipmentStatus::AwaitingPickup], [$second->fresh()->carrier_tracking_code, $second->fresh()->status]);

        // Jamais créée : gardée pendant le délai, puis close, et la boutique peut la renvoyer
        $third = $this->ship($lost = $this->confirmedOrder(), $connection);
        app(CarrierEvents::class)->sync($connection->fresh());
        $this->assertSame(ShipmentStatus::Requested, $third->fresh()->status);
        $this->travel(ShipmentDesk::UNCONFIRMED_GIVE_UP_MINUTES + 1)->minutes();
        app(CarrierEvents::class)->sync($connection->fresh());
        $this->assertSame([ShipmentStatus::Cancelled, null], [$third->fresh()->status, $third->fresh()->carrier_tracking_code]);
        $this->stub(['POST '.self::API.'/orders' => Http::response(['data' => $this->remoteOrder('pending', ['tracking_code' => 'LV-CCCC-0003'])], 201)]);
        $this->assertSame('LV-CCCC-0003', $this->ship($lost->fresh(), $connection)->carrier_tracking_code);
    }

    public function test_the_store_acts_on_the_course_at_the_carrier(): void
    {
        $connection = $this->connect();
        $order = $this->confirmedOrder();
        $shipment = $this->ship($order, $connection);
        $code = self::API.'/orders/LV-7K2M-QX9P';
        $this->stub([
            "PATCH {$code}" => fn (HttpRequest $r) => Http::response(['data' => $this->edited($r, 'pending', ['delivery' => ['scheduled_date' => now()->addDay()->toDateString()]])]),
            "POST {$code}/notes" => Http::response(['data' => ['tracking_code' => 'LV-7K2M-QX9P']], 201),
        ]);
        $this->storeApi($this->store, 'GET', "orders/{$order->id}")->assertJsonPath('data.shipments.0.carrier_actions', ['edit' => 'all', 'decide' => false, 'return' => false, 'note' => true]);

        // Avant le ramassage : tout se modifie, le montant à encaisser suit
        $this->storeApi($this->store, 'PATCH', "shipments/{$shipment->id}/carrier", ['delivery_landmark' => 'Portail bleu', 'items_amount' => 30000])->assertOk();
        Http::assertSent(fn (HttpRequest $r) => $r->method() === 'PATCH' && $r->url() === $code && ($r->data()['delivery_landmark'] ?? null) === 'Portail bleu' && ($r->data()['items_amount'] ?? null) === 30000);
        $this->assertSame(30000, $shipment->fresh()->cod_amount);
        $this->assertStringContainsString('Course modifiée chez Rapide Express : repère, montant à encaisser', $shipment->events()->reorder('id', 'desc')->first()->note);

        // Commande modifiée dans la boutique : la course reprend l'adresse et le montant de la commande
        $order->forceFill(['shipping_address' => 'Cité Arcades, villa 12'])->save();
        $this->storeApi($this->store, 'PATCH', "shipments/{$shipment->id}/carrier", ['from_order' => true])->assertOk();
        Http::assertSent(fn (HttpRequest $r) => $r->method() === 'PATCH' && ($r->data()['delivery_address'] ?? null) === 'Cité Arcades, villa 12' && ($r->data()['items_amount'] ?? null) === 31500 && ! isset($r->data()['pickup_address']));

        $this->storeApi($this->store, 'POST', "shipments/{$shipment->id}/notes", ['note' => 'Appeler avant'])->assertOk();
        Http::assertSent(fn (HttpRequest $r) => $r->url() === "{$code}/notes" && $r['note'] === 'Appeler avant');
        // Avant le ramassage : pas de retour (on annule)
        $this->storeApi($this->store, 'POST', "shipments/{$shipment->id}/return-request")->assertStatus(422);

        // Échec de livraison : la boutique décide sans quitter Jibiat Marchand
        $this->webhook($connection, 'order.status_changed', ['order' => $this->remoteOrder('delivery_failed', ['needs_decision' => true, 'last_incident' => 'Client absent'])], 'evt-f')->assertOk();
        $this->storeApi($this->store, 'GET', "orders/{$order->id}")->assertJsonPath('data.shipments.0.carrier_actions.decide', true)
            ->assertJsonPath('data.shipments.0.carrier_actions.edit', 'delivery');
        $tomorrow = now()->addDay()->toDateString();
        $this->stub(["POST {$code}/decision" => Http::response(['data' => $this->remoteOrder('rescheduled', ['delivery' => ['scheduled_date' => $tomorrow], 'needs_decision' => false])])]);
        $this->storeApi($this->store, 'POST', "shipments/{$shipment->id}/decision", ['decision' => 'redeliver'])->assertJsonValidationErrors('date');
        $this->storeApi($this->store, 'POST', "shipments/{$shipment->id}/decision", ['decision' => 'redeliver', 'date' => $tomorrow, 'note' => 'Après 14 h'])->assertOk()
            ->assertJsonPath('data.status', 'rescheduled')->assertJsonPath('data.needs_decision', false);
        Http::assertSent(fn (HttpRequest $r) => $r->url() === "{$code}/decision" && $r['decision'] === 'redeliver' && $r['date'] === $tomorrow);
        $this->storeApi($this->store, 'POST', "shipments/{$shipment->id}/decision", ['decision' => 'return'])->assertStatus(422);

        // Colis récupéré : retour demandé ; refus de l'entreprise repris tel quel
        $this->stub(["POST {$code}/return-request" => Http::response(['message' => 'Retour impossible à ce stade.'], 422)]);
        $this->storeApi($this->store, 'POST', "shipments/{$shipment->id}/return-request", ['note' => 'Client a annulé'])->assertStatus(422)
            ->assertJsonFragment(['message' => 'Retour impossible à ce stade.']);
    }

    public function test_carrier_actions_need_a_connected_api_carrier(): void
    {
        $manual = app(CarrierConnections::class)->connectManual($this->store, 'Moto Express', '0700000099');
        $shipment = $this->ship($this->confirmedOrder(), $manual);

        $this->storeApi($this->store, 'GET', "orders/{$shipment->order_id}")->assertJsonPath('data.shipments.0.carrier_actions', null);
        $this->storeApi($this->store, 'POST', "shipments/{$shipment->id}/notes", ['note' => 'x'])->assertStatus(422);
    }

    public function test_payout_from_a_manual_carrier_is_entered_by_the_store(): void
    {
        $id = $this->storeApi($this->store, 'POST', 'carriers/manual', ['name' => 'Moto Express'])->assertCreated()->json('data.id');
        $first = $this->ship($this->confirmedOrder(), CarrierConnection::find($id));
        $second = $this->ship($this->confirmedOrder(), CarrierConnection::find($id));
        foreach ([$first, $second] as $shipment) {
            $this->storeApi($this->store, 'POST', "shipments/{$shipment->id}/status", ['status' => 'delivered', 'collected_amount' => 31500])->assertOk();
        }

        $this->storeApi($this->store, 'GET', 'carrier-balances')->assertJsonPath('data.0.carrier', 'Moto Express')
            ->assertJsonPath('data.0.is_api', false)->assertJsonPath('data.0.amount', 63000)->assertJsonPath('data.0.count', 2);

        // Le transporteur a gardé 1 500 F sur la première course
        $this->storeApi($this->store, 'POST', "carriers/{$id}/payouts", ['shipment_ids' => [$first->id], 'amount' => 30000, 'method' => 'wave', 'transaction_ref' => 'W-123'])
            ->assertCreated()->assertJsonPath('data.status', 'discrepancy')->assertJsonPath('data.difference', -1500);
        $this->storeApi($this->store, 'GET', 'carrier-balances')->assertJsonPath('data.0.amount', 31500)->assertJsonPath('data.0.count', 1);
        $this->storeApi($this->store, 'GET', 'carrier-payouts')->assertJsonPath('data.0.carrier', 'Moto Express')
            ->assertJsonPath('data.0.method', 'wave')->assertJsonPath('data.0.lines.0.order_reference', '#1001');

        // Course déjà reversée, ou d'un autre transporteur : refusée
        $this->storeApi($this->store, 'POST', "carriers/{$id}/payouts", ['shipment_ids' => [$first->id, $second->id], 'amount' => 63000])
            ->assertStatus(422)->assertJsonValidationErrors('shipment_ids');
        $this->storeApi($this->store, 'POST', "carriers/{$id}/payouts", ['shipment_ids' => [$second->id], 'amount' => 31500])
            ->assertCreated()->assertJsonPath('data.status', 'matched');
        $this->storeApi($this->store, 'GET', 'carrier-balances')->assertJsonPath('total', 0);

        // Réservé à qui gère les transporteurs
        $cashier = $this->addMember($this->store, User::factory()->create(), Role::Cashier);
        $this->actingAs($cashier);
        $this->storeApi($this->store, 'GET', 'carrier-balances')->assertForbidden();
    }

    public function test_manual_carrier_by_whatsapp(): void
    {
        $id = $this->storeApi($this->store, 'POST', 'carriers/manual', ['name' => 'Moto Express', 'phone' => '0102030405'])->assertCreated()->json('data.id');
        $order = $this->confirmedOrder();
        $shipment = $this->ship($order, CarrierConnection::find($id));

        $message = $this->storeApi($this->store, 'GET', "shipments/{$shipment->id}/message")->assertOk();
        $this->assertStringContainsString('#1001-1', $message->json('data.text'));
        $this->assertStringContainsString('À encaisser : 31 500 F', $message->json('data.text'));
        $this->assertStringStartsWith('https://wa.me/2250102030405?text=', $message->json('data.whatsapp_url'));

        $this->storeApi($this->store, 'POST', "shipments/{$shipment->id}/status", ['status' => 'in_transit'])->assertOk();
        $this->assertSame(OrderStatus::Shipped, $order->fresh()->status);
        $this->storeApi($this->store, 'POST', "shipments/{$shipment->id}/status", ['status' => 'delivered', 'collected_amount' => 31500])->assertOk();
        $this->assertSame([OrderStatus::Completed, 0], [$order->fresh()->status, $order->fresh()->amountDue()]);
        $this->storeApi($this->store, 'POST', "shipments/{$shipment->id}/status", ['status' => 'returned'])->assertStatus(422);
    }

    public function test_rules_and_permissions(): void
    {
        $connection = $this->connect();
        $pending = app(OrderDesk::class)->create($this->store, [
            'source' => 'whatsapp', 'customer_phone' => '+2250506070809', 'delivery_method' => 'delivery',
            'shipping_place_id' => $this->place('Angré')->id, 'items' => [['variant_id' => $this->robe->variants[0]->id, 'quantity' => 1]],
        ], $this->store->owner);
        $this->storeApi($this->store, 'POST', "orders/{$pending->id}/shipments", ['carrier_connection_id' => $connection->id])
            ->assertStatus(422)->assertJsonPath('message', 'Seule une commande confirmée peut être confiée à la livraison.');

        $order = $this->confirmedOrder();
        $this->ship($order, $connection);
        $this->storeApi($this->store, 'POST', "orders/{$order->id}/shipments", ['carrier_connection_id' => $connection->id])
            ->assertStatus(422)->assertJsonPath('message', 'Cette commande a déjà une livraison en cours.');

        // Transporteur qui refuse : la tentative n'est pas gardée
        $this->stub([self::API.'/orders' => Http::response(['message' => 'Données invalides', 'errors' => ['delivery_zone_id' => ['Zone inactive.']]], 422)]);
        $other = $this->confirmedOrder('Yopougon');
        $this->storeApi($this->store, 'POST', "orders/{$other->id}/shipments", ['carrier_connection_id' => $connection->id])
            ->assertStatus(422)->assertJsonPath('message', 'Zone inactive.');
        $this->assertSame(0, Shipment::where('order_id', $other->id)->count());

        $agent = $this->addMember($this->store, User::factory()->create(), Role::ConfirmationAgent);
        $this->logout();
        $this->actingAs($agent);
        $this->storeApi($this->store, 'GET', 'carriers')->assertForbidden();
        $this->storeApi($this->store, 'POST', "orders/{$other->id}/shipments", ['carrier_connection_id' => $connection->id])->assertForbidden();
    }

    public function test_stock_in_the_carrier_warehouse(): void
    {
        $connection = $this->connect();
        $connection->forceFill(['scopes' => [...$connection->scopes, 'stock:read']])->save();
        $this->robe->variants[0]->forceFill(['sku' => 'robe-s'])->save();
        $sku = 'ROBE-S';
        $this->stub([
            self::API.'/hubs' => Http::response(['data' => [['id' => 4, 'name' => 'Entrepôt Treichville', 'zone_id' => 9]]]),
            self::API.'/products*' => Http::response(['data' => [
                ['id' => 55, 'sku' => $sku, 'name' => 'Robe wax S', 'levels' => [['hub_id' => 4, 'on_hand' => 8, 'available' => 7], ['hub_id' => null, 'on_hand' => 2, 'available' => 2]]],
                ['id' => 56, 'sku' => 'INCONNU', 'name' => 'Autre', 'levels' => []],
            ], 'meta' => ['last_page' => 1]]),
        ]);

        // Première visite : aucun entrepôt choisi, la page demande où la boutique dépose
        $this->storeApi($this->store, 'GET', "carriers/{$connection->id}/stock")->assertOk()
            ->assertJsonPath('data.hub', null)->assertJsonPath('data.products', [])->assertJsonPath('data.hubs.0.current', false);
        $locationId = $this->storeApi($this->store, 'POST', "carriers/{$connection->id}/hubs", ['remote_hub_id' => '4'])->assertCreated()->json('data.id');
        $this->storeApi($this->store, 'POST', "carriers/{$connection->id}/hubs", ['remote_hub_id' => '99'])->assertStatus(422);

        $stock = $this->storeApi($this->store, 'GET', "carriers/{$connection->id}/stock")->assertOk();
        $stock->assertJsonPath('data.hubs.0.location_id', $locationId)
            ->assertJsonPath('data.products.0.variant_id', $this->robe->variants[0]->id)
            ->assertJsonPath('data.products.0.remote_on_hand', 8)
            ->assertJsonPath('data.products.0.local_on_hand', 0)
            ->assertJsonPath('data.products.0.difference', 8)
            ->assertJsonPath('data.products.1.variant_id', null)
            ->assertJsonPath('data.hub.name', 'Entrepôt Treichville')->assertJsonPath('data.hub.current', true)
            ->assertJsonPath('data.products.0.never_deposited', false)->assertJsonPath('data.products.1.never_deposited', true);

        // Le chiffre de l'entreprise fait foi : un geste aligne le stock de la boutique dans l'entrepôt
        $this->storeApi($this->store, 'POST', "carriers/{$connection->id}/stock/align", ['variant_id' => $this->robe->variants[0]->id])
            ->assertOk()->assertJsonPath('data.on_hand', 8);
        $this->storeApi($this->store, 'GET', "carriers/{$connection->id}/stock")->assertJsonPath('data.products.0.local_on_hand', 8)->assertJsonPath('data.products.0.difference', 0);
        $this->storeApi($this->store, 'POST', "carriers/{$connection->id}/stock/align", ['variant_id' => $this->robe->variants[1]->id])->assertStatus(422);

        // Historique d'un article : seulement cet entrepôt et ce produit
        $this->stub([self::API.'/stock/movements*' => Http::response(Contract::example('stock-movement-list'))]);
        $this->storeApi($this->store, 'GET', "carriers/{$connection->id}/stock/movements?product=55")->assertOk()->assertJsonPath('supported', true);
        Http::assertSent(fn (HttpRequest $r) => str_starts_with($r->url(), self::API.'/stock/movements') && $r['hub_id'] === '4' && $r['product_id'] === '55');

        // Expédition depuis l'entrepôt du transporteur : course préparée chez lui, avec ses identifiants produits
        $order = $this->confirmedOrder();
        $this->storeApi($this->store, 'POST', "orders/{$order->id}/shipments", ['carrier_connection_id' => $connection->id, 'origin_location_id' => $locationId])->assertCreated();
        Http::assertSent(fn (HttpRequest $r) => $r->url() === self::API.'/orders' && $r->method() === 'POST'
            && $r['pickup_hub_id'] === 4 && $r['items'][0]['product_id'] === 55 && ! isset($r['pickup_address']));
    }

    public function test_the_store_confirms_the_parcels_brought_back_by_the_courier(): void
    {
        $connection = $this->connect();
        $this->assertContains('return_handover.updated', CarrierConnections::WEBHOOK_EVENTS);
        $order = $this->confirmedOrder();
        $shipment = $this->ship($order, $connection);
        $this->webhook($connection, 'order.status_changed', ['order' => $this->remoteOrder('returning')], 'evt-r1')->assertOk();
        $stockBefore = $this->stock();

        // Le livreur arrive : remise du contrat, équipe prévenue
        $this->contractWebhook($connection, 'webhook-return-handover')->assertOk();
        $handover = CarrierReturnHandover::sole();
        $this->assertSame(['R-4821', 'pending', 'Moussa Koné', 2], [$handover->reference, $handover->status, $handover->courier_name, count($handover->parcels)]);
        $this->assertSame('Moussa Koné vous rapporte 2 colis', DatabaseNotification::all()->firstWhere('data.kind', 'return_handover')->data['title']);

        // Bandeau : la remise relue chez l'entreprise, le colis de la boutique relié à sa commande
        $this->stub([self::API.'/return-handovers' => Http::response(Contract::example('return-handover-list'))]);
        $list = $this->storeApi($this->store, 'GET', 'return-handovers')->assertOk()->json('data');
        $this->assertCount(1, $list);
        $this->assertSame($order->id, $list[0]['parcels'][0]['order_id']);
        $this->assertSame($order->fresh()->reference(), $list[0]['parcels'][0]['order_reference']);
        $this->assertNull($list[0]['parcels'][1]['order_id']); // course créée ailleurs
        $this->assertSame(1, DatabaseNotification::all()->where('data.kind', 'return_handover')->count()); // pas de doublon

        // « Tout reçu » : envoyé à l'entreprise ; le stock ne revient qu'avec le statut « Retournée » de la course
        $this->stub(['POST '.self::API.'/return-handovers/R-4821/confirm' => Http::response(Contract::example('return-handover-confirmed'))]);
        $this->storeApi($this->store, 'POST', "return-handovers/{$handover->id}/confirm")->assertOk()->assertJsonPath('data.status', 'confirmed');
        Http::assertSent(fn (HttpRequest $r) => $r->method() === 'POST' && $r->url() === self::API.'/return-handovers/R-4821/confirm');
        $this->assertSame($stockBefore, $this->stock());
        $this->webhook($connection, 'order.status_changed', ['order' => $this->remoteOrder('returned')], 'evt-r2')->assertOk();
        $this->assertSame('returned', $shipment->fresh()->status->value);
        $this->assertSame($stockBefore[0] + 2, $this->stock()[0]);

        // Plus listée chez l'entreprise : plus proposée
        $handover->refresh()->forceFill(['status' => 'pending'])->save();
        $this->stub([self::API.'/return-handovers' => Http::response(['data' => []])]);
        $this->assertSame([], $this->storeApi($this->store, 'GET', 'return-handovers')->assertOk()->json('data'));
        $this->assertSame('closed', $handover->fresh()->status);
    }

    public function test_parcels_missing_from_the_handover_are_reported_to_the_carrier(): void
    {
        $connection = $this->connect();
        $this->contractWebhook($connection, 'webhook-return-handover')->assertOk();
        $handover = CarrierReturnHandover::sole();

        $disputed = Contract::example('return-handover-confirmed');
        $disputed['data'] = ['status' => 'disputed', 'confirmed_at' => null, 'confirmed_via' => null, 'disputed_at' => now()->toIso8601String()] + $disputed['data'];
        $this->stub(['POST '.self::API.'/return-handovers/R-4821/dispute' => Http::response($disputed)]);
        $this->storeApi($this->store, 'POST', "return-handovers/{$handover->id}/dispute")->assertOk()->assertJsonPath('data.status', 'disputed');
        $this->assertSame('disputed', $handover->fresh()->status);

        // Entreprise plus ancienne, sans remise des retours : rien à afficher, pas d'erreur
        $this->stub([self::API.'/return-handovers' => Http::response(['message' => 'Introuvable'], 404)]);
        $this->assertSame([], $this->storeApi($this->store, 'GET', 'return-handovers')->assertOk()->json('data'));
    }

    public function test_the_store_reads_what_the_carrier_owes_and_says_how_to_be_paid(): void
    {
        $connection = $this->connect();
        $this->stub([
            self::API.'/balance/entries*' => Http::response(Contract::example('balance-entries')),
            self::API.'/balance' => Http::response(Contract::example('balance')),
            self::API.'/payment-methods' => Http::response(Contract::example('payment-method-list')),
        ]);

        // Solde tenu par l'entreprise, mouvements pas encore reversés, moyens de paiement
        $this->storeApi($this->store, 'GET', "carriers/{$connection->id}/money")->assertOk()
            ->assertJsonPath('data.supported', true)
            ->assertJsonPath('data.balance.unpaid_total', 57500)
            ->assertJsonPath('data.balance.available', 42500)
            ->assertJsonCount(3, 'data.entries')
            ->assertJsonPath('data.methods.0.is_preferred', true)
            ->assertJsonPath('data.max', Contract::PAYMENT_METHOD_MAX)
            ->assertJsonCount(count(Contract::PAYMENT_METHOD_TYPES), 'data.types');
        Http::assertSent(fn (HttpRequest $r) => str_starts_with($r->url(), self::API.'/balance/entries?unpaid=1'));

        // Ajout, changement, préféré, retrait : transmis à l'entreprise tels quels
        $this->stub(['POST '.self::API.'/payment-methods' => Http::response(Contract::example('payment-method-created'), 201)]);
        $this->storeApi($this->store, 'POST', "carriers/{$connection->id}/payment-methods", ['type' => 'bank', 'number' => 'CI008 01234', 'bank_name' => 'SGCI'])
            ->assertCreated()->assertJsonPath('data.status', 'pending');
        Http::assertSent(fn (HttpRequest $r) => $r->method() === 'POST' && $r->url() === self::API.'/payment-methods' && $r['bank_name'] === 'SGCI');
        $this->storeApi($this->store, 'POST', "carriers/{$connection->id}/payment-methods", ['type' => 'bank', 'number' => 'CI008'])->assertJsonValidationErrors('bank_name');
        $this->storeApi($this->store, 'POST', "carriers/{$connection->id}/payment-methods", ['type' => 'cash', 'number' => '0709980885'])->assertJsonValidationErrors('type');

        $this->stub([
            'PATCH '.self::API.'/payment-methods/13' => Http::response(Contract::example('payment-method-created')),
            'POST '.self::API.'/payment-methods/13/preferred' => Http::response(Contract::example('payment-method-created')),
            'DELETE '.self::API.'/payment-methods/13' => Http::response(null, 204),
        ]);
        $this->storeApi($this->store, 'PATCH', "carriers/{$connection->id}/payment-methods/13", ['holder_name' => 'Boutique Awa SARL'])->assertOk();
        $this->storeApi($this->store, 'POST', "carriers/{$connection->id}/payment-methods/13/preferred")->assertOk();
        $this->storeApi($this->store, 'DELETE', "carriers/{$connection->id}/payment-methods/13")->assertNoContent();

        // Refus de l'entreprise : son message est montré
        $this->stub(['POST '.self::API.'/payment-methods' => Http::response(['message' => 'Six moyens de paiement au plus.'], 422)]);
        $this->storeApi($this->store, 'POST', "carriers/{$connection->id}/payment-methods", ['type' => 'wave', 'number' => '0709980885'])
            ->assertStatus(422)->assertJsonPath('message', 'Six moyens de paiement au plus.');

        // Entreprise plus ancienne, sans ces adresses : pas d'erreur, le solde calculé ici reste la référence
        $this->stub([self::API.'/balance' => Http::response(['message' => 'Introuvable'], 404)]);
        $this->storeApi($this->store, 'GET', "carriers/{$connection->id}/money")->assertOk()->assertExactJson(['data' => ['supported' => false]]);

        // Entreprise sans API : rien à lire chez elle
        $manual = $this->storeApi($this->store, 'POST', 'carriers/manual', ['name' => 'Moto Express'])->json('data.id');
        $this->storeApi($this->store, 'GET', "carriers/{$manual}/money")->assertStatus(422);
    }

    public function test_an_order_for_another_city_goes_through_the_carrier_shipping_zone(): void
    {
        // L'entreprise a une zone « Expédition » (course jusqu'à la gare)
        $zones = Contract::example('zones');
        $zones['data'][] = ['id' => 90, 'name' => 'Expédition', 'parent_id' => null, 'place' => null, 'is_shipping' => true, 'is_active' => true];
        $this->fakeDeliveryApp();
        $this->stub([self::API.'/zones' => Http::response($zones)]);
        $id = $this->storeApi($this->store, 'POST', 'carriers/delivery-app', ['address' => 'rapide.jibiat.com', 'api_key' => self::KEY])->assertCreated()->json('data.id');
        $connection = CarrierConnection::findOrFail($id);

        $this->store->forceFill(['expedition_prepay' => false])->save();
        $order = $this->confirmedOrder('Bouaké');
        $this->assertTrue($order->isExpedition());

        // Devis : celui de la zone « Expédition », demandé à l'entreprise
        $this->stub(['POST '.self::API.'/quotes' => Http::response(Contract::example('quote'))]);
        $quote = collect($this->storeApi($this->store, 'GET', "orders/{$order->id}/shipping-quotes")->assertOk()->json('data'))->firstWhere('connection_id', $connection->id);
        $this->assertSame('Expédition', $quote['zone']);
        $this->assertNull($quote['error']);

        // Course : zone « Expédition » et ville de destination
        $shipped = Contract::example('order-shipped')['data'];
        $this->stub(['POST '.self::API.'/orders' => Http::response(['data' => array_replace_recursive($shipped, ['status' => 'pending', 'delivery' => ['shipping' => ['carrier' => null, 'reference' => null]], 'amounts' => ['shipping_fee' => null, 'collected_amount' => null]])], 201)]);
        $shipment = $this->ship($order, $connection);
        Http::assertSent(fn (HttpRequest $r) => $r->method() === 'POST' && $r->url() === self::API.'/orders'
            && $r['delivery_zone_id'] === 90 && $r['shipping_city'] === 'Bouaké' && ! isset($r['delivery_place']));

        // Colis déposé à la gare par l'entreprise : compagnie, ticket et frais notés sur la commande, qui reste
        // « expédiée » ; pas de dépense de caisse (retenue sur le reversement)
        $this->webhook($connection, 'order.status_changed', ['order' => $shipped], 'evt-exp')->assertOk();
        $order->refresh();
        $this->assertSame(['UTB', 'TK-88213', 2000, 'shipped'], [$order->expedition_company, $order->expedition_ticket, (int) $order->expedition_fee, $order->status->value]);
        $this->assertNotNull($order->expedition_dropped_at);
        $this->assertSame('delivered', $shipment->fresh()->status->value);
        $this->assertSame(0, CashMovement::where('category', 'transport')->count());

        // Ville livrée directement : jamais la zone « Expédition »
        $this->assertNotSame('Expédition', app(CarrierConnections::class)->zoneForPlace($connection, $this->place('Angré')->id)?->name);
    }

    public function test_a_change_is_previewed_and_the_carrier_says_when_it_waits(): void
    {
        $connection = $this->connect();
        $shipment = $this->ship($this->confirmedOrder(), $connection);
        $code = self::API.'/orders/'.$shipment->carrier_tracking_code;
        $cod = $shipment->cod_amount;

        // Aperçu : demandé à l'entreprise, rien n'est enregistré
        $this->stub(["POST {$code}/edit-preview" => Http::response(Contract::example('order-edit-preview'))]);
        $this->storeApi($this->store, 'POST', "shipments/{$shipment->id}/carrier-preview", ['items_amount' => 30000])->assertOk()
            ->assertJsonPath('data.supported', true)->assertJsonPath('data.needs_approval', true)->assertJsonPath('data.fees.to', 2000);
        Http::assertSent(fn (HttpRequest $r) => $r->method() === 'POST' && $r->url() === "{$code}/edit-preview" && $r['items_amount'] === 30000);
        $this->assertNull($shipment->fresh()->carrier_pending_change);

        // L'entreprise dit elle-même que la modification attend (pending_change), avec le nouveau tarif
        $this->stub(["PATCH {$code}" => Http::response(Contract::example('order-change-pending'))]);
        $this->storeApi($this->store, 'PATCH', "shipments/{$shipment->id}/carrier", ['delivery_landmark' => 'Face pharmacie'])->assertOk()
            ->assertJsonPath('data.carrier_pending_change.fees', ['from' => 1500, 'to' => 2000]);
        $this->assertSame($cod, $shipment->fresh()->cod_amount);

        // Plus rien en attente chez elle et la course n'a pas changé : refusée, même sans le webhook de refus
        $shipment->forceFill(['carrier_pending_change' => ['fields' => ['items_amount' => 30000], 'labels' => 'montant à encaisser', 'requested_at' => now()->toIso8601String()]])->save();
        $this->travel(1)->minutes();
        $this->webhook($connection, 'order.updated', ['order' => $this->remoteOrder('pending', ['pending_change' => null]), 'change' => [
            'type' => 'note', 'from_status' => null, 'to_status' => null, 'note' => null, 'fields' => ['delivery_landmark'],
        ]], 'evt-clos')->assertOk();
        $this->assertNull($shipment->fresh()->carrier_pending_change);
        $this->assertStringContainsString('Modification refusée par Rapide Express', $shipment->events()->reorder('id', 'desc')->first()->note);

        // Entreprise plus ancienne, sans aperçu : l'enregistrement se fait directement
        $this->stub(["POST {$code}/edit-preview" => Http::response(['message' => 'Introuvable'], 404)]);
        $this->storeApi($this->store, 'POST', "shipments/{$shipment->id}/carrier-preview", ['items_amount' => 30000])->assertOk()
            ->assertExactJson(['data' => ['supported' => false]]);
    }

    public function test_a_returning_parcel_leaves_with_the_new_delivery(): void
    {
        $connection = $this->connect();
        $order = $this->confirmedOrder();
        $parcel = Contract::example('returning-parcel-list')['data'][0];

        // Proposés à l'envoi : les colis en retour chez l'entreprise qui contiennent un article de la commande
        $this->stub([self::API.'/returning-parcels*' => Http::response(Contract::example('returning-parcel-list'))]);
        $this->storeApi($this->store, 'GET', "orders/{$order->id}/returning-parcels?carrier_connection_id={$connection->id}")->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.tracking_code', $parcel['tracking_code'])->assertJsonPath('data.0.content', $parcel['content']);
        Http::assertSent(fn (HttpRequest $r) => $r->method() === 'GET' && str_starts_with($r->url(), self::API.'/returning-parcels')
            && str_contains(urldecode($r->url()), 'items[0][label]='.$order->items->first()->label()));

        // Choisi : la course est créée avec son code, elle commence « récupérée » chez l'entreprise
        $this->stub(['POST '.self::API.'/orders' => Http::response(['data' => $this->remoteOrder('picked_up', ['reassigned_from' => $parcel['tracking_code']])], 201)]);
        $id = $this->storeApi($this->store, 'POST', "orders/{$order->id}/shipments", ['carrier_connection_id' => $connection->id, 'reuse_tracking_code' => strtolower($parcel['tracking_code'])])
            ->assertCreated()->json('data.id');
        Http::assertSent(fn (HttpRequest $r) => $r->method() === 'POST' && $r->url() === self::API.'/orders' && $r['reuse_tracking_code'] === $parcel['tracking_code']);
        $shipment = Shipment::findOrFail($id);
        $this->assertSame(ShipmentStatus::InTransit, $shipment->status);
        $this->assertStringContainsString('avec le colis en retour '.$parcel['tracking_code'], $shipment->events()->reorder('id')->first()->note);

        // Entreprise plus ancienne ou injoignable : rien à proposer, l'envoi reste possible
        $this->stub([self::API.'/returning-parcels*' => Http::response(['message' => 'Introuvable'], 404)]);
        $this->storeApi($this->store, 'GET', "orders/{$order->id}/returning-parcels?carrier_connection_id={$connection->id}")->assertOk()->assertExactJson(['data' => []]);
        $this->stub([self::API.'/returning-parcels*' => Http::response('', 503)]);
        $this->storeApi($this->store, 'GET', "orders/{$order->id}/returning-parcels?carrier_connection_id={$connection->id}")->assertOk()->assertExactJson(['data' => []]);
    }

    public function test_the_store_declares_products_and_follows_its_stock_at_the_carrier(): void
    {
        $connection = $this->connect();
        $connection->forceFill(['scopes' => [...$connection->scopes, 'stock:read']])->save();
        $this->assertContains('stock.low', CarrierConnections::WEBHOOK_EVENTS);
        $variant = $this->robe->variants[0];
        $variant->forceFill(['sku' => 'SAC-CUIR'])->save();
        $this->stub([
            self::API.'/hubs' => Http::response(['data' => [['id' => 2, 'name' => 'Entrepôt Cocody', 'zone_id' => 9]]]),
            'POST '.self::API.'/products' => Http::response(Contract::example('product-created'), 201),
            self::API.'/products*' => Http::response(Contract::example('product-list')),
            self::API.'/stock/movements*' => Http::response(Contract::example('stock-movement-list')),
        ]);

        // L'entreprise ne connaît pas encore cette référence : proposée à la déclaration
        $this->storeApi($this->store, 'POST', "carriers/{$connection->id}/hubs", ['remote_hub_id' => '2'])->assertCreated();
        $this->storeApi($this->store, 'GET', "carriers/{$connection->id}/stock")->assertOk()
            ->assertJsonPath('data.products.0.is_low', false)->assertJsonPath('data.to_declare.0.variant_id', $variant->id);
        $this->storeApi($this->store, 'POST', "carriers/{$connection->id}/stock/products", ['variant_id' => $variant->id])->assertCreated()
            ->assertJsonPath('data.remote_id', '32')->assertJsonPath('data.sku', 'SAC-CUIR');
        Http::assertSent(fn (HttpRequest $r) => $r->method() === 'POST' && $r->url() === self::API.'/products' && $r['sku'] === 'SAC-CUIR' && $r['name'] === $variant->fullTitle());
        $this->assertSame('32', CarrierProductMapping::where('variant_id', $variant->id)->value('remote_product_id'));

        // Sans référence, la variante ne peut pas être reconnue chez l'entreprise
        $this->robe->variants[1]->forceFill(['sku' => null])->save();
        $this->storeApi($this->store, 'POST', "carriers/{$connection->id}/stock/products", ['variant_id' => $this->robe->variants[1]->id])->assertJsonValidationErrors('variant_id');

        // Mouvements lus chez l'entreprise ; une entreprise plus ancienne ne les donne pas
        $this->storeApi($this->store, 'GET', "carriers/{$connection->id}/stock/movements")->assertOk()->assertJsonPath('supported', true)
            ->assertJsonCount(2, 'data')->assertJsonPath('data.0.type_label', 'Livré')->assertJsonPath('data.0.change', -1)->assertJsonPath('data.1.note', 'Dépôt du lundi');
        $this->stub([self::API.'/stock/movements*' => Http::response(['message' => 'Introuvable'], 404)]);
        $this->storeApi($this->store, 'GET', "carriers/{$connection->id}/stock/movements")->assertOk()->assertExactJson(['data' => [], 'supported' => false]);

        // Stock bas à l'entrepôt : l'équipe est prévenue
        $this->contractWebhook($connection, 'webhook-stock-low')->assertOk();
        $notice = DatabaseNotification::all()->firstWhere('data.kind', 'low_stock');
        $this->assertSame('Stock bas chez Rapide Express', $notice->data['title']);
        $this->assertStringContainsString('Robe wax M : 3 disponibles', $notice->data['body']);
    }

    public function test_the_store_announces_a_drop_off_and_gets_back_the_counted_stock(): void
    {
        $connection = $this->connect();
        $connection->forceFill(['scopes' => [...$connection->scopes, 'stock:read', 'stock:write']])->save();
        $this->assertContains('stock.arrival_received', CarrierConnections::WEBHOOK_EVENTS);
        [$s, $m] = $this->robe->variants;
        $s->forceFill(['sku' => 'ROBE-WAX-S'])->save();
        $m->forceFill(['sku' => 'ROBE-WAX-M'])->save();
        CarrierProductMapping::create(['store_id' => $this->store->id, 'connection_id' => $connection->id, 'variant_id' => $s->id, 'remote_product_id' => '31']);
        $hub = StockLocation::create(['store_id' => $this->store->id, 'name' => 'Entrepôt Cocody', 'type' => StockLocationType::CarrierHub, 'carrier_connection_id' => $connection->id, 'remote_hub_id' => '3', 'is_active' => true, 'priority' => 5]);
        // Une commande attend du stock (envoi automatique refusé)
        $waiting = $this->confirmedOrder();
        app(OrderDesk::class)->log($waiting, 'auto_assignment_failed', ['to' => 'personne', 'error' => DeliveryAdvisor::NO_STOCK], null, 'system');
        $this->stub([
            'POST '.self::API.'/products' => Http::response(Contract::example('product-created'), 201),
            'POST '.self::API.'/stock/arrivals' => Http::response(Contract::example('stock-arrival-announced'), 201),
            self::API.'/stock/arrivals*' => Http::response(Contract::example('stock-arrival-list')),
        ]);

        // Quantités proposées : la commande en attente passe en tête
        $this->storeApi($this->store, 'GET', "carriers/{$connection->id}/arrivals")->assertOk()
            ->assertJsonPath('waiting_orders.0.id', $waiting->id)->assertJsonPath('suggestions.0.variant_id', $s->id)
            ->assertJsonPath('suggestions.0.waiting', 2)->assertJsonPath('suggestions.0.declared', true);

        // Annonce : la taille M, inconnue de l'entreprise, y est déclarée d'abord
        $this->storeApi($this->store, 'POST', "carriers/{$connection->id}/arrivals", [
            'expected_date' => today()->addDay()->toDateString(), 'note' => 'Je passe vers 10 h',
            'lines' => [['variant_id' => $s->id, 'quantity' => 20], ['variant_id' => $m->id, 'quantity' => 10]],
        ])->assertCreated()->assertJsonPath('data.reference', 'ARR-0012')->assertJsonPath('data.status', 'announced');
        Http::assertSent(fn (HttpRequest $r) => $r->method() === 'POST' && $r->url() === self::API.'/products' && $r['sku'] === 'ROBE-WAX-M');
        Http::assertSent(fn (HttpRequest $r) => $r->method() === 'POST' && $r->url() === self::API.'/stock/arrivals'
            && Contract::validateRequest('POST', '/stock/arrivals', $r->data()) === []
            && $r['hub_id'] === 3 && $r['lines'] === [['product_id' => 31, 'quantity' => 20], ['product_id' => 32, 'quantity' => 10]]);
        $this->assertSame('32', CarrierProductMapping::where('variant_id', $m->id)->value('remote_product_id'));
        $this->storeApi($this->store, 'POST', "carriers/{$connection->id}/arrivals", ['expected_date' => today()->subDay()->toDateString(), 'lines' => [['variant_id' => $s->id, 'quantity' => 1]]])
            ->assertJsonValidationErrors('expected_date');

        // Dépôt encore attendu : on change le jour et les quantités
        $this->stub(['PATCH '.self::API.'/stock/arrivals/12' => Http::response(Contract::example('stock-arrival-announced'))]);
        $local = CarrierArrival::where('remote_id', '12')->sole();
        $this->storeApi($this->store, 'PATCH', "carriers/{$connection->id}/arrivals/{$local->id}", [
            'expected_date' => today()->addDays(2)->toDateString(), 'lines' => [['variant_id' => $s->id, 'quantity' => 25]],
        ])->assertOk()->assertJsonPath('data.status', 'announced');
        Http::assertSent(fn (HttpRequest $r) => $r->method() === 'PATCH' && $r->url() === self::API.'/stock/arrivals/12'
            && Contract::validateRequest('PATCH', '/stock/arrivals/12', $r->data()) === []
            && $r['lines'] === [['product_id' => 31, 'quantity' => 25]] && $r['expected_date'] === today()->addDays(2)->toDateString());

        // Pas encore reçu le surlendemain : l'équipe est prévenue une fois
        $this->travel(2)->days();
        $this->assertSame(1, app(CarrierArrivals::class)->notifyLate());
        $this->assertSame(0, app(CarrierArrivals::class)->notifyLate());
        $this->assertNotNull(DatabaseNotification::all()->firstWhere('data.kind', 'carrier_arrival_late'));
        $this->travelBack();

        // L'entreprise a compté : le stock de l'entrepôt est mis à jour une seule fois, la commande repart
        Bus::fake([AutoAssignOrder::class]);
        $this->contractWebhook($connection, 'webhook-stock-arrival-received')->assertOk();
        $this->contractWebhook($connection, 'webhook-stock-arrival-received')->assertOk();
        $level = fn ($variant) => (int) StockLevel::where('location_id', $hub->id)->where('variant_id', $variant->id)->value('on_hand');
        $this->assertSame([20, 9], [$level($s), $level($m)]);
        Bus::assertDispatchedTimes(AutoAssignOrder::class, 1);
        $arrival = CarrierArrival::where('remote_id', '12')->sole();
        $this->assertSame(['received', 35], [$arrival->status, $arrival->received_total]);
        $notice = DatabaseNotification::all()->firstWhere('data.kind', 'carrier_arrival_received');
        $this->assertStringContainsString('Robe wax L : 9 sur 10', $notice->data['body']);
        $this->assertStringContainsString('1 commande(s)', $notice->data['body']);
        $this->assertSame("/gestion/livraisons/entreprises/{$connection->id}/stock?onglet=depots", $notice->data['url']);
        $this->storeApi($this->store, 'POST', "carriers/{$connection->id}/arrivals/{$arrival->id}/cancel")->assertStatus(422);
    }

    public function test_the_store_reads_its_delivery_statistics_at_the_carrier(): void
    {
        $connection = $this->connect();
        $this->stub([
            self::API.'/reports/summary*' => Http::response(Contract::example('report-summary')),
            self::API.'/reports/deliveries*' => Http::response(Contract::example('report-deliveries')),
        ]);

        $this->storeApi($this->store, 'GET', "carriers/{$connection->id}/report?days=7")->assertOk()
            ->assertJsonPath('data.supported', true)->assertJsonPath('data.days', 7)
            ->assertJsonPath('data.summary.counts.delivered', 39)->assertJsonPath('data.summary.amounts.net_to_merchant', 520500)
            ->assertJsonPath('data.deliveries.first_attempt_rate', 87.2)->assertJsonPath('data.deliveries.failure_reasons.0.label', 'Client injoignable')
            ->assertJsonPath('data.deliveries.zones.1.name', 'Yopougon');
        Http::assertSent(fn (HttpRequest $r) => str_starts_with($r->url(), self::API.'/reports/deliveries')
            && str_contains($r->url(), 'from='.today()->subDays(6)->toDateString()) && str_contains($r->url(), 'to='.today()->toDateString()));

        // Entreprise plus ancienne : le point de la période seul
        $this->stub([self::API.'/reports/deliveries*' => Http::response(['message' => 'Introuvable'], 404)]);
        $this->storeApi($this->store, 'GET', "carriers/{$connection->id}/report")->assertOk()
            ->assertJsonPath('data.days', 30)->assertJsonPath('data.deliveries', null)->assertJsonPath('data.summary.counts.total', 48);
        $this->storeApi($this->store, 'GET', "carriers/{$connection->id}/report?days=400")->assertJsonValidationErrors('days');
    }

    public function test_the_store_sets_its_pickup_place_and_report_rhythm_at_the_carrier(): void
    {
        $connection = $this->connect();
        $this->stub([
            'PUT '.self::API.'/pickup-location' => Http::response(Contract::example('pickup-location')),
            'PUT '.self::API.'/report-schedule' => Http::response(Contract::example('report-schedule')),
            self::API.'/pickup-location' => Http::response(Contract::example('pickup-location')),
            self::API.'/report-schedule' => Http::response(Contract::example('report-schedule')),
        ]);

        $this->storeApi($this->store, 'GET', "carriers/{$connection->id}/company-settings")->assertOk()
            ->assertJsonPath('data.supported', true)->assertJsonPath('data.pickup.zone.name', 'Cocody › Angré')
            ->assertJsonPath('data.schedule.reports.daily.send_time', '19:00');

        // Adresse seule : la position et la zone ne partent pas
        $this->storeApi($this->store, 'PUT', "carriers/{$connection->id}/pickup-location", ['address' => 'Rue des jardins', 'landmark' => null])
            ->assertOk()->assertJsonPath('data.landmark', 'Face à la pharmacie');
        Http::assertSent(fn (HttpRequest $r) => $r->method() === 'PUT' && $r->url() === self::API.'/pickup-location' && $r->data() === ['address' => 'Rue des jardins']);
        // Position, puis confirmation de la zone trouvée par l'entreprise
        $this->storeApi($this->store, 'PUT', "carriers/{$connection->id}/pickup-location", ['lat' => 5.34, 'lng' => -4.08, 'accuracy' => 12, 'zone_id' => 14])->assertOk();
        Http::assertSent(fn (HttpRequest $r) => $r->method() === 'PUT' && $r->url() === self::API.'/pickup-location' && ($r->data()['zone_id'] ?? null) === 14 && $r->data()['lat'] === 5.34);
        $this->storeApi($this->store, 'PUT', "carriers/{$connection->id}/pickup-location", ['zone_id' => 14])->assertJsonValidationErrors('lat');

        $rhythm = ['phone' => '+2250709980885', 'reports' => ['daily' => ['active' => true, 'send_time' => '19:00'], 'weekly' => ['active' => false, 'send_time' => '09:00', 'weekday' => 1]]];
        $this->storeApi($this->store, 'PUT', "carriers/{$connection->id}/report-schedule", $rhythm)->assertOk()->assertJsonPath('data.reports.daily.active', true);
        Http::assertSent(fn (HttpRequest $r) => $r->method() === 'PUT' && $r->url() === self::API.'/report-schedule' && $r->data() == $rhythm);
        $this->storeApi($this->store, 'PUT', "carriers/{$connection->id}/report-schedule", ['reports' => ['daily' => ['active' => true, 'send_time' => '25h']]])->assertJsonValidationErrors('reports.daily.send_time');

        // Entreprise plus ancienne : ni lieu de ramassage ni rythme, sans erreur
        $this->stub([
            self::API.'/pickup-location' => Http::response(['message' => 'Introuvable'], 404),
            self::API.'/report-schedule' => Http::response(['message' => 'Introuvable'], 404),
        ]);
        $this->storeApi($this->store, 'GET', "carriers/{$connection->id}/company-settings")->assertOk()
            ->assertJsonPath('data.pickup', null)->assertJsonPath('data.schedule', null);
    }

    public function test_the_carrier_labels_of_several_orders_come_on_one_page(): void
    {
        $connection = $this->connect();
        $first = $this->confirmedOrder();
        $second = $this->confirmedOrder();
        $unshipped = app(OrderDesk::class)->create($this->store, [
            'source' => 'whatsapp', 'customer_name' => 'Awa Koné', 'customer_phone' => '+2250506070810', 'delivery_method' => 'delivery',
            'shipping_place_id' => $this->place('Angré')->id, 'shipping_address' => 'Cité Arcades', 'confirmed' => true,
            'items' => [['variant_id' => $this->robe->variants[1]->id, 'quantity' => 1]],
        ], $this->store->owner);
        $code = $this->ship($first, $connection)->carrier_tracking_code;
        $this->stub([self::API.'/orders' => Http::response(['data' => ['id' => 984, 'tracking_code' => 'LV-2B4D-RT6W'] + $this->remoteOrder('pending')], 201)]);
        $this->ship($second, $connection);
        $this->stub([self::API.'/labels' => Http::response(Contract::example('label-batch'))]);

        // Deux courses chez l'entreprise ; la commande non confiée et le code refusé par l'entreprise sont comptés à part
        $this->storeApi($this->store, 'POST', 'shipments/carrier-labels', ['order_ids' => [$first->id, $second->id, $unshipped->id]])->assertOk()
            ->assertJsonCount(1, 'data.links')->assertJsonPath('data.links.0.carrier', $connection->name)
            ->assertJsonPath('data.links.0.url', Contract::example('label-batch')['data']['url'])->assertJsonPath('data.links.0.count', 3)
            ->assertJsonPath('data.skipped', 2);
        Http::assertSent(fn (HttpRequest $r) => $r->url() === self::API.'/labels' && $r->data()['tracking_codes'] === [$code, 'LV-2B4D-RT6W']);

        // Entreprise plus ancienne ou aucune course : pas de lien, pas d'erreur
        $this->stub([self::API.'/labels' => Http::response(['message' => 'Introuvable'], 404)]);
        $this->storeApi($this->store, 'POST', 'shipments/carrier-labels', ['order_ids' => [$first->id]])->assertOk()->assertJsonPath('data.links', [])->assertJsonPath('data.skipped', 1);
        $this->storeApi($this->store, 'POST', 'shipments/carrier-labels', ['order_ids' => [$unshipped->id]])->assertOk()->assertJsonPath('data.skipped', 1);
        $this->storeApi($this->store, 'POST', 'shipments/carrier-labels', ['order_ids' => []])->assertJsonValidationErrors('order_ids');
    }
}
