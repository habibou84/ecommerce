<?php

namespace App\Services\Billing;

use App\Enums\CancelReason;
use App\Enums\Permission;
use App\Exceptions\BusinessRuleException;
use App\Models\AiUsage;
use App\Models\Boost;
use App\Models\LiveReservation;
use App\Models\LiveSession;
use App\Models\LiveSessionBill;
use App\Models\Order;
use App\Models\OrderCreditBill;
use App\Models\PlatformSetting;
use App\Models\Store;
use App\Models\SubscriptionInvoice;
use App\Models\User;
use App\Notifications\CreditsNotice;
use App\Services\Accounts\TeamNotifier;
use App\Services\Ai\Assistant;
use App\Services\Live\LiveSales;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * Solde unique de la boutique : des commandes et des actions IA, achetés ensemble. Payantes : les commandes prises en
 * live ou par WhatsApp (récap du marchand, panier du catalogue WhatsApp, modèles), et celles venues d'un boost Meta
 * (1 commande chacune, réglable). Gratuites : la boutique en ligne et la saisie à la main. Deux façons de recharger : un
 * pack (commandes + IA incluse), parmi ceux réglés dans la console (l'un peut être conseillé), ou l'illimité 30 jours
 * (IA incluse). Des commandes et des actions IA sont offertes au départ. Tant que « commandes payantes » est éteint
 * dans la console, rien n'est compté.
 *
 * Les commandes d'un live sont retirées à la fin du live (même annulées ensuite, sauf les fausses), celles des
 * commandes WhatsApp chaque soir (hors live : seulement les confirmées, sauf les fausses), celles des boosts à chaque
 * relecture. Le solde peut passer sous zéro après un gros
 * live : le live suivant attend alors une recharge ; un live en cours n'est jamais coupé.
 */
class Credits
{
    public const DEFAULTS = [
        'paid' => false,
        'month_price' => 7000, 'month_ai' => 1000,
        'welcome_orders' => 50, 'welcome_ai' => 20,
        'boost_weight' => 1,
        'min_orders' => 10,
        'alert_at' => 10,
        // Ancien réglage (PayDunya seul) : les recharges suivent désormais le moyen de console › Paiements
        'provider' => 'paydunya',
    ];

    /**
     * Packs de départ (et réglages d'avant la liste : clés pack1_*, pack2_*, pack3_*, le pack 2 conseillé).
     *
     * @var list<array{id: int, orders: int, price: int, ai: int, advised: bool, active: bool}>
     */
    public const DEFAULT_PACKS = [
        ['id' => 1, 'orders' => 100, 'price' => 2500, 'ai' => 100, 'advised' => false, 'active' => true],
        ['id' => 2, 'orders' => 300, 'price' => 6000, 'ai' => 300, 'advised' => true, 'active' => true],
        ['id' => 3, 'orders' => 1000, 'price' => 15000, 'ai' => 1000, 'advised' => false, 'active' => true],
    ];

    /** Packs proposés à la fois, au plus */
    public const MAX_PACKS = 6;

    /** Paiements du solde (et anciens paiements des lives et de l'IA, pour l'historique) */
    public const KINDS = ['credits_pack', 'credits_month', 'live_credit', 'live_month', 'live_day', 'ai_pack'];

    /** Un live resté ouvert plus longtemps est fermé (et compté) tout seul */
    public const MAX_HOURS = 12;

    /** @return array<string, mixed> */
    private function saved(): array
    {
        return json_decode((string) PlatformSetting::where('key', 'billing.credits')->value('value'), true) ?: [];
    }

    /** @return array<string, mixed> */
    public function settings(): array
    {
        $saved = $this->saved();

        return collect([...self::DEFAULTS, ...array_intersect_key($saved, self::DEFAULTS)])->map(fn ($v, $k) => match ($k) {
            'paid' => (bool) $v,
            'provider' => (string) $v,
            default => (int) $v,
        })->all();
    }

    /**
     * Réglages modifiés ; `packs` (liste complète, voir packList) remplace la liste si elle est donnée.
     *
     * @param  array<string, mixed>  $values
     */
    public function update(array $values): array
    {
        $current = $this->packList();
        // Prochain numéro : jamais celui d'un pack retiré (un lien de paiement ancien ne doit pas acheter un autre pack)
        $next = max((int) ($this->saved()['next_pack_id'] ?? 0), max([0, ...array_column($current, 'id')]) + 1);
        $packs = array_key_exists('packs', $values) ? self::normalize($values['packs'], $next) : $current;
        self::check($packs);
        PlatformSetting::put('billing.credits', json_encode([...$this->settings(), ...array_intersect_key($values, self::DEFAULTS),
            'packs' => $packs, 'next_pack_id' => max($next, max(array_column($packs, 'id')) + 1)]));

        return $this->settings();
    }

    /**
     * Tous les packs, masqués compris, du plus petit au plus grand. Sans liste enregistrée : les anciennes clés
     * pack1_* à pack3_* (le pack 2 conseillé), sinon les packs de départ.
     *
     * @return list<array{id: int, orders: int, price: int, ai: int, advised: bool, active: bool}>
     */
    public function packList(): array
    {
        $saved = $this->saved();
        if (is_array($saved['packs'] ?? null)) {
            return self::normalize($saved['packs']);
        }

        return self::normalize(array_map(fn (array $p) => [
            ...$p,
            'orders' => $saved["pack{$p['id']}_orders"] ?? $p['orders'],
            'price' => $saved["pack{$p['id']}_price"] ?? $p['price'],
            'ai' => $saved["pack{$p['id']}_ai"] ?? $p['ai'],
        ], self::DEFAULT_PACKS));
    }

    /**
     * Les packs proposés aux boutiques : commandes, prix, IA incluse, prix par commande, conseillé ou non.
     *
     * @return list<array{index: int, orders: int, price: int, ai: int, unit: int, advised: bool}>
     */
    public function packs(): array
    {
        return array_values(array_map(fn (array $p) => [
            'index' => $p['id'], 'orders' => $p['orders'], 'price' => $p['price'], 'ai' => $p['ai'],
            'unit' => $p['orders'] > 0 ? (int) round($p['price'] / $p['orders']) : 0, 'advised' => $p['advised'],
        ], array_filter($this->packList(), fn (array $p) => $p['active'])));
    }

    /**
     * Liste de packs remise en forme : nombres entiers, un id à chaque pack (pour un nouveau : $next ou le plus grand
     * + 1), triée par nombre de commandes.
     *
     * @param  array<int, mixed>  $packs
     * @return list<array{id: int, orders: int, price: int, ai: int, advised: bool, active: bool}>
     */
    public static function normalize(array $packs, int $next = 1): array
    {
        $list = array_map(fn ($p) => [
            'id' => isset($p['id']) ? (int) $p['id'] : null, 'orders' => (int) ($p['orders'] ?? 0), 'price' => (int) ($p['price'] ?? 0),
            'ai' => (int) ($p['ai'] ?? 0), 'advised' => (bool) ($p['advised'] ?? false), 'active' => (bool) ($p['active'] ?? true),
        ], array_values(array_filter($packs, 'is_array')));
        $next = max($next, max([0, ...array_filter(array_column($list, 'id'))]) + 1);
        foreach ($list as &$p) {
            if (! $p['id'] || $p['id'] < 1) {
                $p['id'] = $next++;
            }
            $p['advised'] = $p['advised'] && $p['active'];
        }
        unset($p);
        usort($list, fn ($a, $b) => [$a['orders'], $a['id']] <=> [$b['orders'], $b['id']]);

        return $list;
    }

    /**
     * Règles d'une liste de packs : 1 à MAX_PACKS packs affichés, ids et tailles uniques, un seul conseillé au plus.
     *
     * @param  list<array{id: int, orders: int, price: int, ai: int, advised: bool, active: bool}>  $packs
     */
    public static function check(array $packs): void
    {
        $active = array_filter($packs, fn ($p) => $p['active']);
        if ($active === []) {
            throw new BusinessRuleException('Affichez au moins un pack.', 'packs');
        }
        if (count($active) > self::MAX_PACKS) {
            throw new BusinessRuleException('Pas plus de '.self::MAX_PACKS.' packs affichés à la fois.', 'packs');
        }
        if (count(array_unique(array_column($packs, 'id'))) !== count($packs)) {
            throw new BusinessRuleException('Deux packs ont le même numéro.', 'packs');
        }
        if (count(array_unique(array_column($packs, 'orders'))) !== count($packs)) {
            throw new BusinessRuleException('Deux packs ont le même nombre de commandes.', 'packs');
        }
        if (count(array_filter($packs, fn ($p) => $p['advised'])) > 1) {
            throw new BusinessRuleException('Un seul pack peut être conseillé.', 'packs');
        }
    }

    /** Commandes et actions IA offertes au départ, une seule fois par boutique */
    public function welcome(Store $store): void
    {
        if ($store->credits_welcomed_at !== null) {
            return;
        }
        $s = $this->settings();
        DB::transaction(function () use ($store, $s) {
            $locked = Store::whereKey($store->id)->lockForUpdate()->firstOrFail();
            if ($locked->credits_welcomed_at === null) {
                $locked->forceFill([
                    'credits_welcomed_at' => now(),
                    'order_credits' => (int) $locked->order_credits + $s['welcome_orders'],
                    'ai_credits' => (int) $locked->ai_credits + $s['welcome_ai'],
                ])->save();
            }
        });
        $store->refresh();
    }

    /** Illimité 30 jours en cours (ou ancien pass 24 h) : fin la plus lointaine, sinon null */
    public function coveredUntil(Store $store): ?CarbonInterface
    {
        return collect([$store->live_pass_until, $store->live_month_until])->filter(fn ($at) => $at !== null && $at->isFuture())->sortDesc()->first();
    }

    /** Ces commandes sont-elles comptées pour cette boutique en ce moment ? */
    public function counting(Store $store): bool
    {
        return $this->settings()['paid'] && $this->coveredUntil($store) === null;
    }

    /** Retire des commandes du solde (sous verrou ; peut passer sous zéro) */
    public function debit(Store $store, int $orders): void
    {
        if ($orders > 0) {
            Store::whereKey($store->id)->decrement('order_credits', $orders);
        }
    }

    /**
     * Commandes créées pendant ce live (même annulées ensuite), sauf les fausses : annulées pour faux numéro, fraude
     * ou doublon (des inconnus ne peuvent pas faire monter le compte avec de fausses réservations).
     */
    public function ordersOf(LiveSession $session, ?CarbonInterface $day = null): int
    {
        $fake = [CancelReason::WrongNumber->value, CancelReason::Fraud->value, CancelReason::Duplicate->value];

        return LiveReservation::forStore($session->store_id)->where('live_session_id', $session->id)->whereNotNull('order_id')
            ->whereHas('order', fn ($o) => $o->where(fn ($q) => $q->whereNull('cancel_reason')->orWhereNotIn('cancel_reason', $fake))
                // Commandes WhatsApp : seulement celles créées ce jour-là (heure de la boutique)
                ->when($day !== null, fn ($q) => $q->whereBetween('created_at', [$day->copy()->startOfDay()->utc(), $day->copy()->endOfDay()->utc()])))
            ->distinct()->count('order_id');
    }

    /**
     * Ouvrir les commandes d'un live : illimité en cours, sinon au moins le minimum de commandes dans le solde. Rien
     * n'est compté quand les commandes payantes sont éteintes.
     */
    public function authorize(Store $store, LiveSession $session): void
    {
        $s = $this->settings();
        if (! $s['paid']) {
            $session->forceFill(['billing' => 'free_mode'])->save();

            return;
        }
        $this->welcome($store);
        DB::transaction(function () use ($store, $session, $s) {
            $store = Store::whereKey($store->id)->lockForUpdate()->firstOrFail();
            if ($this->coveredUntil($store) !== null) {
                $session->forceFill(['billing' => 'month'])->save();

                return;
            }
            if ((int) $store->order_credits < $s['min_orders']) {
                throw new BusinessRuleException('Il te faut au moins '.$s['min_orders'].' commandes dans ton solde pour ouvrir les commandes. Recharge ton solde.', 'payment');
            }
            $session->forceFill(['billing' => 'credits'])->save();
        });
    }

    /**
     * Fin du live : ses commandes retirées du solde, une seule fois. Commandes WhatsApp : jour par jour.
     */
    public function bill(LiveSession $session): void
    {
        if ($session->isWhatsApp()) {
            $this->billWhatsApp($session, true);

            return;
        }
        DB::transaction(function () use ($session) {
            $session = LiveSession::whereKey($session->id)->lockForUpdate()->firstOrFail();
            if ($session->billed_at !== null) {
                return;
            }
            $orders = $this->ordersOf($session);
            $used = 0;
            if ($session->billing === 'credits') {
                $store = Store::whereKey($session->store_id)->lockForUpdate()->firstOrFail();
                $used = $orders;
                $this->debit($store, $used);
            }
            $session->forceFill(['billed_orders' => $orders, 'billed_offered' => 0, 'billed_amount' => $used, 'billed_at' => now()])->save();
        });
    }

    /**
     * Commandes WhatsApp : chaque jour d'ouverture compté le soir venu (commandes du jour retirées du solde) ; à la
     * fermeture ($closing), aussi le jour en cours, puis les totaux sont gardés sur la session.
     */
    public function billWhatsApp(LiveSession $session, bool $closing): void
    {
        if ($session->started_at === null || $session->billed_at !== null) {
            return;
        }
        $tz = Store::find($session->store_id)?->timezone ?: config('app.timezone');
        $last = $closing ? ($session->ended_at ?? now())->copy()->setTimezone($tz)->startOfDay() : now($tz)->startOfDay()->subDay();
        $done = LiveSessionBill::forStore($session->store_id)->where('live_session_id', $session->id)->pluck('day')->map(fn ($d) => $d->toDateString())->all();
        for ($day = $session->started_at->copy()->setTimezone($tz)->startOfDay(); $day->lte($last); $day->addDay()) {
            if (! in_array($day->toDateString(), $done, true)) {
                $this->billDay($session, $day->copy());
            }
        }
        if ($closing) {
            DB::transaction(function () use ($session) {
                $session = LiveSession::whereKey($session->id)->lockForUpdate()->firstOrFail();
                if ($session->billed_at !== null) {
                    return;
                }
                $bills = LiveSessionBill::forStore($session->store_id)->where('live_session_id', $session->id);
                $session->forceFill(['billed_orders' => (int) (clone $bills)->sum('orders'), 'billed_offered' => 0,
                    'billed_amount' => (int) (clone $bills)->sum('amount'), 'billed_at' => now()])->save();
            });
        }
    }

    private function billDay(LiveSession $session, CarbonInterface $day): void
    {
        DB::transaction(function () use ($session, $day) {
            $store = Store::whereKey($session->store_id)->lockForUpdate()->firstOrFail();
            if (LiveSessionBill::forStore($store->id)->where('live_session_id', $session->id)->whereDate('day', $day->toDateString())->exists()) {
                return;
            }
            $orders = $this->ordersOf($session, $day);
            // Ouvertes pendant l'illimité : comptées comme d'habitude une fois les 30 jours finis
            $used = $session->billing === 'credits' || ($session->billing === 'month' && $this->coveredUntil($store) === null) ? $orders : 0;
            $this->debit($store, $used);
            LiveSessionBill::create(['store_id' => $store->id, 'live_session_id' => $session->id, 'day' => $day->toDateString(),
                'orders' => $orders, 'offered' => 0, 'amount' => $used]);
        });
    }

    /**
     * Commandes WhatsApp en pause : commandes payantes, pas d'illimité, et solde à zéro après les jours déjà comptés.
     * Les nouveaux codes ne sont plus pris ; recharger relance les commandes.
     */
    public function paused(LiveSession $session): bool
    {
        if (! $session->isWhatsApp() || $session->billing === 'free_mode' || ! $this->settings()['paid']) {
            return false;
        }
        $store = Store::find($session->store_id);

        return $store !== null && $this->coveredUntil($store) === null && (int) $store->order_credits <= 0;
    }

    /**
     * Pendant le live (ou après) : commandes prises, solde, solde après le live. Null quand rien n'est compté.
     *
     * @return array<string, mixed>|null
     */
    public function progress(LiveSession $session): ?array
    {
        if ($session->billing !== 'credits') {
            return null;
        }
        $store = Store::findOrFail($session->store_id);
        $billed = $session->billed_at !== null;
        $days = $session->isWhatsApp() ? $session->bills()->get() : collect();
        $orders = match (true) {
            $billed => (int) $session->billed_orders,
            $session->isWhatsApp() => $this->ordersOf($session, now($store->timezone ?: config('app.timezone'))),
            default => $this->ordersOf($session),
        };
        $balance = (int) $store->order_credits;
        $min = $this->settings()['min_orders'];

        return [
            'orders' => $orders,
            'used' => $billed ? (int) $session->billed_amount : $orders,
            'balance' => $balance,
            // Pendant : le solde quand ces commandes seront retirées ; après : le solde actuel
            'after' => $billed ? $balance : $balance - $orders,
            'recharge' => $billed && $balance < $min,
            'min_orders' => $min,
            'billed' => $billed,
            'per_day' => $session->isWhatsApp(),
            'days' => $days->map(fn (LiveSessionBill $b) => ['day' => $b->day->toDateString(), 'orders' => $b->orders, 'used' => $b->amount])->values()->all(),
        ];
    }

    /**
     * « récap » du marchand : refusé quand les commandes sont comptées et que le solde est vide (un récap déjà envoyé
     * reste confirmable, même sous zéro).
     */
    public function canRecap(Store $store): bool
    {
        return ! $this->counting($store) || (int) $store->fresh()->order_credits > 0;
    }

    /**
     * Commandes WhatsApp hors live (récap, catalogue, modèles) confirmées les jours passés (heure de la boutique) :
     * retirées du solde, un jour compté par boutique. Les fausses (faux numéro, fraude, doublon) annulées avant ne
     * comptent pas. Alerte quand le solde passe sous le seuil. Renvoie le nombre de commandes retirées.
     */
    public function billOrders(): int
    {
        $fake = [CancelReason::WrongNumber->value, CancelReason::Fraud->value, CancelReason::Duplicate->value];
        $total = 0;
        $storeIds = Order::withoutGlobalScopes()->where('credit_due', true)->whereNull('credit_billed_at')->whereNotNull('confirmed_at')
            ->distinct()->pluck('store_id');
        foreach ($storeIds as $storeId) {
            $total += DB::transaction(function () use ($storeId, $fake) {
                $store = Store::whereKey($storeId)->lockForUpdate()->first();
                if ($store === null) {
                    return 0;
                }
                $tz = $store->timezone ?: config('app.timezone');
                $today = now($tz)->startOfDay();
                $orders = Order::withoutGlobalScopes()->where('store_id', $store->id)->where('credit_due', true)->whereNull('credit_billed_at')
                    ->where('confirmed_at', '<', $today->copy()->utc())->get(['id', 'confirmed_at', 'cancel_reason', 'credit_channel']);
                if ($orders->isEmpty()) {
                    return 0;
                }
                [$false, $counted] = $orders->partition(fn (Order $o) => $o->cancel_reason !== null && in_array($o->cancel_reason->value, $fake, true));
                $before = (int) $store->order_credits;
                foreach ($counted->groupBy(fn (Order $o) => $o->confirmed_at->copy()->setTimezone($tz)->toDateString()) as $day => $group) {
                    $bill = OrderCreditBill::forStore($store->id)->firstOrNew(['store_id' => $store->id, 'day' => $day]);
                    $detail = $bill->detail ?? [];
                    foreach ($group->countBy('credit_channel') as $channel => $count) {
                        $detail[$channel] = ($detail[$channel] ?? 0) + $count;
                    }
                    $bill->fill(['orders' => (int) $bill->orders + $group->count(), 'amount' => (int) $bill->amount + $group->count(), 'detail' => $detail])->save();
                }
                $this->debit($store, $counted->count());
                Order::withoutGlobalScopes()->whereIn('id', $counted->pluck('id'))->update(['credit_billed_at' => now()]);
                Order::withoutGlobalScopes()->whereIn('id', $false->pluck('id'))->update(['credit_due' => false, 'credit_billed_at' => now()]);
                $this->alertLow($store, $before, $before - $counted->count());

                return $counted->count();
            });
        }

        return $total;
    }

    /**
     * Solde passé sous le seuil d'alerte (ou à zéro) : l'équipe est prévenue, une fois par passage.
     */
    private function alertLow(Store $store, int $before, int $after): void
    {
        $at = $this->settings()['alert_at'];
        if ($before === $after || $this->coveredUntil($store) !== null) {
            return;
        }
        $title = match (true) {
            $before > 0 && $after <= 0 => 'Ton solde de commandes est à zéro',
            $before > $at && $after <= $at => "Il te reste {$after} commande".($after > 1 ? 's' : '').' dans ton solde',
            default => null,
        };
        if ($title !== null) {
            DB::afterCommit(fn () => app(TeamNotifier::class)->notify($store, Permission::BillingManage->value,
                new CreditsNotice($store->id, $title, 'Recharge pour continuer à envoyer des récaps et prendre des commandes WhatsApp.')));
        }
    }

    /**
     * Ce que voit la boutique : solde, packs et illimité, ce qui a été utilisé ce mois-ci, paiements.
     *
     * @return array<string, mixed>
     */
    public function overview(Store $store): array
    {
        $s = $this->settings();
        if ($s['paid']) {
            $this->welcome($store);
        }
        $store->refresh();
        $orders = (int) $store->order_credits;
        $since = now()->startOfMonth();
        $covered = $this->coveredUntil($store);

        $lives = LiveSession::forStore($store->id)->where('billing', 'credits')->where('channel', 'live')->where('billed_at', '>=', $since)
            ->latest('billed_at')->get(['id', 'title', 'started_at', 'billed_amount'])
            ->map(fn (LiveSession $l) => ['kind' => 'live', 'label' => $l->title ?: 'Live', 'at' => $l->started_at?->toIso8601String(), 'orders' => -(int) $l->billed_amount]);
        $whatsapp = (int) LiveSessionBill::forStore($store->id)->where('day', '>=', $since->toDateString())->sum('amount');
        $orderBills = OrderCreditBill::forStore($store->id)->where('day', '>=', $since->toDateString())->get(['amount', 'detail']);
        $whatsappOrders = (int) $orderBills->sum('amount');
        // Détail par façon de vendre : recap, catalog, models (la vente automatique)
        $whatsappDetail = [];
        foreach ($orderBills as $bill) {
            foreach ($bill->detail ?? [] as $channel => $count) {
                $whatsappDetail[$channel] = ($whatsappDetail[$channel] ?? 0) + (int) $count;
            }
        }
        $boosts = Boost::forStore($store->id)->where('credits_used', '>', 0)->where('updated_at', '>=', $since)->get(['id', 'name', 'credits_used'])
            ->map(fn (Boost $b) => ['kind' => 'boost', 'label' => $b->name, 'at' => null, 'orders' => -(int) $b->credits_used]);
        $ai = AiUsage::where('store_id', $store->id)->where('succeeded', true)->whereNotIn('feature', Assistant::INCLUDED)->where('created_at', '>=', $since)->count();

        return [
            'paid' => $s['paid'],
            'orders' => $orders,
            'ai' => (int) $store->ai_credits,
            'low' => $s['paid'] && $covered === null && $orders <= $s['alert_at'],
            'month_until' => $covered?->toIso8601String(),
            'packs' => $this->packs(),
            'month' => ['price' => $s['month_price'], 'ai' => $s['month_ai']],
            'min_orders' => $s['min_orders'],
            'boost_weight' => $s['boost_weight'],
            // Moyen de console › Paiements : lien marchand Wave (numéro qui paie, QR code, « J'ai payé ») ou prestataire
            'manual_payment' => app(BillingSettings::class)->manual(),
            'wave_qr_url' => app(BillingSettings::class)->manual() ? app(BillingSettings::class)->qrUrl() : null,
            // Le prochain live peut-il s'ouvrir : rien n'est compté, illimité, oui, ou recharge demandée
            'next' => ! $s['paid'] ? 'free_mode' : ($covered !== null ? 'covered' : ($orders >= $s['min_orders'] ? 'ok' : 'pay')),
            'usage' => [
                'lives' => $lives->values()->all(),
                'whatsapp' => $whatsapp,
                'whatsapp_orders' => $whatsappOrders,
                'whatsapp_detail' => (object) $whatsappDetail,
                'boosts' => $boosts->values()->all(),
                'ai' => $ai,
            ],
            'payments' => SubscriptionInvoice::forStore($store->id)->whereIn('kind', self::KINDS)->whereIn('status', ['paid', 'offered', 'pending'])
                ->latest('id')->limit(30)->get()->map(fn (SubscriptionInvoice $i) => [
                    'number' => $i->number, 'kind' => $i->kind, 'label' => self::label($i), 'amount' => $i->amount,
                    'status' => $i->status, 'paid_at' => $i->paid_at?->toIso8601String(), 'created_at' => $i->created_at->toIso8601String(),
                    // Lien marchand Wave en attente : le panneau Wave peut être rouvert, « J'ai payé » signalé ou non
                    'manual' => $i->provider === 'wave_link',
                    'checkout_url' => $i->status === 'pending' && $i->provider === 'wave_link' ? $i->checkout_url : null,
                    'claimed_at' => $i->provider === 'wave_link' ? ($i->raw['claimed_at'] ?? null) : null,
                ])->all(),
        ];
    }

    public static function label(SubscriptionInvoice $invoice): string
    {
        return match ($invoice->kind) {
            'credits_pack' => 'Pack de '.number_format((int) $invoice->credit_orders, 0, ',', ' ').' commandes'.($invoice->ai_actions ? ' + '.$invoice->ai_actions.' IA' : ''),
            'credits_month', 'live_month' => 'Illimité 30 jours',
            'live_day' => 'Lives pendant 24 h',
            'ai_pack' => 'Recharge IA : '.$invoice->ai_actions.' actions',
            default => 'Crédit live',
        };
    }

    /**
     * Facture d'un pack affiché (par son id) ou de l'illimité 30 jours, payée par le moyen choisi dans console › Paiements
     * (lien marchand Wave : $payerPhone, le numéro Wave qui paie).
     */
    public function checkout(Store $store, string $kind, User $user, ?int $pack = null, ?string $payerPhone = null): SubscriptionInvoice
    {
        $s = $this->settings();
        if ($kind === 'month') {
            $data = ['kind' => 'credits_month', 'billing_cycle' => 'monthly', 'amount' => $s['month_price'], 'ai_actions' => $s['month_ai']];
        } else {
            $chosen = $pack === null ? null : collect($this->packs())->firstWhere('index', $pack);
            if (! $chosen || $chosen['orders'] <= 0) {
                throw new BusinessRuleException('Choisis un pack.', 'pack');
            }
            $data = ['kind' => 'credits_pack', 'billing_cycle' => 'once', 'amount' => $chosen['price'], 'credit_orders' => $chosen['orders'], 'ai_actions' => $chosen['ai']];
        }
        $invoice = new SubscriptionInvoice($data);

        return app(Billing::class)->payCredits($store, $user, $data, self::label($invoice).' · '.$store->name, $payerPhone);
    }

    /**
     * Paiement reçu (ou offert par la console) : commandes et IA ajoutées, ou 30 jours de plus à partir de maintenant
     * ou de la fin en cours. Les anciens paiements encore en attente (crédit live, recharge IA) sont convertis.
     */
    public function activate(Store $store, SubscriptionInvoice $invoice): string
    {
        $ai = (int) $invoice->ai_actions;
        switch ($invoice->kind) {
            case 'credits_pack':
            case 'live_credit':
                $orders = $invoice->kind === 'credits_pack' ? (int) $invoice->credit_orders : intdiv((int) $invoice->amount, max(1, $this->packs()[0]['unit'] ?? 1));
                $store->forceFill(['order_credits' => (int) $store->order_credits + $orders, 'ai_credits' => (int) $store->ai_credits + $ai])->save();

                return $orders.' commandes'.($ai ? ' et '.$ai.' actions IA' : '').' ajoutées : solde de '.$store->order_credits.' commandes';
            case 'ai_pack':
                $store->forceFill(['ai_credits' => (int) $store->ai_credits + $ai])->save();

                return $ai.' actions IA ajoutées';
            case 'live_day':
                $from = $store->live_pass_until?->isFuture() ? $store->live_pass_until : now();
                $store->forceFill(['live_pass_until' => $from->copy()->addDay()])->save();

                return 'Illimité jusqu\'à '.$store->live_pass_until->locale('fr')->isoFormat('dddd HH:mm');
            default:
                $from = $store->live_month_until?->isFuture() ? $store->live_month_until : now();
                $store->forceFill(['live_month_until' => $from->copy()->addDays(30), 'ai_credits' => (int) $store->ai_credits + $ai])->save();

                return 'Illimité jusqu\'au '.$store->live_month_until->locale('fr')->isoFormat('D MMMM à HH:mm').($ai ? ', '.$ai.' actions IA ajoutées' : '');
        }
    }

    /**
     * Lives restés ouverts plus de MAX_HOURS heures : fermés et comptés ; commandes WhatsApp comptées chaque soir.
     */
    public function closeStale(): int
    {
        $stale = LiveSession::withoutGlobalScopes()->where('status', 'live')->where('channel', 'live')->where('started_at', '<', now()->subHours(self::MAX_HOURS))->get();
        $stale = $stale->merge(LiveSession::withoutGlobalScopes()->where('status', 'live')->where('channel', LiveSession::CHANNEL_WHATSAPP)
            ->whereNotNull('orders_until')->where('orders_until', '<=', now())->get());
        $stale->each(fn (LiveSession $session) => app(LiveSales::class)->end($session));
        LiveSession::withoutGlobalScopes()->where('status', 'live')->where('channel', LiveSession::CHANNEL_WHATSAPP)->get()
            ->each(fn (LiveSession $session) => $this->billWhatsApp($session, false));
        // Commandes gardées actives après le live : à l'heure dite, elles s'arrêtent et le live est compté
        $expired = LiveSession::withoutGlobalScopes()->where('status', 'ended')->whereNull('billed_at')
            ->whereNotNull('orders_until')->where('orders_until', '<=', now())->get();
        $expired->each(fn (LiveSession $session) => $this->bill($session));

        return $stale->count() + $expired->count();
    }
}
