<?php

namespace App\Http\Controllers\Api\V1\Marketing;

use App\Exceptions\BusinessRuleException;
use App\Http\Controllers\Controller;
use App\Models\Boost;
use App\Services\Marketing\BoostAds;
use App\Services\Marketing\BoostAudiences;
use App\Services\Marketing\BoostMedia;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Assistant Boost : ce qu'il faut pour lancer une pub, taille du public, lancement, suivi (« Mes boosts »), pause,
 * reprise, arrêt, prolongation, changement de budget, qui réagit à la pub.
 */
class BoostAdsController extends Controller
{
    public function __construct(private readonly BoostAds $ads) {}

    public function setup(): JsonResponse
    {
        return response()->json(['data' => $this->ads->setup($this->currentStore())]);
    }

    public function audience(Request $request): JsonResponse
    {
        $data = $request->validate($this->targetingRules() + ['ad_account_id' => ['required', 'string', 'max:40']]);
        $store = $this->currentStore();
        $targeting = $this->ads->targeting($store, $data['zones'] ?? [], $data['age_min'], $data['age_max'], $data['gender'], $data['interests'] ?? []);

        return response()->json(['data' => $this->ads->audience($store, $data['ad_account_id'], $targeting)]);
    }

    /** Personnes à faire revenir : le public est préparé chez Meta, avec sa taille */
    public function returning(Request $request): JsonResponse
    {
        $data = $request->validate([
            'ad_account_id' => ['required', 'string', 'max:40'],
            'audience' => ['required', Rule::in(['viewed', 'cart'])],
            'audience_days' => ['required', 'integer', Rule::in(BoostAudiences::DAYS)],
        ]);

        return response()->json(['data' => $this->ads->returning($this->currentStore(), $data['ad_account_id'], $data['audience'], (int) $data['audience_days'])]);
    }

    /** Centres d'intérêt de Meta pour un mot */
    public function interests(Request $request): JsonResponse
    {
        $data = $request->validate(['q' => ['required', 'string', 'min:2', 'max:60']], [], ['q' => 'recherche']);

        return response()->json(['data' => $this->ads->interests($this->currentStore(), $data['q'])]);
    }

    /** Dernières publications de la page Facebook */
    public function posts(Request $request): JsonResponse
    {
        $data = $request->validate(['page_id' => ['required', 'string', 'regex:/^\d{1,30}$/']], [], ['page_id' => 'page Facebook']);

        return response()->json(['data' => $this->ads->posts($this->currentStore(), $data['page_id'])]);
    }

    /** Vidéo du téléphone : début de l'envoi, puis un morceau à la fois, puis son état chez Meta */
    public function startVideo(Request $request): JsonResponse
    {
        $data = $request->validate([
            'ad_account_id' => ['required', 'string', 'max:40'],
            'bytes' => ['required', 'integer', 'min:1', 'max:'.BoostMedia::MAX_BYTES],
        ], ['bytes.max' => 'La vidéo ne doit pas dépasser 200 Mo.']);

        return response()->json(['data' => $this->ads->startVideo($this->currentStore(), $data['ad_account_id'], (int) $data['bytes'])]);
    }

    public function sendVideo(Request $request): JsonResponse
    {
        $data = $request->validate([
            'session' => ['required', 'string', 'max:80'],
            'from' => ['required', 'integer', 'min:0'],
            'part' => ['required', 'file', 'max:'.(BoostMedia::PART_BYTES / 1024)],
        ]);

        return response()->json(['data' => $this->ads->sendVideoPart($this->currentStore(), $data['session'], (int) $data['from'], $request->file('part'))]);
    }

    public function video(string $video): JsonResponse
    {
        return response()->json(['data' => $this->ads->video($this->currentStore(), $video)]);
    }

    public function index(): JsonResponse
    {
        $boosts = Boost::query()->latest('id')->limit(30)->get();
        // Chiffres relus chez Meta au plus toutes les 15 minutes
        $boosts->filter(fn (Boost $b) => in_array($b->status, Boost::LIVE, true) && (! $b->synced_at || $b->synced_at->lt(now()->subMinutes(15))))
            ->each(fn (Boost $b) => $this->ads->sync($b));

        return response()->json(['data' => $boosts->map(fn (Boost $b) => $this->ads->present($b))->values()]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate($this->targetingRules() + [
            'kind' => ['required', Rule::in(['product', 'products', 'catalog', 'post', 'video'])],
            // Publication de la page (« page_publication ») ou vidéo déjà envoyée à Meta
            'content_id' => ['required_if:kind,post,video', 'nullable', 'string', $request->input('kind') === 'post' ? 'regex:/^\d{1,30}_\d{1,30}$/' : 'regex:/^\d{1,30}$/'],
            'destination' => ['nullable', Rule::in(['shop', 'whatsapp'])],
            'product_ids' => ['exclude_if:kind,catalog', 'required_if:kind,product,products', 'array', 'max:10'],
            'product_ids.*' => ['integer', 'distinct'],
            'collection_id' => ['nullable', 'integer'],
            'daily_budget' => ['required', 'integer', 'min:500', 'max:1000000'],
            'days' => ['required', 'integer', 'min:1', 'max:60'],
            'audience' => ['nullable', Rule::in(['viewed', 'cart'])],
            'audience_days' => ['required_with:audience', 'nullable', 'integer', Rule::in(BoostAudiences::DAYS)],
            'exclude_buyers' => ['nullable', 'boolean'],
            'starts_at' => ['nullable', 'date_format:Y-m-d\TH:i'],
            'message' => ['exclude_if:kind,post', 'required', 'string', 'max:600'],
            'ad_account_id' => ['required', 'string', 'max:40'],
            'page_id' => ['required', 'string', 'max:40'],
        ], [], ['content_id' => 'publication ou vidéo', 'product_ids' => 'produits', 'daily_budget' => 'budget par jour', 'days' => 'durée', 'starts_at' => 'départ', 'message' => 'texte de la pub', 'page_id' => 'page Facebook', 'ad_account_id' => 'compte publicitaire']);
        $data['destination'] ??= 'shop';
        if ($data['destination'] === 'whatsapp' && $data['kind'] === 'catalog') {
            throw new BusinessRuleException('Une pub WhatsApp présente un ou plusieurs produits, pas le catalogue.', 'kind');
        }
        if (! in_array($data['kind'], ['products', 'catalog'], true)) {
            $data['product_ids'] = array_slice($data['product_ids'] ?? [], 0, 1);
        }
        if ($data['kind'] === 'products' && count($data['product_ids']) < 2) {
            return response()->json(['message' => 'Choisis au moins 2 produits pour un carrousel.', 'errors' => ['product_ids' => ['Choisis au moins 2 produits.']]], 422);
        }
        $boost = $this->ads->launch($this->currentStore(), $request->user(), $data);

        return response()->json(['data' => $this->ads->present($boost)], 201);
    }

    public function action(Request $request, Boost $boost): JsonResponse
    {
        $data = $request->validate([
            'action' => ['required', Rule::in(['pause', 'resume', 'stop', 'extend', 'budget'])],
            'days' => ['required_if:action,extend', 'integer', 'min:1', 'max:30'],
            'daily_budget' => ['required_if:action,budget', 'integer', 'min:500', 'max:1000000'],
        ], [], ['days' => 'durée', 'daily_budget' => 'budget par jour']);
        $boost = match ($data['action']) {
            'extend' => $this->ads->extend($boost, (int) $data['days']),
            'budget' => $this->ads->changeBudget($boost, (int) $data['daily_budget']),
            default => $this->ads->setStatus($boost, $data['action']),
        };

        return response()->json(['data' => $this->ads->present($boost)]);
    }

    /** Qui réagit à la pub : clics par âge, femmes ou hommes, emplacement */
    public function insights(Boost $boost): JsonResponse
    {
        return response()->json(['data' => $this->ads->insights($boost)]);
    }

    /** Supprime un boost pas créé ou terminé, sans dépense ni commande (rien n'est perdu) */
    public function destroy(Boost $boost): JsonResponse
    {
        if (! $boost->isDeletable()) {
            throw new BusinessRuleException('Seul un boost pas créé ou terminé, sans dépense ni commande, peut être supprimé.');
        }
        $boost->delete();

        return response()->json(['data' => ['id' => $boost->id]]);
    }

    /** Efface d'un coup tous les boosts « pas créés » de la boutique */
    public function clearFailed(): JsonResponse
    {
        $deleted = Boost::query()->where('status', 'failed')->where('spend', 0)->where('orders', 0)->where('credits_used', 0)->delete();

        return response()->json(['data' => ['deleted' => $deleted]]);
    }

    /** @return array<string, mixed> */
    private function targetingRules(): array
    {
        return [
            'zones' => ['present', 'array', 'max:30'],
            'zones.*' => ['string', Rule::in(array_keys(BoostAds::LOCATIONS))],
            'age_min' => ['required', 'integer', 'min:18', 'max:65'],
            'age_max' => ['required', 'integer', 'gte:age_min', 'max:65'],
            'gender' => ['required', Rule::in(['all', 'women', 'men'])],
            'interests' => ['nullable', 'array', 'max:10'],
            'interests.*.id' => ['required', 'string', 'regex:/^\d{1,30}$/'],
            'interests.*.name' => ['required', 'string', 'max:120'],
        ];
    }
}
