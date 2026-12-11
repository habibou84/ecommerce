<?php

namespace App\Models;

use App\Models\Concerns\BelongsToStore;
use Illuminate\Database\Eloquent\Model;

/**
 * Demande de tarifs faite à une entreprise de l'annuaire qui n'en a pas défini (contrat socle 1.24) : le marchand
 * est prévenu dès que les prix apparaissent.
 */
class CarrierTariffRequest extends Model
{
    use BelongsToStore;

    /** Au-delà, on ne guette plus la réponse de l'entreprise */
    public const WATCH_DAYS = 30;

    protected $fillable = ['store_id', 'user_id', 'slug', 'name', 'pickup_place', 'defined_at'];

    protected function casts(): array
    {
        return ['defined_at' => 'datetime'];
    }
}
