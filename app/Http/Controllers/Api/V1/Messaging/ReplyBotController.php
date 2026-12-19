<?php

namespace App\Http\Controllers\Api\V1\Messaging;

use App\Http\Controllers\Controller;
use App\Models\Collection as ProductCollection;
use App\Models\ReplyScenario;
use App\Models\WhatsappAccount;
use App\Models\WhatsappLink;
use App\Services\Messaging\AutoReplier;
use App\Services\Messaging\ReplyBot;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * WhatsApp › Assistant des réponses › Bot de réponses : allumer le bot, régler ses scénarios (mots du client, texte,
 * photo de l'article, boutons), en ajouter, et les chiffres du jour.
 */
class ReplyBotController extends Controller
{
    public function __construct(private readonly ReplyBot $bot) {}

    public function show(): JsonResponse
    {
        $store = $this->currentStore();
        $scenarios = $this->bot->scenarios($store);

        return response()->json(['data' => [
            'enabled' => (bool) ($store->auto_replies['bot'] ?? false),
            // L'assistant IA répond à ce que le bot ne comprend pas, s'il est allumé
            'ai_enabled' => AutoReplier::settings($store)['enabled'],
            // Boutons sur le numéro officiel ; choix numérotés sur le WhatsApp relié par QR code
            'channel' => (WhatsappLink::first()?->isConnected() ?? false) ? 'linked' : (WhatsappAccount::first() ? 'official' : null),
            'today' => $this->bot->today($store),
            'scenarios' => $scenarios->map(fn (ReplyScenario $s) => $this->scenarioData($s))->values()->all(),
            'kinds' => collect(ReplyBot::KINDS)->map(fn (array $k, string $kind) => ['kind' => $kind, 'title' => $k['title'], 'hint' => $k['hint']])->values()->all(),
            'actions' => collect(ReplyBot::ACTIONS)->map(fn (string $label, string $action) => ['action' => $action, 'label' => $label])->values()->all(),
            'variables' => ReplyBot::VARIABLES,
            // Catégories que « Nos modèles » peut montrer : les collections, puis les nouveautés
            'collections' => ProductCollection::query()->orderBy('sort_order')->orderBy('title')->withCount('products')->get(['id', 'title'])
                ->map(fn (ProductCollection $c) => ['key' => (string) $c->id, 'title' => $c->title, 'count' => $c->products_count])
                ->push(['key' => 'new', 'title' => '✨ Nouveautés', 'count' => null])->values()->all(),
            'limits' => ['buttons' => ReplyBot::MAX_BUTTONS, 'button_label' => 20, 'pause_minutes' => ReplyBot::HUMAN_PAUSE_MINUTES, 'silence_hours' => ReplyBot::SILENCE_HOURS],
        ]]);
    }

    /** Bot allumé ou éteint */
    public function update(Request $request): JsonResponse
    {
        $data = $request->validate(['enabled' => ['required', 'boolean']]);
        $store = $this->currentStore();
        $store->forceFill(['auto_replies' => array_merge($store->auto_replies ?? [], ['bot' => $data['enabled']])])->save();

        return $this->show();
    }

    /** Nouveau scénario : mots du client, texte, boutons */
    public function store(Request $request): JsonResponse
    {
        $store = $this->currentStore();
        $this->bot->scenarios($store);
        abort_if(ReplyScenario::query()->where('kind', 'custom')->count() >= 30, 422, 'Trente scénarios au plus.');
        $data = $this->validated($request, null);
        ReplyScenario::create($data + ['store_id' => $store->id, 'kind' => 'custom', 'sort_order' => (int) ReplyScenario::query()->max('sort_order') + 10]);

        return $this->show();
    }

    public function scenario(Request $request, ReplyScenario $scenario): JsonResponse
    {
        $scenario->update($this->validated($request, $scenario));
        // « Nos modèles » : l'interrupteur des modèles (lu aussi quand le client écrit « modèles ») suit le scénario
        if ($scenario->kind === 'models') {
            $this->currentStore()->forceFill(['whatsapp_models' => $scenario->enabled])->save();
        }

        return $this->show();
    }

    /** Seuls les scénarios ajoutés s'effacent ; ceux tout prêts s'éteignent */
    public function destroy(ReplyScenario $scenario): JsonResponse
    {
        abort_if($scenario->kind !== 'custom', 422, 'Ce scénario tout prêt ne s\'efface pas : éteignez-le.');
        $scenario->delete();

        return $this->show();
    }

    /**
     * @return array<string, mixed>
     */
    private function validated(Request $request, ?ReplyScenario $scenario): array
    {
        $kind = $scenario?->kind ?? 'custom';
        // Les mots de l'accueil, de la pub et du message pas compris ne servent à rien : ils ne sont pas demandés
        $wordless = in_array($kind, ['welcome', 'ad', 'fallback'], true);
        $ids = ReplyScenario::query()->pluck('id')->map(fn ($id) => 'scenario:'.$id)->all();
        $data = $request->validate([
            'title' => ['required', 'string', 'max:60'],
            'enabled' => ['sometimes', 'boolean'],
            'keywords' => [$kind === 'custom' ? 'required' : 'present', 'array', 'max:20'],
            'keywords.*' => ['string', 'min:2', 'max:40'],
            // Le texte de la livraison est la liste des communes et de leurs prix (lue dans les tarifs)
            'body' => [$kind === 'delivery' ? 'nullable' : 'required', 'nullable', 'string', 'max:1000'],
            'with_photos' => ['sometimes', 'boolean'],
            'buttons' => ['present', 'array', 'max:'.ReplyBot::MAX_BUTTONS],
            'buttons.*.label' => ['required', 'string', 'max:20'],
            'buttons.*.action' => ['required', 'string', Rule::in(array_merge(array_keys(ReplyBot::ACTIONS), $ids))],
            'hidden_collections' => ['sometimes', 'array', 'max:100'],
            'hidden_collections.*' => ['string', 'max:20'],
        ], [
            'keywords.required' => 'Ajoutez au moins un mot que le client écrit.',
            'buttons.max' => 'WhatsApp permet trois boutons au plus.',
            'buttons.*.label.max' => 'Le texte d\'un bouton tient en 20 caractères.',
        ], ['title' => 'nom', 'keywords' => 'mots du client', 'body' => 'texte', 'buttons' => 'boutons']);

        $data['keywords'] = $wordless ? [] : collect($data['keywords'])->map(fn (string $k) => trim($k))->filter()->unique(fn ($k) => ReplyBot::words($k))->values()->all();
        $data['buttons'] = collect($data['buttons'])->map(fn (array $b) => ['label' => trim($b['label']), 'action' => $b['action']])
            ->reject(fn (array $b) => $scenario !== null && $b['action'] === 'scenario:'.$scenario->id)->values()->all();

        if ($kind === 'models') {
            $data['options'] = ['hidden_collections' => array_values(array_unique(array_map('strval', $data['hidden_collections'] ?? $scenario?->options['hidden_collections'] ?? [])))];
        }
        unset($data['hidden_collections']);

        return $data;
    }

    /**
     * @return array<string, mixed>
     */
    private function scenarioData(ReplyScenario $s): array
    {
        return [
            'id' => $s->id, 'kind' => $s->kind, 'title' => $s->title, 'enabled' => $s->enabled, 'keywords' => $s->keywords ?? [],
            'body' => $s->body, 'with_photos' => $s->with_photos, 'buttons' => $s->buttons ?? [], 'uses' => $s->uses,
            'last_used_at' => $s->last_used_at?->toIso8601String(), 'hint' => ReplyBot::KINDS[$s->kind]['hint'] ?? null,
            'hidden_collections' => $s->options['hidden_collections'] ?? [],
        ];
    }
}
