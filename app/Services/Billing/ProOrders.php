<?php

namespace App\Services\Billing;

use App\Enums\OrderStatus;
use App\Enums\Permission;
use App\Enums\SubscriptionStatus;
use App\Exceptions\QuotaExceededException;
use App\Models\LiveReservation;
use App\Models\LiveSession;
use App\Models\Order;
use App\Models\ProOrder;
use App\Models\Store;
use App\Notifications\CreditsNotice;
use App\Services\Accounts\TeamNotifier;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * Compteur unique des commandes Pro : celles prises en live, par WhatsApp (récap, catalogue, chatbot) et venues d'un
 * boost. Chaque formule en comprend un nombre par période de 30 jours (7 à la semaine) ; les packs achetés prennent
 * ensuite le relais. Saisie à la main et boutique en ligne : jamais comptées.
 *
 * Une place est comptée dès que le client réserve, donc le compte ne passe jamais sous zéro. À zéro, live, commandes
 * WhatsApp et chatbot s'arrêtent tout de suite ; ils repartent dès qu'un pack ou une formule est payé. Une commande
 * annulée rend sa place.
 */
class ProOrders
{
    /** Outils de vente retirés de la formule gratuite, gardés tant qu'il reste des commandes achetées */
    public const TOOLS = ['live', 'live_screens', 'whatsapp_codes', 'reply_bot', 'whatsapp_catalog', 'boost', 'boost_ads'];

    public const CLOSED = 'Les commandes sont fermées pour le moment.';

    public const EMPTY = 'Toutes tes commandes Pro sont utilisées : achète un pack ou passe à la formule supérieure pour continuer.';

    /** Part des commandes de la formule à partir de laquelle l'équipe est prévenue */
    private const WARNING = 0.8;

    /** Une réservation sans commande ne garde pas sa place plus longtemps */
    private const HOLD_HOURS = 48;

    public function __construct(private readonly PlanLimits $limits) {}

    /** Boutique dont l'abonnement paie les commandes */
    public function account(Store $store): Store
    {
        return $this->limits->coveringStore($store) ?? $store;
    }

    /**
     * Période en cours et commandes comprises (null : sans limite). Abonnement payé : 30 jours (7 à la semaine) comptés
     * depuis son début. Essai : un nombre fixe pour tout l'essai. Formule gratuite ou offerte : le mois civil.
     *
     * @return array{start: CarbonImmutable, end: CarbonImmutable, orders: ?int, ai: ?int, trial: bool}
     */
    public function window(Store $store): array
    {
        // Abonnement relu : il a pu changer depuis (paiement, fin d'essai)
        $store->unsetRelation('currentSubscription')->unsetRelation('billingStore');
        $account = $this->account($store);
        $plan = $this->limits->plan($store);
        $orders = $this->included($plan?->limits, 'pro_orders');
        $ai = $this->included($plan?->limits, 'ai_actions_per_month');
        $sub = $account->currentSubscription()->first();

        if ($sub !== null && $plan !== null && $sub->plan_id === $plan->id && $sub->current_period_start !== null) {
            $start = CarbonImmutable::instance($sub->current_period_start);
            if ($sub->status === SubscriptionStatus::Trialing) {
                $given = app(Credits::class)->settings()['welcome_orders'];

                return ['start' => $start, 'end' => CarbonImmutable::instance($sub->trial_ends_at ?? $start->addDays(30)),
                    'orders' => $orders === null ? $given : min($orders, $given), 'ai' => $ai === null ? $given : min($ai, $given), 'trial' => true];
            }
            $days = $sub->billing_cycle === 'weekly' ? 7 : 30;
            $start = $start->addDays($days * (int) floor($start->diffInSeconds(now(), false) / 86400 / $days));
            $share = fn (?int $n) => $n === null || $days === 30 ? $n : (int) ceil($n * 7 / 30);

            return ['start' => $start, 'end' => $start->addDays($days), 'orders' => $share($orders), 'ai' => $share($ai), 'trial' => false];
        }
        $start = CarbonImmutable::now($account->timezone ?: config('app.timezone'))->startOfMonth();

        return ['start' => $start->utc(), 'end' => $start->addMonth()->utc(), 'orders' => $orders, 'ai' => $ai, 'trial' => false];
    }

    /** Nombre compris ; une formule qui ne le précise pas n'en a pas (jamais illimité par oubli) */
    private function included(?array $limits, string $key): ?int
    {
        if (! array_key_exists($key, $limits ?? [])) {
            return 0;
        }

        return $limits[$key] === null ? null : (int) $limits[$key];
    }

    /** Commandes de la formule déjà prises dans la période */
    public function used(Store $store, ?array $window = null): int
    {
        $window ??= $this->window($store);

        return ProOrder::where('account_id', $this->account($store)->id)->where('source', ProOrder::PLAN)->whereNull('released_at')
            ->where('created_at', '>=', $window['start'])->count();
    }

    /** Ancien illimité de 30 jours, encore en cours */
    public function unlimitedUntil(Store $store): ?CarbonInterface
    {
        return collect([$store->live_pass_until, $store->live_month_until])->filter(fn ($at) => $at !== null && $at->isFuture())->sortDesc()->first();
    }

    /**
     * Commandes qu'on peut encore prendre : formule, plus packs achetés, moins les places gardées par des clients qui
     * n'ont pas encore de commande ($except : celle de la commande qui se crée). Null : sans limite.
     */
    public function left(Store $store, bool $withHolds = true, int $except = 0): ?int
    {
        $store = $store->fresh() ?? $store;
        $window = $this->window($store);
        if ($window['orders'] === null || $this->unlimitedUntil($store) !== null) {
            return null;
        }
        $raw = max(0, $window['orders'] - $this->used($store, $window)) + max(0, (int) $store->order_credits);

        return max(0, $raw - ($withHolds ? max(0, $this->holds($store) - $except) : 0));
    }

    /** Reste-t-il au moins une commande à prendre ? */
    public function open(Store $store): bool
    {
        return $this->left($store) !== 0;
    }

    /** Commandes achetées (ou illimité) encore utilisables : les outils restent ouverts, même en formule gratuite */
    public function bought(Store $store): bool
    {
        return (int) $store->order_credits > 0 || $this->unlimitedUntil($store) !== null;
    }

    /** Clients qui ont une pièce gardée sans commande, dans un live ou des commandes WhatsApp */
    private function holds(Store $store): int
    {
        return LiveReservation::withoutGlobalScopes()->where('store_id', $store->id)->where('status', 'reserved')->whereNull('order_id')
            ->where('created_at', '>=', now()->subHours(self::HOLD_HOURS))->get(['id', 'live_session_id', 'customer_phone'])
            ->unique(fn (LiveReservation $r) => $r->customer_phone === null ? 'r'.$r->id : $r->live_session_id.'|'.$r->customer_phone)
            ->reject(fn (LiveReservation $r) => $this->ordered((int) $r->live_session_id, $r->customer_phone))->count();
    }

    /** Ce client a déjà une commande ouverte dans ce live : ses articles suivants s'y ajoutent, sans nouvelle place */
    private function ordered(int $sessionId, ?string $phone): bool
    {
        return $phone !== null && LiveReservation::withoutGlobalScopes()->where('live_session_id', $sessionId)->where('customer_phone', $phone)->whereNotNull('order_id')
            ->whereHas('order', fn ($q) => $q->withoutGlobalScopes()->whereIn('status', [OrderStatus::PendingConfirmation->value, OrderStatus::Confirmed->value]))->exists();
    }

    /**
     * Place d'un client qui réserve, dans la transaction de la réservation : deux clients ne prennent pas la dernière.
     */
    public function hasRoomFor(LiveSession $session, ?string $phone): bool
    {
        $store = Store::findOrFail($session->store_id);
        $this->lock($store);
        $held = $phone !== null && LiveReservation::withoutGlobalScopes()->where('live_session_id', $session->id)->where('customer_phone', $phone)
            ->where('status', 'reserved')->whereNull('order_id')->where('created_at', '>=', now()->subHours(self::HOLD_HOURS))->exists();

        return $held || $this->ordered($session->id, $phone) || $this->open($store);
    }

    /** Toujours dans le même ordre (boutique et boutique qui paie) : deux commandes en même temps ne se bloquent pas */
    public function lock(Store $store): void
    {
        Store::whereIn('id', array_unique([$this->account($store)->id, $store->id]))->orderBy('id')->lockForUpdate()->get();
    }

    /**
     * Compte la commande, dans la transaction qui la crée. $held : le client avait réservé, sa place est déjà gardée.
     *
     * @throws QuotaExceededException
     */
    public function take(Store $store, Order $order, string $channel, bool $held = false): void
    {
        if (! $this->tryTake($store, $order, $channel, $held)) {
            throw new QuotaExceededException(self::EMPTY);
        }
    }

    public function tryTake(Store $store, Order $order, string $channel, bool $held = false): bool
    {
        return DB::transaction(function () use ($store, $order, $channel, $held) {
            $account = $this->account($store);
            $this->lock($store);
            $store = $store->fresh();
            if (ProOrder::where('order_id', $order->id)->exists()) {
                return true;
            }
            $window = $this->window($store);
            $free = $this->unlimitedUntil($store) !== null;
            if (! $free && $this->left($store, ! $held) === 0) {
                return false;
            }
            $source = match (true) {
                $free => ProOrder::UNLIMITED,
                $window['orders'] === null || $this->used($store, $window) < $window['orders'] => ProOrder::PLAN,
                default => ProOrder::BALANCE,
            };
            if ($source === ProOrder::BALANCE) {
                Store::whereKey($store->id)->decrement('order_credits');
            }
            ProOrder::create(['store_id' => $store->id, 'account_id' => $account->id, 'order_id' => $order->id, 'channel' => $channel, 'source' => $source]);
            $this->warn($store->fresh(), $held ? 1 : 0);

            return true;
        });
    }

    /** Commande annulée : sa place est rendue (à la formule, ou au pack acheté) */
    public function release(Order $order): void
    {
        DB::transaction(function () use ($order) {
            $row = ProOrder::where('order_id', $order->id)->whereNull('released_at')->lockForUpdate()->first();
            if ($row === null) {
                return;
            }
            $row->update(['released_at' => now()]);
            if ($row->source === ProOrder::BALANCE) {
                // Après la commande : la boutique n'est pas verrouillée derrière elle
                DB::afterCommit(fn () => Store::whereKey($row->store_id)->increment('order_credits'));
            }
        });
    }

    /**
     * L'équipe est prévenue à 80 % des commandes de la formule, quand il en reste peu, puis à zéro : une fois chacun
     * par période, et de nouveau après une recharge.
     */
    private function warn(Store $store, int $except): void
    {
        $left = $this->left($store, true, $except);
        if ($left === null) {
            return;
        }
        $window = $this->window($store);
        $few = app(Credits::class)->settings()['alert_at'];
        $level = match (true) {
            $left === 0 => 'empty',
            $left <= $few => 'few',
            $window['orders'] > 0 && (int) $store->order_credits <= 0 && $this->used($store, $window) >= (int) ceil($window['orders'] * self::WARNING) => 'most',
            default => null,
        };
        $notices = $store->billing_notices ?? [];
        $period = $window['start']->toDateString();
        if ($level === null || ($notices['pro_'.$level] ?? null) === $period) {
            return;
        }
        Store::whereKey($store->id)->update(['billing_notices' => json_encode(['pro_'.$level => $period] + $notices)]);
        [$title, $body] = match ($level) {
            'empty' => ['Commandes Pro terminées', 'Le live, les commandes WhatsApp et le chatbot sont arrêtés. Les commandes déjà prises sont gardées et la saisie à la main continue. Achète un pack ou change de formule pour repartir.'],
            'few' => ["Il te reste {$left} commande".($left > 1 ? 's' : '').' Pro', 'À zéro, le live, les commandes WhatsApp et le chatbot s\'arrêtent. Recharge maintenant pour ne pas être coupé.'],
            default => ["Il te reste {$left} commandes Pro", 'Tu as utilisé plus de 80 % des commandes de ta formule pour cette période.'],
        };
        DB::afterCommit(fn () => app(TeamNotifier::class)->notify($store, Permission::BillingManage->value, new CreditsNotice($store->id, $title, $body)));
    }

    /** Recharge reçue : les alertes « il en reste peu » et « terminées » pourront repartir */
    public function rearm(Store $store): void
    {
        $store->forceFill(['billing_notices' => array_diff_key($store->billing_notices ?? [], ['pro_few' => 1, 'pro_empty' => 1, 'pro_most' => 1]) ?: null])->save();
    }
}
