<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Commande de sachets personnalisés d'un espace marchand : maquette validée (bon à tirer), quantités par format,
 * acompte puis solde, production et livraison.
 */
class BagOrder extends Model
{
    public const STATUSES = [
        'awaiting_deposit' => 'Acompte à payer',
        'in_production' => 'En production',
        'shipping' => 'En livraison',
        'delivered' => 'Livrée',
        'cancelled' => 'Annulée',
    ];

    public const PAYMENT_STATUSES = ['unpaid' => 'Non payé', 'claimed' => 'Paiement annoncé', 'paid' => 'Payé'];

    protected $fillable = [
        'store_id', 'user_id', 'status', 'design', 'lines', 'quantity', 'total', 'deposit', 'deposit_status', 'balance_status',
        'payer_phone', 'approved_at', 'deposit_claimed_at', 'deposit_paid_at', 'balance_claimed_at', 'balance_paid_at',
        'shipped_at', 'delivered_at',
    ];

    protected function casts(): array
    {
        return [
            'design' => 'array',
            'lines' => 'array',
            'quantity' => 'integer',
            'total' => 'integer',
            'deposit' => 'integer',
            'approved_at' => 'datetime',
            'deposit_claimed_at' => 'datetime',
            'deposit_paid_at' => 'datetime',
            'balance_claimed_at' => 'datetime',
            'balance_paid_at' => 'datetime',
            'shipped_at' => 'datetime',
            'delivered_at' => 'datetime',
        ];
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function balance(): int
    {
        return $this->total - $this->deposit;
    }

    public function isOpen(): bool
    {
        return ! in_array($this->status, ['delivered', 'cancelled'], true);
    }

    /**
     * Paiement attendu de l'e-commerçant : l'acompte d'abord, puis le solde (s'il y en a un).
     */
    public function due(): ?string
    {
        if ($this->status === 'cancelled') {
            return null;
        }
        if ($this->deposit_status !== 'paid') {
            return 'deposit';
        }

        return $this->balance() > 0 && $this->balance_status !== 'paid' ? 'balance' : null;
    }
}
