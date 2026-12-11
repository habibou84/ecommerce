<?php

namespace App\Jobs;

use App\Exceptions\BusinessRuleException;
use App\Exceptions\QuotaExceededException;
use App\Models\CarrierRequest;
use App\Models\Store;
use App\Services\Partners\PartnerReferrals;
use App\Services\Shipping\CarrierDirectConnect;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;

/**
 * Boutique invitée par une entreprise de livraison de Jibiat (stores.referred_by) : son compte chez cette entreprise
 * est demandé par la connexion directe, avec « invited » (contrat 1.25), hors de la requête d'inscription. L'entreprise
 * l'ouvre tout de suite et la connexion habituelle est faite (zones, webhook, rapport de parrainage) : le marchand n'a
 * rien à toucher. Si Jibiat ne répond pas, la file réessaie ; en dernier recours, l'écran Livraison garde « Connecter ».
 */
class ConnectInvitingPartner implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 4;

    /** @var list<int> délai croissant entre deux essais (secondes) */
    public array $backoff = [60, 600, 3600];

    public function __construct(public readonly int $storeId) {}

    public function handle(CarrierDirectConnect $direct, PartnerReferrals $referrals): void
    {
        $store = Store::find($this->storeId);
        if ($store === null || blank($store->referred_by)) {
            return;
        }
        $slug = (string) $store->referred_by;

        // Déjà connectée à cette entreprise, ou demande en cours chez elle : rien à refaire
        if ($referrals->partnerConnection($store) !== null
            || CarrierRequest::forStore($store->id)->where('slug', $slug)->whereIn('status', CarrierRequest::OPEN)->exists()) {
            return;
        }

        // L'entreprise ouvre le compte au numéro vérifié du propriétaire (toujours le cas après l'inscription par SMS)
        $owner = $store->owner;
        if ($owner === null || $owner->phone === null || $owner->phone_verified_at === null) {
            return;
        }

        try {
            $direct->request($store, $owner, $slug, invited: true);
        } catch (QuotaExceededException $e) {
            // Limite de l'offre : réessayer n'y changerait rien
            Log::warning('Invitation : entreprise non connectée (limite de l\'offre)', ['store' => $store->id, 'partner' => $slug, 'error' => $e->getMessage()]);
        } catch (BusinessRuleException $e) {
            // Jibiat injoignable, entreprise pas encore lisible, secret absent… : la file réessaie plus tard
            Log::warning('Invitation : entreprise non connectée', ['store' => $store->id, 'partner' => $slug, 'attempt' => $this->attempts(), 'error' => $e->getMessage()]);
            if ($this->job !== null && $this->attempts() < $this->tries) {
                $this->release($this->backoff[$this->attempts() - 1] ?? 3600);
            }
        }
    }
}
