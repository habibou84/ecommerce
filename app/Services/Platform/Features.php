<?php

namespace App\Services\Platform;

use App\Exceptions\BusinessRuleException;
use App\Models\FeatureOverride;
use App\Models\PlatformSetting;
use App\Models\Store;
use App\Services\Billing\PlanLimits;

/**
 * Registre des fonctions : dit si une boutique a une fonction, et pourquoi. Le premier niveau qui tranche gagne :
 * l'interrupteur général de la console (masquée : invisible, le serveur refuse ; test : boutiques choisies ; active),
 * l'exception de la console pour la boutique (offerte ou coupée), puis l'offre de la boutique pour les fonctions
 * d'offre. Masquer ne supprime rien : les connexions des boutiques sont mises en pause.
 */
class Features
{
    public const STATES = ['hidden', 'test', 'on'];

    /** Fonction ouverte à toutes les boutiques dès qu'elle est active */
    public const BASE = 'base';

    /** Fonction comprise ou non selon l'offre de la boutique (plans.features) */
    public const PLAN = 'plan';

    public const BY_SWITCH = 'switch';

    public const BY_TEST = 'test';

    public const BY_OFFER = 'offered';

    public const BY_CUT = 'cut';

    public const BY_PLAN = 'plan';

    public const BY_BASE = 'base';

    /** @var array<string, array{group: string, label: string, description: string, default: string, tier?: string}> */
    public const FEATURES = [
        // Meta et réseaux sociaux : masqués tant que Meta (ou TikTok) n'a pas validé l'application
        'social_meta' => ['group' => 'Meta et réseaux sociaux', 'label' => 'Facebook et Instagram', 'description' => 'Connexion de la page, publication des produits, mesures par publication.', 'default' => 'hidden'],
        'meta_messages' => ['group' => 'Meta et réseaux sociaux', 'label' => 'Messenger et Instagram dans Messages', 'description' => 'Les messages Facebook et Instagram des clients dans la boîte Messages.', 'default' => 'hidden'],
        'meta_catalog' => ['group' => 'Meta et réseaux sociaux', 'label' => 'Catalogue Meta', 'description' => 'Flux du catalogue pour Facebook et Instagram.', 'default' => 'hidden'],
        'meta_connect' => ['group' => 'Meta et réseaux sociaux', 'label' => 'Pixel et catalogue Meta en un clic', 'description' => 'Branchement automatique par la connexion Facebook (la saisie manuelle du pixel reste possible).', 'default' => 'hidden'],
        'boost' => ['group' => 'Meta et réseaux sociaux', 'label' => 'Menu Boost', 'description' => 'Onglet « Boost » : connexion Facebook, pixels vérifiés, booster un produit avec un lien suivi, commandes venues des boosts.', 'default' => 'hidden', 'default_preprod' => 'on'],
        'boost_ads' => ['group' => 'Meta et réseaux sociaux', 'label' => 'Assistant Boost', 'description' => 'Créer et suivre la pub Facebook et Instagram depuis le menu Boost (un produit, plusieurs ou le catalogue). Demande l\'accès « ads_management » validé par Meta.', 'default' => 'hidden', 'default_preprod' => 'on'],
        'whatsapp_catalog' => ['group' => 'Meta et réseaux sociaux', 'label' => 'Catalogue WhatsApp', 'description' => 'Catalogue relié à Meta et paniers WhatsApp reçus comme commandes.', 'default' => 'hidden'],
        'social_tiktok' => ['group' => 'Meta et réseaux sociaux', 'label' => 'TikTok', 'description' => 'Connexion du compte TikTok et publication des produits.', 'default' => 'hidden'],
        // WhatsApp
        'whatsapp_embedded' => ['group' => 'WhatsApp', 'label' => 'Numéro officiel en un clic', 'description' => 'Connexion du numéro WhatsApp officiel de la boutique par Meta.', 'default' => 'on'],
        'whatsapp_qr' => ['group' => 'WhatsApp', 'label' => 'WhatsApp par QR code', 'description' => 'Relier le WhatsApp de la boutique comme WhatsApp Web, pour les boutiques autorisées une à une (fiche de la boutique).', 'default' => 'on'],
        'whatsapp_codes' => ['group' => 'WhatsApp', 'label' => 'Commandes avec codes sans live', 'description' => 'Les clients envoient le code d\'un article (A1, A2…) sur WhatsApp, sans live (WhatsApp › Assistant des ventes). Des commandes déjà ouvertes continuent jusqu\'à leur fermeture.', 'default' => 'hidden'],
        'whatsapp_campaigns' => ['group' => 'WhatsApp', 'label' => 'Campagnes WhatsApp', 'description' => 'Relance des anciens clients.', 'default' => 'on'],
        'whatsapp_api' => ['group' => 'WhatsApp', 'label' => 'WhatsApp automatique', 'description' => 'Messages automatiques aux clients depuis le numéro officiel de la boutique (selon l\'offre).', 'default' => 'on', 'tier' => self::PLAN],
        // Ventes
        'live' => ['group' => 'Ventes', 'label' => 'Vente en live', 'description' => 'Préparer et animer un live, réservations par code.', 'default' => 'on'],
        'live_screens' => ['group' => 'Ventes', 'label' => 'Affichage des articles dans le live', 'description' => 'Écran du live (télé, LIVE Studio, PRISM), mode présentation et cartes.', 'default' => 'on'],
        'online_payment' => ['group' => 'Ventes', 'label' => 'Paiement en ligne', 'description' => 'Comptes Wave, CinetPay, PayDunya des boutiques et liens de paiement (selon l\'offre).', 'default' => 'on', 'tier' => self::PLAN],
        // Étiquettes pré-imprimées à scanner : chaque format s'allume à part ; les étiquettes déjà collées restent lisibles
        'labels_mini' => ['group' => 'Ventes', 'label' => 'Mini étiquettes QR (40 × 30)', 'description' => 'Étiquettes pré-imprimées à coller sur le colis et à scanner pour les relier à la commande (rouleau ou planche A4).', 'default' => 'hidden', 'default_preprod' => 'on'],
        'labels_large' => ['group' => 'Ventes', 'label' => 'Grandes étiquettes QR (10 × 15)', 'description' => 'Même chose en grand format, avec de la place pour écrire le client.', 'default' => 'hidden', 'default_preprod' => 'on'],
        'custom_domain' => ['group' => 'Ventes', 'label' => 'Nom de domaine personnalisé', 'description' => 'La boutique en ligne à l\'adresse de la boutique (selon l\'offre).', 'default' => 'on', 'tier' => self::PLAN],
        // Outils
        'ai' => ['group' => 'Outils', 'label' => 'Assistant IA', 'description' => 'Fiche depuis une photo, commande depuis une conversation, réponses, questions sur les chiffres.', 'default' => 'on'],
        'loyalty' => ['group' => 'Outils', 'label' => 'Fidélité et parrainage clients', 'description' => 'Points, récompenses et parrainage entre clients.', 'default' => 'on'],
        'reviews' => ['group' => 'Outils', 'label' => 'Avis clients', 'description' => 'Avis demandés après la livraison et publiés sur la boutique.', 'default' => 'on'],
        'suppliers' => ['group' => 'Outils', 'label' => 'Fournisseurs et bons de commande', 'description' => 'Achats aux fournisseurs et réception du stock.', 'default' => 'on'],
        'advanced_stats' => ['group' => 'Outils', 'label' => 'Statistiques avancées', 'description' => 'Statistiques détaillées et questions sur les chiffres (selon l\'offre).', 'default' => 'on', 'tier' => self::PLAN],
        // Interface
        // Accueil du téléphone en pages à glisser (Live, Commandes, Caisse, Boutique, Articles, Plus) ; active d'office
        // hors production pour l'essayer en préproduction
        'swipe_nav' => ['group' => 'Interface', 'label' => 'Navigation par glissement', 'description' => 'Sur téléphone, l\'accueil devient des pages à glisser : Live, Commandes, Caisse, Boutique, Articles, Plus.', 'default' => 'hidden', 'default_preprod' => 'on'],
        // Plateforme
        'signup' => ['group' => 'Plateforme', 'label' => 'Inscription de nouvelles boutiques', 'description' => 'Création d\'un espace marchand depuis le site.', 'default' => 'on'],
    ];

    /** @var array<string, string>|null */
    private ?array $states = null;

    /** @var list<int>|null */
    private ?array $testStores = null;

    /** @var array<int, array<string, FeatureOverride>> Exceptions en cours, par boutique */
    private array $overrides = [];

    public static function tier(string $key): string
    {
        return self::FEATURES[$key]['tier'] ?? self::BASE;
    }

    public function state(string $key): string
    {
        $this->states ??= PlatformSetting::group('feature');

        if (in_array($this->states[$key] ?? null, self::STATES, true)) {
            return $this->states[$key];
        }
        $feature = self::FEATURES[$key] ?? [];

        return (app()->environment('production') ? null : ($feature['default_preprod'] ?? null)) ?? $feature['default'] ?? 'on';
    }

    /**
     * Boutiques qui voient les fonctions en test.
     *
     * @return list<int>
     */
    public function testStores(): array
    {
        return $this->testStores ??= array_values(array_map('intval', json_decode((string) PlatformSetting::find('features.test_stores')?->value, true) ?: []));
    }

    /**
     * La boutique voit-elle la fonction ? (interrupteur général, puis exception de la boutique). Pour une fonction
     * d'offre, l'offre décide ensuite : voir allows().
     */
    public function enabled(string $key, ?Store $store = null): bool
    {
        $state = $this->state($key);
        if ($state === 'hidden') {
            return false;
        }
        if ($store !== null && ($override = $this->override($store, $key))) {
            return $override->state === FeatureOverride::ON;
        }

        return $state === 'on' || ($store !== null && in_array($store->id, $this->testStores(), true));
    }

    /** La boutique a-t-elle droit à la fonction ? (interrupteur, exception, puis offre) */
    public function allows(Store $store, string $key): bool
    {
        return $this->stateFor($store, $key)['on'];
    }

    /**
     * État d'une fonction pour une boutique et niveau qui l'a décidé.
     *
     * @return array{on: bool, source: string, until: ?string, reason: ?string}
     */
    public function stateFor(Store $store, string $key): array
    {
        $answer = fn (bool $on, string $source, ?FeatureOverride $o = null) => [
            'on' => $on, 'source' => $source, 'until' => $o?->until?->toDateString(), 'reason' => $o?->reason,
        ];
        $state = $this->state($key);
        if ($state === 'hidden') {
            return $answer(false, self::BY_SWITCH);
        }
        if ($override = $this->override($store, $key)) {
            return $answer($override->state === FeatureOverride::ON, $override->state === FeatureOverride::ON ? self::BY_OFFER : self::BY_CUT, $override);
        }
        if ($state === 'test' && ! in_array($store->id, $this->testStores(), true)) {
            return $answer(false, self::BY_TEST);
        }
        if (self::tier($key) === self::PLAN) {
            return $answer(app(PlanLimits::class)->plan($store)?->hasFeature($key) ?? false, self::BY_PLAN);
        }

        return $answer(true, $state === 'test' ? self::BY_TEST : self::BY_BASE);
    }

    /** Exception en cours de la console pour cette boutique et cette fonction */
    public function override(Store $store, string $key): ?FeatureOverride
    {
        $this->overrides[$store->id] ??= FeatureOverride::query()->where('store_id', $store->id)->current()->get()->keyBy('feature')->all();

        return $this->overrides[$store->id][$key] ?? null;
    }

    /** Après un changement d'exception : la prochaine lecture relit la base */
    public function forget(?Store $store = null): void
    {
        if ($store === null) {
            $this->overrides = [];
        } else {
            unset($this->overrides[$store->id]);
        }
    }

    public function ensure(string $key, ?Store $store): void
    {
        if (! $this->enabled($key, $store)) {
            throw new BusinessRuleException('Cette fonction n\'est pas encore disponible.');
        }
    }

    /**
     * Ce que voit une boutique : fonction => visible.
     *
     * @return array<string, bool>
     */
    public function forStore(?Store $store): array
    {
        return collect(self::FEATURES)->mapWithKeys(fn ($f, $key) => [$key => $this->enabled($key, $store)])->all();
    }

    public function set(string $key, string $state): void
    {
        if (! isset(self::FEATURES[$key]) || ! in_array($state, self::STATES, true)) {
            throw new BusinessRuleException('Fonction ou état inconnu.');
        }
        PlatformSetting::put("feature.{$key}", $state);
        $this->states = null;
    }

    /**
     * @param  list<int>  $ids
     */
    public function setTestStores(array $ids): void
    {
        $ids = Store::whereIn('id', $ids)->pluck('id')->map(fn ($id) => (int) $id)->values()->all();
        PlatformSetting::put('features.test_stores', json_encode($ids));
        $this->testStores = null;
    }
}
