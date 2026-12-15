<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Plan extends Model
{
    protected $fillable = ['code', 'name', 'monthly_price', 'weekly_price', 'yearly_price', 'limits', 'features', 'features_off', 'is_public', 'sort'];

    protected function casts(): array
    {
        return [
            'limits' => 'array',
            'features' => 'array',
            'features_off' => 'array',
            'is_public' => 'boolean',
        ];
    }

    public function limit(string $key): ?int
    {
        return $this->limits[$key] ?? null;
    }

    /** Fonction « ouverte à toutes » du catalogue que cette offre ne comprend pas */
    public function removes(string $feature): bool
    {
        return in_array($feature, $this->features_off ?? [], true);
    }

    public function hasFeature(string $feature): bool
    {
        return (bool) ($this->features[$feature] ?? false);
    }
}
