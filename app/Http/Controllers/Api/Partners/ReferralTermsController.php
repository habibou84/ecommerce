<?php

namespace App\Http\Controllers\Api\Partners;

use App\Http\Controllers\Controller;
use App\Services\Partners\PartnerReferrals;
use Illuminate\Http\JsonResponse;

/**
 * Conditions du parrainage annoncées aux entreprises de Jibiat (contrat socle 1.25, referral-terms), sans clé ni
 * signature : une part de l'abonnement est-elle versée, à quel taux (0 quand elle est coupée), pendant combien de
 * mois, et combien de jours d'essai en plus reçoit l'e-commerçant invité.
 */
class ReferralTermsController extends Controller
{
    public function __invoke(PartnerReferrals $referrals): JsonResponse
    {
        return response()->json(['data' => $referrals->terms()]);
    }
}
