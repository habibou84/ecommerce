<?php

namespace Tests\Feature;

use App\Console\Commands\DemoStorage;
use App\Enums\OrderStatus;
use App\Models\Boost;
use App\Models\Conversation;
use App\Models\ConversationMessage;
use App\Models\Order;
use App\Models\OutboundMessage;
use App\Models\Place;
use App\Models\Product;
use App\Models\ProductImage;
use App\Models\StockLocation;
use App\Models\Store;
use App\Models\User;
use Tests\TestCase;

/**
 * Boutique de la vidéo du stockage : catalogue aux références de l'entrepôt, assistant des réponses allumé, commandes
 * confiées d'elles-mêmes, conversation WhatsApp avec la commande à confirmer ; jamais en production.
 */
class DemoStorageTest extends TestCase
{
    public function test_the_demo_store_is_ready_for_the_video(): void
    {
        $this->artisan('demo:stockage')->assertSuccessful();
        // Relancée : rien en double
        $this->artisan('demo:stockage')->assertSuccessful();

        $store = Store::where('slug', DemoStorage::SLUG)->sole();
        $this->assertSame(User::where('phone', DemoStorage::OWNER_PHONE)->value('id'), $store->owner_id);
        $this->assertTrue($store->auto_replies['enabled']);
        $this->assertSame('auto', $store->assignment_mode);

        // Point de départ à Marcory : les tarifs des entreprises de livraison s'affichent sans demander la commune
        $this->assertSame(
            Place::whereNull('store_id')->where('name', 'Marcory')->value('id'),
            StockLocation::forStore($store->id)->whereNull('carrier_connection_id')->value('place_id'),
        );
        $this->assertNotNull(StockLocation::forStore($store->id)->value('place_id'));
        $this->assertSame(4, Product::forStore($store->id)->count());
        $this->assertTrue(Product::forStore($store->id)->whereHas('variants', fn ($q) => $q->where('sku', 'AM-ROBE-WAX'))->exists());

        $conversation = Conversation::forStore($store->id)->sole();
        $this->assertSame('whatsapp', $conversation->channel);
        $this->assertSame(3, ConversationMessage::forStore($store->id)->where('type', 'auto')->count());

        $order = Order::forStore($store->id)->where('status', OrderStatus::PendingConfirmation)->sole();
        $this->assertSame($order->id, $conversation->order_id);
        $this->assertSame(OrderStatus::PendingConfirmation, $order->status);
        $this->assertSame('whatsapp', $order->source->value);
        $this->assertSame(0, OutboundMessage::count());

        // Boost : publicités reliées, pixel qui reçoit, commandes venues des liens suivis, photos des produits
        $this->assertSame(15, Order::forStore($store->id)->where('utm->utm_medium', 'boost')->count());
        $this->assertSame(2, Boost::forStore($store->id)->count());
        $this->assertSame('100000000000001', $store->fresh()->marketing['meta_pixel_id']);
        $this->assertSame(3, ProductImage::forStore($store->id)->count());
    }

    public function test_it_never_takes_over_another_store_nor_runs_in_production(): void
    {
        $this->createStore(['slug' => DemoStorage::SLUG, 'name' => 'Autre boutique']);
        $this->artisan('demo:stockage')->assertFailed();
        $this->assertSame('Autre boutique', Store::where('slug', DemoStorage::SLUG)->value('name'));

        $this->app->detectEnvironment(fn () => 'production');
        $this->artisan('demo:stockage')->assertFailed();
    }
}
