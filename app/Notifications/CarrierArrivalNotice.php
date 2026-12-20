<?php

namespace App\Notifications;

/**
 * Arrivage chez une entreprise de livraison : reçu et compté (avec l'écart et les commandes reparties), ou en retard.
 */
class CarrierArrivalNotice extends StoreNotification
{
    public function __construct(int $storeId, private readonly string $kind, private readonly string $title, private readonly string $body, private readonly ?int $connectionId = null)
    {
        parent::__construct($storeId);
    }

    public function toArray(object $notifiable): array
    {
        return ['kind' => 'carrier_arrival_'.$this->kind, 'title' => $this->title, 'body' => $this->body, 'url' => $this->connectionId ? '/gestion/livraisons/entreprises/'.$this->connectionId.'/stock?onglet=depots' : '/gestion/livraisons/entreprises'];
    }
}
