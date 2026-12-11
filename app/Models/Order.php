<?php

namespace App\Models;

use App\Enums\CancelReason;
use App\Enums\FulfillmentStatus;
use App\Enums\OrderSource;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Models\Concerns\BelongsToStore;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class Order extends Model
{
    use BelongsToStore;

    protected $fillable = [
        'store_id', 'customer_id', 'source', 'external_reference', 'customer_name', 'customer_phone', 'delivery_method',
        'shipping_name', 'shipping_phone', 'shipping_phone2', 'shipping_place_id', 'shipping_place_label', 'shipping_address',
        'shipping_landmark', 'shipping_latitude', 'shipping_longitude', 'delivery_zone_id', 'pickup_location_id', 'location_id',
        'scheduled_date', 'time_slot', 'discount_total', 'shipping_fee', 'deposit_required', 'deposit_manual', 'discount_code', 'customer_note',
        'internal_note', 'utm',
    ];

    protected function casts(): array
    {
        return [
            'deposit_manual' => 'boolean',
            'deposit_reminded_at' => 'datetime',
            'source' => OrderSource::class,
            'status' => OrderStatus::class,
            'payment_status' => PaymentStatus::class,
            'fulfillment_status' => FulfillmentStatus::class,
            'cancel_reason' => CancelReason::class,
            'scheduled_date' => 'date',
            'utm' => 'array',
            'conversion_context' => 'array',
            'conversion_sent_at' => 'datetime',
            'delivered_conversion_sent_at' => 'datetime',
            'is_preorder' => 'boolean',
            'expedition_prepay' => 'boolean',
            'expedition_advanced' => 'boolean',
            'expedition_dropped_at' => 'datetime',
            'payment_proof_at' => 'datetime',
            'confirmed_at' => 'datetime',
            'credit_due' => 'boolean',
            'credit_billed_at' => 'datetime',
            'callback_at' => 'datetime',
            'shipped_at' => 'datetime',
            'completed_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'returned_at' => 'datetime',
        ];
    }

    public function items(): HasMany
    {
        return $this->hasMany(OrderItem::class)->orderBy('id');
    }

    public function events(): HasMany
    {
        return $this->hasMany(OrderEvent::class)->orderByDesc('id');
    }

    public function confirmations(): HasMany
    {
        return $this->hasMany(OrderConfirmation::class)->orderByDesc('id');
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class)->orderBy('id');
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class)->withTrashed();
    }

    public function place(): BelongsTo
    {
        return $this->belongsTo(Place::class, 'shipping_place_id');
    }

    public function zone(): BelongsTo
    {
        return $this->belongsTo(DeliveryZone::class, 'delivery_zone_id');
    }

    /** Ville de destination d'une expédition (colis déposé à la gare) */
    public function expeditionCity(): BelongsTo
    {
        return $this->belongsTo(Place::class, 'expedition_city_id');
    }

    public function isExpedition(): bool
    {
        return $this->expedition_city_id !== null && $this->delivery_method === 'delivery';
    }

    /**
     * Montant à payer avant d'expédier : articles et livraison jusqu'à la gare (les frais de la compagnie, connus
     * au dépôt, sont à part).
     */
    public function expeditionPrepayDue(): int
    {
        $fee = $this->expedition_payer === 'before' ? (int) $this->expedition_fee : 0;

        return max(0, $this->total - $fee - $this->amount_paid + $this->amount_refunded);
    }

    // Qui livre, choisi à la saisie : l'expédition est créée à la confirmation
    public function plannedCourier(): BelongsTo
    {
        return $this->belongsTo(Courier::class, 'planned_courier_id');
    }

    public function plannedCarrier(): BelongsTo
    {
        return $this->belongsTo(CarrierConnection::class, 'planned_carrier_connection_id');
    }

    /** Entreprise de l'annuaire choisie à la saisie : la commande attend l'ouverture du compte chez elle */
    public function plannedCarrierRequest(): BelongsTo
    {
        return $this->belongsTo(CarrierRequest::class, 'planned_carrier_request_id');
    }

    public function location(): BelongsTo
    {
        return $this->belongsTo(StockLocation::class, 'location_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * « #1042 »
     */
    public function reference(): string
    {
        return ($this->store?->order_prefix ?? '#').$this->number;
    }

    /** Acompte encore à payer (0 sans acompte, ou une fois payé) */
    public function depositDue(): int
    {
        return $this->deposit_required ? max(0, (int) $this->deposit_required - ((int) $this->amount_paid - (int) $this->amount_refunded)) : 0;
    }

    /**
     * À payer avant que la commande parte : tout (expédition payée avant l'envoi), sinon l'acompte.
     */
    public function upfrontDue(): int
    {
        return $this->isExpedition() && $this->expedition_prepay ? $this->expeditionPrepayDue() : $this->depositDue();
    }

    public function amountDue(): int
    {
        return max(0, $this->total - $this->amount_paid + $this->amount_refunded);
    }

    public function trackingUrl(): string
    {
        return $this->store->url('/suivi/'.$this->tracking_token);
    }

    /**
     * QR de l'étiquette collée sur le colis : page publique du colis (boutique, numéro, statut), sans le code de
     * livraison ni les données du client, que le livreur ou un inconnu qui tient le colis ne doit pas voir. Le lien
     * de suivi du client (trackingUrl) n'est jamais imprimé sur le colis.
     */
    public function labelUrl(): string
    {
        if ($this->label_token === null) {
            $this->forceFill(['label_token' => Str::random(24)])->saveQuietly();
        }

        return $this->store->url('/colis/'.$this->label_token);
    }

    /**
     * Ticket de caisse du client (lien public, imprimable sur une imprimante de tickets de 58 ou 80 mm).
     */
    public function receiptUrl(): string
    {
        return $this->store->url('/recu/'.$this->tracking_token);
    }

    public function shipments(): HasMany
    {
        return $this->hasMany(Shipment::class)->orderBy('sequence');
    }
}
