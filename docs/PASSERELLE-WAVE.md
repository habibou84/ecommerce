# Téléphone des paiements (application Passerelle)

Validation automatique des abonnements payés par le **lien marchand Wave** (console › Paiements, moyen « Lien marchand
Wave »). Sans téléphone relié, rien ne change : le validateur confirme chaque paiement à la main.

## Principe
Un téléphone Android dédié reçoit les paiements sur Wave Business. L'application **Passerelle** (la même que celle de
Jibiat, `habibou84/deliverynew`, dossier `mobile/passerelle-wave`) lit la notification « Paiement reçu: Nom (numéro) a
payé 12 500F le… » et l'envoie à `https://api.<domaine>/webhooks/wave-notifications`. La facture en attente du même
numéro et du même montant, créée avant le paiement et depuis moins de 48 heures, est validée seule
(`App\Services\Billing\WaveNotifications`). Dans le doute (aucune facture, deux boutiques ou deux achats différents),
rien n'est validé : le paiement reste dans « Paiements Wave à valider ».

Les **recharges du solde** (packs de commandes, illimité 30 jours) suivent le même moyen que les abonnements
(console › Paiements) : avec le lien marchand Wave, elles se valident de la même façon (validateur ou téléphone).

Le téléphone de Jibiat Marchand est un **autre téléphone** que celui de Jibiat, avec un autre compte Wave Business.

## Mise en route
1. Console › Paiements › « Validation automatique » : télécharger l'application depuis le téléphone des paiements
   (adresse réglée par `BILLING_GATEWAY_APP_URL`, par défaut celle de Jibiat).
2. Dans l'application : autoriser l'accès aux notifications, la batterie, la sonnerie.
3. Console : taper son mot de passe, « Relier le téléphone », copier le code de liaison (montré une seule fois) et le
   coller dans l'application, puis « Essayer ».
4. Dans l'application, étape « Code de validation » : choisir le code demandé avant chaque réponse donnée sur le téléphone.

## Protections (`App\Services\Billing\PaymentPhone`)
- **Code de liaison** : 48 caractères, gardé haché (`platform_settings`, clés `gateway.*`), remplacé à chaque liaison.
- **Clé du téléphone** : créée dans Android Keystore, elle signe chaque envoi (heure et contenu, en-têtes
  `X-Passerelle-Time`, `X-Passerelle-Key`, `X-Passerelle-Signature`). La première clé reçue avec le code est retenue ;
  ensuite seul ce téléphone est écouté. Un envoi sans signature est toujours refusé.
- **Code de validation** : choisi sur le téléphone (`set_pin`), gardé haché, demandé pour « Reçu » et « Non reçu »
  (`decide`). Cinq codes faux : 15 minutes de blocage ; la console répond toujours.
- L'application ne lit que la vraie application Wave et est signée par une clé privée (voir le README de l'application).
- Aucun argent ne sort par ce circuit : le pire cas est un abonnement activé sans paiement, visible en comparant les
  notifications reçues (console) au relevé Wave.

## Surveillance et relances
`billing:watch-phone` (chaque minute) :
- téléphone muet depuis 10 minutes, débranché sous 20 % de batterie ou accès aux notifications retiré : e-mail au
  validateur (SMS sinon), rappel toutes les heures, message au retour ;
- facture déclarée payée (« J'ai payé ») et pas encore décidée : relance du validateur 5, 15, 30 et 60 minutes après.
  Pendant ce temps le téléphone sonne (réponse au signe de vie, `alarms`).

## Tests
`tests/Feature/Billing/PaymentPhoneTest.php`.
