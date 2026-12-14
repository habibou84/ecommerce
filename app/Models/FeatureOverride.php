<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Exception de la console pour une boutique : une fonction offerte (on) ou coupée (off), jusqu'à une date ou sans fin.
 */
class FeatureOverride extends Model
{
    public const ON = 'on';

    public const OFF = 'off';

    protected $fillable = ['store_id', 'feature', 'state', 'reason', 'until', 'admin_id', 'reminded_at', 'ended_at'];

    protected function casts(): array
    {
        return ['until' => 'date', 'reminded_at' => 'datetime', 'ended_at' => 'datetime'];
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    public function admin(): BelongsTo
    {
        return $this->belongsTo(User::class, 'admin_id');
    }

    /** En cours : ni terminée à la main, ni arrivée à sa date de fin */
    public function scopeCurrent(Builder $query): Builder
    {
        return $query->whereNull('ended_at')->where(fn (Builder $q) => $q->whereNull('until')->orWhere('until', '>=', now()->toDateString()));
    }
}
