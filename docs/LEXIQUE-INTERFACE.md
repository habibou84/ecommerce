# Lexique et règles d'écriture de l'interface

Ces règles valent pour tous les textes de Jibiat Marchand : écrans, boutons, messages, notifications.
Les suivre évite qu'une même chose porte plusieurs noms d'un écran à l'autre.

## Le ton

- **On vouvoie le marchand, son équipe et les livreurs.** « Choisissez vos articles », « Votre solde ».
- **On tutoie les clientes seulement dans ce qui leur est adressé directement** : l'écran affiché pendant
  le live (`LiveDisplay`, `LiveShowStage`, `LiveOverlay`), les textes de publicité proposés (`BoostWizard`),
  les phrases suggérées au marchand pour son live (« Merci à toi ! », champ `say` du copilote).
- Phrases courtes, à la voix active. Un bouton dit ce qu'il fait : « Confirmer », « Faire livrer ».
- Pas de « (s) » : on accorde (`commande{{ n > 1 ? 's' : '' }}`) ou on écrit « Aucun… ».

## Les mots retenus

| On écrit | On n'écrit plus | Où |
| --- | --- | --- |
| Argent chez les livreurs | Argent des livreurs, Argent à récupérer chez les livreurs | Menu Caisse, accueil |
| Argent chez les entreprises | À recevoir des entreprises | Menu Caisse |
| Ma caisse | Vue d'ensemble (caisse) | Menu Caisse |
| Toutes mes boutiques | Vue d'ensemble (plusieurs boutiques) | Menu, titre des pages « mes-boutiques » |
| Ma boutique | Informations de l'espace marchand, Informations | Réglages |
| Nouvelle commande | Commande (bouton +) | Accueil, liste des commandes |
| Coller un message | Coller WhatsApp | Accueil (le message peut venir de Facebook ou Instagram) |
| Toutes les dates | Tout (période) | Liste des commandes, pour ne pas confondre avec l'onglet « Toutes » |
| Préparer un live | Faire un live | Menu Live, accueil (le live se prépare ici et se fait sur TikTok ou Facebook) |
| Boost Facebook | 🚀 Boost Facebook | Menu : pas d'émoji dans le menu |

## Icônes

- Les icônes viennent de `ColorIcon` (en couleur) ou `Icon` (trait). Pas d'émoji comme icône : ils changent
  d'un téléphone à l'autre et les lecteurs d'écran les lisent (« cercle rouge »). Un émoji gardé pour
  décorer un texte est entouré d'un `<span aria-hidden="true">`.
- Les icônes en couleur (`colorIcons.js`) illustrent une rubrique ; elles ne disent jamais un état.

## Charte des couleurs

Toutes les couleurs sont déclarées dans `resources/css/app.css` (`@theme`). Pas de couleur écrite en dur
(`#…`, `bg-[#…]`) dans la gestion : on utilise les classes ci-dessous. Seul l'écran diffusé pendant le live
(LiveDisplay, LiveShowStage, LiveOverlay) a sa propre palette.

Règle 60 / 30 / 10 : les fonds sont sable ou blancs (60 %), l'encre porte les textes, les liens et ce qui est actif
(30 %), le vert de la marque signe l'écran sans le remplir (10 %). Quand tout est vert, plus rien ne ressort.

| Rôle | Classes | Pour |
| --- | --- | --- |
| Sable | `slate-50` (fond d'écran), `slate-100` à `300` (survols, bordures), `white` (cartes) | Fonds et bordures |
| Encre | `slate-900` (texte, liens, actif), `slate-400` à `800` (textes secondaires), `field` (bord des champs) | Textes, titres, chiffres, liens (`link-ink`), filtre actif (`chip-on`), bandeaux et cartes vedettes (`bg-brand-grad`) |
| Marque | `emerald-700` (bouton principal, logo), `emerald-800` (survol) | Un bouton principal par écran, le trait de l'élément actif (`nav-on`, `tab-on`, onglet souligné), le champ en cours de saisie |
| Live | `live`, `live-soft` | En petit seulement : onglet Live, son icône, point « en direct ». Les cartes du live sont en `bg-brand-grad` |
| Attention | `ocre-*`, ocre doré (`amber` et `orange` reprennent l'ocre) | À confirmer, non payée, à faire livrer, stock bas, échec à décider |
| Danger | `red-*` | Retard, perte, refus, erreur, suppression |
| En cours | `sky-*` | Confirmée, en préparation, course demandée |
| Mouvement | `violet-*` | En route, en livraison |
| Réussite | `emerald-*` | Livrée, payée, active |
| Neutre (fini) | `slate-*` | Annulée, brouillon, archivée, colis revenu |
| Externes | `whatsapp`, `facebook` | Uniquement leurs propres boutons |

- Badge d'état : fond doux + texte foncé de la même teinte (`bg-ocre-50 text-ocre-800`, `bg-sky-100 text-sky-800`…).
- Texte blanc seulement sur `emerald-700` ou plus foncé, `slate-900`, `ocre-700`, `red-600`, `whatsapp`, `facebook`, `bg-brand-grad`.
- Le vert ne sert pas à dire « cliquable » ni à décorer. Un lien dans un texte est en `link-ink` (encre, souligné d'un
  trait vert). Un chiffre ou un titre est en encre. Une pastille d'icône ou un encadré d'aide est en `slate-100`.
  Un compteur (non lus, à traiter) est en `ocre-700` ou en `slate-800`, jamais en vert.
- Filtre, pastille ou segment actif : `chip-on` (encre pleine). Onglet souligné actif : `border-emerald-700 text-slate-900`.
  Entrée de menu active : `nav-on`. Onglet actif de la barre du bas : `tab-on`.
- `bg-brand-grad` est un aplat d'encre (plus de dégradé vert) ; le vert y revient en détail (`text-emerald-200`, bouton).
- Couleurs des statuts : `lib/orders.js` (`STATUS_TONES`, `PAYMENT_TONES`) et `lib/shipping.js` (`SHIPMENT_TONES`).
- Deux choix côte à côte (ex. « Préparer un live » / « Commandes WhatsApp ») ont la même forme : le choix retenu
  prend `border-emerald-700 bg-emerald-50` et une coche.
- Étoiles de notation et badge premium : `yellow` (« or »).

## Polices et tailles de texte

Deux polices, déclarées dans `resources/css/app.css` : **Inter** pour le texte, **Plus Jakarta Sans** pour les
titres (`h1`, `h2`, `h3`, `font-display`) et les gros chiffres (`text-2xl` et plus).

Six tailles seulement, chacune avec un rôle. Pas de taille écrite à la main (`text-[15px]`) : le test
`tests/Feature/InterfaceTypographyTest.php` les refuse.

| Rôle | Taille | Classe | Pour |
| --- | --- | --- | --- |
| Mention | 13 px | `text-xs` | Dates, aides, badges, surtitres en capitales |
| Texte | 14 px | `text-sm` | Listes, tableaux, boutons, menus |
| Texte à lire | 16 px | `text-base` | Texte sur téléphone, champs de saisie, messages, explications |
| Titre de carte | 18 px | `text-lg` | Nom d'un client, d'un produit, titre d'une carte ou d'une section |
| Titre d'écran | 24 px | `text-2xl` | Un seul par écran, en haut ; chiffres des tuiles de statistiques |
| Gros chiffre | 30 px | `text-3xl` | Montant ou total à lire d'un coup d'œil |

- Hors échelle : les icônes et émojis (`text-xl`, `text-4xl`… restent permis pour eux seuls), l'écran diffusé
  pendant le live (LiveDisplay, LiveShowStage, LiveOverlay) et les écrans vus de loin, dont la taille suit l'écran
  (`text-[9vh]`, `text-[38vmin]`), la boutique en ligne, les PDF et les e-mails.
- `text-pastille` (11 px) : uniquement pour le chiffre d'une pastille posée sur une icône, faute de place.

## Explications

Dès la première phrase, on doit comprendre de quoi il s'agit. Une explication suit toujours le même ordre :

1. **Phrase clé** : `explain` (16 px, gras, noir). Ce que c'est ou ce qui va se passer, 60 caractères au plus.
2. **Détail** : `explain-detail` (14 px, gris foncé). Une ou deux lignes, 100 caractères au plus.
3. **Le reste** (étapes, cas particuliers, conditions) : replié dans `ExplainMore` (« En savoir plus »).

- Un choix à sélectionner : un titre court qui suffit pour choisir, puis une ligne `explain-detail` sur la conséquence.
- Sous une carte qui a déjà un titre, une seule ligne `explain-detail` suffit souvent.
- Jamais d'explication en `text-xs` ni en gris clair (`slate-400`, `slate-500`) : `text-xs` reste aux dates, badges et surtitres.
- La conséquence d'abord, le comment ensuite : « Les clients peuvent encore commander. » puis « Par les codes… ».
- Les aides sous un champ (`Field hint`) sont en `explain-detail`.
- Le test `tests/Feature/InterfaceExplanationsTest.php` refuse une explication en `text-xs` gris clair de 60 caractères
  ou plus, et un paragraphe de plus de 140 caractères hors de sa phrase clé (`<b class="block">`) : le reste va dans
  `ExplainMore`. Les écrans diffusés pendant le live ne sont pas concernés.
