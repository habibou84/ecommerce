<?php

namespace App\Services\Shipping;

use App\Exceptions\BusinessRuleException;

/**
 * Le transporteur a refusé la demande ou ne répond pas. Le message est montré au marchand.
 */
class CarrierException extends BusinessRuleException
{
    /**
     * Pas de réponse claire (coupure, délai dépassé, erreur du serveur, requête identique en cours) : la demande a pu
     * être faite chez le transporteur.
     */
    public bool $uncertain = false;

    /** Champ refusé par le transporteur (première erreur de validation), quand il le dit */
    public ?string $refusedField = null;

    public static function unreachable(string $name): self
    {
        return self::uncertain("{$name} ne répond pas. Réessayez dans quelques instants.");
    }

    public static function uncertain(string $message): self
    {
        $e = new self($message);
        $e->uncertain = true;

        return $e;
    }
}
