<?php

namespace App\Http\Controllers\Api\V1\Shipping;

use App\Http\Controllers\Controller;
use App\Models\CarrierConnection;
use App\Services\Shipping\CarrierConnections;
use App\Services\Shipping\CarrierException;
use App\Services\Shipping\Drivers\DeliveryAppDriver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;
use Jibiat\Socle\Contract\Contract;

/**
 * Argent chez une entreprise de livraison Jibiat (contrat socle 1.16) : ce qu'elle doit d'après son propre relevé,
 * et comment le marchand veut être payé (Wave, Orange Money, banque…). Ce que le marchand ajoute ou change reste
 * « à vérifier » par l'entreprise.
 */
class CarrierMoneyController extends Controller
{
    public function __construct(private readonly CarrierConnections $connections) {}

    public function show(int $carrier): JsonResponse
    {
        $connection = CarrierConnection::findOrFail($carrier);
        $money = $this->driver($connection)->money($connection);

        return response()->json(['data' => $money === null ? ['supported' => false] : [
            'supported' => true,
            'types' => collect(Contract::PAYMENT_METHOD_TYPES)->map(fn ($label, $value) => ['value' => $value, 'label' => $label])->values(),
            ...$money,
        ]]);
    }

    public function store(Request $request, int $carrier): JsonResponse
    {
        $connection = CarrierConnection::findOrFail($carrier);

        return response()->json(['data' => $this->driver($connection)->savePaymentMethod($connection, null, $this->validated($request, true))], 201);
    }

    public function update(Request $request, int $carrier, int $method): JsonResponse
    {
        $connection = CarrierConnection::findOrFail($carrier);

        return response()->json(['data' => $this->driver($connection)->savePaymentMethod($connection, $method, $this->validated($request, false))]);
    }

    public function prefer(int $carrier, int $method): JsonResponse
    {
        $connection = CarrierConnection::findOrFail($carrier);

        return response()->json(['data' => $this->driver($connection)->preferPaymentMethod($connection, $method)]);
    }

    public function destroy(int $carrier, int $method): Response
    {
        $connection = CarrierConnection::findOrFail($carrier);
        $this->driver($connection)->removePaymentMethod($connection, $method);

        return response()->noContent();
    }

    /**
     * @return array<string, mixed>
     */
    private function validated(Request $request, bool $creating): array
    {
        $need = $creating ? 'required' : 'sometimes';

        return $request->validate([
            'type' => [$need, Rule::in(array_keys(Contract::PAYMENT_METHOD_TYPES))],
            'number' => [$need, 'string', 'max:60'],
            'holder_name' => ['nullable', 'string', 'max:120'],
            'bank_name' => ['nullable', 'required_if:type,bank', 'string', 'max:80'],
            'is_preferred' => ['nullable', 'boolean'],
        ], [], ['type' => 'moyen', 'number' => 'numéro', 'holder_name' => 'nom du titulaire', 'bank_name' => 'banque']);
    }

    private function driver(CarrierConnection $connection): DeliveryAppDriver
    {
        $driver = $this->connections->driver($connection);
        if (! $driver instanceof DeliveryAppDriver) {
            throw new CarrierException('Cette entreprise de livraison n\'est pas reliée par Jibiat : son solde se suit ici, à la main.');
        }

        return $driver;
    }
}
