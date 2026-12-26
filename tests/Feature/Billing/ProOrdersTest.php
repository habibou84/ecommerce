<?php

namespace Tests\Feature\Billing;

use App\Enums\CancelReason;
use App\Enums\SubscriptionStatus;
use App\Exceptions\BusinessRuleException;
use App\Models\LiveItem;
use App\Models\LiveReservation;
use App\Models\LiveSession;
use App\Models\Order;
use App\Models\Place;
use App\Models\Plan;
use App\Models\ProOrder;
use App\Models\Store;
use App\Services\Billing\Billing;
use App\Services\Billing\Credits;
use App\Services\Billing\ProOrders;
use App\Services\Catalog\CatalogWriter;
use App\Services\Live\LiveSales;
use App\Services\Orders\OrderDesk;
use App\Services\Platform\Features;
use Database\Seeders\PlanSeeder;
use Tests\Concerns\LiveProductsHavePhotos;
use Tests\TestCase;

/**
 * Compteur unique des commandes Pro : compris dans la formule, puis packs ; arrêt automatique à zéro ; périodes de
 * 30 jours, essai en jours ou en commandes, délai de grâce, réglages de la console gardés aux mises à jour.
 */
class ProOrdersTest extends TestCase
{
    use LiveProductsHavePhotos;

    private Store $store;

    private int $variant;

    private int $phone = 1000;

    protected function setUp(): void
    {
        parent::setUp();
        $this->giveProductsPhotos();
        $this->store = $this->createStore(['slug' => 'awa', 'name' => 'Awa Mode']);
        $this->variant = app(CatalogWriter::class)->save($this->store, null, ['title' => 'Robe wax', 'variants' => [['price' => 15000, 'on_hand' => 500]]])->variants()->value('id');
        $this->actingAs($this->store->owner);
    }

    private function subscribe(int $orders, string $cycle = 'monthly', string $plan = 'pro'): void
    {
        $model = Plan::where('code', $plan)->sole();
        $model->update(['limits' => ['pro_orders' => $orders, 'ai_actions_per_month' => $orders] + $model->limits]);
        $this->store->subscriptions()->update(['status' => 'active', 'trial_ends_at' => null, 'billing_cycle' => $cycle, 'plan_id' => $model->id,
            'current_period_start' => now(), 'current_period_end' => $cycle === 'weekly' ? now()->addWeek() : now()->addDays(30)]);
    }

    private function live(): LiveSession
    {
        $id = $this->storeApi($this->store, 'POST', 'lives', ['title' => 'Live', 'hold_minutes' => 30, 'items' => [['variant_id' => $this->variant, 'quantity' => 300]]])->assertCreated()->json('data.id');
        $this->storeApi($this->store, 'POST', "lives/{$id}/start")->assertOk();

        return LiveSession::find($id);
    }

    /** Avec quartier : la commande se crée tout de suite ; sans : la pièce est gardée */
    private function reserve(LiveSession $live, bool $place = true, ?string $phone = null): LiveReservation
    {
        return app(LiveSales::class)->reserve(LiveItem::where('live_session_id', $live->id)->firstOrFail(), array_filter([
            'name' => 'Cliente', 'phone' => $phone ?? '+22507'.str_pad((string) ++$this->phone, 8, '0', STR_PAD_LEFT),
            'place_id' => $place ? Place::whereNull('store_id')->where('name', 'Yopougon')->value('id') : null,
        ]), 'page');
    }

    private function refused(callable $do): void
    {
        try {
            $do();
        } catch (BusinessRuleException $e) {
            $this->assertSame(ProOrders::CLOSED, $e->getMessage());

            return;
        }
        $this->fail('Commande acceptée alors qu\'il n\'en reste plus.');
    }

    /** @return list<string> */
    private function alerts(): array
    {
        return $this->store->owner->notifications()->get()->map(fn ($n) => $n->data['title'])->filter(fn ($t) => str_contains($t, 'Pro'))->values()->all();
    }

    public function test_the_live_stops_by_itself_when_the_orders_run_out_and_starts_again_after_a_pack(): void
    {
        $this->subscribe(3);
        $live = $this->live();
        $this->reserve($live);
        $this->reserve($live);
        $this->storeApi($this->store, 'GET', "lives/{$live->id}")->assertJsonPath('data.paused', false)->assertJsonPath('data.billing.left', 1)->assertJsonPath('data.billing.low', true);

        // La dernière place est gardée par une cliente sans quartier : plus personne d'autre, mais elle garde sa commande
        $held = $this->reserve($live, false);
        $this->assertSame(0, app(ProOrders::class)->left($this->store));
        $this->refused(fn () => $this->reserve($live));
        $this->assertFalse($live->fresh()->takesOrders());
        $this->assertNull(LiveSales::ordering($this->store->id));
        $this->storeApi($this->store, 'GET', "lives/{$live->id}")->assertJsonPath('data.status', 'live')->assertJsonPath('data.paused', true);

        app(LiveSales::class)->complete($this->store, $held->customer_phone, 'Yopougon');
        $this->assertSame([3, 3], [Order::count(), ProOrder::where('source', 'plan')->count()]);
        $this->assertContains('💳 Commandes Pro terminées', $this->alerts());

        // La saisie à la main continue
        $this->storeApi($this->store, 'POST', 'orders', ['source' => 'whatsapp', 'customer_phone' => '0102030405', 'delivery_method' => 'pickup', 'items' => [['variant_id' => $this->variant, 'quantity' => 1]]])->assertCreated();
        $this->assertSame(3, ProOrder::count());

        // Un pack : le live reprend aussitôt, sur le pack
        $this->store->fresh()->forceFill(['order_credits' => 10])->save();
        $this->reserve($live);
        $this->assertSame([9, 'balance'], [$this->store->fresh()->order_credits, ProOrder::latest('id')->first()->source]);
    }

    public function test_a_customer_who_adds_an_article_takes_only_one_order(): void
    {
        $this->subscribe(1);
        $live = $this->live();
        $this->reserve($live, true, '+2250708091011');
        $this->assertSame(0, app(ProOrders::class)->left($this->store));
        $this->assertTrue(app(ProOrders::class)->hasRoomFor($live, '+2250708091011'));
        $this->assertFalse(app(ProOrders::class)->hasRoomFor($live, '+2250708091012'));
    }

    public function test_a_cancelled_order_is_given_back_where_it_was_taken(): void
    {
        $this->subscribe(1);
        $this->store->forceFill(['order_credits' => 1])->save();
        $live = $this->live();
        $this->reserve($live);
        $this->reserve($live);
        $this->assertSame(0, app(ProOrders::class)->left($this->store));

        [$plan, $pack] = ProOrder::orderBy('id')->get()->all();
        $this->assertSame(['plan', 'balance'], [$plan->source, $pack->source]);
        app(OrderDesk::class)->cancel(Order::find($pack->order_id), CancelReason::WrongNumber, null, null);
        $this->assertSame([1, 1], [$this->store->fresh()->order_credits, app(ProOrders::class)->used($this->store)]);
        app(OrderDesk::class)->cancel(Order::find($plan->order_id), CancelReason::Other, null, null);
        $this->assertSame([2, 0], [app(ProOrders::class)->left($this->store), app(ProOrders::class)->used($this->store)]);
    }

    public function test_the_team_is_warned_at_80_percent_then_at_the_last_ones_once_each(): void
    {
        app(Credits::class)->update(['alert_at' => 1]);
        $this->subscribe(10);
        $live = $this->live();
        foreach (range(1, 7) as $i) {
            $this->reserve($live);
        }
        $this->assertSame([], $this->alerts());
        $this->reserve($live);
        $this->assertSame(['💳 Il te reste 2 commandes Pro'], $this->alerts());
        $this->reserve($live);
        $this->reserve($live);
        $this->assertEqualsCanonicalizing(['💳 Il te reste 2 commandes Pro', '💳 Il te reste 1 commande Pro', '💳 Commandes Pro terminées'], $this->alerts());
    }

    public function test_the_count_starts_again_every_30_days_even_with_a_yearly_plan_and_every_week_by_the_week(): void
    {
        $this->subscribe(300, 'yearly');
        $pro = app(ProOrders::class);
        $live = $this->live();
        $this->reserve($live);
        $this->assertSame(299, $pro->left($this->store));
        $this->travel(29)->days();
        $this->assertSame(1, $pro->used($this->store));
        $this->travel(2)->days();
        $this->assertSame([0, 300], [$pro->used($this->store), $pro->left($this->store)]);

        // À la semaine : 7 jours, 300 × 7 / 30
        $this->subscribe(300, 'weekly');
        $this->assertSame([70, 70, 7.0], [$pro->window($this->store)['orders'], $pro->window($this->store)['ai'], round(now()->diffInDays($pro->window($this->store)['end']))]);
    }

    public function test_the_trial_ends_with_its_days_or_its_orders(): void
    {
        app(Credits::class)->update(['welcome_orders' => 2]);
        $live = $this->live();
        $this->reserve($live);
        app(Billing::class)->run();
        $this->assertSame(SubscriptionStatus::Trialing, $this->store->currentSubscription()->first()->status);
        $this->reserve($live);
        $this->refused(fn () => $this->reserve($live));
        app(Billing::class)->run();
        $this->assertNull($this->store->currentSubscription()->first());

        // Formule gratuite : ni live, ni chatbot, ni IA ; la saisie à la main reste
        $features = app(Features::class);
        $features->forget();
        $free = Store::find($this->store->id);
        $free->forceFill(['ai_credits' => 0])->save();
        foreach (['live', 'reply_bot', 'whatsapp_catalog', 'ai'] as $key) {
            $this->assertFalse($features->enabled($key, $free), $key);
        }
        $this->storeApi($free, 'POST', 'orders', ['source' => 'whatsapp', 'customer_phone' => '0102030405', 'delivery_method' => 'pickup', 'items' => [['variant_id' => $this->variant, 'quantity' => 1]]])->assertCreated();
    }

    public function test_a_late_payment_within_the_grace_period_gives_no_free_days_then_back_to_free(): void
    {
        $this->subscribe(300);
        $end = now()->addDays(30)->startOfSecond();
        $this->store->subscriptions()->update(['current_period_end' => $end]);
        $billing = app(Billing::class);
        $offer = fn () => $billing->offer($this->store->fresh(), Plan::where('code', 'pro')->sole(), 1, $this->store->owner);

        // Payé 2 jours après l'échéance : la période suivante part de l'échéance
        $this->travelTo($end->copy()->addDays(2));
        $billing->run();
        $this->assertSame(SubscriptionStatus::PastDue, $this->store->currentSubscription()->first()->status);
        $offer();
        $sub = $this->store->currentSubscription()->first();
        $this->assertSame([$end->toDateTimeString(), $end->copy()->addDays(30)->toDateTimeString()], [$sub->current_period_start->toDateTimeString(), $sub->current_period_end->toDateTimeString()]);

        // Sans paiement : 3 jours de grâce, puis la formule gratuite
        $this->travelTo($sub->current_period_end->copy()->addDays(2));
        $billing->run();
        $this->assertNotNull($this->store->currentSubscription()->first());
        $this->travel(2)->days();
        $billing->run();
        $billing->run();
        $this->assertNull($this->store->currentSubscription()->first());
    }

    public function test_updating_the_server_keeps_the_plans_of_the_console(): void
    {
        Plan::where('code', 'starter')->update(['name' => 'Essentiel', 'monthly_price' => 4000, 'limits' => json_encode(['pro_orders' => 250]), 'features_off' => json_encode(['boost'])]);
        Plan::where('code', 'business')->delete();
        $this->seed(PlanSeeder::class);
        $plan = Plan::where('code', 'starter')->sole();
        $this->assertSame(['Essentiel', 4000, ['pro_orders' => 250], ['boost']], [$plan->name, $plan->monthly_price, $plan->limits, $plan->features_off]);
        $this->assertSame(['Premium', 3000], [Plan::where('code', 'business')->sole()->name, Plan::where('code', 'business')->sole()->limit('pro_orders')]);
    }

    public function test_stores_under_one_subscription_share_its_orders(): void
    {
        $this->subscribe(2, 'monthly', 'business');
        $kids = $this->createStore(['slug' => 'kids', 'owner_id' => $this->store->owner_id], null);
        $this->storeApi($this->store, 'POST', "my-stores/{$kids->id}/attach")->assertOk();
        $this->reserve($this->live());
        $this->assertSame([1, 1], [app(ProOrders::class)->left($this->store), app(ProOrders::class)->left($kids->fresh())]);
    }
}
