# Jibiat Marchand (e-commerce) — consignes pour Claude

Jibiat Marchand est l'application des e-commerçants (boutiques, commandes, stock, expéditions). Elle confie les
livraisons aux entreprises **Jibiat** (`habibou84/deliverynew`) par leur API publique `/api/public/v1` et reçoit leurs
webhooks signés. Le code commun est dans `habibou84/socle`.

## Langue
Toujours répondre en français. Textes de l'interface, messages, commits et PR en français.

## Branches et déploiement
- `main` = préproduction, `production` = production. Le déploiement est automatique à la fusion (migrations comprises).
- On ouvre une PR seulement à la demande (« ouvre la PR et fusionne », « mets en production »).
- Mise en production : PR `main` → `production`. Signaler les PR d'autres sessions qui partent avec.
- Ne pas faire travailler deux sessions sur le même écran ou le même service en même temps
  (ex. le formulaire de commande) : finir et fusionner l'une avant l'autre.

## Tests et style
```bash
php artisan test     # PostgreSQL : base jibiat_marchand_test, utilisateur jibiat / secret (comme la CI)
vendor/bin/pint      # style (la CI lance pint --test)
npm run build        # build front-end
```
Si PostgreSQL ou Redis sont arrêtés : `service postgresql start; service redis-server start`.

## Livraison par Jibiat
- Pilote : `app/Services/Shipping/Drivers/DeliveryAppDriver.php` ; lecture d'une course :
  `RemoteShipment::fromDeliveryApp` ; statuts : `ShipmentStatus::fromDeliveryApp` ; webhooks : `CarrierEvents` ;
  actions sur la course (modifier, décider, retour, note) : `ShipmentDesk`.
- Point de départ d'un colis : `Departures` (adresse de ramassage et son quartier, `stock_locations.place_id`). Les
  tarifs d'une entreprise de Jibiat se lisent chez elle (`CarrierTariffs`, avant comme après la connexion) : on ne les
  saisit pas ici. Une entreprise qui ne ramasse pas au point de départ ne peut pas être choisie (`pickup_covered`).
- Course créée chez l'entreprise sans passer par la boutique : reprise en commande (canal `carrier`) et livraison par
  `OutsideCourses` (webhook ou synchronisation). Reprises : les courses créées depuis le début de la reprise et celles
  encore en cours ; pas les anciennes courses terminées (elles fausseraient l'argent à recevoir).
- Contrat avec Jibiat dans `habibou84/socle` (`contract/v1`) : `tests/Feature/Shipping/ShippingTest.php` simule Jibiat
  avec `Contract::example()` et vérifie que chaque statut, course et webhook du contrat est compris. Utiliser ces
  exemples plutôt que des réponses écrites à la main.
- Un nouveau champ ou statut de Jibiat doit d'abord être compris ici (un statut inconnu ne doit rien casser).
- Un changement de socle se fait dans son dépôt, puis `composer update habibou84/socle` ici et dans Jibiat.
- Une fonctionnalité qui touche les deux applications : socle d'abord, puis Jibiat, puis Jibiat Marchand.

## Téléphone des paiements (application Passerelle)
- Validation automatique des abonnements payés par lien Wave : `docs/PASSERELLE-WAVE.md`, `PaymentPhone`,
  `WaveNotifications`, webhook `/webhooks/wave-notifications`. L'application Android est celle de Jibiat
  (`habibou84/deliverynew`, `mobile/passerelle-wave`) : un changement du protocole (signature des envois, `set_pin`,
  `decide`, `alarms`) se fait dans les deux serveurs.

## Formules et commandes Pro
- Un seul compteur, `ProOrders` (table `pro_orders`) : live, WhatsApp (récap, catalogue, chatbot) et boost prennent une
  commande Pro ; saisie à la main et boutique en ligne jamais. Nombre par offre : `plans.limits.pro_orders`, puis packs
  (`stores.order_credits`). À zéro, live, commandes WhatsApp et chatbot s'arrêtent (`ProOrders::open`).
- Une nouvelle façon de vendre comptée passe `credit_channel` à `OrderDesk::create` ; rien d'autre à décompter.
- `PlanSeeder` ne fait que créer les offres manquantes : changer une offre existante se fait dans la console ou par migration.

## Fonctions et console
- Une fonction qu'on veut pouvoir allumer, éteindre, offrir ou couper entre au catalogue `Features::FEATURES`
  (`app/Services/Platform/Features.php`) : ouverte à toutes, selon l'offre (`tier` plan) ou sur autorisation (`tier` grant).
- Le registre tranche dans cet ordre : interrupteur général (masquée, test, active), exception de la console pour la
  boutique (`feature_overrides` : offerte ou coupée, motif, date de fin), puis l'offre (`plans.features`,
  `plans.features_off`). `enabled()` dit si la boutique voit la fonction, `allows()` si elle y a droit,
  `stateFor()` pourquoi.
- Pas de nouvel interrupteur par boutique sur `stores` : passer par une exception (fiche boutique › Fonctions).
- Ce qui attend une action de l'équipe s'ajoute à `ConsoleTodoController` (Console › À traiter).
