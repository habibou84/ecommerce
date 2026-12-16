<?php

namespace App\Services\Shipping;

use Jibiat\Socle\Contract\Contract;

/**
 * Disponibilité en direct d'une entreprise Jibiat (contrat socle 1.26, objet « availability ») : livreurs libres ou
 * bientôt libres près du ramassage, livreurs sur le chemin retour. Rien quand l'entreprise ne la partage pas (hors
 * formule Pro) ou quand le niveau est inconnu : on n'affiche alors rien, surtout pas « indisponible ».
 */
final class CarrierAvailability
{
    /** Niveaux qui méritent la mention « Suggéré » : ramassage possible tout de suite */
    public const SUGGESTED = ['available', 'return_trip'];

    /**
     * @return array<string, mixed>|null
     */
    public static function fromDeliveryApp(mixed $data): ?array
    {
        if (! is_array($data) || ($data['live'] ?? false) !== true) {
            return null;
        }
        $level = $data['level'] ?? null;
        if (! is_string($level) || ! array_key_exists($level, Contract::AVAILABILITY_LEVELS)) {
            return null;
        }

        $int = fn (string $key) => isset($data[$key]) && is_numeric($data[$key]) ? (int) $data[$key] : null;

        return [
            'level' => $level,
            'label' => Contract::AVAILABILITY_LEVELS[$level],
            'rank' => array_search($level, array_keys(Contract::AVAILABILITY_LEVELS), true),
            'message' => is_string($data['message'] ?? null) ? $data['message'] : null,
            'pickup_zone' => is_string($data['pickup_zone'] ?? null) ? $data['pickup_zone'] : null,
            'couriers_free' => $int('couriers_free'),
            'couriers_soon' => $int('couriers_soon'),
            'pickup_eta_minutes' => $int('pickup_eta_minutes'),
            'cutoff_time' => is_string($data['cutoff_time'] ?? null) ? $data['cutoff_time'] : null,
            'return_trips' => collect(is_array($data['return_trips'] ?? null) ? $data['return_trips'] : [])
                ->filter(fn ($t) => is_array($t) && isset($t['ends_in']))
                ->map(fn (array $t) => [
                    'ends_in' => (string) $t['ends_in'],
                    'heads_to' => array_values(array_map('strval', is_array($t['heads_to'] ?? null) ? $t['heads_to'] : [])),
                    'in_progress' => (bool) ($t['in_progress'] ?? false),
                    'covers_delivery' => isset($t['covers_delivery']) ? (bool) $t['covers_delivery'] : null,
                ])->values()->all(),
            'as_of' => is_string($data['as_of'] ?? null) ? $data['as_of'] : null,
        ];
    }

    /**
     * Choisit l'entreprise suggérée parmi des propositions (« availability », « covered », « fee ») : ramassage
     * possible tout de suite, la plus disponible puis la moins chère. null quand aucune ne peut ramasser maintenant.
     *
     * @param  list<array<string, mixed>>  $carriers
     */
    public static function suggest(array $carriers): int|string|null
    {
        $best = collect($carriers)
            ->filter(fn (array $c) => ($c['covered'] ?? true) && in_array($c['availability']['level'] ?? null, self::SUGGESTED, true))
            ->sortBy(fn (array $c) => [$c['availability']['rank'], $c['fee'] ?? PHP_INT_MAX])
            ->first();

        return $best['id'] ?? null;
    }
}
