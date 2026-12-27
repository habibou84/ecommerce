<?php

namespace App\Services\Billing;

use App\Enums\Permission;
use App\Enums\StoreStatus;
use App\Enums\SubscriptionStatus;
use App\Models\Plan;
use App\Models\PlatformSetting;
use App\Models\Store;
use App\Models\Subscription;
use App\Notifications\BillingNotice;
use App\Services\Accounts\TeamNotifier;
use Carbon\CarbonImmutable;

/**
 * Gratuité donnée depuis la console, sans paiement ni fin d'essai :
 *  - pour tous (interrupteur général) : une offre au choix, jusqu'à une date ou sans limite, avec un bandeau facultatif ;
 *  - pour un espace marchand (« gratuit à vie ») : prioritaire, même quand l'interrupteur général est éteint.
 *  - par une clé d'accès (carte à QR code, voir AccessKeys).
 * Les limites de l'offre donnée s'appliquent. Un abonnement payé plus élevé est gardé.
 * À la fin de la gratuité générale, chaque espace marchand qui ne paie pas reçoit un délai (essai) avant le retour
 * au fonctionnement normal.
 */
class FreeAccess
{
    public const GRACE_DAYS = 14;

    /** @var array<string, mixed>|null */
    private ?array $settings = null;

    private Plan|false|null $plan = null;

    public function __construct(private readonly TeamNotifier $notifier) {}

    /**
     * @return array{enabled: bool, plan: ?string, until: ?string, banner: ?string, grace_days: int}
     */
    public function settings(): array
    {
        if ($this->settings === null) {
            $s = PlatformSetting::group('free');
            $this->settings = [
                'enabled' => ($s['enabled'] ?? '0') === '1',
                'plan' => $s['plan'] ?? null,
                'until' => $s['until'] ?? null,
                'banner' => filled($s['banner'] ?? null) ? $s['banner'] : null,
                'grace_days' => (int) ($s['grace_days'] ?? self::GRACE_DAYS),
            ];
        }

        return $this->settings;
    }

    /**
     * Offre donnée à tous en ce moment (interrupteur allumé et date de fin non passée).
     */
    public function globalPlan(): ?Plan
    {
        if ($this->plan === null) {
            $s = $this->settings();
            $this->plan = $s['enabled'] && ! $this->expired() ? (Plan::where('code', $s['plan'])->first() ?? false) : false;
        }

        return $this->plan ?: null;
    }

    /**
     * Offre gratuite qui s'applique à cet espace marchand : la plus élevée entre « gratuit à vie », sa clé d'accès
     * active et la gratuité générale.
     */
    public function planFor(Store $store): ?Plan
    {
        return $this->source($store)[0];
    }

    /**
     * @return array{0: ?Plan, 1: ?string} offre donnée et sa provenance (forever, key, global)
     */
    private function source(Store $store): array
    {
        $best = [null, null];
        $candidates = [
            'forever' => $store->free_plan_id !== null ? $store->freePlan : null,
            'key' => app(AccessKeys::class)->planFor($store),
            'global' => $this->globalPlan(),
        ];
        foreach ($candidates as $from => $plan) {
            if ($plan !== null && ($best[0] === null || $plan->sort > $best[0]->sort)) {
                $best = [$plan, $from];
            }
        }

        return $best;
    }

    /**
     * Ce que l'espace marchand voit : offre donnée, sans limite ou jusqu'à quand, bandeau, clé d'accès.
     *
     * @return array{plan: string, plan_code: string, forever: bool, until: ?string, banner: ?string, from: string}|null
     */
    public function present(Store $store): ?array
    {
        [$plan, $from] = $this->source($store);
        if ($plan === null) {
            return null;
        }
        $key = $from === 'key' ? app(AccessKeys::class)->present($store) : null;
        $forever = $from === 'forever' || ($key['founder'] ?? false);

        return [
            'plan' => $plan->name,
            'plan_code' => $plan->code,
            'forever' => $forever,
            'until' => $from === 'global' ? $this->settings()['until'] : ($key['until'] ?? null),
            'banner' => $from === 'global' ? $this->settings()['banner'] : null,
            'from' => $from,
        ];
    }

    /**
     * Réglages de la gratuité générale. L'extinction (ou une date de fin déjà passée) lance le délai pour chacun.
     *
     * @param  array{enabled: bool, plan: string, until: ?string, banner: ?string, grace_days: int}  $data
     */
    public function update(array $data): int
    {
        $wasActive = $this->globalPlan() !== null;
        PlatformSetting::put('free.enabled', $data['enabled'] ? '1' : '0');
        PlatformSetting::put('free.plan', $data['plan']);
        PlatformSetting::put('free.until', $data['until'] ?? null);
        PlatformSetting::put('free.banner', filled($data['banner'] ?? null) ? trim($data['banner']) : null);
        PlatformSetting::put('free.grace_days', (string) $data['grace_days']);
        $this->settings = null;
        $this->plan = null;

        return $wasActive && $this->globalPlan() === null ? $this->endForAll() : 0;
    }

    /** Arrêt immédiat, sans délai : chaque boutique reçoit un nouvel essai à la place (TrialRestart) */
    public function stop(): void
    {
        PlatformSetting::put('free.enabled', '0');
        $this->settings = null;
        $this->plan = null;
    }

    /**
     * Tâche quotidienne : la date de fin de la gratuité générale est passée.
     */
    public function sweep(): int
    {
        $s = $this->settings();
        if (! $s['enabled'] || ! $this->expired()) {
            return 0;
        }
        PlatformSetting::put('free.enabled', '0');
        $this->settings = null;
        $this->plan = null;

        return $this->endForAll(Plan::where('code', $s['plan'])->first());
    }

    /**
     * Fin de la gratuité générale : un délai (essai de l'offre donnée) pour chaque espace marchand qui ne paie pas.
     */
    private function endForAll(?Plan $given = null): int
    {
        $given ??= Plan::where('code', $this->settings()['plan'])->first();
        if ($given === null) {
            return 0;
        }
        $days = max(1, $this->settings()['grace_days']);
        $end = CarbonImmutable::now()->addDays($days)->endOfDay();
        $count = 0;

        Store::query()->whereNull('free_plan_id')->where('status', '!=', StoreStatus::Closed->value)->where('status', '!=', StoreStatus::Suspended->value)
            ->with('currentSubscription')->chunkById(200, function ($stores) use ($given, $end, &$count) {
                foreach ($stores as $store) {
                    $sub = $store->currentSubscription;
                    if ($sub?->status === SubscriptionStatus::Active || $store->billing_store_id !== null) {
                        continue;
                    }
                    if ($sub?->status === SubscriptionStatus::Trialing) {
                        if ($sub->trial_ends_at === null || $sub->trial_ends_at->lt($end)) {
                            $sub->update(['trial_ends_at' => $end, 'current_period_end' => $end]);
                        }
                    } else {
                        Subscription::create([
                            'store_id' => $store->id, 'plan_id' => $given->id, 'status' => SubscriptionStatus::Trialing,
                            'trial_ends_at' => $end, 'current_period_start' => now(), 'current_period_end' => $end,
                        ]);
                        $store->forceFill(['status' => StoreStatus::Trial])->save();
                    }
                    $this->notifier->notify($store, Permission::BillingManage->value, new BillingNotice(
                        $store->id,
                        'Fin de la période gratuite',
                        "La période gratuite de Jibiat Marchand se termine. Vous gardez l'offre {$given->name} jusqu'au {$end->locale('fr')->isoFormat('D MMMM')} : choisissez ensuite votre offre dans Mon abonnement.",
                    ));
                    $count++;
                }
            });

        return $count;
    }

    private function expired(): bool
    {
        $until = $this->settings()['until'];

        return $until !== null && CarbonImmutable::parse($until)->endOfDay()->isPast();
    }
}
