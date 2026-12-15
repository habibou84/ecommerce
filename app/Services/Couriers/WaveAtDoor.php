<?php

namespace App\Services\Couriers;

use App\Enums\OrderStatus;
use App\Enums\PaymentKind;
use App\Enums\PaymentMethod;
use App\Enums\Permission;
use App\Exceptions\BusinessRuleException;
use App\Models\CashCollection;
use App\Models\Courier;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Shipment;
use App\Models\User;
use App\Notifications\OrderAlertNotice;
use App\Services\Accounts\TeamNotifier;
use App\Services\Live\LiveCheckout;
use App\Services\Orders\OrderDesk;
use chillerlan\QRCode\QRCode;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Jibiat\Socle\Money;

/**
 * Paiement Wave à la livraison, sur le compte Wave de la boutique : le livreur montre le QR code du lien Wave du
 * marchand, le client paie, le livreur le signale et attend. Rien n'est payé tant que le marchand n'a pas vérifié
 * dans son Wave : il valide (la commande est payée, le livreur peut remettre le colis) ou refuse.
 */
class WaveAtDoor
{
    public const PROVIDER = 'wave_door';

    private const DURING_DELIVERY = ['in_transit', 'out_for_delivery', 'rescheduled', 'failed'];

    public function __construct(private readonly OrderDesk $orders) {}

    /** La boutique a donné son lien Wave et il reste de l'argent à recevoir */
    public function available(Order $order): bool
    {
        return filled($order->store->wave_link) && $order->amountDue() > 0;
    }

    /** Paiement signalé par le livreur, pas encore vérifié par le marchand */
    public function pending(Order $order): ?Payment
    {
        return Payment::forStore($order->store_id)->where('order_id', $order->id)->where('provider', self::PROVIDER)->where('status', 'pending')->latest('id')->first();
    }

    /** Dernier signalement refusé par le marchand (tant que la commande reste à encaisser) */
    public function refused(Order $order): ?Payment
    {
        $last = Payment::forStore($order->store_id)->where('order_id', $order->id)->where('provider', self::PROVIDER)->latest('id')->first();

        return $last !== null && $last->status === 'failed' && $last->failure_reason === 'refused' ? $last : null;
    }

    /**
     * QR code du lien Wave de la boutique, montant déjà rempli : le client le scanne avec son téléphone.
     *
     * @return array{url: string, amount: int, qr: string}
     */
    public function qr(Shipment $shipment): array
    {
        $order = $this->payable($shipment);
        $url = LiveCheckout::waveLink((string) $order->store->wave_link, $order->amountDue());

        return ['url' => $url, 'amount' => $order->amountDue(), 'qr' => (new QRCode)->render($url)];
    }

    /**
     * « Le client a payé » : le paiement attend la vérification du marchand, prévenu tout de suite.
     */
    public function declare(Shipment $shipment, Courier $courier): Payment
    {
        $order = $this->payable($shipment);
        if (($pending = $this->pending($order)) !== null) {
            return $pending;
        }
        $payment = Payment::create([
            'store_id' => $order->store_id,
            'order_id' => $order->id,
            'kind' => PaymentKind::CodMobile,
            'provider' => self::PROVIDER,
            'method' => PaymentMethod::Wave,
            'amount' => $order->amountDue(),
            'currency' => $order->store->currency,
            'status' => 'pending',
            'provider_reference' => $shipment->reference(),
            'idempotency_key' => (string) Str::uuid(),
            'note' => 'Wave à la livraison, signalé par '.$courier->name,
            'recorded_by' => $courier->user_id,
            'raw' => ['shipment_id' => $shipment->id, 'courier_id' => $courier->id],
        ]);
        $this->orders->log($order, 'wave_door_declared', ['amount' => $payment->amount, 'courier' => $courier->name], $courier->user);
        rescue(fn () => app(TeamNotifier::class)->notify($order->store, Permission::OrdersManage->value, new OrderAlertNotice(
            $order->store_id, 'wave_door', '💳 Paiement Wave à valider',
            trim($courier->name.' attend chez le client · N° '.$order->reference().' · '.Money::format($payment->amount)),
            '/gestion/commandes/'.$order->id,
        )), report: false);

        return $payment;
    }

    /** Le client paie finalement autrement (espèces) : le livreur retire son signalement */
    public function withdraw(Shipment $shipment): void
    {
        $pending = $this->pending($shipment->order);
        if ($pending !== null) {
            $pending->forceFill(['status' => 'failed', 'failure_reason' => 'withdrawn'])->save();
            $this->orders->log($shipment->order, 'wave_door_withdrawn', ['amount' => $pending->amount], $shipment->courier?->user);
        }
    }

    /** Le marchand voit l'argent dans son Wave : la commande est payée, le livreur peut remettre le colis */
    public function accept(Order $order, User $actor): Payment
    {
        return DB::transaction(function () use ($order, $actor) {
            $order = Order::whereKey($order->id)->lockForUpdate()->firstOrFail();
            $payment = $this->pending($order) ?? throw new BusinessRuleException('Aucun paiement Wave à valider.');
            if ($order->status === OrderStatus::Cancelled || $order->amountDue() <= 0) {
                $payment->forceFill(['status' => 'failed', 'failure_reason' => 'nothing_due'])->save();
                throw new BusinessRuleException('Cette commande n\'a plus rien à encaisser.');
            }
            $payment->forceFill(['status' => 'succeeded', 'amount' => min($payment->amount, $order->amountDue()), 'paid_at' => now()])->save();
            $this->orders->refreshPaymentStatus($order);
            $this->orders->log($order, 'payment_recorded', ['amount' => $payment->amount, 'method' => 'wave', 'kind' => PaymentKind::CodMobile->value], $actor);
            // Trace de l'encaissement fait par le livreur (pas des espèces : rien à verser)
            if (isset($payment->raw['shipment_id'], $payment->raw['courier_id'])) {
                CashCollection::create(['store_id' => $order->store_id, 'shipment_id' => $payment->raw['shipment_id'], 'courier_id' => $payment->raw['courier_id'],
                    'payment_id' => $payment->id, 'amount' => $payment->amount, 'method' => 'wave', 'collected_at' => now()]);
            }

            return $payment;
        });
    }

    /** « Je ne le vois pas » : rien n'est payé, le livreur est prévenu sur son écran */
    public function reject(Order $order, User $actor): void
    {
        $payment = $this->pending($order) ?? throw new BusinessRuleException('Aucun paiement Wave à valider.');
        $payment->forceFill(['status' => 'failed', 'failure_reason' => 'refused'])->save();
        $this->orders->log($order, 'wave_door_refused', ['amount' => $payment->amount], $actor);
    }

    private function payable(Shipment $shipment): Order
    {
        if (! in_array($shipment->status->value, self::DURING_DELIVERY, true)) {
            throw new BusinessRuleException('Le paiement Wave se fait pendant la livraison.');
        }
        $order = $shipment->order;
        if (! $this->available($order)) {
            throw new BusinessRuleException(filled($order->store->wave_link) ? 'Cette commande n\'a plus rien à encaisser.' : 'La boutique n\'a pas encore donné son lien Wave.');
        }

        return $order;
    }
}
