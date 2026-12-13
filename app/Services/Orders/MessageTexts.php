<?php

namespace App\Services\Orders;

use App\Exceptions\BusinessRuleException;
use App\Models\Customer;
use App\Models\Order;
use App\Models\Shipment;
use App\Models\Store;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Jibiat\Socle\Money;
use Jibiat\Socle\PhoneNumber;

/**
 * Textes des messages au client, modifiables par le marchand, avec des mots entre accolades remplacés par les
 * informations de la commande ({prenom}, {total}…). Une ligne dont un mot remplacé est vide (ex. {reste} quand
 * tout est payé) disparaît. Les modèles WhatsApp de Meta, eux, ne se modifient pas ici : Meta doit les approuver.
 */
class MessageTexts
{
    public const MESSAGES = [
        'confirm_request' => [
            'label' => 'Demande de confirmation (depuis votre WhatsApp)',
            'text' => "Bonjour {prenom}, merci pour votre commande {commande} chez {boutique} :\n{articles}\n\nTotal : {total} ({adresse}).\n💳 Acompte à payer pour valider la commande : {acompte}\n\nPouvez-vous nous confirmer la commande et votre disponibilité ? Répondez « OUI » pour confirmer.",
        ],
        'whatsapp_confirmation' => [
            'label' => 'Demande de confirmation automatique (boutons Confirmer / Annuler, dans la conversation)',
            'text' => "Bonjour {prenom}, merci pour votre commande {commande} chez {boutique} :\n{articles}\n\nTotal : {total} ({adresse}).\n💳 Acompte à payer pour valider la commande : {acompte}\n\nConfirmez-vous la commande ?",
        ],
        'courier_on_the_way' => [
            'label' => 'Livreur en route (au départ du livreur ; boutons J\'attends / Pas disponible)',
            'text' => "Bonjour {prenom}, votre commande {commande} de {boutique} arrive ! 🛵\nVotre livreur {livreur} est en route, joignable au {tel_livreur}.\nMontant à payer : {reste}\nMerci de rester joignable.",
        ],
        'confirmed' => [
            'label' => 'Commande confirmée',
            'text' => "Bonjour {prenom}, votre commande {commande} est confirmée ✅\nTotal : {total}\nReste à payer : {reste}\nSuivez-la ici : {suivi}",
        ],
        'payment_reminder' => [
            'label' => 'Rappel de paiement',
            'text' => 'Bonjour {prenom}, pour la commande {commande}, le reste à payer est de {reste}. Merci !',
        ],
        'shipped' => [
            'label' => 'Commande en route',
            'text' => "Bonjour {prenom}, votre commande {commande} est en route 🚚\nMontant à payer à la livraison : {reste}\nSuivi : {suivi}",
        ],
        'new_date' => [
            'label' => 'Nouvelle date de livraison (après une livraison ratée)',
            'text' => "Bonjour {prenom}, nous n'avons pas pu vous livrer votre commande {commande} de {boutique}.\nNouvelle livraison prévue {date_livraison}.\nMontant à payer : {reste}\nMerci de rester joignable 🙏",
        ],
        'thanks' => [
            'label' => 'Remerciement',
            'text' => 'Bonjour {prenom}, merci pour votre achat chez {boutique} ! Nous espérons que vous êtes satisfait(e). À bientôt 🙏',
        ],
        'relaunch' => [
            'label' => 'Relance d\'un client (bouton Relancer de l\'onglet Clients)',
            'text' => 'Bonjour {prenom}, ça fait un moment ! 😊 Il y a du nouveau chez {boutique}, venez voir : {lien_boutique}',
        ],
        'review_request' => [
            'label' => 'Demande d\'avis',
            'text' => "Bonjour {prenom}, merci d'avoir commandé chez {boutique} ! Votre avis sur les articles reçus nous aide beaucoup ⭐\n{lien_avis}",
        ],
    ];

    public const PLACEHOLDERS = [
        'prenom' => 'prénom du client',
        'boutique' => 'nom de la boutique',
        'commande' => 'numéro de commande',
        'articles' => 'liste des articles',
        'total' => 'total',
        'reste' => 'reste à payer (ligne retirée si tout est payé)',
        'acompte' => 'acompte encore à payer (ligne retirée sans acompte)',
        'adresse' => 'livraison ou retrait',
        'suivi' => 'lien de suivi',
        'lien_avis' => 'lien pour donner son avis',
        'lien_boutique' => 'lien de la boutique en ligne',
        'livreur' => 'prénom du livreur',
        'tel_livreur' => 'téléphone du livreur',
        'date_livraison' => 'jour de livraison (« demain », « le lundi 23 novembre »)',
    ];

    /**
     * Acompte encore à payer avant que la commande parte (pas pour une expédition payée d'avance : tout est dû).
     */
    public static function depositDue(Order $order): int
    {
        return $order->isExpedition() && $order->expedition_prepay ? 0 : $order->depositDue();
    }

    public function text(Store $store, string $key): string
    {
        return ($store->message_texts[$key] ?? null) ?: self::MESSAGES[$key]['text'];
    }

    public function render(Order $order, string $key, ?string $text = null): string
    {
        $order->loadMissing(['items', 'store']);
        $text ??= $this->text($order->store, $key);
        // Le livreur n'est cherché que si le message le nomme (une requête de moins par commande dans les listes)
        $values = $this->values($order, str_contains($text, '{livreur}') || str_contains($text, '{tel_livreur}'));
        $lines = [];
        foreach (explode("\n", $text) as $line) {
            preg_match_all('/\{(\w+)\}/', $line, $m);
            $used = array_intersect($m[1], array_keys($values));
            if ($used !== [] && collect($used)->contains(fn ($p) => $values[$p] === '')) {
                continue;
            }
            $lines[] = strtr($line, collect($values)->mapWithKeys(fn ($v, $k) => ['{'.$k.'}' => $v])->all());
        }

        return trim(preg_replace("/\n{3,}/", "\n\n", implode("\n", $lines)));
    }

    /**
     * Message à un client sans commande en cours (relance) : seuls {prenom}, {boutique} et {lien_boutique} ont un sens.
     */
    public function renderForCustomer(Store $store, Customer $customer, string $key): string
    {
        $order = (new Order)->forceFill(['store_id' => $store->id, 'customer_name' => $customer->name, 'number' => 0, 'tracking_token' => 'relance',
            'delivery_method' => 'delivery', 'subtotal' => 0, 'shipping_fee' => 0, 'total' => 0, 'amount_paid' => 0, 'amount_refunded' => 0]);
        $order->setRelation('store', $store);
        $order->setRelation('items', collect());

        return $this->render($order, $key);
    }

    /**
     * @param  array<string, ?string>  $texts  texte par message ; vide = texte d'origine
     */
    public function save(Store $store, array $texts): void
    {
        $saved = $store->message_texts ?? [];
        foreach ($texts as $key => $text) {
            if (! isset(self::MESSAGES[$key])) {
                continue;
            }
            $text = trim((string) $text);
            if ($text === '' || $text === self::MESSAGES[$key]['text']) {
                unset($saved[$key]);

                continue;
            }
            preg_match_all('/\{(\w+)\}/', $text, $m);
            if ($unknown = array_diff($m[1], array_keys(self::PLACEHOLDERS))) {
                throw new BusinessRuleException('Mot inconnu dans « '.self::MESSAGES[$key]['label'].' » : {'.implode('}, {', $unknown).'}.', "texts.{$key}");
            }
            $saved[$key] = Str::limit($text, 1500, '');
        }
        $store->forceFill(['message_texts' => $saved ?: null])->save();
    }

    /**
     * @return array<string, string>
     */
    private function values(Order $order, bool $withCourier = true): array
    {
        // Livreur de la livraison en cours (message « livreur en route »)
        $courier = $withCourier && $order->exists ? Shipment::forStore($order->store_id)->where('order_id', $order->id)->whereNotNull('courier_id')
            ->whereNotIn('status', ['cancelled', 'rejected'])->latest('id')->first()?->courier : null;

        return [
            'prenom' => $order->customer_name ? (string) strtok($order->customer_name, ' ') : 'cher client',
            'boutique' => $order->store->name,
            'commande' => $order->reference(),
            'articles' => $order->items->map(fn ($i) => "• {$i->quantity} × {$i->label()}")->implode("\n"),
            'total' => Money::format($order->total),
            'reste' => $order->amountDue() > 0 ? Money::format($order->amountDue()) : '',
            'acompte' => self::depositDue($order) > 0 ? Money::format(self::depositDue($order)) : '',
            'adresse' => $order->delivery_method === 'pickup' ? 'à retirer en boutique' : 'à livrer à '.trim(($order->shipping_place_label ?? '').' '.($order->shipping_address ?? '')),
            'suivi' => $order->trackingUrl(),
            'lien_avis' => $order->store->url('/avis/'.$order->tracking_token),
            'lien_boutique' => $order->store->url(),
            'livreur' => $courier ? (string) strtok($courier->name, ' ') : '',
            'tel_livreur' => $courier?->phone ? PhoneNumber::display($courier->phone) : '',
            'date_livraison' => self::dayWords($order->scheduled_date),
        ];
    }

    /** « aujourd'hui », « demain », « le lundi 23 novembre » */
    public static function dayWords(?\DateTimeInterface $date): string
    {
        if ($date === null) {
            return '';
        }
        $day = Carbon::parse($date)->startOfDay();

        return match (true) {
            $day->isToday() => 'aujourd\'hui',
            $day->isTomorrow() => 'demain',
            default => 'le '.$day->locale('fr')->translatedFormat('l j F'),
        };
    }
}
