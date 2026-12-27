<?php

namespace Tests\Feature\Billing;

use App\Enums\StoreStatus;
use App\Enums\SubscriptionStatus;
use App\Models\AdminAction;
use App\Models\Plan;
use App\Models\Store;
use App\Models\SubscriptionInvoice;
use App\Models\User;
use App\Notifications\BillingNotice;
use App\Services\Billing\Billing;
use App\Services\Billing\FreeAccess;
use App\Services\Billing\ProOrders;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Console › Tarifs : toutes les boutiques recommencent leur essai, bonus offerts à zéro, achats gardés.
 */
class TrialRestartTest extends TestCase
{
    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        $this->admin = User::factory()->create(['phone' => '+2250701020304']);
        $this->admin->forceFill(['is_super_admin' => true] + self::consoleTwoFactor())->save();
    }

    private function console(string $method, string $path, array $data = []): TestResponse
    {
        return $this->actingAs($this->admin)->withSession(['console_admin' => $this->admin->id, 'console_since' => now()->timestamp])
            ->apiOn('http://admin.localhost', $method, 'console/'.$path, $data);
    }

    private function invoice(Store $store, array $data): void
    {
        SubscriptionInvoice::create($data + ['store_id' => $store->id, 'status' => 'paid', 'number' => Str::random(12), 'idempotency_key' => (string) Str::uuid(),
            'billing_cycle' => 'monthly', 'provider' => 'wave_link', 'paid_at' => now(), 'period_start' => now()]);
    }

    /** Abonnement en cours, payé ($amount) ou offert (0) */
    private function subscribed(string $slug, int $amount, string $plan = 'starter'): Store
    {
        $store = $this->createStore(['slug' => $slug, 'status' => StoreStatus::Active], null);
        $id = Plan::where('code', $plan)->value('id');
        $sub = $store->subscriptions()->create(['plan_id' => $id, 'status' => 'active', 'billing_cycle' => 'monthly', 'current_period_start' => now(), 'current_period_end' => now()->addDays(20)]);
        $this->invoice($store, ['plan_id' => $id, 'subscription_id' => $sub->id, 'amount' => $amount, 'status' => $amount ? 'paid' : 'offered', 'period_end' => now()->addDays(20)]);

        return $store;
    }

    private function trialing(Store $store): void
    {
        $sub = $store->currentSubscription()->first();
        $this->assertSame([SubscriptionStatus::Trialing, 'pro', now()->addDays(30)->toDateString()], [$sub?->status, $sub?->plan->code, $sub?->trial_ends_at->toDateString()]);
        $this->assertSame(1, $store->subscriptions()->whereIn('status', ['trialing', 'active', 'past_due'])->count());
        $this->assertSame(StoreStatus::Trial, $store->fresh()->status);
    }

    public function test_everyone_starts_a_new_trial_and_gifts_go_back_to_zero(): void
    {
        $free = $this->createStore(['slug' => 'gratuit', 'status' => StoreStatus::Active, 'order_credits' => 300, 'ai_credits' => 40, 'live_month_until' => now()->addDays(9)], null);
        $trial = $this->createStore(['slug' => 'essai']);
        $trial->currentSubscription->update(['trial_ends_at' => now()->addDays(3), 'current_period_start' => now()->subDays(27)]);
        $offered = $this->subscribed('offert', 0, 'business');
        $suspended = $this->createStore(['slug' => 'suspendue', 'status' => StoreStatus::Suspended, 'order_credits' => 5], null);

        // L'aperçu ne change rien
        $this->console('GET', 'trial-restart')->assertOk()->assertJsonPath('data.trial', 3)->assertJsonPath('data.bonus_orders', 300)
            ->assertJsonPath('data.bonus_ai', 40)->assertJsonPath('data.closed', 1)->assertJsonPath('data.kept', []);
        $this->assertSame(300, $free->fresh()->order_credits);

        $this->console('POST', 'trial-restart')->assertStatus(422);
        $this->console('POST', 'trial-restart', ['confirm' => true])->assertOk()->assertJsonPath('data.trial', 3);
        foreach ([$free, $trial, $offered] as $store) {
            $this->trialing($store);
            $this->assertSame(50, app(ProOrders::class)->left($store));
            Notification::assertSentTo($store->owner, BillingNotice::class);
        }
        $free->refresh();
        $this->assertSame([0, 0, null], [$free->order_credits, $free->ai_credits, $free->live_month_until]);
        $this->assertSame([StoreStatus::Suspended, 5], [$suspended->fresh()->status, $suspended->fresh()->order_credits]);
        // L'état d'avant est dans le journal
        $this->assertSame(300, AdminAction::where('store_id', $free->id)->where('action', 'trial_restart')->sole()->data['before']['order_credits']);

        // Relancé par erreur : rien ne recommence
        $this->console('POST', 'trial-restart', ['confirm' => true])->assertOk()->assertJsonPath('data.trial', 0)->assertJsonPath('data.done', 3);

        // Et l'essai se termine normalement
        $this->travel(31)->days();
        app(Billing::class)->run();
        $this->assertNull($free->currentSubscription()->first());
        $this->assertSame(0, app(ProOrders::class)->left($free));
    }

    public function test_what_was_paid_is_kept(): void
    {
        $paid = $this->subscribed('payee', 3500);
        $paid->forceFill(['order_credits' => 120])->save();
        $this->invoice($paid, ['kind' => 'credits_pack', 'credit_orders' => 100, 'ai_actions' => 100, 'amount' => 2500]);
        // Pack acheté, sans abonnement : 30 commandes restantes sur 100 achetées, plus rien d'offert
        $pack = $this->createStore(['slug' => 'pack', 'order_credits' => 30, 'ai_credits' => 150], null);
        $this->invoice($pack, ['kind' => 'credits_pack', 'credit_orders' => 100, 'ai_actions' => 100, 'amount' => 2500]);
        $month = $this->createStore(['slug' => 'illimite', 'live_month_until' => now()->addDays(9)], null);
        $this->invoice($month, ['kind' => 'credits_month', 'amount' => 7000, 'period_end' => now()->addDays(9)]);
        // Abonnement payé mais terminé : essai comme tout le monde
        $late = $this->subscribed('retard', 3500);
        $late->subscriptions()->update(['status' => 'past_due', 'current_period_end' => now()->subDay()]);

        $this->console('POST', 'trial-restart', ['confirm' => true])->assertOk()->assertJsonPath('data.paid', 1)->assertJsonPath('data.trial', 3)
            ->assertJsonPath('data.kept_orders', 130)->assertJsonPath('data.bonus_orders', 20)->assertJsonPath('data.kept.0.why', 'paid');
        $this->assertSame([SubscriptionStatus::Active, 'starter'], [$paid->currentSubscription()->first()->status, $paid->currentSubscription()->first()->plan->code]);
        $this->assertSame([100, StoreStatus::Active], [$paid->fresh()->order_credits, $paid->fresh()->status]);
        $this->assertSame([30, 100], [$pack->fresh()->order_credits, $pack->fresh()->ai_credits]);
        $this->assertSame(80, app(ProOrders::class)->left($pack));
        $this->assertNotNull($month->fresh()->live_month_until);
        $this->trialing($late);
    }

    public function test_free_for_all_stops_and_free_forever_is_a_choice(): void
    {
        $this->console('PUT', 'free', ['enabled' => true, 'plan' => 'pro', 'grace_days' => 14])->assertOk();
        $store = $this->createStore(['slug' => 'awa'], null);
        $forever = $this->createStore(['slug' => 'ami', 'status' => StoreStatus::Active, 'free_plan_id' => Plan::where('code', 'business')->value('id')], null);

        $this->console('GET', 'trial-restart')->assertJsonPath('data.free_for_all', true)->assertJsonPath('data.trial', 1)->assertJsonPath('data.kept.0.why', 'forever');
        $this->console('GET', 'trial-restart?forever=1')->assertJsonPath('data.trial', 2)->assertJsonPath('data.forever', 0);

        $this->console('POST', 'trial-restart', ['confirm' => true])->assertOk();
        $this->assertNull(app(FreeAccess::class)->globalPlan());
        $this->trialing($store);
        $this->assertNotNull($forever->fresh()->free_plan_id);
        $this->assertNull($forever->currentSubscription()->first());

        $this->travel(2)->days();
        $this->console('POST', 'trial-restart', ['confirm' => true, 'forever' => true])->assertOk();
        $this->assertNull($forever->fresh()->free_plan_id);
        $this->trialing($forever);
    }

    public function test_stores_sharing_a_paid_subscription_stay_covered(): void
    {
        $main = $this->subscribed('principale', 35000, 'business');
        $second = $this->createStore(['slug' => 'seconde', 'owner_id' => $main->owner_id, 'billing_store_id' => $main->id], null);

        $this->console('POST', 'trial-restart', ['confirm' => true])->assertOk()->assertJsonPath('data.covered', 1)->assertJsonPath('data.trial', 0);
        $this->assertNull($second->currentSubscription()->first());
        $this->assertSame(3000, app(ProOrders::class)->left($second));
    }
}
