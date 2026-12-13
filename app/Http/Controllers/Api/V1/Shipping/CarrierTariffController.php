<?php

namespace App\Http\Controllers\Api\V1\Shipping;

use App\Http\Controllers\Controller;
use App\Models\CarrierConnection;
use App\Services\Shipping\CarrierDirectory;
use App\Services\Shipping\CarrierTariffs;
use App\Services\Shipping\Departures;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Tarifs d'une entreprise de Jibiat depuis le point de départ de la boutique : avant la connexion (annuaire) comme
 * après, la même liste en lecture seule. Entreprise sans tarifs : « Demander les tarifs ».
 */
class CarrierTariffController extends Controller
{
    public function show(Request $request, CarrierTariffs $tariffs, Departures $departures, CarrierDirectory $directory): JsonResponse
    {
        $data = $request->validate([
            'slug' => ['required_without:carrier', 'nullable', 'string', 'max:100'],
            'carrier' => ['required_without:slug', 'nullable', 'integer'],
            'location_id' => ['nullable', 'integer'],
        ]);
        $store = $this->currentStore();
        $location = $departures->location($store, $data['location_id'] ?? null);
        $code = $departures->guess($store, $location);

        if (! empty($data['carrier'])) {
            $connection = CarrierConnection::where('status', 'active')->findOrFail($data['carrier']);
            abort_unless($connection->isApi(), 404);
            $name = $connection->name;
            $result = $tariffs->ofConnection($connection, $code);
            $pending = null;
        } else {
            $company = $directory->find($data['slug']);
            abort_if($company === null, 404, 'Entreprise introuvable dans l\'annuaire.');
            $name = $company['name'];
            $result = $tariffs->ofDirectory($company['slug'], $code);
            $pending = $tariffs->pending($store, $company['slug']);
        }

        return response()->json(['data' => [
            'name' => $name,
            'connected' => ! empty($data['carrier']),
            // null : l'entreprise ne répond pas (ou n'est pas encore à jour)
            'available' => $result !== null,
            'defined' => $result['defined'] ?? null,
            'pickup' => $result['pickup'] ?? null,
            'lines' => $result['lines'] ?? [],
            'location_id' => $location->id,
            // Adresse de ramassage sans quartier enregistré : à compléter pour des prix sûrs
            'needs_place' => $departures->needsPlace($location),
            'departures' => $departures->options($store),
            'requested_at' => $pending?->created_at?->toIso8601String(),
        ]]);
    }

    public function request(Request $request, CarrierTariffs $tariffs, Departures $departures): JsonResponse
    {
        $data = $request->validate([
            'slug' => ['required', 'string', 'max:100'],
            'location_id' => ['nullable', 'integer'],
        ]);
        $store = $this->currentStore();
        $code = $departures->guess($store, $departures->location($store, $data['location_id'] ?? null));
        $tariffRequest = $tariffs->request($store, $request->user(), $data['slug'], $code);

        return response()->json(['data' => ['requested_at' => $tariffRequest->created_at->toIso8601String(), 'name' => $tariffRequest->name]], $tariffRequest->wasRecentlyCreated ? 201 : 200);
    }
}
