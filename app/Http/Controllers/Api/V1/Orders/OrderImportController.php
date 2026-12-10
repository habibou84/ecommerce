<?php

namespace App\Http\Controllers\Api\V1\Orders;

use App\Http\Controllers\Controller;
use App\Models\Place;
use App\Services\Orders\OrderImporter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Jibiat\Socle\PhoneNumber;
use Jibiat\Socle\Rules\PhoneNumber as PhoneRule;
use Symfony\Component\HttpFoundation\Response;

/**
 * Courses sans passer par le catalogue : une course rapide (quelques champs), ou un fichier CSV ou Excel de courses
 * (aperçu contrôlé avec dry_run, puis création).
 */
class OrderImportController extends Controller
{
    public function __construct(private readonly OrderImporter $importer) {}

    public function quick(Request $request): JsonResponse
    {
        if (is_string($request->input('phone')) && PhoneNumber::isValid($request->input('phone'))) {
            $request->merge(['phone' => PhoneNumber::normalize($request->input('phone'))]);
        }
        $data = $request->validate([
            'phone' => ['required', new PhoneRule],
            'name' => ['nullable', 'string', 'max:120'],
            'place_id' => ['required', 'integer'],
            'address' => ['nullable', 'string', 'max:255'],
            'landmark' => ['nullable', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:255'],
            'amount' => ['required', 'integer', 'min:0', 'max:100000000'],
            'date' => ['nullable', 'date', 'after_or_equal:today'],
            'note' => ['nullable', 'string', 'max:2000'],
            ...$this->delivererRules(),
        ], [], ['phone' => 'téléphone du client', 'name' => 'nom du client', 'place_id' => 'quartier', 'address' => 'adresse', 'amount' => 'montant à encaisser',
            'description' => 'contenu du colis', 'date' => 'date de livraison', 'planned_courier_id' => 'livreur', 'planned_carrier_connection_id' => 'entreprise de livraison']);
        abort_unless(Place::visibleTo($this->currentStore()->id)->whereKey($data['place_id'])->exists(), 422, 'Quartier inconnu.');

        $order = $this->importer->quick($this->currentStore(), $data, $data, $request->user());

        return response()->json(['data' => ['id' => $order->id, 'reference' => $order->reference()]], 201);
    }

    public function template(): Response
    {
        return response(OrderImporter::template(), 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="modele-import-courses.csv"',
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'file' => ['required', 'file', 'max:5120', 'mimes:csv,txt,xlsx'],
            'dry_run' => ['sometimes', 'boolean'],
            'skip_invalid' => ['sometimes', 'boolean'],
            ...$this->delivererRules(),
        ], [], ['file' => 'fichier', 'planned_courier_id' => 'livreur', 'planned_carrier_connection_id' => 'entreprise de livraison']);

        $file = $request->file('file');
        $extension = strtolower($file->getClientOriginalExtension() ?: $file->extension());
        if ($request->boolean('dry_run')) {
            return response()->json(['data' => $this->importer->preview($this->currentStore(), $file->getRealPath(), $extension)]);
        }

        $result = $this->importer->import($this->currentStore(), $file->getRealPath(), $extension, $data, $request->boolean('skip_invalid'), $request->user());

        return response()->json(['data' => $result], $result['created'] ? 201 : 200);
    }

    /** @return array<string, list<string>> */
    private function delivererRules(): array
    {
        return [
            'planned_courier_id' => ['sometimes', 'nullable', 'integer', 'prohibits:planned_carrier_connection_id'],
            'planned_carrier_connection_id' => ['sometimes', 'nullable', 'integer'],
        ];
    }
}
