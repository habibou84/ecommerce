<?php

namespace App\Models;

use App\Models\Concerns\BelongsToStore;
use Illuminate\Database\Eloquent\Model;

/**
 * Un scénario du bot de réponses : quand il se déclenche (mots du client, bouton, pub, premier message), ce qu'il
 * répond (texte avec {article}, {prix}…, photos de l'article) et ses boutons (3 au plus).
 *
 * @property list<string>|null $keywords
 * @property list<array{label: string, action: string}>|null $buttons
 * @property array{hidden_collections?: list<string>}|null $options
 */
class ReplyScenario extends Model
{
    use BelongsToStore;

    protected $fillable = ['store_id', 'kind', 'title', 'enabled', 'keywords', 'body', 'with_photos', 'buttons', 'options', 'sort_order', 'uses', 'last_used_at'];

    protected function casts(): array
    {
        return [
            'enabled' => 'boolean', 'with_photos' => 'boolean', 'keywords' => 'array', 'buttons' => 'array', 'options' => 'array',
            'sort_order' => 'integer', 'uses' => 'integer', 'last_used_at' => 'datetime',
        ];
    }
}
