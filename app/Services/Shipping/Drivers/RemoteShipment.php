<?php

namespace App\Services\Shipping\Drivers;

use App\Enums\ShipmentStatus;
use Jibiat\Socle\Contract\Contract;
use Jibiat\Socle\PhoneNumber;

/**
 * Course telle que la décrit le transporteur, ramenée à la forme commune.
 */
final class RemoteShipment
{
    public function __construct(
        public readonly string $trackingCode,
        public readonly ?ShipmentStatus $status,
        public readonly string $rawStatus,
        public readonly ?string $trackingUrl = null,
        public readonly ?int $fee = null,
        public readonly ?int $collected = null,
        public readonly ?string $deliveryCode = null,
        public readonly ?string $incident = null,
        public readonly int $attempts = 0,
        public readonly ?string $proofPhotoUrl = null,
        public readonly ?string $merchantReference = null,
        public readonly ?string $occurredAt = null,
        public readonly ?string $paymentMethod = null,
        public readonly ?string $proofPhotoPath = null,
        public readonly ?string $rescheduledTo = null,
        public readonly ?string $scheduledDate = null,
        public readonly ?bool $needsDecision = null,
        public readonly ?bool $returnRequested = null,
        /** Notes du livreur (contrat 1.3) : can_rate, merchant, recipient ; null si l'entreprise ne les envoie pas */
        public readonly ?array $ratings = null,
        /** Étiquette à imprimer (contrat 1.5) : lien signé, valable 7 jours ; null si l'entreprise ne l'envoie pas */
        public readonly ?string $labelUrl = null,
        /** Annulation (contrat 1.9) : by (merchant / company), name, role, reason, reason_label, note ; null sinon */
        public readonly ?array $cancellation = null,
        /**
         * Nouvelle date demandée (contrat 1.10) : status, missed_day, requested_at, max_date, answer_url ; false quand
         * l'entreprise dit qu'il n'y en a pas (ou plus), null quand elle ne l'envoie pas (version plus ancienne)
         */
        public readonly array|false|null $reschedule = null,
        /** Raison du retour (contrat 1.11) : refused, max_attempts, company, merchant ; null si inconnue ou pas de retour */
        public readonly ?string $returnCause = null,
        /** Colis réaffecté (contrat 1.15) : code de la nouvelle course qui l'emporte, ou de la course d'origine */
        public readonly ?string $reassignedTo = null,
        public readonly ?string $reassignedFrom = null,
        /** Ce que le livreur encaisse (articles, plus son tarif si le client le paie), selon l'entreprise */
        public readonly ?int $codAmount = null,
        /**
         * Champs modifiables de la course tels que l'entreprise les a (mêmes noms que PATCH orders/{code}) : dit si une
         * modification envoyée est appliquée ou attend la validation de l'agence.
         *
         * @var array<string, mixed>
         */
        public readonly array $editable = [],
        /**
         * Expédition vers une autre ville (contrat 1.17) : city, puis carrier et reference une fois le colis déposé à
         * la gare ; null pour une livraison ordinaire ou une entreprise plus ancienne
         *
         * @var array{city?: ?string, carrier?: ?string, reference?: ?string}|null
         */
        public readonly ?array $shipping = null,
        /** Frais du transporteur payés à la gare (contrat : amounts.shipping_fee) */
        public readonly ?int $shippingFee = null,
        /**
         * Modification en attente de la validation de l'entreprise (contrat 1.18) : changes, fees, cod, requested_at ;
         * false quand elle dit qu'il n'y en a pas, null quand elle ne l'envoie pas (version plus ancienne)
         */
        public readonly array|false|null $pendingChange = null,
        /**
         * Ce que la course contient et quand elle a été créée : sert à reprendre une course créée chez l'entreprise
         * sans passer par la boutique (OutsideCourses).
         *
         * @var array{description?: string, items?: list<array{label: string, quantity: int, unit_price: int}>, fee_payer?: string, zone_name?: string, created_at?: string}
         */
        public readonly array $content = [],
    ) {}

    /**
     * Course de l'API publique de Delivery App (PublicOrderResource).
     *
     * @param  array<string, mixed>  $order
     */
    public static function fromDeliveryApp(array $order, ?string $occurredAt = null): self
    {
        $photos = collect($order['proof']['photos'] ?? []);
        $photo = $photos->firstWhere('type', 'photo_delivery') ?? $photos->first();
        $status = (string) ($order['status'] ?? '');
        $scheduled = $order['delivery']['scheduled_date'] ?? null;

        return new self(
            trackingCode: (string) $order['tracking_code'],
            status: ShipmentStatus::fromDeliveryApp($status),
            rawStatus: $status,
            trackingUrl: $order['tracking_url'] ?? null,
            fee: isset($order['amounts']['delivery_fee']) ? (int) $order['amounts']['delivery_fee'] : null,
            collected: isset($order['amounts']['collected_amount']) ? (int) $order['amounts']['collected_amount'] : null,
            deliveryCode: $order['delivery_code'] ?? null,
            incident: $order['last_incident'] ?? null,
            attempts: (int) ($order['attempts_count'] ?? 0),
            proofPhotoUrl: $photo['url'] ?? null,
            merchantReference: $order['merchant_reference'] ?? null,
            // Heure du changement chez le transporteur (un webhook relancé garde la sienne)
            occurredAt: $order['updated_at'] ?? $occurredAt,
            // Course reportée : la nouvelle date est la date de livraison prévue
            rescheduledTo: $status === 'rescheduled' ? $scheduled : null,
            scheduledDate: $scheduled,
            needsDecision: array_key_exists('needs_decision', $order) ? (bool) $order['needs_decision'] : null,
            returnRequested: array_key_exists('return_requested', $order) ? (bool) $order['return_requested'] : null,
            ratings: is_array($order['ratings'] ?? null) ? $order['ratings'] : null,
            labelUrl: is_string($order['label_url'] ?? null) ? $order['label_url'] : null,
            cancellation: is_array($order['cancellation'] ?? null) ? $order['cancellation'] : null,
            reschedule: array_key_exists('reschedule', $order) ? (is_array($order['reschedule']) ? $order['reschedule'] : false) : null,
            returnCause: is_string($order['return_cause'] ?? null) ? $order['return_cause'] : null,
            reassignedTo: is_string($order['reassigned_to'] ?? null) ? $order['reassigned_to'] : null,
            reassignedFrom: is_string($order['reassigned_from'] ?? null) ? $order['reassigned_from'] : null,
            codAmount: isset($order['amounts']['cod_amount']) ? (int) $order['amounts']['cod_amount'] : null,
            editable: array_filter([
                'recipient_name' => $order['recipient']['name'] ?? null,
                'recipient_phone' => $order['recipient']['phone'] ?? null,
                'recipient_phone2' => $order['recipient']['phone2'] ?? null,
                'delivery_zone_id' => $order['delivery']['zone_id'] ?? null,
                'delivery_address' => $order['delivery']['address'] ?? null,
                'delivery_landmark' => $order['delivery']['landmark'] ?? null,
                'delivery_scheduled_date' => $scheduled,
                'items_amount' => $order['amounts']['items_amount'] ?? null,
            ], fn ($v) => $v !== null),
            shipping: is_array($order['delivery']['shipping'] ?? null) ? $order['delivery']['shipping'] : null,
            shippingFee: isset($order['amounts']['shipping_fee']) ? (int) $order['amounts']['shipping_fee'] : null,
            pendingChange: array_key_exists('pending_change', $order) ? (is_array($order['pending_change']) ? $order['pending_change'] : false) : null,
            content: array_filter([
                'description' => is_string($order['description'] ?? null) ? trim($order['description']) : null,
                'items' => collect(is_array($order['items'] ?? null) ? $order['items'] : [])
                    ->filter(fn ($item) => is_array($item) && filled($item['label'] ?? null))
                    ->map(fn (array $item) => ['label' => (string) $item['label'], 'quantity' => max(1, (int) ($item['quantity'] ?? 1)), 'unit_price' => max(0, (int) ($item['unit_price'] ?? 0))])
                    ->values()->all(),
                'fee_payer' => is_string($order['amounts']['fee_payer'] ?? null) ? $order['amounts']['fee_payer'] : null,
                'zone_name' => is_string($order['delivery']['zone_name'] ?? null) ? $order['delivery']['zone_name'] : null,
                'created_at' => is_string($order['created_at'] ?? null) ? $order['created_at'] : null,
            ], fn ($v) => $v !== null && $v !== '' && $v !== []),
        );
    }

    /**
     * Les valeurs demandées sont-elles celles de la course chez l'entreprise ? Seuls les champs qu'elle renvoie
     * comptent (téléphones comparés une fois normalisés, textes sans les espaces autour).
     *
     * @param  array<string, mixed>  $requested
     */
    public function reflects(array $requested): bool
    {
        foreach ($requested as $field => $value) {
            if (! array_key_exists($field, $this->editable) || $value === null || $value === '') {
                continue;
            }
            $remote = $this->editable[$field];
            $same = match (true) {
                str_contains($field, 'phone') => PhoneNumber::normalize((string) $value) === PhoneNumber::normalize((string) $remote),
                in_array($field, ['delivery_zone_id', 'items_amount'], true) => (int) $value === (int) $remote,
                default => trim((string) $value) === trim((string) $remote),
            };
            if (! $same) {
                return false;
            }
        }

        return true;
    }

    /**
     * « Refusé par le client : le colis vous sera retourné ». Le retour n'est « demandé » par la boutique que pour
     * merchant ; une raison inconnue (nouvelle version de Jibiat) ou absente reste une phrase neutre.
     */
    public static function returnText(?string $cause): string
    {
        return Contract::RETURN_CAUSES[$cause ?? ''] ?? 'Le colis vous sera retourné';
    }

    /** « Annulée par Koné (Dispatch) : Client injoignable avant le ramassage · Appelé 3 fois » */
    public static function cancellationText(?array $cancellation, string $carrier = 'l\'entreprise'): ?string
    {
        if ($cancellation === null) {
            return null;
        }
        $who = ($cancellation['by'] ?? null) === 'merchant' ? 'la boutique'
            : trim(($cancellation['name'] ?? '') ?: $carrier).(! empty($cancellation['role']) ? ' ('.$cancellation['role'].')' : '');
        $why = collect([$cancellation['reason_label'] ?? null, $cancellation['note'] ?? null])->filter()->unique()->implode(' · ');

        return (! empty($cancellation['rejected']) ? 'Refusée' : 'Annulée').' par '.$who.($why !== '' ? ' : '.$why : '');
    }
}
