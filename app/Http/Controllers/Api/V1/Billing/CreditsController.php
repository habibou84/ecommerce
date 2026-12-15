<?php

namespace App\Http\Controllers\Api\V1\Billing;

use App\Http\Controllers\Controller;
use App\Models\SubscriptionInvoice;
use App\Services\Billing\Billing;
use App\Services\Billing\BillingSettings;
use App\Services\Billing\Credits;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Jibiat\Socle\PhoneNumber;
use Jibiat\Socle\Rules\PhoneNumber as PhoneRule;

/**
 * Mon solde : commandes et actions IA, packs ou illimité 30 jours payés par le moyen de console › Paiements (lien
 * marchand Wave validé, ou page du prestataire), retour du paiement, « J'ai payé ».
 */
class CreditsController extends Controller
{
    public function __construct(private readonly Credits $credits) {}

    public function show(): JsonResponse
    {
        return response()->json(['data' => $this->credits->overview($this->currentStore())]);
    }

    public function checkout(Request $request, Billing $billing, BillingSettings $settings): JsonResponse
    {
        $data = $request->validate([
            'kind' => ['required', Rule::in(['pack', 'month'])],
            'pack' => ['required_if:kind,pack', 'nullable', 'integer', 'between:1,3'],
            'payer_phone' => [Rule::requiredIf($settings->manual()), 'nullable', new PhoneRule],
        ], [], ['kind' => 'choix', 'pack' => 'pack', 'payer_phone' => 'numéro Wave']);
        $payer = filled($data['payer_phone'] ?? null) ? PhoneNumber::display(PhoneNumber::normalize($data['payer_phone'])) : null;
        $invoice = $this->credits->checkout($this->currentStore(), $data['kind'], $request->user(), isset($data['pack']) ? (int) $data['pack'] : null, $payer);

        return response()->json(['data' => ['number' => $invoice->number, 'checkout_url' => $invoice->checkout_url, 'manual' => $invoice->provider === 'wave_link',
            'invoice' => $billing->presentInvoice($invoice)]], 201);
    }

    /**
     * Lien marchand Wave : « J'ai payé », le validateur est prévenu une seconde fois.
     */
    public function claimPaid(string $number, Billing $billing): JsonResponse
    {
        $invoice = SubscriptionInvoice::forStore($this->currentStore()->id)->whereIn('kind', Credits::KINDS)->where('number', $number)->firstOrFail();
        $invoice = $billing->claimPaid($invoice);

        return response()->json(['data' => ['invoice' => $billing->presentInvoice($invoice)] + $this->credits->overview($this->currentStore())]);
    }

    /**
     * Retour de PayDunya : statut relu chez le prestataire (jamais sur la seule foi du retour).
     */
    public function confirm(string $number, Billing $billing): JsonResponse
    {
        $invoice = SubscriptionInvoice::forStore($this->currentStore()->id)->whereIn('kind', Credits::KINDS)->where('number', $number)->firstOrFail();
        $invoice = $billing->confirm($invoice);

        return response()->json(['data' => ['status' => $invoice->status] + $this->credits->overview($this->currentStore())]);
    }
}
