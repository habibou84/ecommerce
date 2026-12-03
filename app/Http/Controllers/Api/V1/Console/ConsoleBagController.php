<?php

namespace App\Http\Controllers\Api\V1\Console;

use App\Http\Controllers\Controller;
use App\Models\AdminAction;
use App\Models\BagOrder;
use App\Services\Materiel\BagShop;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Console › Sachets : commandes de sachets personnalisés (paiements à confirmer, production, livraison) et réglages
 * (proposés ou non, prix par format et par palier, acompte, quantité minimale). Chaque changement est journalisé.
 */
class ConsoleBagController extends Controller
{
    public function __construct(private readonly BagShop $shop) {}

    public function index(Request $request): JsonResponse
    {
        $status = $request->query('status');
        $orders = BagOrder::with('store:id,name')
            ->when($status === 'open', fn ($q) => $q->whereNotIn('status', ['delivered', 'cancelled']))
            ->when($status && $status !== 'open', fn ($q) => $q->where('status', $status))
            ->latest('id')->limit(100)->get();
        $claimed = fn ($q) => $q->where('deposit_status', 'claimed')->orWhere('balance_status', 'claimed');

        return response()->json(['data' => [
            'settings' => $this->shop->settings(),
            'wave' => $this->shop->wave(),
            'open' => $this->shop->open(),
            'formats' => collect(BagShop::FORMATS)->map(fn ($f, $code) => ['code' => $code] + $f)->values(),
            'statuses' => BagOrder::STATUSES,
            'orders' => $orders->map(fn (BagOrder $o) => $this->shop->present($o, true))->values(),
            'totals' => [
                'open' => BagOrder::whereNotIn('status', ['delivered', 'cancelled'])->count(),
                'to_check' => BagOrder::where('status', '!=', 'cancelled')->where($claimed)->count(),
                'in_production' => BagOrder::where('status', 'in_production')->count(),
                'sales' => (int) BagOrder::where('status', 'delivered')->sum('total'),
            ],
        ]]);
    }

    public function settings(Request $request): JsonResponse
    {
        $rules = [
            'enabled' => ['required', 'boolean'],
            'deposit_rate' => ['required', 'integer', 'min:10', 'max:100'],
            'min_quantity' => ['required', 'integer', 'min:'.BagShop::STEP, 'max:100000'],
            'prices' => ['present', 'array'],
        ];
        foreach (array_keys(BagShop::FORMATS) as $code) {
            $rules["prices.{$code}"] = ['present', 'array', 'max:10'];
            $rules["prices.{$code}.*.from"] = ['required', 'integer', 'min:1', 'max:1000000'];
            $rules["prices.{$code}.*.price"] = ['required', 'integer', 'min:1', 'max:1000000'];
        }
        $data = $request->validate($rules, [], ['deposit_rate' => 'acompte', 'min_quantity' => 'quantité minimale', 'prices' => 'prix']);
        $this->shop->updateSettings($data);
        $this->log($request, 'sachets_settings', $data);

        return $this->index($request);
    }

    public function advance(Request $request, int $order): JsonResponse
    {
        $data = $request->validate(['status' => ['required', Rule::in([...BagShop::FLOW, 'cancelled'])]]);
        $model = BagOrder::with('store')->findOrFail($order);
        $data['status'] === 'cancelled' ? $this->shop->cancel($model, byConsole: true) : $this->shop->advance($model, $data['status']);
        $this->log($request, 'sachets_order_status', ['number' => $model->number, 'status' => $data['status']], $model->store_id);

        return $this->index($request);
    }

    public function paid(Request $request, int $order): JsonResponse
    {
        $data = $request->validate(['kind' => ['required', 'in:deposit,balance'], 'paid' => ['required', 'boolean']]);
        $model = BagOrder::with('store')->findOrFail($order);
        $this->shop->markPaid($model, $data['kind'], $data['paid']);
        $this->log($request, 'sachets_order_'.$data['kind'].($data['paid'] ? '_paid' : '_unpaid'), ['number' => $model->number], $model->store_id);

        return $this->index($request);
    }

    private function log(Request $request, string $action, array $data, ?int $storeId = null): void
    {
        AdminAction::create(['admin_id' => $request->user()->id, 'store_id' => $storeId, 'action' => $action, 'data' => $data, 'ip' => $request->ip()]);
    }
}
