<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Commande Pro comptée (live, WhatsApp, chatbot, boost) : dans la formule, ou sur un pack acheté. Voir ProOrders.
 */
class ProOrder extends Model
{
    public const PLAN = 'plan';

    public const BALANCE = 'balance';

    public const UNLIMITED = 'unlimited';

    protected $fillable = ['store_id', 'account_id', 'order_id', 'channel', 'source', 'released_at'];

    protected function casts(): array
    {
        return ['released_at' => 'datetime'];
    }
}
