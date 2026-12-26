<?php

namespace App\Notifications;

/**
 * Commandes Pro : bientôt terminées, ou terminées (voir ProOrders::warn).
 */
class CreditsNotice extends StoreNotification
{
    public function __construct(int $storeId, private readonly string $title, private readonly string $body)
    {
        parent::__construct($storeId);
    }

    public function toArray(object $notifiable): array
    {
        return ['kind' => 'credits', 'title' => '💳 '.$this->title, 'body' => $this->body, 'url' => '/gestion/solde'];
    }
}
