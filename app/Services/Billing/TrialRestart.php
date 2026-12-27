<?php

namespace App\Services\Billing;

use App\Enums\Permission;
use App\Enums\StoreStatus;
use App\Enums\SubscriptionStatus;
use App\Models\AdminAction;
use App\Models\Plan;
use App\Models\Store;
use App\Models\Subscription;
use App\Models\SubscriptionInvoice;
use App\Models\User;
use App\Notifications\BillingNotice;
use App\Services\Accounts\TeamNotifier;
use App\Support\TrialOffer;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Console › Tarifs : toutes les boutiques recommencent leur essai aujourd'hui, et ce qui leur avait été offert
 * (commandes, actions IA, illimité, mois offerts, gratuité pour tous) revient à zéro.
 *
 * Ce qui a été payé est toujours gardé : abonnement payé en cours, commandes et actions IA achetées, illimité payé.
 * Les cartes et clés d'accès en cours aussi (elles s'annulent une par une dans Clés d'accès). « Gratuit à vie » :
 * gardé, sauf si la console demande de le retirer. Boutiques suspendues ou fermées : inchangées.
 */
class TrialRestart
{
    /** Boutique déjà remise à l'essai depuis moins longtemps : passée, pour pouvoir relancer après une interruption */
    private const AGAIN_HOURS = 24;

    public function __construct(
        private readonly PlanLimits $limits,
        private readonly AccessKeys $keys,
        private readonly FreeAccess $free,
        private readonly Credits $credits,
        private readonly TeamNotifier $notifier,
    ) {}

    /**
     * Ce qui se passerait, sans rien changer.
     *
     * @return array<string, mixed>
     */
    public function preview(bool $forever = false): array
    {
        $out = $this->blank();
        $this->each(function (Store $store) use (&$out, $forever) {
            $this->count($out, $store, $this->decide($store, $forever));
        });

        return $out;
    }

    /**
     * @return array<string, mixed>
     */
    public function run(User $admin, bool $forever = false, ?string $ip = null): array
    {
        return Cache::lock('trial-restart', 600)->block(5, function () use ($admin, $forever, $ip) {
            $plan = Plan::where('code', config('platform.trial_plan'))->firstOrFail();
            // D'abord : une gratuité générale encore allumée empêcherait les essais de se terminer
            $this->free->stop();
            $out = $this->blank();
            $this->each(function (Store $store) use (&$out, $admin, $forever, $ip, $plan) {
                $this->count($out, $store, $this->restart($store, $plan, $admin, $forever, $ip));
            });

            return $out;
        });
    }

    /**
     * @return array<string, mixed>
     */
    private function restart(Store $store, Plan $plan, User $admin, bool $forever, ?string $ip): array
    {
        return DB::transaction(function () use ($store, $plan, $admin, $forever, $ip) {
            $store = Store::whereKey($store->id)->lockForUpdate()->firstOrFail();
            $do = $this->decide($store, $forever);
            if ($do['result'] === 'done') {
                return $do;
            }
            $trial = $do['result'] === 'trial';
            $before = $store->only(['order_credits', 'ai_credits', 'live_pass_until', 'live_month_until', 'free_plan_id'])
                + ['status' => $store->status->value, 'subscription' => $store->currentSubscription()->first()?->only(['id', 'plan_id', 'status', 'trial_ends_at', 'current_period_end'])];

            $store->forceFill(['order_credits' => $do['orders'], 'ai_credits' => $do['ai']]
                + ($do['unlimited'] ? [] : ['live_pass_until' => null, 'live_month_until' => null])
                + ($trial ? ['free_plan_id' => null, 'status' => StoreStatus::Trial, 'billing_notices' => null] : []))->save();

            if ($trial) {
                $store->subscriptions()->whereIn('status', [SubscriptionStatus::Trialing->value, SubscriptionStatus::Active->value, SubscriptionStatus::PastDue->value])
                    ->update(['status' => SubscriptionStatus::Cancelled->value, 'cancelled_at' => now()]);
                $end = now()->addDays(TrialOffer::days());
                $store->subscriptions()->create(['plan_id' => $plan->id, 'status' => SubscriptionStatus::Trialing,
                    'trial_ends_at' => $end, 'current_period_start' => now(), 'current_period_end' => $end]);
                $orders = $this->credits->settings()['welcome_orders'];
                DB::afterCommit(fn () => $this->notifier->notify($store, Permission::BillingManage->value, new BillingNotice($store->id, 'Votre essai commence aujourd\'hui',
                    "Jibiat Marchand a de nouvelles formules. Vous essayez l'offre {$plan->name} jusqu'au {$end->locale('fr')->isoFormat('D MMMM')}, avec {$orders} commandes Pro (live, WhatsApp, chatbot) et autant d'actions IA. Les anciens bonus sont terminés ; ce que vous avez acheté est gardé.")));
            }
            // Dans le journal, avec l'état d'avant : une boutique peut être remise comme elle était
            AdminAction::create(['admin_id' => $admin->id, 'store_id' => $store->id, 'action' => 'trial_restart', 'ip' => $ip,
                'data' => ['result' => $do['result'], 'before' => $before]]);

            return $do;
        });
    }

    /**
     * Sort d'une boutique : « trial » (essai aujourd'hui), « paid », « covered » (par l'abonnement payé d'une autre),
     * « key », « forever » (offre gardée), « done » (déjà fait) ; et ce qu'elle garde de ses achats.
     *
     * @return array{result: string, orders: int, ai: int, unlimited: bool, bonus_orders: int, bonus_ai: int}
     */
    private function decide(Store $store, bool $forever): array
    {
        $covering = $this->limits->coveringStore($store);
        $result = match (true) {
            AdminAction::where('store_id', $store->id)->where('action', 'trial_restart')->where('created_at', '>', now()->subHours(self::AGAIN_HOURS))->exists() => 'done',
            $this->paying($store) => 'paid',
            $covering !== null && $this->paying($covering) => 'covered',
            $this->keys->planFor($store) !== null => 'key',
            $store->free_plan_id !== null && ! $forever => 'forever',
            default => 'trial',
        };

        $paid = SubscriptionInvoice::forStore($store->id)->where('status', 'paid')->where('amount', '>', 0)->whereIn('kind', Credits::KINDS)->get();
        $unit = max(1, $this->credits->packs()[0]['unit'] ?? 1);
        // On ne sait pas si ce sont les commandes offertes ou achetées qui ont servi : le doute profite à la boutique
        $bought = $paid->sum(fn (SubscriptionInvoice $i) => match ($i->kind) {
            'credits_pack' => (int) $i->credit_orders,
            'live_credit' => intdiv((int) $i->amount, $unit),
            default => 0,
        });
        $orders = min(max(0, (int) $store->order_credits), $bought);
        $ai = min(max(0, (int) $store->ai_credits), (int) $paid->sum('ai_actions'));

        return ['result' => $result, 'orders' => $orders, 'ai' => $ai,
            'unlimited' => $paid->contains(fn (SubscriptionInvoice $i) => in_array($i->kind, ['credits_month', 'live_month', 'live_day'], true) && $i->period_end?->isFuture()),
            'bonus_orders' => max(0, (int) $store->order_credits) - $orders, 'bonus_ai' => max(0, (int) $store->ai_credits) - $ai];
    }

    /** Abonnement en cours, payé pour de l'argent (pas un essai ni des mois offerts) */
    private function paying(Store $store): bool
    {
        $sub = Subscription::where('store_id', $store->id)->where('status', SubscriptionStatus::Active->value)->latest('id')->first();

        return $sub !== null && SubscriptionInvoice::forStore($store->id)->where('subscription_id', $sub->id)->where('status', 'paid')
            ->where('amount', '>', 0)->where('period_end', '>', now())->exists();
    }

    private function each(callable $do): void
    {
        Store::query()->whereNotIn('status', [StoreStatus::Closed->value, StoreStatus::Suspended->value])->chunkById(100, function ($stores) use ($do) {
            foreach ($stores as $store) {
                $do($store);
            }
        });
    }

    /** @return array<string, mixed> */
    private function blank(): array
    {
        return ['trial' => 0, 'paid' => 0, 'covered' => 0, 'key' => 0, 'forever' => 0, 'done' => 0,
            'bonus_orders' => 0, 'bonus_ai' => 0, 'kept_orders' => 0, 'kept_ai' => 0, 'kept' => [],
            'days' => TrialOffer::days(), 'plan' => TrialOffer::planName(), 'orders' => $this->credits->settings()['welcome_orders'],
            'free_for_all' => $this->free->globalPlan() !== null,
            'closed' => Store::query()->whereIn('status', [StoreStatus::Closed->value, StoreStatus::Suspended->value])->count()];
    }

    /**
     * @param  array<string, mixed>  $out
     * @param  array<string, mixed>  $do
     */
    private function count(array &$out, Store $store, array $do): void
    {
        $out[$do['result']]++;
        if ($do['result'] === 'done') {
            return;
        }
        $out['bonus_orders'] += $do['bonus_orders'];
        $out['bonus_ai'] += $do['bonus_ai'];
        $out['kept_orders'] += $do['orders'];
        $out['kept_ai'] += $do['ai'];
        if ($do['result'] !== 'trial') {
            $out['kept'][] = ['id' => $store->id, 'name' => $store->name, 'why' => $do['result']];
        }
    }
}
