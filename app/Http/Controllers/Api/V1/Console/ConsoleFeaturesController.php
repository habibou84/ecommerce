<?php

namespace App\Http\Controllers\Api\V1\Console;

use App\Http\Controllers\Controller;
use App\Models\AdminAction;
use App\Models\FeatureOverride;
use App\Models\Plan;
use App\Models\Store;
use App\Models\Subscription;
use App\Services\Platform\Features;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

/**
 * Console › Fonctions : chaque fonction masquée, en test (boutiques à qui elle est offerte) ou active, et les exceptions par boutique
 * (offerte ou coupée, avec motif et date de fin) ; chaque changement est noté dans le journal.
 */
class ConsoleFeaturesController extends Controller
{
    public function __construct(private readonly Features $features) {}

    public function index(): JsonResponse
    {
        // Exceptions en cours, par fonction : boutiques à qui elle est offerte, boutiques pour qui elle est coupée
        $overrides = FeatureOverride::query()->current()->selectRaw('feature, state, count(*) as total')->groupBy('feature', 'state')->get()->groupBy('feature');
        $count = fn (string $key, string $state) => (int) ($overrides->get($key)?->firstWhere('state', $state)?->total ?? 0);
        $plans = Plan::orderBy('sort')->get();
        // Adoption : boutiques abonnées (essai compris) à chaque offre
        $subscribed = Subscription::whereIn('status', ['trialing', 'active', 'past_due'])->groupBy('plan_id')->selectRaw('plan_id, count(distinct store_id) as total')->pluck('total', 'plan_id');
        // Fonction en test ou sur autorisation : les boutiques qui l'ont (elles seules)
        $chosen = FeatureOverride::query()->with('store:id,name')->current()->where('state', FeatureOverride::ON)->get()->groupBy('feature');

        return response()->json(['data' => [
            'features' => collect(Features::FEATURES)->map(fn ($f, $key) => [
                'key' => $key, 'group' => $f['group'], 'label' => $f['label'], 'description' => $f['description'], 'state' => $this->features->state($key),
                'tier' => Features::tier($key), 'per_store' => Features::perStore($key),
                // Fonction d'offre : boutiques qui l'ont par leur abonnement
                'plan_stores' => Features::tier($key) === Features::PLAN ? (int) $plans->filter(fn (Plan $p) => $p->hasFeature($key))->sum(fn (Plan $p) => $subscribed[$p->id] ?? 0) : null,
                // Fonction d'offre : les offres qui la comprennent
                'plans' => Features::tier($key) === Features::PLAN ? $plans->filter(fn (Plan $p) => $p->hasFeature($key))->pluck('name')->values() : null,
                // Fonction ouverte à toutes : les offres qui ne la comprennent pas
                'removed_from' => Features::tier($key) === Features::BASE ? $plans->filter(fn (Plan $p) => $p->removes($key))->pluck('name')->values() : null,
                'offered' => $count($key, FeatureOverride::ON), 'cut' => $count($key, FeatureOverride::OFF),
                'stores' => $this->features->state($key) === 'test' || Features::tier($key) === Features::GRANT
                    ? ($chosen->get($key)?->filter(fn (FeatureOverride $o) => $o->store !== null)->take(30)->map(fn (FeatureOverride $o) => ['id' => $o->store_id, 'name' => $o->store->name])->values() ?? [])
                    : null,
            ])->values(),
        ]]);
    }

    public function update(Request $request, string $key): JsonResponse
    {
        abort_unless(isset(Features::FEATURES[$key]), 404);
        $state = $request->validate(['state' => ['required', Rule::in(Features::STATES)]])['state'];
        $before = $this->features->state($key);
        $this->features->set($key, $state);
        $this->log($request, 'feature.'.$key, ['from' => $before, 'to' => $state]);

        return $this->index();
    }

    /** Fiche boutique › Fonctions : chaque fonction du catalogue, ouverte ou non pour cette boutique, et pourquoi */
    public function store(int $store): JsonResponse
    {
        $model = Store::findOrFail($store);

        return response()->json(['data' => collect(Features::FEATURES)->filter(fn ($f, $key) => Features::perStore($key))->map(fn ($f, $key) => [
            'key' => $key, 'group' => $f['group'], 'label' => $f['label'], 'tier' => Features::tier($key),
        ] + $this->features->stateFor($model, $key))->values()]);
    }

    /** Offrir ou couper une fonction pour une boutique (motif obligatoire, date de fin au choix), ou revenir à la règle générale */
    public function decide(Request $request, int $store, string $key): JsonResponse
    {
        abort_unless(Features::perStore($key), 404);
        $model = Store::findOrFail($store);
        $data = $request->validate([
            'state' => ['present', 'nullable', Rule::in([FeatureOverride::ON, FeatureOverride::OFF])],
            'reason' => ['required_with:state', 'nullable', 'string', 'min:3', 'max:200'],
            'until' => ['nullable', 'date', 'after_or_equal:today'],
        ], [], ['state' => 'décision', 'reason' => 'motif', 'until' => 'date de fin']);
        $until = $data['state'] !== null && ! empty($data['until']) ? Carbon::parse($data['until']) : null;
        $this->features->decide($model, $key, $data['state'], $data['reason'] ?? null, $until, $request->user());
        $this->log($request, match ($data['state']) {
            FeatureOverride::ON => 'feature_offered', FeatureOverride::OFF => 'feature_cut', default => 'feature_reset',
        }, ['feature' => $key, 'label' => Features::FEATURES[$key]['label'], 'reason' => $data['reason'] ?? null, 'until' => $until?->toDateString()], $model);

        return $this->store($model->id);
    }

    /** Même décision pour plusieurs boutiques cochées dans la liste : offrir, couper ou revenir à la règle générale */
    public function bulk(Request $request, string $key): JsonResponse
    {
        abort_unless(Features::perStore($key), 404);
        $data = $request->validate([
            'store_ids' => ['required', 'array', 'min:1', 'max:200'],
            'store_ids.*' => ['integer'],
            'state' => ['present', 'nullable', Rule::in([FeatureOverride::ON, FeatureOverride::OFF])],
            'reason' => ['required_with:state', 'nullable', 'string', 'min:3', 'max:200'],
            'until' => ['nullable', 'date', 'after_or_equal:today'],
        ], [], ['store_ids' => 'boutiques', 'state' => 'décision', 'reason' => 'motif', 'until' => 'date de fin']);
        $until = $data['state'] !== null && ! empty($data['until']) ? Carbon::parse($data['until']) : null;
        $stores = Store::whereIn('id', $data['store_ids'])->get();
        foreach ($stores as $store) {
            $this->features->decide($store, $key, $data['state'], $data['reason'] ?? null, $until, $request->user());
            $this->log($request, match ($data['state']) {
                FeatureOverride::ON => 'feature_offered', FeatureOverride::OFF => 'feature_cut', default => 'feature_reset',
            }, ['feature' => $key, 'label' => Features::FEATURES[$key]['label'], 'reason' => $data['reason'] ?? null, 'until' => $until?->toDateString(), 'bulk' => $stores->count()], $store);
        }

        return response()->json(['data' => ['done' => $stores->count()]]);
    }

    private function log(Request $request, string $action, array $data, ?Store $store = null): void
    {
        AdminAction::create(['admin_id' => $request->user()->id, 'store_id' => $store?->id, 'action' => $action, 'data' => $data, 'ip' => $request->ip()]);
    }
}
