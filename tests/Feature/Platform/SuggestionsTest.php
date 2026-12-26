<?php

namespace Tests\Feature\Platform;

use App\Enums\Role;
use App\Models\LiveSession;
use App\Models\Order;
use App\Models\Store;
use App\Models\SuggestionState;
use App\Models\User;
use App\Services\Billing\Credits;
use App\Services\Catalog\CatalogWriter;
use App\Services\Orders\OrderDesk;
use App\Services\Platform\Suggestions;
use Tests\TestCase;

/**
 * Suggestions « Bon à savoir » : Récap proposé à qui recopie ses commandes, solde bas dit avant un live ; plus tard,
 * ne plus proposer, une seule découverte par jour.
 */
class SuggestionsTest extends TestCase
{
    private Store $store;

    private int $variant;

    protected function setUp(): void
    {
        parent::setUp();
        $this->store = $this->createStore(['slug' => 'awa', 'name' => 'Awa Mode']);
        $product = app(CatalogWriter::class)->save($this->store, null, ['title' => 'Robe wax', 'variants' => [['price' => 15000, 'on_hand' => 500]]]);
        $this->variant = $product->variants()->value('id');
        $this->actingAs($this->store->owner);
    }

    /** Commandes saisies à la main par l'équipe */
    private function typed(int $count, ?string $creditChannel = null): void
    {
        for ($i = 0; $i < $count; $i++) {
            app(OrderDesk::class)->create($this->store, [
                'source' => 'whatsapp', 'customer_name' => 'Awa', 'customer_phone' => '07'.random_int(10000000, 99999999), 'delivery_method' => 'pickup',
                'credit_channel' => $creditChannel, 'items' => [['variant_id' => $this->variant, 'quantity' => 1]],
            ], $this->store->owner, 'user');
        }
    }

    private function at(string $place): ?array
    {
        return $this->storeApi($this->store, 'GET', "suggestions?place={$place}")->assertOk()->json('data');
    }

    public function test_recap_is_suggested_after_enough_orders_typed_by_hand(): void
    {
        $this->typed(Suggestions::MANUAL_ORDERS - 1);
        $this->assertNull($this->at('order_saved'));

        $this->typed(1);
        $tip = $this->at('order_saved');
        $this->assertSame('recap', $tip['key']);
        $this->assertStringContainsString('10 commandes', $tip['detail']);
        $this->assertSame('/gestion/whatsapp/ventes?onglet=recap', $tip['cta']['to']);
        // Commandes payantes éteintes : on ne parle pas du solde
        $this->assertNull($tip['cost']);
        $this->assertSame(1, SuggestionState::forStore($this->store->id)->where('key', 'recap')->value('shown_count'));
    }

    public function test_recap_is_not_suggested_to_a_store_that_already_uses_it(): void
    {
        $this->typed(Suggestions::MANUAL_ORDERS);
        $this->typed(1, 'recap');

        $this->assertNull($this->at('order_saved'));
    }

    public function test_recap_is_only_suggested_to_those_who_can_set_it_up(): void
    {
        $this->typed(Suggestions::MANUAL_ORDERS);
        $agent = User::factory()->create();
        $this->addMember($this->store, $agent, Role::ConfirmationAgent);
        $this->actingAs($agent);

        $this->assertNull($this->at('order_saved'));
    }

    public function test_later_brings_it_back_after_a_week_and_never_closes_it_for_good(): void
    {
        $this->typed(Suggestions::MANUAL_ORDERS);
        $this->assertNotNull($this->at('order_saved'));

        $this->storeApi($this->store, 'POST', 'suggestions/recap', ['action' => 'later'])->assertOk();
        $this->assertNull($this->at('order_saved'));
        $this->travel(Suggestions::SNOOZE_DAYS + 1)->days();
        $this->typed(Suggestions::MANUAL_ORDERS);
        $this->assertNotNull($this->at('order_saved'));

        $this->storeApi($this->store, 'POST', 'suggestions/recap', ['action' => 'never'])->assertOk();
        $this->travel(60)->days();
        $this->typed(Suggestions::MANUAL_ORDERS);
        $this->assertNull($this->at('order_saved'));
    }

    public function test_low_balance_is_said_before_a_live_when_the_last_one_took_more(): void
    {
        app(Credits::class)->update(['paid' => true]);
        $this->store->forceFill(['credits_welcomed_at' => now(), 'order_credits' => 30])->save();
        $this->assertNull($this->at('live_prepare'));

        LiveSession::create(['store_id' => $this->store->id, 'title' => 'Samedi', 'status' => 'ended', 'hold_minutes' => 30])
            ->forceFill(['billing' => 'credits', 'billed_orders' => 64, 'billed_amount' => 64, 'billed_at' => now()->subDay()])->save();
        $tip = $this->at('live_prepare');
        $this->assertSame('low_balance', $tip['key']);
        $this->assertSame('attention', $tip['tone']);
        $this->assertStringContainsString('Il vous reste 30 commandes', $tip['detail']);
        $this->assertStringContainsString('en a pris 64', $tip['detail']);
        $this->assertSame('recharge', $tip['cta']['action']);

        // Solde suffisant, ou illimité : plus rien à dire
        $this->store->forceFill(['order_credits' => 64])->save();
        $this->assertNull($this->at('live_prepare'));
        $this->store->forceFill(['order_credits' => 5, 'live_month_until' => now()->addDays(10)])->save();
        $this->assertNull($this->at('live_prepare'));
    }

    public function test_recap_tells_what_it_costs_when_orders_are_counted(): void
    {
        app(Credits::class)->update(['paid' => true]);
        $this->typed(Suggestions::MANUAL_ORDERS);

        $this->assertSame('1 commande confirmée = 1 commande de votre solde.', $this->at('order_saved')['cost']);
    }

    public function test_an_unknown_place_or_suggestion_is_refused(): void
    {
        $this->storeApi($this->store, 'GET', 'suggestions?place=partout')->assertStatus(422);
        $this->storeApi($this->store, 'POST', 'suggestions/inconnue', ['action' => 'later'])->assertNotFound();
        $this->assertSame(0, Order::forStore($this->store->id)->count());
    }
}
