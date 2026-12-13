<?php

namespace App\Services\Shipping;

use App\Enums\StockLocationType;
use App\Models\Place;
use App\Models\StockLocation;
use App\Models\Store;
use App\Services\Stock\StockKeeper;
use Jibiat\Socle\Places\Places as CommonPlaces;

/**
 * Point de départ d'un colis : une adresse de ramassage de la boutique et son quartier dans la liste commune. Les
 * entreprises de livraison donnent leurs prix depuis ce lieu, et ne peuvent être choisies que si elles y ramassent.
 */
class Departures
{
    public function __construct(private readonly StockKeeper $stock) {}

    /** Adresse de ramassage choisie, sinon celle par défaut de la boutique */
    public function location(Store $store, ?int $locationId): StockLocation
    {
        $chosen = $locationId ? StockLocation::forStore($store->id)->where('is_active', true)->with('place.parent.parent')->find($locationId) : null;

        // Par défaut : la même adresse que la commande qui sera créée
        return $chosen ?? $this->stock->defaultLocation($store)->load('place.parent.parent');
    }

    /** Quartier enregistré pour cette adresse : le seul envoyé avec une course */
    public function code(?StockLocation $location): ?string
    {
        if ($location === null || $location->type === StockLocationType::CarrierHub) {
            return null;
        }

        return $location->place?->commonCode();
    }

    /** Adresse de la boutique sans quartier enregistré : à compléter pour des prix sûrs */
    public function needsPlace(StockLocation $location): bool
    {
        return $location->place_id === null && $location->type !== StockLocationType::CarrierHub;
    }

    /**
     * Quartier enregistré, sinon celui qu'on lit dans l'adresse (de l'emplacement, puis de la boutique) : assez pour
     * montrer des prix, pas pour refuser une entreprise.
     */
    public function guess(Store $store, ?StockLocation $location): ?string
    {
        return $this->code($location)
            ?? (CommonPlaces::inText((string) $location?->address)[0]['code'] ?? null)
            ?? (CommonPlaces::inText((string) $store->address)[0]['code'] ?? null);
    }

    /**
     * Adresses proposées comme point de départ. L'entrepôt d'une entreprise de livraison n'a pas de quartier à
     * donner : le colis y est déjà.
     *
     * @return list<array{id: int, name: string, place: string|null, has_place: bool}>
     */
    public function options(Store $store): array
    {
        $this->stock->defaultLocation($store);

        return StockLocation::forStore($store->id)->where('is_active', true)
            ->with('place.parent')->orderBy('priority')->orderBy('id')->get()
            ->map(fn (StockLocation $l) => ['id' => $l->id, 'name' => $l->name, 'place' => $l->place?->label(), 'has_place' => ! $this->needsPlace($l)])
            ->all();
    }

    /**
     * Liste officielle où situer une adresse de ramassage : les communes (et les villes sans commune) de la liste
     * commune à Jibiat, chacune avec ses quartiers. La commune suffit, le quartier précise.
     *
     * @return list<array{id: int, name: string, city: string|null, quarters: list<array{id: int, name: string}>}>
     */
    public function places(): array
    {
        $official = Place::query()->where('is_active', true)->whereNull('store_id')->orderBy('name')->get(['id', 'parent_id', 'type', 'name']);
        $children = $official->groupBy('parent_id');
        $cities = $official->where('type', 'city')->keyBy('id');
        $entry = fn (Place $p, ?string $city) => [
            'id' => $p->id, 'name' => $p->name, 'city' => $city,
            'quarters' => $children->get($p->id, collect())->where('type', 'neighborhood')->map(fn (Place $q) => ['id' => $q->id, 'name' => $q->name])->values()->all(),
        ];
        // Les communes d'abord (rangées par ville), puis les villes qui n'ont pas de commune
        $communes = $official->where('type', 'commune')->map(fn (Place $p) => $entry($p, $cities->get($p->parent_id)?->name));
        $withCommunes = $official->where('type', 'commune')->pluck('parent_id')->unique();

        return $communes->concat($cities->reject(fn (Place $c) => $withCommunes->contains($c->id))->map(fn (Place $c) => $entry($c, null)))->values()->all();
    }

    /**
     * Commune (ou quartier) d'une adresse de ramassage, parmi la liste officielle. Le lieu doit être une commune,
     * une ville ou un quartier actif de cette liste.
     */
    public function official(int $placeId): ?Place
    {
        return Place::query()->where('is_active', true)->whereNull('store_id')->with('parent.parent')->find($placeId);
    }

    /**
     * Nouveau point de départ ajouté pendant la saisie d'une commande : une adresse de ramassage de plus, avec sa
     * commune. Elle se complète (type, carte, stock) dans Stock › Emplacements.
     */
    public function add(Store $store, string $name, Place $place, ?string $address): StockLocation
    {
        return StockLocation::create([
            'store_id' => $store->id, 'name' => $name, 'type' => StockLocationType::Warehouse, 'address' => $address, 'place_id' => $place->id,
            'priority' => StockLocation::forStore($store->id)->count(), 'is_active' => true,
        ]);
    }
}
