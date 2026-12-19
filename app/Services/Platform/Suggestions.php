<?php

namespace App\Services\Platform;

use App\Enums\OrderStatus;
use App\Enums\Permission;
use App\Models\LiveSession;
use App\Models\Order;
use App\Models\Store;
use App\Models\SuggestionState;
use App\Models\User;
use App\Services\Accounts\StoreRoles;
use App\Services\Billing\Credits;

/**
 * Suggestions « Bon à savoir » : un service qui rendrait la vie plus simple, proposé à l'endroit où il sert, juste
 * après l'action (commande enregistrée, live préparé). Une seule par écran, tirée de l'activité de la boutique, jamais
 * pour un service déjà utilisé. « Plus tard » la fait revenir dans 7 jours, la croix la ferme pour de bon, et une
 * personne ne découvre pas plus d'une nouvelle suggestion par jour. Le solde bas avant un live n'est pas une
 * découverte : il est dit à chaque fois, tant qu'il n'est pas remis à plus tard.
 */
class Suggestions
{
    /** Suggestions possibles par endroit, dans l'ordre de préférence */
    public const PLACES = ['order_saved' => ['recap'], 'live_prepare' => ['low_balance']];

    public const ACTIONS = ['later', 'never', 'open', 'listen'];

    /** « Plus tard » : la suggestion revient après ce délai */
    public const SNOOZE_DAYS = 7;

    /** Récap est proposé à partir de ce nombre de commandes saisies à la main en 7 jours */
    public const MANUAL_ORDERS = 10;

    /** Un service utilisé depuis moins longtemps n'est pas proposé */
    public const USED_DAYS = 30;

    /** Suggestions dites à chaque fois (elles préviennent, elles ne font pas découvrir un service) */
    private const WARNINGS = ['low_balance'];

    public function __construct(private readonly Credits $credits, private readonly StoreRoles $roles) {}

    /**
     * La suggestion à montrer à cet endroit, ou null. La montrer la compte comme vue.
     *
     * @return array<string, mixed>|null
     */
    public function at(Store $store, User $user, string $place): ?array
    {
        $states = SuggestionState::forStore($store->id)->where('user_id', $user->id)->get()->keyBy('key');
        // Une nouvelle suggestion déjà découverte aujourd'hui : les autres attendent demain
        $discoveredToday = $states->contains(fn (SuggestionState $s) => ! in_array($s->key, self::WARNINGS, true) && $s->first_shown_at?->isToday());
        foreach (self::PLACES[$place] ?? [] as $key) {
            $state = $states->get($key);
            if ($state?->dismissed_at !== null || $state?->snoozed_until?->isFuture()) {
                continue;
            }
            if (! in_array($key, self::WARNINGS, true) && $state?->first_shown_at === null && $discoveredToday) {
                continue;
            }
            $suggestion = match ($key) {
                'recap' => $this->recap($store, $user),
                'low_balance' => $this->lowBalance($store),
                default => null,
            };
            if ($suggestion !== null) {
                $this->touch($store, $user, $key, fn (SuggestionState $s) => $s->forceFill([
                    'shown_count' => $s->shown_count + 1, 'first_shown_at' => $s->first_shown_at ?? now(), 'last_shown_at' => now(),
                ]));

                return ['key' => $key] + $suggestion;
            }
        }

        return null;
    }

    /** Ce que la personne a fait de la suggestion : plus tard, ne plus proposer, ouverte, écoutée */
    public function record(Store $store, User $user, string $key, string $action): void
    {
        $this->touch($store, $user, $key, fn (SuggestionState $s) => $s->forceFill(match ($action) {
            'later' => ['snoozed_until' => now()->addDays(self::SNOOZE_DAYS)],
            'never' => ['dismissed_at' => now()],
            'open' => ['opened_at' => now()],
            default => ['listened_at' => now()],
        }));
    }

    /**
     * Récap : pour qui recopie ses commandes à la main et ne s'en sert pas encore.
     *
     * @return array<string, mixed>|null
     */
    private function recap(Store $store, User $user): ?array
    {
        if (! $this->roles->can($user, $store, Permission::StoreManage)) {
            return null;
        }
        if (Order::forStore($store->id)->where('credit_channel', 'recap')->where('created_at', '>=', now()->subDays(self::USED_DAYS))->exists()) {
            return null;
        }
        $typed = Order::forStore($store->id)->whereNotNull('created_by')->whereNull('credit_channel')
            ->where('status', '!=', OrderStatus::Cancelled->value)->where('created_at', '>=', now()->subDays(7))->count();
        if ($typed < self::MANUAL_ORDERS) {
            return null;
        }
        $counted = $this->credits->counting($store);

        return [
            'tone' => 'info',
            'kicker' => 'Bon à savoir',
            'title' => "Avec Récap, la commande s'enregistre toute seule.",
            'detail' => "Vous avez saisi {$typed} commandes à la main cette semaine. Écrivez « récap » dans la discussion WhatsApp : plus rien à recopier.",
            'more' => [
                'Vous discutez avec votre cliente comme d\'habitude, sur WhatsApp.',
                'Quand elle a fini de choisir, vous écrivez « récap ». Elle reçoit le récapitulatif : articles, livraison, total.',
                'Dès que c\'est confirmé, la commande est enregistrée ici. Vous n\'avez rien à saisir.',
            ],
            'cost' => $counted ? '1 commande confirmée = 1 commande de votre solde.' : null,
            'cta' => ['label' => 'Découvrir Récap', 'to' => '/gestion/whatsapp/ventes?onglet=recap'],
            'audio' => $this->audio('recap'),
        ];
    }

    /**
     * Solde plus bas que les commandes du dernier live : prévenir avant d'ouvrir, sans bloquer.
     *
     * @return array<string, mixed>|null
     */
    private function lowBalance(Store $store): ?array
    {
        if (! $this->credits->counting($store)) {
            return null;
        }
        $last = (int) LiveSession::forStore($store->id)->where('channel', 'live')->whereNotNull('billed_at')->where('billed_orders', '>', 0)
            ->latest('billed_at')->value('billed_orders');
        $orders = (int) $store->fresh()->order_credits;
        if ($last === 0 || $orders >= $last) {
            return null;
        }
        $left = $orders > 0 ? "Il vous reste {$orders} commande".($orders > 1 ? 's' : '') : 'Votre solde est vide';

        return [
            'tone' => 'attention',
            'kicker' => 'Avant de commencer',
            'title' => 'Votre solde est un peu juste pour ce live.',
            'detail' => "{$left}. Votre dernier live en a pris {$last}. Un live en cours n'est jamais coupé.",
            'more' => [
                'Les commandes d\'un live sont retirées du solde à la fin du live.',
                'Si le solde passe sous zéro, le live suivant attend une recharge.',
            ],
            'cost' => null,
            'cta' => ['label' => 'Recharger', 'action' => 'recharge'],
            'audio' => $this->audio('solde-bas'),
        ];
    }

    /**
     * Message vocal qui explique la suggestion (public/audio/conseils) ; null tant qu'il n'est pas enregistré.
     *
     * @return array{url: string}|null
     */
    private function audio(string $name): ?array
    {
        $path = "audio/conseils/{$name}.mp3";

        return is_file(public_path($path)) ? ['url' => '/'.$path.'?v='.filemtime(public_path($path))] : null;
    }

    /** @param callable(SuggestionState): SuggestionState $change */
    private function touch(Store $store, User $user, string $key, callable $change): void
    {
        $change(SuggestionState::firstOrNew(['store_id' => $store->id, 'user_id' => $user->id, 'key' => $key]))->save();
    }
}
