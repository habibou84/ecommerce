<?php

namespace App\Services\Platform;

use App\Models\Store;
use App\Models\WhatsappLink;
use App\Services\WhatsApp\WhatsAppBridge;
use RuntimeException;

/**
 * Ce qu'une décision de la console entraîne dans la boutique, au-delà du droit lui-même (exception posée, retirée ou
 * arrivée à sa date de fin).
 */
class FeatureEffects
{
    public function changed(Store $store, string $key, bool $allowed): void
    {
        // WhatsApp par QR code retiré : le téléphone relié de la boutique est déconnecté
        if ($key === 'whatsapp_qr' && ! $allowed) {
            $link = WhatsappLink::withoutGlobalScopes()->where('store_id', $store->id)->first();
            if ($link !== null) {
                try {
                    app(WhatsAppBridge::class)->logout($link);
                } catch (RuntimeException) {
                    // Service injoignable : la liaison est tout de même retirée côté boutique
                }
                $link->delete();
            }
        }
    }
}
