<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\Platform\Suggestions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Suggestions « Bon à savoir » : celle à montrer à un endroit, et ce que la personne en fait.
 */
class SuggestionController extends Controller
{
    public function __construct(private readonly Suggestions $suggestions) {}

    public function show(Request $request): JsonResponse
    {
        $data = $request->validate(['place' => ['required', Rule::in(array_keys(Suggestions::PLACES))]]);

        return response()->json(['data' => $this->suggestions->at($this->currentStore(), $request->user(), $data['place'])]);
    }

    public function act(Request $request, string $key): JsonResponse
    {
        $data = $request->validate(['action' => ['required', Rule::in(Suggestions::ACTIONS)]]);
        $this->suggestions->record($this->currentStore(), $request->user(), $key, $data['action']);

        return response()->json(['data' => null]);
    }
}
