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
 * Commandes Pro et actions IA : ce qui reste, et packs payés par le moyen de console › Paiements (lien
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
            'pack' => ['required', 'integer', 'min:1'],
            'payer_phone' => [Rule::requiredIf($settings->manual()), 'nullable', new PhoneRule],
        ], [], ['pack' => 'pack', 'payer_phone' => 'numéro Wave']);
        $payer = filled($data['payer_phone'] ?? null) ? PhoneNumber::display(PhoneNumber::normalize($data['payer_phone'])) : null;
        $invoice = $this->credits->checkout($this->currentStore(), $request->user(), (int) $data['pack'], $payer);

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
