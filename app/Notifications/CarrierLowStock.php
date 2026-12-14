<?php

namespace App\Notifications;

/**
 * Stock bas à l'entrepôt d'une entreprise de livraison (webhook stock.low, contrat 1.20) : à réapprovisionner.
 */
class CarrierLowStock extends StoreNotification
{
    public function __construct(int $storeId, private readonly string $carrier, private readonly string $product, private readonly int $available)
    {
        parent::__construct($storeId);
    }

    public function toArray(object $notifiable): array
    {
        return [
            'kind' => $this->available <= 0 ? 'out_of_stock' : 'low_stock',
            'title' => ($this->available <= 0 ? 'Rupture de stock chez ' : 'Stock bas chez ').$this->carrier,
            'body' => $this->product.' : '.max(0, $this->available).' disponible'.($this->available > 1 ? 's' : '').' à l\'entrepôt',
            'url' => '/gestion/livraisons/entreprises',
        ];
    }
}
