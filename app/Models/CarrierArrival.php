<?php

namespace App\Models;

use App\Models\Concerns\BelongsToStore;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Arrivage chez une entreprise de livraison (contrat 1.27) : dépôt annoncé, puis compté par l'entreprise. Les lignes
 * gardent la variante de la boutique en face du produit de l'entreprise.
 */
class CarrierArrival extends Model
{
    use BelongsToStore;

    protected $fillable = ['store_id', 'carrier_connection_id', 'location_id', 'remote_id', 'reference', 'status', 'expected_date', 'note', 'lines', 'announced_total', 'received_total', 'difference_note', 'received_at', 'late_notified_at', 'created_by'];

    protected function casts(): array
    {
        return [
            'expected_date' => 'date',
            'lines' => 'array',
            'announced_total' => 'integer',
            'received_total' => 'integer',
            'received_at' => 'datetime',
            'late_notified_at' => 'datetime',
        ];
    }

    public function connection(): BelongsTo
    {
        return $this->belongsTo(CarrierConnection::class, 'carrier_connection_id');
    }

    public function location(): BelongsTo
    {
        return $this->belongsTo(StockLocation::class);
    }

    public function isLate(): bool
    {
        return $this->status === 'announced' && $this->expected_date->lt(today());
    }
}
