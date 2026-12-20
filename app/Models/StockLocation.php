<?php

namespace App\Models;

use App\Enums\StockLocationType;
use App\Models\Concerns\BelongsToStore;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class StockLocation extends Model
{
    use BelongsToStore;

    protected $fillable = ['store_id', 'name', 'type', 'carrier_connection_id', 'remote_hub_id', 'address', 'landmark', 'latitude', 'longitude', 'phone', 'is_pickup_point', 'fulfills_online_orders', 'priority', 'is_active', 'place_id'];

    protected function casts(): array
    {
        return [
            'type' => StockLocationType::class,
            'is_pickup_point' => 'boolean',
            'fulfills_online_orders' => 'boolean',
            'is_active' => 'boolean',
            'latitude' => 'float',
            'longitude' => 'float',
        ];
    }

    /** Quartier de l'adresse dans la liste des lieux : point de départ des colis pour les entreprises de livraison */
    public function place(): BelongsTo
    {
        return $this->belongsTo(Place::class);
    }

    /** Entrepôt d'une entreprise de livraison : sa connexion */
    public function carrierConnection(): BelongsTo
    {
        return $this->belongsTo(CarrierConnection::class);
    }

    public function levels(): HasMany
    {
        return $this->hasMany(StockLevel::class, 'location_id');
    }
}
