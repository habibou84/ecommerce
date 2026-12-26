<?php

namespace App\Jobs;

use App\Models\Order;
use App\Services\Marketing\Conversions;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Commande livrée et encaissée envoyée à l'API Conversions de Meta. Un seul envoi en attente par commande (la
 * livraison et l'encaissement arrivent souvent ensemble).
 */
class SendDeliveredConversion implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    public int $backoff = 60;

    public int $uniqueFor = 600;

    public function __construct(public readonly int $orderId) {}

    public function uniqueId(): string
    {
        return (string) $this->orderId;
    }

    public function handle(Conversions $conversions): void
    {
        $order = Order::withoutGlobalScopes()->with('store')->find($this->orderId);
        if ($order !== null && ! $conversions->sendDelivered($order) && $conversions->deliveredIsDue($order) && $this->attempts() < $this->tries) {
            $this->release($this->backoff);
        }
    }
}
