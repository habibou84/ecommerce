<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Notification de Wave Business reçue du téléphone des paiements de la plateforme, et ce qu'elle a donné.
 */
class WaveNotification extends Model
{
    public const MATCHED = 'matched';

    public const UNMATCHED = 'unmatched';

    public const AMBIGUOUS = 'ambiguous';

    public const IGNORED = 'ignored';

    protected $fillable = ['fingerprint', 'text', 'payer_name', 'payer_phone', 'amount', 'posted_at', 'paid_at', 'outcome', 'subscription_invoice_id'];

    protected function casts(): array
    {
        return ['amount' => 'integer', 'posted_at' => 'datetime', 'paid_at' => 'datetime'];
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(SubscriptionInvoice::class, 'subscription_invoice_id')->withoutGlobalScopes();
    }
}
