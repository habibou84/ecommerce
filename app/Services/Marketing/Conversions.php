<?php

namespace App\Services\Marketing;

use App\Enums\OrderSource;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Jobs\SendDeliveredConversion;
use App\Models\Order;
use App\Services\WhatsApp\WhatsAppCloud;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * API Conversions de Meta : l'achat est aussi envoyé par le serveur, pour être compté même quand le navigateur
 * bloque le pixel. Même identifiant d'événement que le pixel (page de remerciement) : Meta ne le compte qu'une fois.
 * Un second événement part quand la commande est livrée et encaissée (statut reçu du transporteur ou du livreur).
 */
class Conversions
{
    public const GRAPH = 'https://graph.facebook.com/'.WhatsAppCloud::VERSION;

    /** Événement personnalisé « livrée et encaissée » (à choisir chez Meta comme conversion personnalisée) */
    public const DELIVERED = 'PurchaseDelivered';

    /** Jours pendant lesquels la visite du client attend la livraison et l'encaissement */
    public const VISIT_DAYS = 90;

    public static function eventId(Order $order): string
    {
        return 'order-'.$order->id;
    }

    public static function deliveredEventId(Order $order): string
    {
        return 'delivered-'.$order->id;
    }

    /**
     * Achat à la commande, sur la boutique en ligne.
     *
     * @param  array{ip?: ?string, user_agent?: ?string, fbp?: ?string, fbc?: ?string, url?: ?string}  $context  visite du client
     */
    public function sendPurchase(Order $order, array $context = []): bool
    {
        if ($order->conversion_sent_at !== null || ! $this->send($order, 'Purchase', self::eventId($order), $order->created_at, $context)) {
            return false;
        }
        $order->forceFill(['conversion_sent_at' => now()])->save();

        return true;
    }

    /**
     * Commande livrée et payée en entier : la vente réelle, celle sur laquelle la publicité doit apprendre quand le
     * client paie à la livraison (une commande refusée ou retournée n'arrive jamais ici).
     */
    public function sendDelivered(Order $order): bool
    {
        if (! $this->deliveredIsDue($order) || ! $this->send($order, self::DELIVERED, self::deliveredEventId($order), now(), $order->conversion_context ?? [])) {
            return false;
        }
        // La visite du client ne sert plus : on ne la garde pas
        $order->forceFill(['delivered_conversion_sent_at' => now(), 'conversion_context' => null])->save();

        return true;
    }

    /**
     * Mêmes commandes que l'achat (boutique en ligne), une fois livrées et payées, pas encore envoyées.
     */
    public function deliveredIsDue(Order $order): bool
    {
        return $order->source === OrderSource::OnlineStore
            && $order->status === OrderStatus::Completed
            && $order->payment_status === PaymentStatus::Paid
            && $order->delivered_conversion_sent_at === null;
    }

    /**
     * À appeler quand une commande vient d'être livrée ou payée : l'envoi part après l'enregistrement, hors de la requête.
     */
    public function queueDelivered(Order $order): void
    {
        if (! $this->deliveredIsDue($order)) {
            return;
        }
        $store = $order->store;
        if ($store->marketingId('meta_pixel_id') !== null && app(MetaAds::class)->conversionsToken($store) !== null) {
            SendDeliveredConversion::dispatch($order->id)->afterCommit();
        }
    }

    /**
     * Efface la visite du client (adresse IP, navigateur, cookies du pixel) des commandes où elle ne servira plus :
     * annulées ou retournées, ou trop anciennes sans avoir été livrées et payées. Renvoie le nombre de commandes.
     */
    public function forgetVisits(): int
    {
        // Sans toucher à la date de modification des commandes
        return Order::withoutGlobalScopes()->whereNotNull('conversion_context')
            ->where(fn ($q) => $q->whereIn('status', [OrderStatus::Cancelled->value, OrderStatus::Returned->value])
                ->orWhere('created_at', '<', now()->subDays(self::VISIT_DAYS)))
            ->toBase()->update(['conversion_context' => null]);
    }

    /**
     * @param  array{ip?: ?string, user_agent?: ?string, fbp?: ?string, fbc?: ?string, url?: ?string}  $context  visite du client
     */
    private function send(Order $order, string $name, string $eventId, CarbonInterface $at, array $context): bool
    {
        $store = $order->store;
        $pixel = $store->marketingId('meta_pixel_id');
        // Jeton collé à la main, sinon l'accès donné par la connexion Facebook (pixel et catalogue en un clic)
        $token = app(MetaAds::class)->conversionsToken($store);
        if ($pixel === null || $token === null) {
            return false;
        }

        $order->loadMissing('items');
        // Mêmes identifiants que le catalogue (lignes libres, sans article, laissées de côté)
        $items = $order->items->map(fn ($i) => ['id' => CatalogFeed::itemId($i->sku, $i->variant_id), 'quantity' => $i->quantity, 'item_price' => $i->unit_price])
            ->filter(fn ($i) => $i['id'] !== null)->values();
        $hash = fn (?string $value) => filled($value) ? [hash('sha256', $value)] : null;
        $names = preg_split('/\s+/', Str::lower(trim((string) $order->customer_name))) ?: [];
        $fbclid = $order->utm['fbclid'] ?? null;

        $event = [
            'event_name' => $name,
            'event_time' => $at->getTimestamp(),
            'event_id' => $eventId,
            'action_source' => 'website',
            'event_source_url' => $context['url'] ?? $store->url('/commande'),
            'user_data' => array_filter([
                'ph' => $hash(preg_replace('/\D/', '', (string) $order->customer_phone)),
                'fn' => $hash($names[0] ?? null),
                'ln' => $hash(count($names) > 1 ? end($names) : null),
                'country' => $hash(Str::lower($store->country)),
                'external_id' => $hash($order->customer_id ? (string) $order->customer_id : null),
                'client_ip_address' => $context['ip'] ?? null,
                'client_user_agent' => $context['user_agent'] ?? null,
                'fbp' => $context['fbp'] ?? null,
                'fbc' => $context['fbc'] ?? ($fbclid ? 'fb.1.'.$order->created_at->getTimestampMs().'.'.$fbclid : null),
            ]),
            'custom_data' => [
                'currency' => $store->currency,
                'value' => $order->total,
                'order_id' => $order->reference(),
                'content_type' => 'product',
                'content_ids' => $items->pluck('id')->all(),
                'contents' => $items->all(),
                'num_items' => (int) $order->items->sum('quantity'),
            ],
        ];

        try {
            // Jeton dans le corps (jamais dans l'adresse : un message d'erreur réseau la recopie dans les journaux)
            $response = Http::timeout(10)->asJson()->post(self::GRAPH."/{$pixel}/events", ['data' => [$event], 'access_token' => $token]);
        } catch (Throwable $e) {
            Log::warning('API Conversions injoignable', ['order' => $order->id, 'event' => $name, 'error' => class_basename($e)]);

            return false;
        }

        if (! $response->successful()) {
            Log::warning('API Conversions : envoi refusé', ['order' => $order->id, 'event' => $name, 'status' => $response->status(), 'error' => $response->json('error.message')]);

            return false;
        }

        return true;
    }
}
