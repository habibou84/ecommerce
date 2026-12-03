<?php

namespace App\Notifications;

/**
 * Commande de sachets personnalisés : acompte reçu, en production, en livraison, livrée, annulée.
 */
class BagOrderNotice extends StoreNotification
{
    public function __construct(int $storeId, private readonly string $title, private readonly string $body)
    {
        parent::__construct($storeId);
    }

    public function toArray(object $notifiable): array
    {
        return ['kind' => 'sachets', 'title' => $this->title, 'body' => $this->body, 'url' => '/gestion/sachets'];
    }
}
