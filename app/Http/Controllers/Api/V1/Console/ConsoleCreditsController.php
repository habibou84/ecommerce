<?php

namespace App\Http\Controllers\Api\V1\Console;

use App\Http\Controllers\Controller;
use App\Models\AdminAction;
use App\Models\ProOrder;
use App\Models\Store;
use App\Models\SubscriptionInvoice;
use App\Services\Billing\BillingSettings;
use App\Services\Billing\Credits;
use App\Services\Billing\ProOrders;
use App\Services\Billing\TrialRestart;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Console › Tarifs : packs de commandes Pro (ajoutés, masqués, retirés, l'un d'eux conseillé), commandes de l'essai,
 * seuil d'alerte et délai de grâce ; ventes du mois ; commandes ou actions IA offertes à une boutique.
 */
class ConsoleCreditsController extends Controller
{
    public function __construct(private readonly Credits $credits) {}

    public function show(): JsonResponse
    {
        $since = now()->startOfMonth();
        $paid = SubscriptionInvoice::withoutGlobalScopes()->whereIn('kind', ['credits_pack', 'credits_month'])->where('status', 'paid')->where('paid_at', '>=', $since)
            ->selectRaw('kind, count(*) as n, sum(amount) as total')->groupBy('kind')->get()->keyBy('kind');
        $used = ProOrder::whereNull('released_at')->where('created_at', '>=', $since)->count();
        // Le prestataire des recharges est celui de console › Paiements (l'ancien réglage n'est plus montré)
        $s = collect($this->credits->settings())->except('provider')->all();

        return response()->json(['data' => $s + [
            // Tous les packs (masqués compris) : id, commandes, prix, IA, conseillé, affiché
            'packs' => $this->credits->packList(),
            'max_packs' => Credits::MAX_PACKS,
            // Moyen de console › Paiements, aussi pour les recharges : prêt (lien ou QR code Wave, clés du prestataire)
            'provider' => app(BillingSettings::class)->provider(),
            'provider_label' => BillingSettings::PROVIDERS[app(BillingSettings::class)->provider()],
            'provider_ready' => app(BillingSettings::class)->manual() ? app(BillingSettings::class)->ready()
                : (bool) (app(BillingSettings::class)->available()[app(BillingSettings::class)->provider()] ?? false),
            'month' => [
                'packs' => ['count' => (int) ($paid['credits_pack']->n ?? 0), 'total' => (int) ($paid['credits_pack']->total ?? 0)],
                'orders_used' => $used,
            ],
        ]]);
    }

    public function update(Request $request): JsonResponse
    {
        $count = ['sometimes', 'integer', 'min:0', 'max:100000'];
        $rules = ['welcome_orders' => ['sometimes', 'integer', 'min:1', 'max:100000'], 'alert_at' => $count, 'grace_days' => ['sometimes', 'integer', 'min:0', 'max:60']];
        $rules += [
            'packs' => ['sometimes', 'array', 'min:1', 'max:20'],
            'packs.*.id' => ['nullable', 'integer', 'min:1'],
            'packs.*.orders' => ['required', 'integer', 'min:1', 'max:100000'],
            'packs.*.price' => ['required', 'integer', 'min:100', 'max:10000000'],
            'packs.*.ai' => ['required', 'integer', 'min:0', 'max:100000'],
            'packs.*.advised' => ['sometimes', 'boolean'],
            'packs.*.active' => ['sometimes', 'boolean'],
        ];
        $data = $request->validate($rules, [], ['welcome_orders' => 'commandes de l\'essai', 'alert_at' => 'alerte', 'grace_days' => 'délai de grâce',
            'packs.*.orders' => 'commandes du pack', 'packs.*.price' => 'prix du pack', 'packs.*.ai' => 'actions IA du pack']);
        $before = $this->credits->settings() + ['packs' => $this->credits->packList()];
        $this->credits->update($data);
        $after = $this->credits->settings() + ['packs' => $this->credits->packList()];
        AdminAction::create(['admin_id' => $request->user()->id, 'action' => 'tarifs_updated', 'data' => ['before' => $before, 'after' => $after], 'ip' => $request->ip()]);

        return $this->show();
    }

    /** Nouvel essai pour toutes les boutiques : ce qui se passerait */
    public function trialPreview(Request $request, TrialRestart $restart): JsonResponse
    {
        return response()->json(['data' => $restart->preview($request->boolean('forever'))]);
    }

    /** Nouvel essai pour toutes les boutiques : lancé */
    public function trialRestart(Request $request, TrialRestart $restart): JsonResponse
    {
        $data = $request->validate(['confirm' => ['required', 'accepted'], 'forever' => ['sometimes', 'boolean']]);

        return response()->json(['data' => $restart->run($request->user(), (bool) ($data['forever'] ?? false), $request->ip())]);
    }

    /**
     * Offert à une boutique : des commandes Pro ou des actions IA (facture à 0 F).
     */
    public function offer(Request $request, int $store): JsonResponse
    {
        $model = Store::findOrFail($store);
        $data = $request->validate([
            'orders' => ['nullable', 'integer', 'min:1', 'max:100000'],
            'ai' => ['nullable', 'integer', 'min:1', 'max:100000'],
        ], [], ['orders' => 'commandes offertes', 'ai' => 'actions IA offertes']);
        if (empty($data['orders']) && empty($data['ai'])) {
            throw ValidationException::withMessages(['orders' => 'Choisissez des commandes ou des actions IA à offrir.']);
        }
        $offers = [];
        if (! empty($data['orders']) || ! empty($data['ai'])) {
            $offers[] = ['kind' => 'credits_pack', 'billing_cycle' => 'once', 'credit_orders' => (int) ($data['orders'] ?? 0), 'ai_actions' => (int) ($data['ai'] ?? 0)];
        }
        foreach ($offers as $offer) {
            $invoice = SubscriptionInvoice::create($offer + ['store_id' => $model->id, 'amount' => 0, 'status' => 'offered', 'number' => Str::random(20),
                'idempotency_key' => (string) Str::uuid(), 'provider' => 'offered', 'paid_at' => now()]);
            $invoice->update(['number' => 'JM-'.now()->format('Y').'-'.str_pad((string) $invoice->id, 6, '0', STR_PAD_LEFT)]);
            $this->credits->activate($model, $invoice);
            app(ProOrders::class)->rearm($model);
            $invoice->update(['period_start' => now()]);
        }
        AdminAction::create(['admin_id' => $request->user()->id, 'store_id' => $model->id, 'action' => 'credits_offered', 'data' => $data, 'ip' => $request->ip()]);

        return response()->json(['data' => $this->credits->overview($model->fresh())]);
    }
}
