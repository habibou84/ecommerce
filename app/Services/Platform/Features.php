<?php

namespace App\Services\Platform;

use App\Exceptions\BusinessRuleException;
use App\Models\FeatureOverride;
use App\Models\Plan;
use App\Models\PlatformSetting;
use App\Models\Store;
use App\Models\User;
use App\Notifications\FeatureOfferEnding;
use App\Services\Billing\BillingSettings;
use App\Services\Billing\PlanLimits;
use App\Services\Billing\ProOrders;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Throwable;

/**
 * Registre des fonctions : dit si une boutique a une fonction, et pourquoi. Le premier niveau qui tranche gagne :
 * l'interrupteur général de la console (masquée : invisible, le serveur refuse ; test : seulement les boutiques à qui
 * elle est offerte ; active), l'exception de la console pour la boutique (offerte ou coupée), puis l'offre de la
 * boutique (fonction d'offre comprise, ou fonction ouverte à toutes que l'offre retire). Une fonction « sur autorisation » reste fermée tant qu'elle n'est pas offerte
 * à la boutique. Masquer ne supprime rien : les connexions des boutiques sont mises en pause.
 */
class Features
{
    public const STATES = ['hidden', 'test', 'on'];

    /** Fonction ouverte à toutes les boutiques dès qu'elle est active */
    public const BASE = 'base';

    /** Fonction comprise ou non selon l'offre de la boutique (plans.features) */
    public const PLAN = 'plan';

    /** Sur autorisation : fermée, sauf pour les boutiques à qui la console l'offre */
    public const GRANT = 'grant';

    public const BY_SWITCH = 'switch';

    public const BY_TEST = 'test';

    public const BY_OFFER = 'offered';

    public const BY_CUT = 'cut';

    public const BY_PLAN = 'plan';

    public const BY_BASE = 'base';

    public const BY_GRANT = 'grant';

    /** L'équipe de la console est prévenue ce nombre de jours avant la fin d'une fonction offerte */
    public const REMIND_DAYS = 3;

    /** @var array<string, array{group: string, label: string, description: string, default: string, tier?: string, per_store?: bool}> */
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
        'whatsapp_qr' => ['group' => 'WhatsApp', 'label' => 'WhatsApp par QR code', 'description' => 'Relier le WhatsApp de la boutique comme WhatsApp Web, pour les boutiques autorisées une à une (fiche de la boutique › Fonctions).', 'default' => 'on', 'tier' => self::GRANT],
        'whatsapp_codes' => ['group' => 'WhatsApp', 'label' => 'Commandes avec codes sans live', 'description' => 'Les clients envoient le code d\'un article (A1, A2…) sur WhatsApp, sans live (WhatsApp › Assistant des ventes). Des commandes déjà ouvertes continuent jusqu\'à leur fermeture.', 'default' => 'hidden'],
        'reply_bot' => ['group' => 'WhatsApp', 'label' => 'Vente automatique (bot)', 'description' => 'Bot de vente sans IA (WhatsApp › Assistant des ventes › Vente automatique) : accueil, nos modèles, prix d\'un article avec sa photo, livraison, suivi de commande, avec des boutons ; « Commander » prend la commande.', 'default' => 'hidden', 'default_preprod' => 'on'],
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
        'signup' => ['group' => 'Plateforme', 'label' => 'Inscription de nouvelles boutiques', 'description' => 'Création d\'un espace marchand depuis le site.', 'default' => 'on', 'per_store' => false],
    ];

    /** @var array<string, string>|null */
    private ?array $states = null;

    /** @var array<int, array<string, FeatureOverride>> Exceptions en cours, par boutique */
    private array $overrides = [];

    /** Une offre au moins retire-t-elle une fonction ouverte à toutes ? (sinon l'offre des boutiques n'est pas lue) */
    private ?bool $someRemoved = null;

    /** @var array<int, ?Plan> Offre en cours, par boutique */
    private array $plans = [];

    /** Peut-on l'offrir ou la couper boutique par boutique ? (non pour un réglage de toute la plateforme) */
    public static function perStore(string $key): bool
    {
        return isset(self::FEATURES[$key]) && (self::FEATURES[$key]['per_store'] ?? true);
    }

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
     * La boutique voit-elle la fonction ? (interrupteur général, puis exception de la boutique). En test : seulement
     * les boutiques à qui elle est offerte. Pour une fonction d'offre ou sur autorisation, allows() dit ensuite si la
     * boutique y a droit.
     */
    public function enabled(string $key, ?Store $store = null): bool
    {
        $state = $this->state($key);
        if ($state === 'hidden') {
            return false;
        }
        $override = $store !== null ? $this->override($store, $key) : null;
        // Sur autorisation : l'écran reste visible et dit à la boutique qu'elle n'est pas autorisée
        if (self::tier($key) === self::GRANT) {
            return $state === 'on' || $override?->state === FeatureOverride::ON;
        }

        if ($override !== null) {
            return $override->state === FeatureOverride::ON;
        }

        return $state === 'on' && ! ($store !== null && $this->removedByPlan($store, $key));
    }

    /** Fonction ouverte à toutes que l'offre de la boutique ne comprend pas (console › Offres) */
    private function removedByPlan(Store $store, string $key): bool
    {
        if (self::tier($key) !== self::BASE) {
            return false;
        }
        $this->someRemoved ??= Plan::query()->get(['id', 'features_off'])->contains(fn (Plan $p) => ! empty($p->features_off));
        if (! $this->someRemoved) {
            return false;
        }
        if (! array_key_exists($store->id, $this->plans)) {
            $this->plans[$store->id] = app(PlanLimits::class)->plan($store);
        }

        if (! ($this->plans[$store->id]?->removes($key) ?? false)) {
            return false;
        }

        // Commandes ou actions IA déjà achetées : utilisables jusqu'au bout, même en formule gratuite
        return $key === 'ai' ? (int) $store->ai_credits <= 0
            : ! (in_array($key, ProOrders::TOOLS, true) && app(ProOrders::class)->bought($store));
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
        if ($state === 'test') {
            return $answer(false, self::BY_TEST);
        }
        if (self::tier($key) === self::GRANT) {
            return $answer(false, self::BY_GRANT);
        }
        if (self::tier($key) === self::PLAN) {
            return $answer(app(PlanLimits::class)->plan($store)?->hasFeature($key) ?? false, self::BY_PLAN);
        }

        return $this->removedByPlan($store, $key) ? $answer(false, self::BY_PLAN) : $answer(true, self::BY_BASE);
    }

    /** Exception en cours de la console pour cette boutique et cette fonction */
    public function override(Store $store, string $key): ?FeatureOverride
    {
        $this->overrides[$store->id] ??= FeatureOverride::query()->where('store_id', $store->id)->current()->get()->keyBy('feature')->all();

        return $this->overrides[$store->id][$key] ?? null;
    }

    /**
     * Décision de la console pour une boutique : offrir (on), couper (off) ou revenir à la règle générale (null).
     * L'exception en cours est terminée et gardée pour l'historique.
     */
    public function decide(Store $store, string $key, ?string $state, ?string $reason = null, ?CarbonInterface $until = null, ?User $admin = null): ?FeatureOverride
    {
        if (! self::perStore($key) || ! in_array($state, [FeatureOverride::ON, FeatureOverride::OFF, null], true)) {
            throw new BusinessRuleException('Fonction ou décision inconnue.');
        }
        // Sur autorisation : fermée d'office, « couper » revient à retirer l'autorisation
        if ($state === FeatureOverride::OFF && self::tier($key) === self::GRANT) {
            $state = null;
        }
        FeatureOverride::query()->where('store_id', $store->id)->where('feature', $key)->whereNull('ended_at')->update(['ended_at' => now()]);
        $override = $state === null ? null : FeatureOverride::create([
            'store_id' => $store->id, 'feature' => $key, 'state' => $state, 'reason' => $reason, 'until' => $until?->toDateString(), 'admin_id' => $admin?->id,
        ]);
        $this->forget($store);
        app(FeatureEffects::class)->changed($store, $key, $this->allows($store, $key));

        return $override;
    }

    /** Termine les exceptions arrivées à leur date de fin : la boutique revient à la règle générale */
    public function expireDue(): int
    {
        $due = FeatureOverride::query()->with('store')->whereNull('ended_at')->whereNotNull('until')->where('until', '<', now()->toDateString())->get();
        FeatureOverride::whereKey($due->modelKeys())->update(['ended_at' => now()]);
        $this->forget();
        foreach ($due as $override) {
            if ($override->store !== null) {
                app(FeatureEffects::class)->changed($override->store, $override->feature, $this->allows($override->store, $override->feature));
            }
        }

        return $due->count();
    }

    /** Prévient l'équipe de la console des fonctions offertes qui se terminent bientôt (une fois par offre) */
    public function remindEnding(): int
    {
        $ending = FeatureOverride::query()->with('store:id,name')->current()->where('state', FeatureOverride::ON)->whereNotNull('until')
            ->where('until', '<=', now()->addDays(self::REMIND_DAYS)->toDateString())->whereNull('reminded_at')->orderBy('until')->get();
        if ($ending->isEmpty()) {
            return 0;
        }
        $lines = $ending->map(fn (FeatureOverride $o) => (self::FEATURES[$o->feature]['label'] ?? $o->feature).' · '.($o->store?->name ?? 'boutique supprimée').' · jusqu\'au '.$o->until->format('d/m/Y'))->all();
        $admins = User::where('is_super_admin', true)->where('status', 'active')->get();
        try {
            Notification::send($admins, new FeatureOfferEnding($lines));
        } catch (Throwable $e) {
            Log::warning('Notification « fonction offerte bientôt terminée » non envoyée', ['error' => $e->getMessage()]);
        }
        $mailer = app(BillingSettings::class)->mailer();
        $emails = $admins->pluck('email')->filter()->values();
        if ($mailer !== null && $emails->isNotEmpty()) {
            try {
                Notification::route('mail', $emails->all())->notifyNow(new FeatureOfferEnding($lines, true, $mailer['mailer'], $mailer['from']));
            } catch (Throwable $e) {
                Log::warning('E-mail « fonction offerte bientôt terminée » non envoyé', ['error' => $e->getMessage()]);
            }
        }
        FeatureOverride::whereKey($ending->modelKeys())->update(['reminded_at' => now()]);

        return $ending->count();
    }

    /**
     * Fonctions offertes par la console à cette boutique (écran Abonnement du marchand).
     *
     * @return list<array{label: string, until: ?string}>
     */
    public function offeredTo(Store $store): array
    {
        $this->override($store, '');

        return collect($this->overrides[$store->id])->filter(fn (FeatureOverride $o, string $key) => $o->state === FeatureOverride::ON && isset(self::FEATURES[$key]) && $this->state($key) !== 'hidden')
            ->map(fn (FeatureOverride $o, string $key) => ['label' => self::FEATURES[$key]['label'], 'until' => $o->until?->toDateString()])->values()->all();
    }

    /** Après un changement d'exception : la prochaine lecture relit la base */
    public function forget(?Store $store = null): void
    {
        if ($store === null) {
            $this->overrides = $this->plans = [];
            $this->someRemoved = null;
        } else {
            unset($this->overrides[$store->id], $this->plans[$store->id]);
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
}
