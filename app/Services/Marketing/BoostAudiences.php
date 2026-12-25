<?php

namespace App\Services\Marketing;

use App\Services\WhatsApp\WhatsAppCloud;
use Illuminate\Support\Facades\Cache;
use RuntimeException;

/**
 * Publics plus précis d'un boost, chez Meta : visiteurs de la boutique en ligne reconnus par le pixel (ont vu un
 * produit, panier rempli, acheteurs récents) et centres d'intérêt. Les publics de visiteurs sont créés une fois sur le
 * compte publicitaire du marchand, puis repris ; Meta les tient à jour. Aucun nom ni numéro de client n'est envoyé.
 */
class BoostAudiences
{
    /** Événement du pixel qui fait entrer dans chaque public, et son nom chez Meta */
    public const SOURCES = [
        'viewed' => ['ViewContent', 'ont vu un produit'],
        'cart' => ['AddToCart', 'panier rempli'],
        'buyers' => ['Purchase', 'acheteurs'],
    ];

    public const DAYS = [7, 14, 30];

    /** Acheteurs exclus : commande depuis ce nombre de jours */
    public const BUYER_DAYS = 30;

    public function __construct(private readonly WhatsAppCloud $graph) {}

    /**
     * Identifiant du public chez Meta, créé s'il n'existe pas encore sur ce compte publicitaire.
     */
    public function id(string $token, string $adAccount, string $pixel, string $source, int $days): string
    {
        $key = "boost-audience-id:{$adAccount}:{$pixel}:{$source}:{$days}";
        if ($id = Cache::get($key)) {
            return $id;
        }
        [$event, $label] = self::SOURCES[$source];
        $name = "Jibiat · {$label} · {$days} jours · {$pixel}";
        $rows = $this->graph->graph('GET', $adAccount.'/customaudiences', $token, ['fields' => 'id,name', 'limit' => 500])['data'] ?? [];
        $id = (string) (collect($rows)->firstWhere('name', $name)['id'] ?? '');
        if ($id === '') {
            $id = (string) ($this->graph->graph('POST', $adAccount.'/customaudiences', $token, [
                'name' => $name,
                'rule' => json_encode(['inclusions' => ['operator' => 'or', 'rules' => [[
                    'event_sources' => [['id' => $pixel, 'type' => 'pixel']],
                    'retention_seconds' => $days * 86400,
                    'filter' => ['operator' => 'and', 'filters' => [['field' => 'event', 'operator' => 'eq', 'value' => $event]]],
                ]]]]),
                'prefill' => true,
            ])['id'] ?? '');
        }
        if ($id === '') {
            throw new RuntimeException('Meta n\'a pas créé le public.');
        }
        // Une journée seulement : le marchand peut supprimer le public chez Meta
        Cache::put($key, $id, now()->addDay());

        return $id;
    }

    /**
     * Taille d'un public de visiteurs. Meta ne donne pas les petits nombres : « small » en dessous de 1 000 (ou public
     * encore en préparation).
     *
     * @return array{lower: int, upper: int, small: bool}
     */
    public function size(string $token, string $id): array
    {
        $row = $this->graph->graph('GET', $id, $token, ['fields' => 'approximate_count_lower_bound,approximate_count_upper_bound']);
        $lower = max(0, (int) ($row['approximate_count_lower_bound'] ?? 0));
        $upper = max($lower, (int) ($row['approximate_count_upper_bound'] ?? 0));

        return ['lower' => $lower, 'upper' => $upper, 'small' => $upper <= 1000];
    }

    /**
     * Centres d'intérêt de Meta pour un mot (en français).
     *
     * @return list<array{id: string, name: string}>
     */
    public function interests(string $token, string $words): array
    {
        return Cache::remember('boost-interests:'.md5(mb_strtolower($words)), now()->addDay(), fn () => collect(
            $this->graph->graph('GET', 'search', $token, ['type' => 'adinterest', 'q' => $words, 'locale' => 'fr_FR', 'limit' => 12])['data'] ?? []
        )->filter(fn ($r) => filled($r['id'] ?? null) && filled($r['name'] ?? null))
            ->map(fn ($r) => ['id' => (string) $r['id'], 'name' => (string) $r['name']])->unique('id')->values()->all());
    }
}
