<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\BagOrder;
use App\Services\Catalog\ImageStore;
use App\Services\Materiel\BagShop;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Jibiat\Socle\PhoneNumber;

/**
 * « Mes sachets », côté gestion : composer son sachet personnalisé, valider le bon à tirer, payer l'acompte (puis le
 * solde) par Wave, suivre la production.
 */
class BagController extends Controller
{
    public function __construct(private readonly BagShop $shop, private readonly ImageStore $images) {}

    public function index(): JsonResponse
    {
        $store = $this->currentStore();
        $open = $this->shop->open();
        $settings = $this->shop->settings();

        return response()->json(['data' => [
            'open' => $open,
            'formats' => $open ? $this->shop->formats() : [],
            'colors' => collect(BagShop::COLORS)->map(fn ($c, $code) => ['code' => $code] + $c)->values(),
            'step' => BagShop::STEP,
            'min_quantity' => $settings['min_quantity'],
            'deposit_rate' => $settings['deposit_rate'],
            // Ce que la boutique sait déjà : la maquette part de là
            'defaults' => [
                'company' => $store->name,
                'tagline' => $store->tagline,
                'whatsapp' => PhoneNumber::display($store->whatsapp_phone ?: $store->phone),
                'logo_path' => $store->logo_path,
                'logo_url' => $store->logo_path ? $this->images->urls($store->logo_path)['medium'] : null,
            ],
            'orders' => BagOrder::where('store_id', $store->id)->latest('id')->limit(20)->get()->map(fn (BagOrder $o) => $this->shop->present($o))->values(),
        ]]);
    }

    public function logo(Request $request): JsonResponse
    {
        $request->validate(['image' => ['required', 'file', 'image', 'mimes:jpeg,jpg,png,webp', 'max:'.ImageStore::MAX_UPLOAD_KB]], [], ['image' => 'logo']);

        return response()->json(['data' => $this->shop->storeLogo($this->currentStore(), $request->file('image'))]);
    }

    public function quote(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->shop->quote($this->validatedLines($request))]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'company' => ['required', 'string', 'max:60'],
            'tagline' => ['nullable', 'string', 'max:80'],
            'social' => ['nullable', 'string', 'max:60'],
            'whatsapp' => ['nullable', 'string', 'max:30'],
            'bag_color' => ['required', Rule::in(array_keys(BagShop::COLORS))],
            'logo_color' => ['required', 'regex:/^#[0-9A-Fa-f]{6}$/'],
            'logo_path' => ['nullable', 'string', 'max:255'],
            'payer_phone' => ['required', 'string', 'max:30'],
            'rights' => ['accepted'],
            'approved' => ['accepted'],
        ], [
            'rights.accepted' => 'Confirmez que vous avez le droit d\'utiliser ce logo et ce nom.',
            'approved.accepted' => 'Validez la maquette (bon à tirer) avant de commander.',
        ], ['company' => 'nom de l\'entreprise', 'tagline' => 'slogan', 'social' => 'réseau social', 'logo_color' => 'couleur du logo', 'bag_color' => 'couleur du sachet', 'payer_phone' => 'numéro Wave']);
        $data['lines'] = $this->validatedLines($request);
        $order = $this->shop->order($this->currentStore(), $request->user(), $data);

        return response()->json(['data' => $this->shop->present($order)], 201);
    }

    public function claim(int $order): JsonResponse
    {
        return response()->json(['data' => $this->shop->present($this->shop->claim($this->find($order)))]);
    }

    public function cancel(int $order): JsonResponse
    {
        return response()->json(['data' => $this->shop->present($this->shop->cancel($this->find($order)))]);
    }

    /**
     * @return list<array{format: string, quantity: int}>
     */
    private function validatedLines(Request $request): array
    {
        $data = $request->validate([
            'lines' => ['required', 'array', 'min:1', 'max:'.count(BagShop::FORMATS)],
            'lines.*.format' => ['required', Rule::in(array_keys(BagShop::FORMATS))],
            'lines.*.quantity' => ['required', 'integer', 'min:0', 'max:100000'],
        ], [], ['lines' => 'quantités', 'lines.*.quantity' => 'quantité']);

        return array_map(fn ($l) => ['format' => $l['format'], 'quantity' => (int) $l['quantity']], $data['lines']);
    }

    private function find(int $order): BagOrder
    {
        return BagOrder::where('store_id', $this->currentStore()->id)->findOrFail($order);
    }
}
