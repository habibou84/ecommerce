<?php

namespace App\Notifications;

/**
 * Stock bas à l'entrepôt d'une entreprise de livraison (webhook stock.low, contrat 1.20) : à réapprovisionner.
 */
class CarrierLowStock extends StoreNotification
{
    public function __construct(int $storeId, private readonly string $carrier, private readonly string $product, private readonly int $available, private readonly ?int $connectionId = null, private readonly int $waiting = 0)
    {
        parent::__construct($storeId);
    }

    public function toArray(object $notifiable): array
    {
        return [
            'kind' => $this->available <= 0 ? 'out_of_stock' : 'low_stock',
            'title' => ($this->available <= 0 ? 'Rupture de stock chez ' : 'Stock bas chez ').$this->carrier,
            'body' => $this->product.' : '.max(0, $this->available).' disponible'.($this->available > 1 ? 's' : '').' à l\'entrepôt'
                .($this->waiting > 0 ? '. '.$this->waiting.' commande'.($this->waiting > 1 ? 's attendent' : ' attend').' ce stock' : '').'. Annoncez un dépôt.',
            // Ouvre l'annonce du dépôt chez cette entreprise
            'url' => $this->connectionId ? '/gestion/livraisons/entreprises/'.$this->connectionId.'/depot' : '/gestion/livraisons/entreprises',
        ];
    }
}
