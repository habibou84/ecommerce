<?php

namespace App\Services\WhatsApp;

use App\Enums\ConfirmationOutcome;
use App\Enums\OrderSource;
use App\Enums\OrderStatus;
use App\Enums\Permission;
use App\Jobs\SendWhatsAppMessage;
use App\Models\Cart;
use App\Models\Conversation;
use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderEvent;
use App\Models\OutboundMessage;
use App\Models\Shipment;
use App\Models\Store;
use App\Models\WhatsappAccount;
use App\Notifications\CourierAlert;
use App\Notifications\ShipmentAlert;
use App\Services\Accounts\TeamNotifier;
use App\Services\Live\LiveCheckout;
use App\Services\Orders\Expeditions;
use App\Services\Orders\MessageTexts;
use App\Services\Orders\OrderDesk;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Jibiat\Socle\Money;
use Jibiat\Socle\PhoneNumber;
use Throwable;

/**
 * Messages WhatsApp automatiques aux clients, envoyés depuis le numéro WhatsApp Business du marchand :
 * demande de confirmation (boutons Confirmer / Annuler), expédition, livraison, lien de paiement, panier abandonné.
 */
class CustomerMessenger
{
    /**
     * Événements, avec les variables du modèle Meta dans l'ordre ({{1}}, {{2}}…) et ses boutons.
     */
    public const EVENTS = [
        'order_confirmation' => ['label' => 'Demande de confirmation (boutons Confirmer / Annuler)', 'variables' => ['nom du client', 'n° de commande', 'montant'], 'buttons' => ['Confirmer', 'Annuler']],
        'courier_on_the_way' => ['label' => 'Livreur en route (quand votre livreur part livrer : nom, numéro, montant ; boutons J\'attends / Pas disponible)', 'variables' => ['nom du client', 'n° de commande', 'boutique', 'nom du livreur', 'téléphone du livreur', 'montant à payer'], 'buttons' => ['J\'attends', 'Pas disponible']],
        'order_shipped' => ['label' => 'Commande en route', 'variables' => ['nom du client', 'n° de commande', 'lien de suivi'], 'buttons' => []],
        'order_expedited' => ['label' => 'Colis expédié vers une autre ville (compagnie, ticket, frais)', 'variables' => ['nom du client', 'n° de commande', 'ville', 'compagnie et ticket', 'frais d\'expédition'], 'buttons' => []],
        'order_delivered' => ['label' => 'Commande livrée (remerciement)', 'variables' => ['nom du client', 'n° de commande'], 'buttons' => []],
        'review_request' => ['label' => 'Demande d\'avis (24 h après la livraison)', 'variables' => ['nom du client', 'boutique', 'lien de l\'avis'], 'buttons' => []],
        'payment_link' => ['label' => 'Lien de paiement', 'variables' => ['nom du client', 'n° de commande', 'montant', 'lien'], 'buttons' => []],
        'campaign' => ['label' => 'Relance des clients (nouveautés, offres)', 'variables' => ['nom du client', 'boutique', 'message', 'lien'], 'buttons' => [], 'manual' => true],
        'cart_recovery' => ['label' => 'Relance de panier abandonné', 'variables' => ['nom du client', 'boutique', 'lien du panier'], 'buttons' => []],
        'daily_tips' => ['label' => 'Conseils du soir (envoyés à l\'équipe après le rapport)', 'variables' => ['boutique', 'conseils'], 'buttons' => []],
        'daily_report' => ['label' => 'Rapport du jour (envoyé à l\'équipe)', 'variables' => ['boutique', 'date', 'commandes reçues', 'montant livré', 'à confirmer', 'à expédier'], 'buttons' => []],
    ];

    public function __construct(private readonly OrderDesk $orders, private readonly Inbox $inbox) {}

    public function account(int $storeId, string $event): ?WhatsappAccount
    {
        $account = WhatsappAccount::forStore($storeId)->first();

        return $account?->automates($event) && filled($account->templates[$event] ?? null) ? $account : null;
    }

    /**
     * Journal des commandes → messages (création à confirmer, expédition, livraison).
     */
    public function onOrderEvent(OrderEvent $event): void
    {
        $event->loadMissing('order.store');
        $order = $event->order;
        if ($order === null) {
            return;
        }

        if ($event->type === 'created' && $order->status === OrderStatus::PendingConfirmation) {
            // Commande du live passée sur WhatsApp (numéro officiel), récap de la boutique, modèles, panier du catalogue
            // suivi de la commune : le récapitulatif en image, avec « Je confirme », sert de demande de confirmation.
            // Pas de second message.
            if (! $this->liveRecapAsks($order) && ! $this->chatRecapAsks($order)) {
                $this->requestConfirmation($order, automatic: true);
            }

            return;
        }

        $kind = match (true) {
            $event->type === 'status_changed' && ($event->data['to'] ?? null) === OrderStatus::Shipped->value => 'order_shipped',
            $event->type === 'status_changed' && ($event->data['to'] ?? null) === OrderStatus::Completed->value => 'order_delivered',
            default => null,
        };
        // Expédition : le client est prévenu au dépôt à la gare (compagnie, ticket, frais), pas quand le livreur part
        if ($kind === 'order_shipped' && $order->isExpedition()) {
            $kind = null;
        }
        if ($kind) {
            $this->forOrder($order, $kind);
        }
        if ($kind === 'order_delivered') {
            $this->forOrder($order, 'review_request', delay: now()->addDay());
        }
    }

    public function forOrder(Order $order, string $event, array $extra = [], ?\DateTimeInterface $delay = null): ?OutboundMessage
    {
        $account = $this->account($order->store_id, $event);
        if ($account === null || blank($order->customer_phone)) {
            return null; // pas de WhatsApp, ou client anonyme au comptoir
        }

        $name = Str::before((string) ($order->customer_name ?: 'cher client'), ' ');
        $params = match ($event) {
            'order_confirmation' => [$name, $order->reference(), Money::format($order->total)],
            'order_shipped' => [$name, $order->reference(), $order->trackingUrl()],
            'order_delivered' => [$name, $order->reference()],
            'order_expedited' => [$name, $order->reference(), $order->expeditionCity?->name ?? 'votre ville',
                $order->expedition_company.($order->expedition_ticket ? ', ticket n° '.$order->expedition_ticket : ''), Expeditions::feeSentence($order)],
            'review_request' => [$name, $order->store->name, $order->store->url('/avis/'.$order->tracking_token)],
            'payment_link' => [$name, $order->reference(), Money::format($extra['amount']), $extra['url']],
        };
        $buttons = $event === 'order_confirmation' ? ["confirm:{$order->id}", "cancel:{$order->id}"] : [];

        return $this->queue($account, $order->customer_phone, $event, $params, $buttons, 'order', $order->id, $delay);
    }

    /**
     * Demande de confirmation par WhatsApp (boutons Confirmer / Annuler) : dans la conversation, gratuitement et sans
     * modèle, si le client a écrit à la boutique depuis moins de 24 h ; sinon par le modèle approuvé.
     * « automatic » : à la création de la commande, seulement si la boutique l'a activé dans ses réglages.
     */
    public function requestConfirmation(Order $order, bool $automatic = false): ?OutboundMessage
    {
        $channel = $this->confirmationChannel($order, $automatic);
        if ($channel === null) {
            return null;
        }
        $account = WhatsappAccount::forStore($order->store_id)->first();
        $buttons = ["confirm:{$order->id}", "cancel:{$order->id}"];

        if ($channel === 'template') {
            $name = Str::before((string) ($order->customer_name ?: 'cher client'), ' ');

            return $this->queue($account, $order->customer_phone, 'order_confirmation', [$name, $order->reference(), Money::format($order->total)], $buttons, 'order', $order->id);
        }

        $text = $this->confirmationText($order);
        $message = OutboundMessage::create([
            'store_id' => $account->store_id, 'channel' => 'whatsapp', 'to_phone' => $order->customer_phone, 'event' => 'order_confirmation',
            'body' => $text, 'related_type' => 'order', 'related_id' => $order->id, 'status' => 'queued',
        ]);
        SendWhatsAppMessage::dispatch($message->id, [], array_combine($buttons, self::EVENTS['order_confirmation']['buttons']), $text)->afterCommit();
        $this->inbox->logAutomatic($account->store_id, $order->customer_phone, '🤖 '.$text.' [Confirmer] [Annuler]');

        return $message;
    }

    /**
     * Commande du live dont la cliente écrit au numéro officiel : le live lui envoie son propre récapitulatif à confirmer.
     */
    private function liveRecapAsks(Order $order): bool
    {
        if ($order->source !== OrderSource::Live || blank($order->customer_phone)) {
            return false;
        }
        $conversation = Conversation::forStore($order->store_id)->where('channel', 'whatsapp')->where('contact', $order->customer_phone)->first();

        return $conversation !== null && $conversation->canReply() && $this->inbox->officialFor($conversation) !== null;
    }

    /**
     * Commande passée dans la conversation (récap de la boutique, modèles, panier du catalogue suivi de la commune) :
     * la conversation lui envoie elle-même son récapitulatif à confirmer.
     */
    private function chatRecapAsks(Order $order): bool
    {
        return match ($order->credit_channel) {
            'recap', 'models' => true,
            'catalog' => (bool) Store::whereKey($order->store_id)->value('whatsapp_cart_flow'),
            default => false,
        };
    }

    /**
     * Comment demander la confirmation de cette commande : « conversation » (gratuit), « template », ou null (impossible).
     */
    public function confirmationChannel(Order $order, bool $automatic = false): ?string
    {
        $account = WhatsappAccount::forStore($order->store_id)->first();
        if ($account === null || $account->status !== 'active' || blank($order->customer_phone) || $order->status !== OrderStatus::PendingConfirmation) {
            return null;
        }
        if ($automatic && ! $account->automates('order_confirmation')) {
            return null;
        }
        // Une seule demande automatique par commande
        if ($automatic && OutboundMessage::where('related_type', 'order')->where('related_id', $order->id)->where('event', 'order_confirmation')->exists()) {
            return null;
        }

        $conversation = Conversation::forStore($order->store_id)->where('channel', 'whatsapp')->where('contact', $order->customer_phone)->first();
        if ($conversation?->canReply()) {
            return 'conversation';
        }

        if (blank($account->templates['order_confirmation'] ?? null)) {
            return null;
        }
        // Modèle payant envoyé tout seul : seulement vers un mobile du pays, et pas plus de 60 par heure et par boutique
        // (des commandes avec des numéros inventés ne vident pas le compte WhatsApp du marchand ni sa réputation)
        if ($automatic) {
            if (! PhoneNumber::isLocalMobile($order->customer_phone)) {
                return null;
            }
            $key = 'auto-confirmation:'.$order->store_id;
            if (RateLimiter::tooManyAttempts($key, self::AUTO_TEMPLATES_PER_HOUR)) {
                return null;
            }
            RateLimiter::hit($key, 3600);
        }

        return 'template';
    }

    public const AUTO_TEMPLATES_PER_HOUR = 60;

    /**
     * Colis déposé à la gare : dans la conversation (gratuit, sans modèle) si le client a écrit depuis moins de 24 h,
     * sinon par le modèle une fois approuvé par Meta ; null s'il faut prévenir le client à la main.
     */
    public function expedited(Order $order): ?OutboundMessage
    {
        $account = WhatsappAccount::forStore($order->store_id)->first();
        if ($account === null || $account->status !== 'active' || blank($order->customer_phone) || ! ($account->automations['order_expedited'] ?? true)) {
            return null;
        }

        $conversation = Conversation::forStore($order->store_id)->where('channel', 'whatsapp')->where('contact', $order->customer_phone)->first();
        if ($conversation?->canReply()) {
            $text = Expeditions::message($order);
            $message = OutboundMessage::create([
                'store_id' => $account->store_id, 'channel' => 'whatsapp', 'to_phone' => $order->customer_phone, 'event' => 'order_expedited',
                'body' => $text, 'related_type' => 'order', 'related_id' => $order->id, 'status' => 'queued',
            ]);
            SendWhatsAppMessage::dispatch($message->id, [], [], $text)->afterCommit();
            $this->inbox->logAutomatic($account->store_id, $order->customer_phone, '🤖 '.$text);

            return $message;
        }

        return ($account->template_status['order_expedited'] ?? null) === 'APPROVED' ? $this->forOrder($order, 'order_expedited') : null;
    }

    /**
     * Commande confiée à une entreprise de livraison : le jour qu'elle a fixé (heure limite, jours de passage) est dit au
     * client, dans sa conversation (gratuit, sans modèle), s'il a écrit depuis moins de 24 h. null sinon.
     */
    public function deliveryDay(Shipment $shipment): ?OutboundMessage
    {
        $order = $shipment->order;
        // Jibiat laisse la date vide pour une livraison le jour même (journée encore ouverte)
        $day = $shipment->scheduled_date ?? ($shipment->connection?->isApi() ? today() : null);
        if ($order === null || $day === null) {
            return null;
        }
        $when = match (true) {
            $day->isToday() => 'aujourd\'hui',
            $day->isTomorrow() => 'demain ('.$day->locale('fr')->translatedFormat('l j F').')',
            default => 'le '.$day->locale('fr')->translatedFormat('l j F'),
        };
        $name = Str::before((string) ($order->customer_name ?: ''), ' ');
        $text = trim('Bonjour '.$name).', votre commande '.$order->reference().' est partie chez '.($shipment->connection?->name ?? 'notre entreprise de livraison')
            .' : livraison prévue '.$when.'. Vous serez appelé avant le passage du livreur.';

        return $this->inConversation($order, 'order_delivery_day', $text);
    }

    /**
     * Stock manquant à l'envoi : le client sait que sa commande est bien prise et qu'elle partira un peu plus tard.
     */
    public function stockDelay(Order $order): ?OutboundMessage
    {
        $name = Str::before((string) ($order->customer_name ?: ''), ' ');
        $text = trim('Bonjour '.$name).', votre commande '.$order->reference().' est bien prise. Un article arrive dans notre stock : '
            .'elle partira en livraison dès qu\'il est là, nous vous prévenons.';

        return $this->inConversation($order, 'order_stock_delay', $text);
    }

    /**
     * Message dans la conversation du client, seulement s'il a écrit depuis moins de 24 h (sans modèle Meta).
     */
    private function inConversation(Order $order, string $event, string $text): ?OutboundMessage
    {
        $account = WhatsappAccount::forStore($order->store_id)->first();
        if ($account === null || $account->status !== 'active' || blank($order->customer_phone)) {
            return null;
        }
        $conversation = Conversation::forStore($order->store_id)->where('channel', 'whatsapp')->where('contact', $order->customer_phone)->first();
        if (! $conversation?->canReply()) {
            return null;
        }

        $message = OutboundMessage::create([
            'store_id' => $account->store_id, 'channel' => 'whatsapp', 'to_phone' => $order->customer_phone, 'event' => $event,
            'body' => $text, 'related_type' => 'order', 'related_id' => $order->id, 'status' => 'queued',
        ]);
        SendWhatsAppMessage::dispatch($message->id, [], [], $text)->afterCommit();
        $this->inbox->logAutomatic($account->store_id, $order->customer_phone, '🤖 '.$text);

        return $message;
    }

    private function confirmationText(Order $order): string
    {
        $texts = app(MessageTexts::class);
        $text = $texts->render($order, 'whatsapp_confirmation');
        // Texte personnalisé par la boutique sans {acompte} : l'acompte est quand même annoncé
        $due = MessageTexts::depositDue($order);
        if ($due > 0 && ! str_contains($texts->text($order->store ?? Store::findOrFail($order->store_id), 'whatsapp_confirmation'), '{acompte}')) {
            $text .= "\n\n💳 Acompte à payer pour valider la commande : ".Money::format($due);
        }

        return $text;
    }

    public function forCart(Cart $cart): ?OutboundMessage
    {
        $account = $this->account($cart->store_id, 'cart_recovery');
        if ($account === null || ! $cart->phone) {
            return null;
        }
        $cart->loadMissing('store');

        return $this->queue($account, $cart->phone, 'cart_recovery', [
            // Prénom seulement en lettres : un « nom » saisi ne peut pas glisser un lien dans le message de la boutique
            Str::limit(Str::before(trim(preg_replace("/[^\\p{L}' -]/u", '', (string) $cart->name)) ?: 'cher client', ' '), 30, ''), $cart->store->name, $cart->store->url('/panier/reprendre/'.$cart->token),
        ], [], 'cart', $cart->id);
    }

    /**
     * Message à un membre de l'équipe (rapport quotidien), depuis le WhatsApp de la boutique.
     *
     * @param  list<string>  $params
     */
    /**
     * Message d'une relance (campagne) à un client, étalé dans le temps par $delay.
     *
     * @param  list<string>  $params
     */
    public function forCampaign(WhatsappAccount $account, string $phone, array $params, int $campaignId, ?\DateTimeInterface $delay = null): OutboundMessage
    {
        return $this->queue($account, $phone, 'campaign', $params, [], 'campaign', $campaignId, $delay);
    }

    public function forTeam(Store $store, string $phone, string $event, array $params, string $type, int $id): ?OutboundMessage
    {
        $account = $this->account($store->id, $event);

        return $account && $phone !== '' ? $this->queue($account, $phone, $event, $params, [], $type, $id) : null;
    }

    private function queue(WhatsappAccount $account, string $phone, string $event, array $params, array $buttons, string $type, int $id, ?\DateTimeInterface $delay = null): OutboundMessage
    {
        // Mode sans carte : pas de modèle payant tenté (il serait refusé) ; le marchand l'envoie depuis son WhatsApp
        if ($account->skipsTemplates()) {
            return OutboundMessage::create([
                'store_id' => $account->store_id, 'channel' => 'whatsapp', 'to_phone' => $phone, 'event' => $event,
                'body' => ($account->templates[$event] ?? $event).' · '.implode(' · ', $params),
                'related_type' => $type, 'related_id' => $id, 'status' => 'manual',
                'error' => 'Sans carte chez Meta : à envoyer depuis votre WhatsApp',
            ]);
        }
        $message = OutboundMessage::create([
            'store_id' => $account->store_id,
            'channel' => 'whatsapp',
            'to_phone' => $phone,
            'event' => $event,
            'body' => $account->templates[$event].' · '.implode(' · ', $params),
            'related_type' => $type,
            'related_id' => $id,
            'status' => 'queued',
        ]);
        SendWhatsAppMessage::dispatch($message->id, $params, $buttons)->afterCommit()->delay($delay);
        if ($type !== 'report') {
            $this->inbox->logAutomatic($account->store_id, $phone, '🤖 '.Str::before(self::EVENTS[$event]['label'], ' (').' · '.implode(' · ', $params));
        }

        return $message;
    }

    /**
     * Notification de Meta : réponses aux boutons (confirmation de commande), statuts des messages, et messages envoyés
     * depuis l'application WhatsApp Business du téléphone (échos, numéro en coexistence).
     *
     * @param  array<string, mixed>  $payload
     */
    public function handleInbound(WhatsappAccount $account, array $payload): void
    {
        foreach ($payload['entry'] ?? [] as $entry) {
            foreach ($entry['changes'] ?? [] as $change) {
                $value = $change['value'] ?? [];

                foreach ($value['statuses'] ?? [] as $status) {
                    // Refus de paiement annoncé après coup par Meta (#131042) : avertissement « ajoutez une carte »
                    if (($status['status'] ?? null) === 'failed' && (int) ($status['errors'][0]['code'] ?? 0) === 131042) {
                        $account->forceFill(['payment_missing_at' => now()])->save();
                    }
                    $this->inbox->updateStatus($account->store_id, (string) ($status['id'] ?? ''), (string) ($status['status'] ?? ''), ($status['status'] ?? null) === 'failed' ? mb_substr((string) ($status['errors'][0]['title'] ?? 'Échec'), 0, 250) : null);
                    $column = ['sent' => 'sent_at', 'delivered' => 'delivered_at', 'read' => 'read_at'][$status['status'] ?? ''] ?? null;
                    OutboundMessage::forStore($account->store_id)->where('provider_message_id', $status['id'] ?? '')->update(array_filter([
                        'status' => $status['status'] ?? null,
                        $column => $column ? now() : null,
                        'error' => ($status['status'] ?? null) === 'failed' ? mb_substr((string) ($status['errors'][0]['title'] ?? 'Échec'), 0, 250) : null,
                    ]));
                }

                // Messages envoyés depuis l'application WhatsApp Business du téléphone (numéro en coexistence)
                foreach ($value['message_echoes'] ?? [] as $echo) {
                    $this->inbox->fromBusinessApp($account, $echo);
                }

                foreach ($value['messages'] ?? [] as $message) {
                    $this->inbox->receive($account, $message, $value['contacts'] ?? []);
                    $this->optOut($account, $message);
                    $reply = $message['button']['payload'] ?? $message['interactive']['button_reply']['id'] ?? null;
                    if (is_string($reply) && preg_match('/^(confirm|cancel):(\d+)$/', $reply, $m)) {
                        $this->answer($account, (int) $m[2], $m[1], (string) ($message['from'] ?? ''));
                    }
                    if (is_string($reply) && preg_match('/^eta_(ok|ko):(\d+)$/', $reply, $m)) {
                        $this->etaReply($account, (int) $m[2], $m[1], (string) ($message['from'] ?? ''));
                    }
                }
            }
        }
    }

    /**
     * Votre livreur part livrer : le client est prévenu (nom et numéro du livreur, montant à payer) et peut répondre
     * « J'attends » ou « Pas disponible ». Gratuit dans la conversation si le client a écrit depuis moins de 24 h,
     * sinon par le modèle approuvé ; rien si la boutique ne l'a pas activé.
     */
    public function courierOnTheWay(Shipment $shipment): ?OutboundMessage
    {
        $shipment->loadMissing('order.store', 'courier');
        $order = $shipment->order;
        $account = WhatsappAccount::forStore($shipment->store_id)->first();
        if ($account === null || ! $account->automates('courier_on_the_way') || blank($order->customer_phone) || $shipment->courier === null) {
            return null;
        }
        $phone = $order->shipping_phone ?: $order->customer_phone;
        $buttons = ["eta_ok:{$shipment->id}", "eta_ko:{$shipment->id}"];
        $conversation = Conversation::forStore($shipment->store_id)->where('channel', 'whatsapp')->where('contact', $phone)->first();

        if ($conversation?->canReply()) {
            $text = app(MessageTexts::class)->render($order, 'courier_on_the_way');
            $message = OutboundMessage::create([
                'store_id' => $account->store_id, 'channel' => 'whatsapp', 'to_phone' => $phone, 'event' => 'courier_on_the_way',
                'body' => $text, 'related_type' => 'shipment', 'related_id' => $shipment->id, 'status' => 'queued',
            ]);
            SendWhatsAppMessage::dispatch($message->id, [], array_combine($buttons, self::EVENTS['courier_on_the_way']['buttons']), $text)->afterCommit();
            $this->inbox->logAutomatic($account->store_id, $phone, '🤖 '.$text.' [J\'attends] [Pas disponible]');
        } elseif (filled($account->templates['courier_on_the_way'] ?? null)) {
            $message = $this->queue($account, $phone, 'courier_on_the_way', [
                Str::before((string) ($order->customer_name ?: 'cher client'), ' '), $order->reference(), $order->store->name,
                $shipment->courier->name, PhoneNumber::display($shipment->courier->phone), $order->amountDue() > 0 ? Money::format($order->amountDue()) : 'déjà payé',
            ], $buttons, 'shipment', $shipment->id);
        } else {
            return null;
        }
        $shipment->forceFill(['customer_notified_at' => now(), 'customer_response' => null, 'customer_response_at' => null])->save();

        return $message;
    }

    /**
     * Le client répond au message du livreur en route : noté sur la livraison ; « Pas disponible » prévient le
     * livreur et l'équipe tout de suite.
     */
    private function etaReply(WhatsappAccount $account, int $shipmentId, string $choice, string $from): void
    {
        $shipment = Shipment::forStore($account->store_id)->with('order', 'courier.user')->find($shipmentId);
        $order = $shipment?->order;
        if ($shipment === null || $order === null || ltrim((string) ($order->shipping_phone ?: $order->customer_phone), '+') !== ltrim($from, '+')
            || ! in_array($shipment->status->value, ['in_transit', 'out_for_delivery', 'rescheduled', 'failed'], true)) {
            return;
        }
        $response = $choice === 'ok' ? 'available' : 'unavailable';
        $shipment->forceFill(['customer_response' => $response, 'customer_response_at' => now()])->save();
        $this->orders->log($order, 'customer_eta_reply', ['response' => $response, 'shipment' => $shipment->reference()], null, 'customer');

        if ($response === 'unavailable') {
            $shipment->courier?->user?->notify(new CourierAlert($shipment, 'Client pas disponible', 'Appelez-le avant de vous déplacer.'));
            app(TeamNotifier::class)->notify($order->store ?? $shipment->store, Permission::OrdersView->value,
                new ShipmentAlert($shipment, 'Client pas disponible pour la livraison', 'Il a répondu au message « livreur en route ».'));
        }
    }

    /**
     * « STOP » (ou « arrêt ») : le client ne reçoit plus de relances de la boutique.
     *
     * @param  array<string, mixed>  $message
     */
    private function optOut(WhatsappAccount $account, array $message): void
    {
        $text = mb_strtolower(trim((string) ($message['text']['body'] ?? $message['button']['text'] ?? '')));
        if (! in_array($text, ['stop', 'arret', 'arrêt', 'arreter', 'arrêter', 'stop pub'], true)) {
            return;
        }
        Customer::forStore($account->store_id)->where('phone', '+'.ltrim((string) ($message['from'] ?? ''), '+'))
            ->update(['accepts_marketing' => false, 'marketing_opt_out_at' => now()]);
    }

    /**
     * « Confirmer » alors que l'acompte (ou l'expédition payée d'avance) n'est pas payé : le client reçoit une réponse,
     * avec le montant et comment payer, au lieu de rien. Une seule fois par quart d'heure (boutons touchés plusieurs fois).
     */
    private function askUpfront(Order $order): void
    {
        $due = $order->upfrontDue();
        if ($due <= 0 || ! Cache::add('upfront-reply:'.$order->id, true, now()->addMinutes(15))) {
            return;
        }
        $conversation = Conversation::forStore($order->store_id)->where('channel', 'whatsapp')->where('contact', $order->customer_phone)->first();
        if ($conversation === null || ! $conversation->canReply()) {
            return;
        }
        $what = $order->isExpedition() && $order->expedition_prepay ? 'dès réception du paiement de '.Money::format($due).' (avant l\'envoi)' : 'dès réception de l\'acompte de '.Money::format($due);
        try {
            $this->inbox->replyAutomatically($conversation, "Merci ! 🙏 Votre commande n° {$order->reference()} sera confirmée {$what}.\n".app(LiveCheckout::class)->howToPay($order));
            $this->orders->log($order, 'upfront_requested', ['amount' => $due, 'via' => 'whatsapp_confirm'], null, 'customer');
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * Le client a répondu par un bouton : la commande est confirmée ou annulée (si elle attend encore).
     */
    private function answer(WhatsappAccount $account, int $orderId, string $choice, string $from): void
    {
        $order = Order::forStore($account->store_id)->find($orderId);
        // Seul le client de la commande peut répondre pour elle
        if ($order === null || ltrim((string) $order->customer_phone, '+') !== ltrim($from, '+') || $order->status !== OrderStatus::PendingConfirmation) {
            return;
        }
        // Paiement exigé avant (boutique en paiement en ligne obligatoire, acompte) : « Confirmer » ne remplace pas
        // le paiement ; la commande est confirmée quand il arrive
        $mustPay = $order->upfrontDue() > 0
            || ($order->source?->value === 'online_store' && $order->store?->online_payment === 'required' && $order->amountDue() > 0);
        if ($choice === 'confirm' && $mustPay) {
            $this->askUpfront($order);

            return;
        }

        try {
            $this->orders->recordConfirmation($order, $choice === 'confirm' ? ConfirmationOutcome::Confirmed : ConfirmationOutcome::Refused,
                'whatsapp', $choice === 'confirm' ? 'Confirmée par le client sur WhatsApp' : 'Annulée par le client sur WhatsApp', null, null);
        } catch (Throwable $e) {
            report($e);
        }
    }
}
