<?php

namespace App\Http\Resources;

use App\Enums\OrderStatus;
use App\Models\ConversationMessage;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Shipment;
use App\Services\Catalog\ImageStore;
use App\Services\Couriers\WaveAtDoor;
use App\Services\Orders\Expeditions;
use App\Services\Places\DeliveryRates;
use App\Services\Shipping\ShipmentPresenter;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Jibiat\Socle\PhoneNumber;

/**
 * @mixin Order
 */
class OrderResource extends JsonResource
{
    private bool $detailed = false;

    public function detailed(): static
    {
        $this->detailed = true;

        return $this;
    }

    public function toArray(Request $request): array
    {
        $summary = [
            'id' => $this->id,
            'number' => $this->number,
            'reference' => $this->reference(),
            'status' => $this->status->value,
            'status_label' => $this->status->label(),
            'payment_status' => $this->payment_status->value,
            'payment_status_label' => $this->payment_status->label(),
            'fulfillment_status' => $this->fulfillment_status->value,
            'source' => $this->source->value,
            'source_label' => $this->source->label(),
            'customer_id' => $this->customer_id,
            'customer_name' => $this->customer_name,
            'customer_phone' => $this->customer_phone,
            'customer_phone_display' => PhoneNumber::display($this->customer_phone),
            'delivery_method' => $this->delivery_method,
            'shipping_place_label' => $this->shipping_place_label,
            // Expédition vers une autre ville (ville de destination ; déposée à la gare ou non)
            'expedition_city' => $this->isExpedition() ? $this->expeditionCity?->name : null,
            'expedition_dropped' => $this->isExpedition() && $this->expedition_dropped_at !== null,
            'total' => $this->total,
            'amount_paid' => $this->amount_paid,
            'amount_refunded' => $this->amount_refunded,
            'amount_due' => $this->amountDue(),
            'risk_score' => $this->risk_score,
            'callback_at' => $this->callback_at?->toIso8601String(),
            'items_count' => $this->whenCounted('items'),
            'created_at' => $this->created_at->toIso8601String(),
        ];

        if (! $this->detailed) {
            return $summary;
        }

        $images = app(ImageStore::class);

        return $summary + [
            'shipping_name' => $this->shipping_name,
            'shipping_phone' => $this->shipping_phone,
            'shipping_phone2' => $this->shipping_phone2,
            'shipping_place_id' => $this->shipping_place_id,
            'shipping_address' => $this->shipping_address,
            'shipping_landmark' => $this->shipping_landmark,
            'delivery_zone' => $this->zone?->only(['id', 'name', 'fee', 'eta_label']),
            // Qui livre, choisi à la saisie (l'expédition est créée à la confirmation)
            'planned_courier' => $this->plannedCourier?->only(['id', 'name']),
            'planned_carrier' => $this->plannedCarrier?->only(['id', 'name']),
            // Entreprise pas encore partenaire : compte en cours d'ouverture (24 h au plus quand le colis attend)
            'planned_carrier_request' => $this->planned_carrier_request_id ? $this->plannedCarrierRequest?->only(['id', 'slug', 'name', 'status', 'decide_before']) : null,
            // Envoi automatique de la course au livreur choisi qui a échoué (pas de course en cours) : la raison, à montrer
            'assignment_error' => $this->assignmentError(),
            'location_id' => $this->location_id,
            'scheduled_date' => $this->scheduled_date?->toDateString(),
            'time_slot' => $this->time_slot,
            'subtotal' => $this->subtotal,
            'discount_total' => $this->discount_total,
            'is_preorder' => $this->is_preorder,
            'points_used' => $this->points_used,
            'points_discount' => $this->points_discount,
            'referral_discount' => $this->referral_discount,
            'discount_code' => $this->discount_code,
            'shipping_fee' => $this->shipping_fee,
            'cost_total' => $this->cost_total,
            'deposit_required' => $this->deposit_required,
            // À payer avant que la commande parte : expédition payée avant l'envoi, ou acompte ; reçu WhatsApp à vérifier
            'upfront' => [
                'due' => $this->resource->upfrontDue(),
                'deposit_due' => $this->resource->depositDue(),
                'deposit_manual' => (bool) $this->deposit_manual,
                'blocking' => Expeditions::blockingDue($this->resource) > 0,
                'payment_proof_at' => $this->payment_proof_at?->toIso8601String(),
                'payment_proof_conversation_id' => $this->payment_proof_message_id ? ConversationMessage::whereKey($this->payment_proof_message_id)->value('conversation_id') : null,
            ],
            'expedition' => $this->isExpedition() ? [
                'city' => $this->expeditionCity?->name,
                'payer' => $this->expedition_payer,
                'payer_label' => Expeditions::PAYERS[$this->expedition_payer] ?? null,
                'prepay' => $this->expedition_prepay,
                'prepay_due' => Expeditions::blockingDue($this->resource),
                // Reçu de paiement envoyé par la cliente sur WhatsApp (à vérifier, puis valider le paiement)
                'payment_proof_at' => $this->payment_proof_at?->toIso8601String(),
                'payment_proof_conversation_id' => $this->payment_proof_message_id ? ConversationMessage::whereKey($this->payment_proof_message_id)->value('conversation_id') : null,
                'balance' => Expeditions::balance($this->resource),
                'fee' => $this->expedition_fee,
                'company' => $this->expedition_company,
                'ticket' => $this->expedition_ticket,
                'advanced' => $this->expedition_advanced,
                'dropped_at' => $this->expedition_dropped_at?->toIso8601String(),
                'receipt' => $this->expedition_receipt_path !== null,
                'companies' => app(DeliveryRates::class)->companies(),
                // Message au client : envoyé tout seul, ou état du modèle chez Meta (bouton manuel en attendant)
                'message_state' => Expeditions::messageState($this->resource),
                // Message au client, à envoyer soi-même si WhatsApp n'est pas branché
                'whatsapp_url' => $this->expedition_dropped_at && filled($this->customer_phone)
                    ? 'https://wa.me/'.ltrim((string) $this->customer_phone, '+').'?text='.rawurlencode(Expeditions::message($this->resource)) : null,
            ] : null,
            'customer_note' => $this->customer_note,
            'internal_note' => $this->internal_note,
            'cancel_reason' => $this->cancel_reason?->value,
            'cancel_reason_label' => $this->cancel_reason?->label(),
            'cancel_note' => $this->cancel_note,
            'tracking_url' => $this->trackingUrl(),
            'receipt_url' => $this->receiptUrl(),
            // Lien d'avis du client, une fois la commande livrée
            'review_url' => $this->status === OrderStatus::Completed && filled($this->customer_phone) ? $this->store->url('/avis/'.$this->tracking_token) : null,
            'is_editable' => $this->status->isEditable(),
            'next_statuses' => array_map(fn ($s) => ['value' => $s->value, 'label' => $s->label()], $this->status->allowedTransitions()),
            'items' => $this->items->map(fn (OrderItem $i) => [
                'id' => $i->id,
                'variant_id' => $i->variant_id,
                'product_id' => $i->product_id,
                'title' => $i->title,
                'variant_title' => $i->variant_title,
                'sku' => $i->sku,
                'thumb' => $i->image_path ? $images->urls($i->image_path)['thumb'] : null,
                'quantity' => $i->quantity,
                'unit_price' => $i->unit_price,
                'total' => $i->total,
                'stock_state' => $i->stock_state,
            ]),
            // Paiements reçus (les tentatives en ligne non abouties ne sont pas listées)
            'payments' => $this->payments->where('status', 'succeeded')->values()->map(fn ($p) => [
                'id' => $p->id,
                'kind_label' => $p->kind->label(),
                'method_label' => $p->method->label(),
                'amount' => $p->amount,
                'reference' => $p->provider_reference,
                'paid_at' => $p->paid_at?->toIso8601String(),
                'recorded_by' => $p->recorder?->name,
            ]),
            // Wave à la livraison signalé par le livreur, à vérifier par la boutique
            'wave_door' => ($w = $this->payments->first(fn ($p) => $p->status === 'pending' && $p->provider === WaveAtDoor::PROVIDER)) ? [
                'amount' => $w->amount,
                'courier' => $w->recorder?->name,
                'declared_at' => $w->created_at?->toIso8601String(),
            ] : null,
            'confirmations' => $this->confirmations->map(fn ($c) => [
                'outcome' => $c->outcome->value,
                'outcome_label' => $c->outcome->label(),
                'channel' => $c->channel,
                'note' => $c->note,
                'callback_at' => $c->callback_at?->toIso8601String(),
                'user' => $c->user?->name,
                'created_at' => $c->created_at->toIso8601String(),
            ]),
            'shipments' => $this->shipments->map(fn (Shipment $s) => ShipmentPresenter::present($s)),
            'events' => $this->events->map(fn ($e) => [
                'type' => $e->type,
                'data' => $e->data,
                'user' => $e->user?->name,
                'actor_type' => $e->actor_type,
                'created_at' => $e->created_at->toIso8601String(),
            ]),
        ];
    }

    /**
     * Dernier envoi automatique au livreur choisi en échec, sans course en cours depuis.
     *
     * @return array{to: ?string, error: ?string}|null
     */
    private function assignmentError(): ?array
    {
        if (! $this->relationLoaded('events') || ! $this->relationLoaded('shipments')
            || $this->shipments->contains(fn (Shipment $s) => ! $s->status->isFinal())) {
            return null;
        }
        $last = $this->events->filter(fn ($e) => in_array($e->type, ['auto_assigned', 'auto_assignment_failed', 'shipment_created'], true))
            ->sortBy('id')->last();

        return $last?->type === 'auto_assignment_failed' ? ['to' => $last->data['to'] ?? null, 'error' => $last->data['error'] ?? null] : null;
    }

    public static function loadDetail(Order $order): Order
    {
        return $order->load(['items', 'payments.recorder:id,name', 'confirmations.user:id,name', 'events.user:id,name', 'zone', 'store', 'shipments.connection', 'shipments.courier', 'shipments.events', 'shipments.origin', 'plannedCourier', 'plannedCarrier', 'plannedCarrierRequest', 'expeditionCity']);
    }
}
