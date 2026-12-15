<?php

namespace App\Models;

use App\Models\Concerns\BelongsToStore;
use Illuminate\Database\Eloquent\Model;

/** Ce qu'une personne a fait d'une suggestion « Bon à savoir » : vue, plus tard, fermée, ouverte, écoutée */
class SuggestionState extends Model
{
    use BelongsToStore;

    protected $fillable = ['store_id', 'user_id', 'key', 'shown_count', 'first_shown_at', 'last_shown_at', 'snoozed_until', 'dismissed_at', 'opened_at', 'listened_at'];

    protected function casts(): array
    {
        return ['shown_count' => 'integer', 'first_shown_at' => 'datetime', 'last_shown_at' => 'datetime', 'snoozed_until' => 'datetime',
            'dismissed_at' => 'datetime', 'opened_at' => 'datetime', 'listened_at' => 'datetime'];
    }
}
