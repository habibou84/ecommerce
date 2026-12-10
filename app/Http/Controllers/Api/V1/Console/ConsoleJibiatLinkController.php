<?php

namespace App\Http\Controllers\Api\V1\Console;

use App\Http\Controllers\Controller;
use App\Models\AdminAction;
use App\Services\Platform\JibiatLink;
use App\Services\Shipping\CarrierDirectory;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/**
 * Console › Réglages › Liaison avec Jibiat : les deux secrets partagés et les adresses de Jibiat, réglés sans toucher
 * au fichier .env du serveur. Un secret n'est jamais renvoyé ni noté dans le Journal : seulement son empreinte, à
 * comparer avec celle de la console de Jibiat.
 */
class ConsoleJibiatLinkController extends Controller
{
    public function __construct(private readonly JibiatLink $link) {}

    public function show(): JsonResponse
    {
        return response()->json(['data' => $this->link->state()]);
    }

    public function update(Request $request): JsonResponse
    {
        $secret = ['nullable', 'string', 'min:'.JibiatLink::SECRET_MIN, 'max:200', 'regex:/^[\x21-\x7E]+$/'];
        $data = $request->validate([
            'premium_secret' => $secret,
            'connect_secret' => $secret,
            'domains' => ['nullable', 'string', 'max:500', function (string $attribute, mixed $value, Closure $fail) {
                foreach (JibiatLink::hosts((string) $value) as $host) {
                    if (preg_match('/^([a-z0-9-]+\.)+[a-z]{2,}$/', $host) !== 1) {
                        $fail("« {$host} » n'est pas un nom de domaine (exemple : jibiat.com).");
                    }
                }
            }],
            'directory_url' => ['nullable', 'string', 'max:200', 'regex:/^https:\/\/([a-z0-9-]+\.)+[a-z]{2,}(:\d{2,5})?(\/[A-Za-z0-9._\-\/]*)?$/i'],
        ], [
            'premium_secret.regex' => 'Le secret ne contient ni espace ni accent.',
            'connect_secret.regex' => 'Le secret ne contient ni espace ni accent.',
            'directory_url.regex' => 'Adresse attendue : https:// et un nom de domaine (exemple : https://jibiat.com/api/public/directory).',
        ], [
            'premium_secret' => 'secret des cartes Premium', 'connect_secret' => 'secret de la connexion directe',
            'domains' => 'domaines de Jibiat', 'directory_url' => 'annuaire de Jibiat',
        ]);

        $changed = $this->link->save($data);
        $this->changed($request, 'jibiat_link_updated', $changed);

        return $this->show();
    }

    /** Retire la valeur de la console : celle du fichier .env du serveur sert de nouveau */
    public function reset(Request $request, string $field): JsonResponse
    {
        $this->link->reset($field);
        $this->changed($request, 'jibiat_link_reset', [$field]);

        return $this->show();
    }

    /**
     * Journal : le nom des réglages changés, jamais leur valeur. L'annuaire gardé en mémoire est relu.
     *
     * @param  list<string>  $fields
     */
    private function changed(Request $request, string $action, array $fields): void
    {
        if ($fields === []) {
            return;
        }
        Cache::forget(CarrierDirectory::CACHE_KEY);
        AdminAction::create(['admin_id' => $request->user()->id, 'action' => $action, 'data' => ['fields' => $fields], 'ip' => $request->ip()]);
    }
}
