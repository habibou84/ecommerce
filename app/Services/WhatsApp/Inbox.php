<?php

namespace App\Services\WhatsApp;

use App\Enums\Permission;
use App\Exceptions\BusinessRuleException;
use App\Models\Boost;
use App\Models\Conversation;
use App\Models\ConversationMessage;
use App\Models\Customer;
use App\Models\SocialAccount;
use App\Models\Store;
use App\Models\User;
use App\Models\WhatsappAccount;
use App\Models\WhatsappLink;
use App\Notifications\CustomerMessage;
use App\Services\Accounts\TeamNotifier;
use App\Services\Live\LiveSales;
use App\Services\Messaging\AutoReplier;
use App\Services\Messaging\ReplyBot;
use App\Services\Social\MetaSocial;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Jibiat\Socle\PhoneNumber;
use RuntimeException;

/**
 * Boîte « Messages » : les messages des clients reçus sur le WhatsApp de la boutique sont rangés par conversation,
 * l'équipe y répond (dans les 24 h permises par Meta, sans limite par le WhatsApp relié par QR code) et crée la commande
 * depuis la conversation.
 */
class Inbox
{
    public function __construct(private readonly WhatsAppCloud $cloud, private readonly TeamNotifier $team, private readonly MetaSocial $social, private readonly WhatsAppBridge $bridge) {}

    /**
     * Message Messenger (page Facebook) ou Instagram reçu d'un client : même boîte que WhatsApp, un fil par client.
     *
     * @param  array<string, mixed>  $event  évènement « messaging » de Meta
     */
    public function receiveSocial(SocialAccount $account, array $event): ?ConversationMessage
    {
        $message = $event['message'] ?? null;
        $from = (string) ($event['sender']['id'] ?? '');
        if (! is_array($message) || ! empty($message['is_echo']) || $from === '' || $from === $account->external_id) {
            return null;
        }
        $providerId = $message['mid'] ?? null;
        if ($providerId && ConversationMessage::forStore($account->store_id)->where('provider_message_id', $providerId)->exists()) {
            return null;
        }
        $attachment = $message['attachments'][0]['type'] ?? null;
        $body = trim((string) ($message['text'] ?? '')) ?: match ($attachment) {
            'image' => '📷 Photo', 'video' => '🎬 Vidéo', 'audio' => '🎤 Message vocal', 'file' => '📄 Document',
            null => null, default => 'Message non affichable ici : ouvrez '.SocialAccount::NETWORKS[$account->network].' pour le voir.',
        };
        if ($body === null) {
            return null;
        }
        $channel = $account->network === 'facebook' ? 'messenger' : 'instagram';
        $sentAt = isset($event['timestamp']) ? Carbon::createFromTimestampMs((int) $event['timestamp']) : now();
        $known = Conversation::forStore($account->store_id)->where('channel', $channel)->where('contact', $from)->value('contact_name');
        $name = $known ?? $this->social->profileName($account, $from);

        [$created, $conversation, $alert] = DB::transaction(function () use ($account, $channel, $from, $name, $body, $providerId, $sentAt, $attachment) {
            $conversation = Conversation::forStore($account->store_id)->lockForUpdate()->firstOrNew(['channel' => $channel, 'contact' => $from]);
            $alert = $conversation->unread_count === 0 || $conversation->last_inbound_at === null || $conversation->last_inbound_at->lt($sentAt->copy()->subMinutes(10));
            $conversation->fill([
                'store_id' => $account->store_id,
                'contact_name' => $name ? Str::limit($name, 117) : $conversation->contact_name,
                'last_preview' => Str::limit($body, 197),
                'last_message_at' => $sentAt,
                'last_inbound_at' => $sentAt,
                'unread_count' => $conversation->unread_count + 1,
            ])->save();

            $created = $conversation->messages()->create([
                'store_id' => $account->store_id, 'direction' => 'in', 'type' => $attachment ? (in_array($attachment, ['image', 'video', 'audio'], true) ? $attachment : 'other') : 'text',
                'body' => $body, 'provider_message_id' => $providerId, 'status' => 'received', 'sent_at' => $sentAt,
            ]);

            return [$created, $conversation, $alert];
        });

        if ($alert && $account->store) {
            $this->team->notify($account->store, Permission::OrdersConfirm->value, new CustomerMessage($conversation, $body));
        }

        return $created;
    }

    /**
     * Message reçu d'un client (notification de Meta). Une notification rejouée n'est enregistrée qu'une fois.
     *
     * @param  array<string, mixed>  $message
     * @param  list<array<string, mixed>>  $contacts
     */
    public function receive(WhatsappAccount $account, array $message, array $contacts = []): ?ConversationMessage
    {
        $from = (string) ($message['from'] ?? '');
        if (self::isPlatform($from)) {
            return null;
        }
        if (($message['type'] ?? null) === 'order' && $from !== '') {
            $items = collect($message['order']['product_items'] ?? [])->map(fn ($i) => [
                'ref' => $i['product_retailer_id'] ?? null, 'quantity' => $i['quantity'] ?? 0, 'price' => $i['item_price'] ?? null,
            ])->all();
            $name = collect($contacts)->firstWhere('wa_id', $from)['profile']['name'] ?? null;

            return $this->receiveOrder($account->store_id, '+'.ltrim($from, '+'), $name, $items, null, $message['order']['text'] ?? null,
                $message['id'] ?? null, isset($message['timestamp']) ? Carbon::createFromTimestamp((int) $message['timestamp']) : now(), false);
        }
        $body = self::readable($message);
        if ($from === '' || $body === null) {
            return null;
        }
        $providerId = $message['id'] ?? null;
        if ($providerId && ConversationMessage::forStore($account->store_id)->where('provider_message_id', $providerId)->exists()) {
            return null;
        }

        $name = collect($contacts)->firstWhere('wa_id', $from)['profile']['name'] ?? null;
        $sentAt = isset($message['timestamp']) ? Carbon::createFromTimestamp((int) $message['timestamp']) : now();
        $type = in_array($message['type'] ?? '', ['text', 'image', 'audio', 'video', 'document', 'location', 'sticker', 'button', 'interactive'], true) ? $message['type'] : 'other';

        // Bouton ou ligne de liste touchés : leur identifiant (ex. « live:place:12 ») accompagne le libellé
        $payload = $message['interactive']['button_reply']['id'] ?? $message['interactive']['list_reply']['id'] ?? $message['button']['payload'] ?? null;
        // Client arrivé par une pub « Envoyer un message » : la pub (celle d'un boost) dit de quel article il parle
        $adId = ($message['referral']['source_type'] ?? null) === 'ad' && filled($message['referral']['source_id'] ?? null) ? (string) $message['referral']['source_id'] : null;

        return $this->land($account->store_id, '+'.ltrim($from, '+'), $name, $type, $body, $providerId, $sentAt, false,
            $type === 'image' ? ($message['image']['id'] ?? null) : null, is_string($payload) ? $payload : null, $adId);
    }

    /**
     * Numéro de Jibiat Marchand (support, inscription et connexion par WhatsApp) : ses messages au propriétaire
     * (liens et codes de connexion) ne passent jamais par la boîte Messages, que toute l'équipe peut lire, et
     * l'équipe ne peut pas lui écrire au nom du propriétaire.
     */
    public static function isPlatform(?string $phone): bool
    {
        $phone = PhoneNumber::normalize((string) $phone);
        if ($phone === '') {
            return false;
        }
        $platform = array_filter([PhoneNumber::normalize((string) config('platform.support_whatsapp')), app(PlatformWhatsApp::class)->phone()]);

        return in_array($phone, $platform, true);
    }

    /**
     * Message d'un client reçu par le WhatsApp relié par QR code (service whatsapp-bridge).
     *
     * @param  array{id: string, from: string, name?: ?string, kind?: ?string, text?: ?string, lat?: mixed, lng?: mixed, at?: mixed, items?: mixed, total?: mixed, ad?: ?string}  $event
     */
    public function receiveLinked(WhatsappLink $link, array $event): ?ConversationMessage
    {
        if (self::isPlatform((string) ($event['from'] ?? ''))) {
            return null;
        }
        $kind = (string) ($event['kind'] ?? 'text');
        $text = isset($event['text']) ? trim((string) $event['text']) : null;
        if ($kind === 'order') {
            $from = '+'.ltrim((string) ($event['from'] ?? ''), '+');

            return $from === '+' ? null : $this->receiveOrder($link->store_id, $from, $event['name'] ?? null, is_array($event['items'] ?? null) ? $event['items'] : [],
                is_numeric($event['total'] ?? null) ? (int) $event['total'] : null, $text, (string) ($event['id'] ?? '') ?: null,
                isset($event['at']) ? Carbon::createFromTimestamp((int) $event['at']) : now(), true);
        }
        $caption = fn (string $label) => trim($label.($text ? ' : '.$text : ''));
        $body = match ($kind) {
            'text' => $text,
            'image' => $caption('📷 Photo'),
            'video' => $caption('🎬 Vidéo'),
            'audio' => '🎤 Message vocal',
            'sticker' => 'Autocollant',
            'document' => $caption('📄 Document'),
            'location' => self::location(['latitude' => $event['lat'] ?? null, 'longitude' => $event['lng'] ?? null, 'name' => $text]),
            default => 'Message non affichable ici : ouvrez WhatsApp pour le voir.',
        };
        $from = '+'.ltrim((string) ($event['from'] ?? ''), '+');
        $id = (string) ($event['id'] ?? '');
        if ($body === null || $body === '' || $from === '+' || $id === '' || ConversationMessage::forStore($link->store_id)->where('provider_message_id', $id)->exists()) {
            return null;
        }
        $sentAt = isset($event['at']) ? Carbon::createFromTimestamp((int) $event['at']) : now();
        $type = in_array($kind, ['text', 'image', 'audio', 'video', 'document', 'location', 'sticker'], true) ? $kind : 'other';

        return $this->land($link->store_id, $from, $event['name'] ?? null, $type, $body, $id, $sentAt, true,
            adId: is_string($event['ad'] ?? null) && $event['ad'] !== '' ? $event['ad'] : null);
    }

    /**
     * Message écrit depuis le téléphone de la boutique (WhatsApp relié) : il apparaît aussi dans le fil, s'il existe.
     */
    public function fromPhone(WhatsappLink $link, string $to, string $text, string $id): ?ConversationMessage
    {
        return $this->fromMerchantPhone($link->store_id, $to, trim($text), $id, null);
    }

    /**
     * Message envoyé depuis l'application WhatsApp Business du téléphone, sur le numéro officiel resté dans
     * l'application (coexistence) : Meta le renvoie en « écho ». Il apparaît dans le fil comme une réponse de l'équipe
     * (les assistants se taisent) ; « récap » et « confirmé » y sont compris.
     *
     * @param  array<string, mixed>  $echo
     */
    public function fromBusinessApp(WhatsappAccount $account, array $echo): ?ConversationMessage
    {
        $body = self::readable($echo);

        return $body === null ? null : $this->fromMerchantPhone($account->store_id, (string) ($echo['to'] ?? ''), trim($body), (string) ($echo['id'] ?? ''),
            isset($echo['timestamp']) ? Carbon::createFromTimestamp((int) $echo['timestamp']) : null, ($echo['type'] ?? 'text') === 'text');
    }

    private function fromMerchantPhone(int $storeId, string $to, string $text, string $id, ?Carbon $sentAt, bool $isText = true): ?ConversationMessage
    {
        if ($text === '' || $id === '' || ltrim($to, '+') === '' || self::isPlatform($to) || ConversationMessage::forStore($storeId)->where('provider_message_id', $id)->exists()) {
            return null;
        }
        $conversation = Conversation::forStore($storeId)->where('channel', 'whatsapp')->where('contact', '+'.ltrim($to, '+'))->first();
        if ($conversation === null) {
            return null;
        }
        $message = $this->record($conversation, 'text', $text, 'sent', $id, null, $sentAt);
        // « récap » : la commande reconstituée part au client ; « confirmé » : la commande est confirmée
        if ($isText) {
            rescue(fn () => app(RecapOrders::class)->fromMerchant($conversation, $text));
        }

        return $message;
    }

    /**
     * Panier du catalogue WhatsApp : commande « à confirmer » créée tout de suite et reliée à la conversation, où le
     * panier apparaît en clair. Une notification rejouée ne crée pas une deuxième commande.
     *
     * @param  list<array<string, mixed>>  $items
     */
    private function receiveOrder(int $storeId, string $phone, ?string $name, array $items, ?int $total, ?string $text, ?string $providerId, Carbon $sentAt, bool $viaLink): ?ConversationMessage
    {
        $store = Store::find($storeId);
        if ($store === null || ($providerId && ConversationMessage::forStore($storeId)->where('provider_message_id', $providerId)->exists())) {
            return null;
        }
        ['order' => $order, 'body' => $body] = app(CatalogOrders::class)->place($store, $phone, $name, $items, $total, $text, trustedPrices: ! $viaLink);
        $message = $this->land($storeId, $phone, $name, 'order', $body, $providerId, $sentAt, $viaLink);
        if ($order !== null) {
            $message->conversation->forceFill(['order_id' => $order->id])->save();
            // Assistant des ventes : commune demandée, puis récapitulatif avec « Je confirme »
            if ($store->whatsapp_cart_flow) {
                rescue(fn () => app(RecapOrders::class)->follow($message->conversation, $order));
            }
        }

        return $message;
    }

    /**
     * @param  ?string  $mediaId  photo reçue par le WhatsApp officiel (identifiant de média de Meta, lu à la demande)
     */
    private function land(int $storeId, string $phone, ?string $name, string $type, string $body, ?string $providerId, Carbon $sentAt, bool $viaLink, ?string $mediaId = null, ?string $payload = null, ?string $adId = null): ConversationMessage
    {
        $received = DB::transaction(function () use ($storeId, $phone, $name, $type, $body, $providerId, $sentAt, $viaLink, $mediaId, $adId) {
            // Pub du boost par laquelle le client arrive : gardée pour lui rattacher sa commande
            $boostId = $adId === null ? null : Boost::forStore($storeId)->where('ad_id', $adId)->value('id');
            $conversation = Conversation::forStore($storeId)->lockForUpdate()->firstOrNew(['channel' => 'whatsapp', 'contact' => $phone]);
            // Alerte à l'équipe pour un nouveau fil de discussion, pas à chaque message d'une conversation en cours
            $alert = $conversation->unread_count === 0 || $conversation->last_inbound_at === null || $conversation->last_inbound_at->lt($sentAt->copy()->subMinutes(10));
            $conversation->fill([
                'store_id' => $storeId,
                'contact_name' => $name ? Str::limit($name, 117) : $conversation->contact_name,
                'customer_id' => $conversation->customer_id ?? Customer::forStore($storeId)->where('phone', $phone)->value('id'),
                'last_preview' => Str::limit($body, 197),
                'last_message_at' => $sentAt,
                'last_inbound_at' => $sentAt,
                'unread_count' => $conversation->unread_count + 1,
            ] + ($boostId === null ? [] : ['boost_id' => $boostId, 'boost_at' => $sentAt]))->forceFill(['via_link' => $viaLink])->save();

            $created = $conversation->messages()->create([
                'store_id' => $storeId,
                'direction' => 'in',
                'type' => $type,
                'body' => $body,
                'provider_message_id' => $providerId,
                'media_id' => $mediaId,
                'status' => 'received',
                'sent_at' => $sentAt,
            ]);

            return [$created, $conversation, $alert];
        });

        [$created, $conversation, $alert] = $received;
        $store = $alert ? Store::find($storeId) : null;
        if ($store) {
            $this->team->notify($store, Permission::OrdersConfirm->value, new CustomerMessage($conversation, $body));
        }
        // Vente en live, récap, modèles, prix de livraison ; sinon le bot de réponses (scénarios de la boutique) ;
        // sinon la réponse automatique de l'assistant IA
        if (! app(LiveSales::class)->fromWhatsApp($conversation, $created, $payload) && ! app(ReplyBot::class)->handle($conversation, $created, $payload, $adId)) {
            app(AutoReplier::class)->schedule($created);
        }

        return $created;
    }

    /**
     * Réponse de l'équipe, envoyée tout de suite : une erreur de Meta est montrée à la personne qui répond.
     */
    public function reply(Conversation $conversation, string $text, User $user): ConversationMessage
    {
        $message = $this->send($conversation, $text, $user);
        // « récap » et « confirmé » écrits depuis l'application : comme depuis le téléphone de la boutique
        if ($conversation->channel === 'whatsapp' && (RecapOrders::recapText($text) !== null || RecapOrders::confirms($text))) {
            rescue(fn () => app(RecapOrders::class)->fromMerchant($conversation, $text));
        }

        return $message;
    }

    private function send(Conversation $conversation, string $text, User $user): ConversationMessage
    {
        if (self::isPlatform($conversation->contact)) {
            throw new BusinessRuleException('Les échanges avec le support Jibiat Marchand restent sur le téléphone du propriétaire.', 'body');
        }
        // WhatsApp relié par QR code : la réponse part du téléphone de la boutique, sans limite de 24 h
        $link = $this->linkFor($conversation);
        if ($link !== null) {
            try {
                $id = $this->bridge->send($link, $conversation->contact, $text);
            } catch (RuntimeException $e) {
                throw new BusinessRuleException($e->getMessage(), 'body');
            }

            // En file dans le service : « envoyé » quand WhatsApp l'a pris, puis remis, lu ou en échec
            return $this->record($conversation, 'text', $text, 'queued', $id, $user);
        }
        if (! $conversation->canReply()) {
            throw new BusinessRuleException('Le client n\'a pas écrit depuis plus de 24 h : '.$this->label($conversation).' n\'autorise plus de réponse libre. Répondez depuis votre téléphone ou attendez son prochain message.', 'body');
        }
        if ($conversation->channel !== 'whatsapp') {
            $account = SocialAccount::forStore($conversation->store_id)->where('network', $conversation->channel === 'messenger' ? 'facebook' : 'instagram')->first()
                ?? throw new BusinessRuleException($this->label($conversation).' n\'est plus connecté (Marketing › Réseaux sociaux).', 'body');
            try {
                $id = $this->social->send($account, $conversation->contact, $text);
            } catch (RuntimeException $e) {
                throw new BusinessRuleException($e->getMessage(), 'body');
            }

            return $this->record($conversation, 'text', $text, 'sent', $id, $user);
        }
        $account = WhatsappAccount::forStore($conversation->store_id)->first();
        if ($account === null) {
            throw new BusinessRuleException('Le WhatsApp de votre espace marchand n\'est plus connecté (Réglages › WhatsApp).', 'body');
        }

        try {
            $id = $this->cloud->sendText($account, $conversation->contact, $text);
        } catch (RuntimeException $e) {
            throw new BusinessRuleException($e->getMessage(), 'body');
        }

        return $this->record($conversation, 'text', $text, 'sent', $id, $user);
    }

    /**
     * Réponse automatique (réglages des réponses automatiques) : même chemin que celle de l'équipe, sans auteur.
     * Une erreur d'envoi est remontée telle quelle (RuntimeException ou BusinessRuleException).
     */
    public function replyAutomatically(Conversation $conversation, string $text): ConversationMessage
    {
        $link = $this->linkFor($conversation);
        if ($link !== null) {
            return $this->record($conversation, 'auto', $text, 'queued', $this->bridge->send($link, $conversation->contact, $text, slow: true));
        }
        $account = $conversation->channel === 'whatsapp' && $conversation->canReply() ? WhatsappAccount::forStore($conversation->store_id)->first() : null;
        if ($account === null) {
            throw new BusinessRuleException('Aucun WhatsApp connecté ne permet de répondre à ce client.');
        }

        return $this->record($conversation, 'auto', $text, 'sent', $this->cloud->sendText($account, $conversation->contact, $text));
    }

    /**
     * Réponse automatique avec une image (le texte en légende), par le WhatsApp relié par QR code ou le numéro officiel.
     */
    public function replyImageAutomatically(Conversation $conversation, string $image, string $caption): ConversationMessage
    {
        $link = $this->linkFor($conversation);
        if ($link !== null) {
            return $this->record($conversation, 'auto', $caption, 'queued', $this->bridge->send($link, $conversation->contact, $caption, slow: true, image: $image), media: ['media_url' => $image]);
        }
        $account = $this->officialFor($conversation) ?? throw new BusinessRuleException('Aucun WhatsApp connecté ne permet d\'envoyer une image à ce client.');

        return $this->record($conversation, 'auto', $caption, 'sent', $this->cloud->sendImage($account, $conversation->contact, $image, $caption), media: ['media_url' => $image]);
    }

    /**
     * Réponse automatique riche (photo, liste, boutons) par le WhatsApp officiel, dans les 24 h ; elle apparaît dans
     * le fil avec un résumé. Null si la conversation ne passe pas par le numéro officiel (l'appelant répond en texte).
     *
     * @param  callable(WhatsAppCloud, WhatsappAccount, string): string  $send  envoi, renvoie l'identifiant de Meta
     */
    public function replyRich(Conversation $conversation, string $preview, callable $send): ?ConversationMessage
    {
        $account = $this->officialFor($conversation);
        if ($account === null) {
            return null;
        }

        $this->cloud->lastMessage = null;
        $id = $send($this->cloud, $account, $conversation->contact);
        [$body, $media] = self::shown($this->cloud->lastMessage, $preview);

        return $this->record($conversation, 'auto', $body, 'sent', $id, media: $media);
    }

    /**
     * Ce que le client a vu d'un message riche : texte, photo et choix (boutons ou lignes de la liste) ; le résumé
     * seul si le message n'est pas lisible.
     *
     * @param  array<string, mixed>|null  $sent
     * @return array{0: string, 1: array{media_url?: string, options?: array<string, mixed>}}
     */
    private static function shown(?array $sent, string $preview): array
    {
        $interactive = $sent['interactive'] ?? null;
        if (($sent['type'] ?? null) === 'image') {
            return [(string) ($sent['image']['caption'] ?? $preview), array_filter(['media_url' => $sent['image']['link'] ?? null])];
        }
        if (! is_array($interactive) || ! isset($interactive['body']['text'])) {
            return [$preview, []];
        }
        $options = $interactive['type'] === 'list'
            ? ['button' => $interactive['action']['button'] ?? null, 'rows' => collect($interactive['action']['sections'] ?? [])->flatMap(fn ($s) => $s['rows'] ?? [])
                ->map(fn ($r) => array_filter(['title' => $r['title'] ?? '', 'description' => $r['description'] ?? null]))->values()->all()]
            : ['buttons' => collect($interactive['action']['buttons'] ?? [])->map(fn ($b) => (string) ($b['reply']['title'] ?? ''))->values()->all()];

        return [(string) $interactive['body']['text'], array_filter(['media_url' => $interactive['header']['image']['link'] ?? null, 'options' => array_filter($options)])];
    }

    /**
     * Numéro officiel par lequel répondre avec des photos, listes et boutons : conversation WhatsApp qui ne passe pas
     * par le WhatsApp relié, client qui a écrit depuis moins de 24 h, numéro actif.
     */
    public function officialFor(Conversation $conversation): ?WhatsappAccount
    {
        if ($conversation->channel !== 'whatsapp' || ! $conversation->canReply() || $this->linkFor($conversation) !== null) {
            return null;
        }
        $account = WhatsappAccount::forStore($conversation->store_id)->first();

        return $account !== null && $account->status !== 'disabled' ? $account : null;
    }

    /**
     * Message automatique (confirmation, suivi…) envoyé à un client qui a déjà une conversation : il apparaît dans le fil.
     */
    public function logAutomatic(int $storeId, string $phone, string $label): void
    {
        $conversation = Conversation::forStore($storeId)->where('channel', 'whatsapp')->where('contact', $phone)->first();
        if ($conversation !== null) {
            $this->record($conversation, 'template', $label, 'sent');
        }
    }

    /**
     * Statut d'un message envoyé (remis, lu, échec), d'après Meta.
     */
    public function updateStatus(int $storeId, string $providerId, string $status, ?string $error): void
    {
        if (! in_array($status, ['sent', 'delivered', 'read', 'failed'], true)) {
            return;
        }
        ConversationMessage::forStore($storeId)->where('provider_message_id', $providerId)->where('direction', 'out')
            ->update(array_filter(['status' => $status, 'error' => $error]));
    }

    /**
     * Photo reçue d'un client, en octets : lue chez Meta (numéro officiel) ou au service du WhatsApp relié, puis
     * gardée 30 jours pour Conversations ; null si elle n'est plus disponible.
     */
    public function photo(Conversation $conversation, ConversationMessage $message): ?string
    {
        if ($message->direction !== 'in' || $message->type !== 'image') {
            return null;
        }
        $path = "conversation-photos/{$message->store_id}/{$message->id}";
        $disk = Storage::disk('local');
        if ($disk->exists($path)) {
            return $disk->get($path);
        }
        $bytes = $conversation->via_link
            ? (($link = $this->linkFor($conversation)) && $message->provider_message_id ? $this->bridge->image($link, $message->provider_message_id) : null)
            : (($account = WhatsappAccount::forStore($message->store_id)->first()) && $message->media_id ? $this->cloud->image($account, $message->media_id) : null);
        if ($bytes !== null && $message->sent_at->gt(now()->subDays(30))) {
            $disk->put($path, $bytes);
        }

        return $bytes;
    }

    /**
     * WhatsApp relié (QR code ou numéro) par lequel répondre, sans limite de 24 h : celui de la boutique s'il est
     * connecté. Seule exception : le client a écrit en dernier à un autre numéro, celui de la connexion officielle de
     * Meta ; la réponse part alors de ce numéro-là, pour ne pas venir d'un numéro qu'il ne connaît pas.
     */
    public function linkFor(Conversation $conversation): ?WhatsappLink
    {
        if ($conversation->channel !== 'whatsapp') {
            return null;
        }
        $link = WhatsappLink::connectedFor($conversation->store_id);
        if ($link === null || $conversation->via_link) {
            return $link;
        }
        $official = WhatsappAccount::forStore($conversation->store_id)->value('display_phone');
        $digits = fn (?string $phone) => substr((string) preg_replace('/\D/', '', (string) $phone), -10);

        return $official === null || $digits($official) === '' || $digits($official) === $digits($link->phone) ? $link : null;
    }

    private function label(Conversation $conversation): string
    {
        return ['messenger' => 'Messenger', 'instagram' => 'Instagram'][$conversation->channel] ?? 'WhatsApp';
    }

    public function markRead(Conversation $conversation): void
    {
        if ($conversation->unread_count > 0) {
            $conversation->forceFill(['unread_count' => 0])->save();
        }
    }

    /**
     * @param  array{media_url?: string, options?: array<string, mixed>}  $media
     */
    private function record(Conversation $conversation, string $type, string $body, string $status, ?string $providerId = null, ?User $user = null, ?Carbon $sentAt = null, array $media = []): ConversationMessage
    {
        $sentAt ??= now();
        $conversation->forceFill(['last_preview' => Str::limit($body, 197), 'last_message_at' => $sentAt])->save();

        return $conversation->messages()->create([
            'store_id' => $conversation->store_id,
            'direction' => 'out',
            'type' => $type,
            'body' => $body,
            'provider_message_id' => $providerId,
            'status' => $status,
            'user_id' => $user?->id,
            'sent_at' => $sentAt,
        ] + $media);
    }

    /**
     * Texte lisible d'un message WhatsApp ; null pour ce qui n'a pas sa place dans le fil (réactions, messages système).
     *
     * @param  array<string, mixed>  $m
     */
    public static function readable(array $m): ?string
    {
        $caption = fn (string $label, ?string $text) => trim($label.($text ? ' : '.$text : ''));

        return match ($m['type'] ?? null) {
            'text' => (string) ($m['text']['body'] ?? ''),
            'button' => (string) ($m['button']['text'] ?? $m['button']['payload'] ?? ''),
            'interactive' => (string) ($m['interactive']['button_reply']['title'] ?? $m['interactive']['list_reply']['title'] ?? ''),
            'image' => $caption('📷 Photo', $m['image']['caption'] ?? null),
            'video' => $caption('🎬 Vidéo', $m['video']['caption'] ?? null),
            'audio' => '🎤 Message vocal',
            'sticker' => 'Autocollant',
            'document' => $caption('📄 Document', $m['document']['filename'] ?? $m['document']['caption'] ?? null),
            'location' => self::location($m['location'] ?? []),
            'reaction', 'system', 'unsupported', 'request_welcome' => null,
            default => 'Message non affichable ici : ouvrez WhatsApp pour le voir.',
        };
    }

    /**
     * @param  array<string, mixed>  $l
     */
    private static function location(array $l): string
    {
        $place = collect([$l['name'] ?? null, $l['address'] ?? null])->filter()->implode(', ');
        $map = isset($l['latitude'], $l['longitude']) ? "https://maps.google.com/?q={$l['latitude']},{$l['longitude']}" : '';

        return trim('📍 Position'.($place ? ' : '.$place : '')."\n".$map);
    }
}
