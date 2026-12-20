<?php

namespace App\Http\Controllers\Api\V1\Shipping;

use App\Http\Controllers\Controller;
use App\Models\CarrierArrival;
use App\Models\CarrierConnection;
use App\Services\Shipping\CarrierArrivals;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Arrivages chez une entreprise de Jibiat (contrat 1.27) : liste, articles à déposer avec les quantités proposées,
 * annonce du dépôt et annulation.
 */
class CarrierArrivalController extends Controller
{
    public function __construct(private readonly CarrierArrivals $arrivals) {}

    public function index(int $carrier): JsonResponse
    {
        $connection = CarrierConnection::findOrFail($carrier);

        return response()->json([
            'data' => $this->arrivals->list($connection)->map(fn (CarrierArrival $a) => $this->present($a))->values(),
            'suggestions' => $this->arrivals->suggestions($connection),
            'waiting_orders' => $this->arrivals->waitingOrders($connection->store_id)->map(fn ($o) => ['id' => $o->id, 'reference' => $o->reference()])->values(),
        ]);
    }

    public function store(Request $request, int $carrier): JsonResponse
    {
        $data = $request->validate([
            'location_id' => ['nullable', 'integer'],
            'expected_date' => ['required', 'date', 'after_or_equal:today', 'before:+60 days'],
            'note' => ['nullable', 'string', 'max:500'],
            'lines' => ['required', 'array', 'min:1', 'max:100'],
            'lines.*.variant_id' => ['required', 'integer'],
            'lines.*.quantity' => ['required', 'integer', 'min:1', 'max:100000'],
        ], [], ['expected_date' => 'jour du dépôt', 'lines' => 'articles']);
        $arrival = $this->arrivals->announce(CarrierConnection::findOrFail($carrier), $data, $request->user());

        return response()->json(['data' => $this->present($arrival)], 201);
    }

    public function update(Request $request, int $carrier, int $arrival): JsonResponse
    {
        $data = $request->validate([
            'expected_date' => ['sometimes', 'date', 'after_or_equal:today', 'before:+60 days'],
            'note' => ['sometimes', 'nullable', 'string', 'max:500'],
            'lines' => ['sometimes', 'array', 'min:1', 'max:100'],
            'lines.*.variant_id' => ['required', 'integer'],
            'lines.*.quantity' => ['required', 'integer', 'min:1', 'max:100000'],
        ], [], ['expected_date' => 'jour du dépôt', 'lines' => 'articles']);
        $model = CarrierArrival::where('carrier_connection_id', $carrier)->findOrFail($arrival);

        return response()->json(['data' => $this->present($this->arrivals->change($model, $data))]);
    }

    public function cancel(int $carrier, int $arrival): JsonResponse
    {
        $model = CarrierArrival::where('carrier_connection_id', $carrier)->findOrFail($arrival);

        return response()->json(['data' => $this->present($this->arrivals->cancel($model))]);
    }

    /** @return array<string, mixed> */
    private function present(CarrierArrival $a): array
    {
        return [
            'id' => $a->id,
            'reference' => $a->reference,
            'status' => $a->status,
            'is_late' => $a->isLate(),
            'expected_date' => $a->expected_date->toDateString(),
            'note' => $a->note,
            'lines' => $a->lines,
            'announced_total' => $a->announced_total,
            'received_total' => $a->received_total,
            'difference_note' => $a->difference_note,
            'received_at' => $a->received_at?->toIso8601String(),
        ];
    }
}
