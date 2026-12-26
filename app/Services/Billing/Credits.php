<?php

namespace App\Services\Billing;

use App\Enums\CancelReason;
use App\Exceptions\BusinessRuleException;
use App\Models\LiveReservation;
use App\Models\LiveSession;
use App\Models\LiveSessionBill;
use App\Models\PlatformSetting;
use App\Models\ProOrder;
use App\Models\Store;
use App\Models\SubscriptionInvoice;
use App\Models\User;
use App\Services\Live\LiveSales;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * Packs de commandes Pro et réglages du compteur. Chaque formule comprend ses commandes Pro et autant d'actions IA
 * (voir ProOrders, qui compte) ; un abonné qui a tout utilisé achète un pack (commandes et IA), parmi ceux réglés dans
 * la console. Un pack n'a pas de date de fin et sert après les commandes de la formule.
 *
 * Bilan des lives et des commandes WhatsApp : ici aussi, mais rien n'y est retiré, tout est compté à la commande.
 */
class Credits
{
    public const DEFAULTS = [
        // Commandes Pro (et autant d'actions IA) de l'essai gratuit
        'welcome_orders' => 50,
        // Alerte quand il en reste ce nombre
        'alert_at' => 10,
        // Jours laissés après l'échéance avant le retour à la formule gratuite
        'grace_days' => 3,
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

    /** Un live resté ouvert plus longtemps est fermé tout seul */
    public const MAX_HOURS = 12;

    public function __construct(private readonly ProOrders $pro, private readonly PlanLimits $limits) {}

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

    /** Ancien illimité 30 jours (ou pass 24 h) encore en cours : fin la plus lointaine, sinon null */
    public function coveredUntil(Store $store): ?CarbonInterface
    {
        return $this->pro->unlimitedUntil($store);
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

    /** Ouvrir les commandes d'un live : il faut au moins une commande Pro à prendre */
    public function authorize(Store $store, LiveSession $session): void
    {
        if (! $this->pro->open($store)) {
            throw new BusinessRuleException(ProOrders::EMPTY, 'payment');
        }
        $session->forceFill(['billing' => $this->pro->left($store) === null ? 'month' : 'credits'])->save();
    }

    /**
     * Bilan à la fin du live, une seule fois. Commandes WhatsApp : jour par jour.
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
            $session->forceFill(['billed_orders' => $orders, 'billed_offered' => 0, 'billed_amount' => $session->billing === 'credits' ? $orders : 0, 'billed_at' => now()])->save();
        });
    }

    /**
     * Commandes WhatsApp : bilan de chaque jour d'ouverture, fait le soir venu ; à la fermeture ($closing), aussi le jour en cours, puis les totaux sont gardés sur la session.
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
            $used = $session->billing === 'credits' ? $orders : 0;
            LiveSessionBill::create(['store_id' => $store->id, 'live_session_id' => $session->id, 'day' => $day->toDateString(),
                'orders' => $orders, 'offered' => 0, 'amount' => $used]);
        });
    }

    /** Commandes Pro terminées : ce live (ou ces commandes WhatsApp) n'en prend plus ; une recharge les relance */
    public function paused(LiveSession $session): bool
    {
        $store = Store::find($session->store_id);

        return $store !== null && ! $this->pro->open($store);
    }

    /**
     * Pendant le live (ou après) : commandes prises, et commandes Pro restantes (null : sans limite).
     *
     * @return array<string, mixed>
     */
    public function progress(LiveSession $session): array
    {
        $store = Store::findOrFail($session->store_id);
        $billed = $session->billed_at !== null;
        $days = $session->isWhatsApp() ? $session->bills()->get() : collect();
        $left = $this->pro->left($store);

        return [
            'orders' => match (true) {
                $billed => (int) $session->billed_orders,
                $session->isWhatsApp() => $this->ordersOf($session, now($store->timezone ?: config('app.timezone'))),
                default => $this->ordersOf($session),
            },
            'left' => $left,
            // Avertissement affiché à l'écran du live
            'low' => $left !== null && $left <= $this->settings()['alert_at'],
            'billed' => $billed,
            'per_day' => $session->isWhatsApp(),
            'days' => $days->map(fn (LiveSessionBill $b) => ['day' => $b->day->toDateString(), 'orders' => $b->orders])->values()->all(),
        ];
    }

    /** « récap » du marchand : refusé quand il ne reste plus de commandes Pro */
    public function canRecap(Store $store): bool
    {
        return $this->pro->open($store);
    }

    /**
     * Ce que voit la boutique : commandes Pro et actions IA restantes, ce que comprend la formule, packs achetés,
     * commandes de la période par façon de vendre, paiements.
     *
     * @return array<string, mixed>
     */
    public function overview(Store $store): array
    {
        $store->refresh();
        $window = $this->pro->window($store);
        $left = $this->pro->left($store);
        $covered = $this->coveredUntil($store);
        $aiUsed = $this->limits->used($store, 'ai_actions_per_month');
        $channels = ProOrder::where('store_id', $store->id)->whereNull('released_at')->where('created_at', '>=', $window['start'])
            ->selectRaw('channel, count(*) as n')->groupBy('channel')->pluck('n', 'channel');

        return [
            'plan' => $this->limits->plan($store)?->name,
            // Restantes en tout (null : sans limite)
            'orders' => $left,
            'ai' => $window['ai'] === null ? null : max(0, $window['ai'] - $aiUsed) + max(0, (int) $store->ai_credits),
            // Comprises dans la formule pour la période, et déjà utilisées
            'included' => $window['orders'],
            'used' => $this->pro->used($store, $window),
            'ai_included' => $window['ai'],
            'ai_used' => $aiUsed,
            'period_end' => $window['end']->toIso8601String(),
            'trial' => $window['trial'],
            // Packs achetés, pas encore utilisés
            'extra' => max(0, (int) $store->order_credits),
            'extra_ai' => max(0, (int) $store->ai_credits),
            'low' => $left !== null && $left <= $this->settings()['alert_at'] && ($window['orders'] !== 0 || $left > 0),
            'month_until' => $covered?->toIso8601String(),
            'packs' => $this->packs(),
            'can_buy' => $this->canBuy($store),
            // Moyen de console › Paiements : lien marchand Wave (numéro qui paie, QR code, « J'ai payé ») ou prestataire
            'manual_payment' => app(BillingSettings::class)->manual(),
            'wave_qr_url' => app(BillingSettings::class)->manual() ? app(BillingSettings::class)->qrUrl() : null,
            // Le prochain live peut-il s'ouvrir
            'next' => $left === null ? 'covered' : ($left > 0 ? 'ok' : 'pay'),
            'usage' => (object) $channels->map(fn ($n) => (int) $n)->all(),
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

    /** Packs réservés aux boutiques qui ont une formule avec des commandes Pro (payée ou offerte, pas l'essai) */
    public function canBuy(Store $store): bool
    {
        $window = $this->pro->window($store);

        return ! $window['trial'] && $window['orders'] !== 0;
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
     * Facture d'un pack affiché (par son id), payée par le moyen choisi dans console › Paiements (lien marchand Wave :
     * $payerPhone, le numéro Wave qui paie).
     */
    public function checkout(Store $store, User $user, ?int $pack = null, ?string $payerPhone = null): SubscriptionInvoice
    {
        if (! $this->canBuy($store)) {
            throw new BusinessRuleException('Choisis d\'abord une formule : les packs s\'ajoutent à un abonnement.', 'plan');
        }
        $chosen = $pack === null ? null : collect($this->packs())->firstWhere('index', $pack);
        if (! $chosen || $chosen['orders'] <= 0) {
            throw new BusinessRuleException('Choisis un pack.', 'pack');
        }
        $data = ['kind' => 'credits_pack', 'billing_cycle' => 'once', 'amount' => $chosen['price'], 'credit_orders' => $chosen['orders'], 'ai_actions' => $chosen['ai']];

        return app(Billing::class)->payCredits($store, $user, $data, self::label(new SubscriptionInvoice($data)).' · '.$store->name, $payerPhone);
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

                return $orders.' commandes'.($ai ? ' et '.$ai.' actions IA' : '').' ajoutées';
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
