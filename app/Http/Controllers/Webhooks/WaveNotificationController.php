<?php

namespace App\Http\Controllers\Webhooks;

use App\Http\Controllers\Controller;
use App\Services\Billing\PaymentPhone;
use App\Services\Billing\WaveNotifications;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Téléphone des paiements de la plateforme (application Passerelle) : notifications de Wave Business, signe de vie
 * (la réponse lui donne les paiements qui attendent une décision, pour qu'il sonne) et réponse donnée sur le
 * téléphone. Chaque envoi porte le code de liaison et la signature de la clé du téléphone (PaymentPhone).
 */
class WaveNotificationController extends Controller
{
    public function __invoke(Request $request, PaymentPhone $phone, WaveNotifications $notifications): JsonResponse
    {
        if (! $phone->checkToken($request->bearerToken())) {
            return response()->json(['message' => 'Jeton inconnu : reliez de nouveau le téléphone depuis la console.'], 401);
        }
        if (($refusal = $phone->check($request)) !== null) {
            return $refusal;
        }
        $phone->seen();
        // Bouton « Essayer » de l'application
        if ($request->boolean('test')) {
            return response()->json(['data' => ['outcome' => 'test', 'pin_set' => $phone->pinSet()]]);
        }
        if ($request->boolean('heartbeat')) {
            $phone->beat($request->validate([
                'battery' => ['nullable', 'integer', 'between:0,100'],
                'charging' => ['nullable', 'boolean'],
                'listener' => ['nullable', 'boolean'],
                'version' => ['nullable', 'string', 'max:20'],
            ]));

            return response()->json(['data' => ['outcome' => 'heartbeat', 'alarms' => $notifications->alarms(), 'pin_set' => $phone->pinSet()]]);
        }
        if ($request->filled('set_pin')) {
            $data = $request->validate(['set_pin' => ['required', 'string', 'regex:/^\d{4,8}$/'], 'old_pin' => ['nullable', 'string', 'max:8']]);

            return $phone->setPin($data['set_pin'], $data['old_pin'] ?? null) ?? response()->json(['data' => ['outcome' => 'pin_set']]);
        }
        if ($request->filled('decide')) {
            $data = $request->validate(['decide' => ['required', 'string', 'regex:/^[pd]\d{1,18}$/'], 'decision' => ['required', Rule::in(['received', 'missing'])], 'pin' => ['nullable', 'string', 'max:8']]);
            // Avoir le téléphone en main ne suffit pas : le code choisi sur le téléphone est demandé
            if (($refusal = $phone->checkPin($data['pin'] ?? null)) !== null) {
                return $refusal;
            }
            $invoice = $notifications->decide($data['decide'], $data['decision'] === 'received');
            if ($invoice === null) {
                return response()->json(['message' => 'Ce paiement n\'attend plus de réponse.'], 404);
            }

            return response()->json(['data' => ['outcome' => 'decided', 'status' => $invoice->status === 'paid' ? 'received' : 'missing']]);
        }
        $data = $request->validate([
            'text' => ['required', 'string', 'max:2000'],
            'title' => ['nullable', 'string', 'max:200'],
            'posted_at' => ['nullable', 'date'],
            'key' => ['nullable', 'string', 'max:200'],
        ]);

        return response()->json(['data' => ['outcome' => $notifications->receive($data)->outcome]]);
    }
}
