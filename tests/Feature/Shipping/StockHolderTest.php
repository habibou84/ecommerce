<?php

namespace Tests\Feature\Shipping;

use App\Enums\StockLocationType;
use App\Models\CarrierConnection;
use App\Models\Conversation;
use App\Models\Courier;
use App\Models\CourierPayRule;
use App\Models\Order;
use App\Models\OutboundMessage;
use App\Models\Place;
use App\Models\Product;
use App\Models\StockLevel;
use App\Models\StockLocation;
use App\Models\Store;
use App\Services\Catalog\CatalogWriter;
use App\Services\Orders\OrderDesk;
use App\Services\Places\Places;
use App\Services\Shipping\DeliveryAdvisor;
use App\Services\Stock\StockKeeper;
use App\Services\WhatsApp\CustomerMessenger;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Envoi automatique à l'entreprise de livraison qui garde le stock (son entrepôt) : elle passe avant mes livreurs,
 * la commande n'est jamais coupée en deux, le stock manquant est signalé et le client apprend son jour de livraison.
 */
class StockHolderTest extends TestCase
{
    private Store $store;

    private Product $robe;

    private CarrierConnection $express;

    private StockLocation $hub;

    private StockLocation $shop;

    protected function setUp(): void
    {
        parent::setUp();
        $this->store = $this->createStore(['slug' => 'awa', 'name' => 'Awa Mode']);
        app(Places::class)->provisionDefaultZone($this->store);
        $this->robe = app(CatalogWriter::class)->save($this->store, null, ['title' => 'Robe wax', 'variants' => [['price' => 15000, 'on_hand' => 2]]]);
        $this->actingAs($this->store->owner);
        $this->shop = StockLocation::forStore($this->store->id)->sole();

        $rule = CourierPayRule::create(['store_id' => $this->store->id, 'name' => 'Course', 'type' => 'per_delivery', 'amount' => 1500]);
        Courier::create(['store_id' => $this->store->id, 'name' => 'Koffi', 'phone' => '+2250102030405', 'status' => 'active', 'is_available' => true, 'pay_rule_id' => $rule->id]);
        $this->express = CarrierConnection::findOrFail($this->storeApi($this->store, 'POST', 'carriers/manual', ['name' => 'Jibiat Express', 'phone' => '0708091011'])->assertCreated()->json('data.id'));
        // Entrepôt de Jibiat Express, avec 5 robes
        $this->hub = StockLocation::create(['store_id' => $this->store->id, 'name' => 'Entrepôt Jibiat Express', 'type' => StockLocationType::CarrierHub, 'carrier_connection_id' => $this->express->id, 'is_active' => true, 'priority' => 5]);
        app(StockKeeper::class)->adjust(null, $this->robe->variants[0], $this->hub, 5);

        $this->storeApi($this->store, 'PATCH', 'shipping-rules', ['assignment_mode' => 'auto', 'dispatch_default' => 'stock_holder'])->assertOk()
            ->assertJsonPath('dispatch_default', 'stock_holder')->assertJsonPath('announce_delivery_day', true)->assertJsonPath('stock_delay_notice', false)
            ->assertJsonPath('stock_holders.0.carrier', 'Jibiat Express');
    }

    private function order(int $quantity, ?int $locationId = null): Order
    {
        return app(OrderDesk::class)->create($this->store, [
            'source' => 'whatsapp', 'customer_name' => 'Fatou Bamba', 'customer_phone' => '+2250506070809', 'delivery_method' => 'delivery',
            'shipping_place_id' => Place::whereNull('store_id')->where('name', 'Angré')->value('id'), 'confirmed' => true, 'location_id' => $locationId,
            'items' => [['variant_id' => $this->robe->variants[0]->id, 'quantity' => $quantity]],
        ], $this->store->owner)->fresh(['shipments', 'events']);
    }

    private function reserved(StockLocation $location): int
    {
        return (int) StockLevel::where('location_id', $location->id)->where('variant_id', $this->robe->variants[0]->id)->value('reserved');
    }

    public function test_the_company_holding_the_stock_delivers_before_my_couriers(): void
    {
        // Stock déjà réservé dans l'entrepôt : l'entreprise livre, au départ de son entrepôt
        $order = $this->order(1, $this->hub->id);
        $shipment = $order->shipments->sole();
        $this->assertSame([$this->express->id, $this->hub->id], [$shipment->carrier_connection_id, $shipment->origin_location_id]);
        $this->assertTrue($order->events->contains(fn ($e) => $e->type === 'auto_assigned' && $e->data['to'] === 'Jibiat Express'));

        // Stock chez moi au complet : mon livreur, comme avant
        $mine = $this->order(1);
        $this->assertSame('Koffi', $mine->shipments->sole()->courier?->name);

        // « Mes livreurs » par défaut : l'entrepôt n'y change rien
        $this->storeApi($this->store, 'PATCH', 'shipping-rules', ['dispatch_default' => 'own_courier'])->assertOk();
        $this->assertSame('Koffi', $this->order(1, $this->hub->id)->shipments->sole()->courier?->name);
        $this->storeApi($this->store, 'PATCH', 'shipping-rules', ['dispatch_default' => 'nobody'])->assertStatus(422);
    }

    public function test_the_order_moves_whole_to_the_warehouse_that_has_everything(): void
    {
        // 3 robes : la boutique n'en a que 2 (vente en rupture permise), l'entrepôt en a 5 → tout part de l'entrepôt
        $this->robe->forceFill(['allow_backorder' => true])->save();
        $order = $this->order(3);
        $shipment = $order->shipments->sole();
        $this->assertSame([$this->express->id, $this->hub->id, $this->hub->id], [$shipment->carrier_connection_id, $shipment->origin_location_id, $order->fresh()->location_id]);
        $this->assertSame([0, 3], [$this->reserved($this->shop), $this->reserved($this->hub)]);
    }

    public function test_missing_stock_keeps_the_order_and_warns_the_team(): void
    {
        // 9 robes : ni la boutique ni l'entrepôt n'ont tout → personne, l'équipe est prévenue, rien n'est coupé
        $this->robe->forceFill(['allow_backorder' => true])->save();
        $order = $this->order(9);
        $this->assertCount(0, $order->shipments);
        $this->assertTrue($order->events->contains(fn ($e) => $e->type === 'auto_assignment_failed' && $e->data['error'] === DeliveryAdvisor::NO_STOCK));
        $this->assertTrue(DB::table('notifications')->where('data', 'like', '%Stock manquant%')->exists());
        $this->storeApi($this->store, 'GET', "orders/{$order->id}")->assertJsonPath('data.assignment_error.error', DeliveryAdvisor::NO_STOCK);
    }

    public function test_the_customer_hears_the_delivery_day_in_the_conversation(): void
    {
        Http::fake(['https://graph.facebook.com/*' => Http::response(['messaging_product' => 'whatsapp', 'messages' => [['id' => 'wamid.1']]])]);
        $this->storeApi($this->store, 'PUT', 'whatsapp', [
            'phone_number_id' => '1098765', 'waba_id' => '2233', 'display_phone' => '+2250700000001', 'access_token' => 'EAAG-token', 'app_secret' => 'app-secret',
        ])->assertOk();

        $shipment = $this->order(1, $this->hub->id)->shipments->sole();
        $shipment->forceFill(['scheduled_date' => today()->addDay()])->save();
        $messenger = app(CustomerMessenger::class);

        // Pas de conversation récente : rien (le modèle Meta n'est pas utilisé pour ce message)
        $this->assertNull($messenger->deliveryDay($shipment->fresh(['order', 'connection'])));

        Conversation::create(['store_id' => $this->store->id, 'channel' => 'whatsapp', 'contact' => '+2250506070809', 'last_inbound_at' => now(), 'last_message_at' => now()]);
        $message = $messenger->deliveryDay($shipment->fresh(['order', 'connection']));
        $this->assertStringContainsString('Bonjour Fatou, votre commande', $message->body);
        $this->assertStringContainsString('est partie chez Jibiat Express : livraison prévue demain (', $message->body);

        $this->assertStringContainsString('Un article arrive dans notre stock', $messenger->stockDelay($shipment->order)->body);
        $this->assertSame(2, OutboundMessage::whereIn('event', ['order_delivery_day', 'order_stock_delay'])->count());
    }
}
