<?php

namespace App\Services\Billing;

use App\Models\SubscriptionInvoice;
use App\Models\WaveNotification;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Jibiat\Socle\Money;
use Jibiat\Socle\PhoneNumber;
use Throwable;

/**
 * Validation automatique des paiements par lien Wave : le téléphone des paiements (application Passerelle) transmet
 * chaque notification de Wave Business (« Paiement reçu: Awa Koné (0709980885) a payé 5 000F le… »). La facture en
 * attente du même numéro et du même montant est validée seule ; dans le doute (aucune facture, ou plusieurs achats
 * différents), rien n'est validé et le validateur décide comme avant.
 */
class WaveNotifications
{
    /** Une facture attend la notification pendant 48 heures */
    private const WINDOW_HOURS = 48;

    /** Fuseau des heures écrites par Wave dans ses notifications (compte marchand ivoirien) */
    public const WAVE_TIMEZONE = 'Africa/Abidjan';

    /** Relances du validateur après « J'ai payé », tant que le paiement n'est pas décidé (minutes) */
    public const REMINDERS = [5, 15, 30, 60];

    public function __construct(private readonly Billing $billing, private readonly PaymentAlerts $alerts) {}

    /**
     * Notification reçue du téléphone : enregistrée une seule fois, puis rapprochée d'une facture en attente.
     *
     * @param  array{title?: ?string, text: string, posted_at?: ?string, key?: ?string}  $data
     */
    public function receive(array $data): WaveNotification
    {
        $text = Str::limit(trim($data['text']), 497);
        // Android reposte une notification mise à jour avec une autre heure : la clé et le texte suffisent à la reconnaître
        $fingerprint = hash('sha256', ($data['key'] ?? '').'|'.$text);
        if (($known = WaveNotification::query()->where('fingerprint', $fingerprint)->first()) !== null) {
            return $known;
        }

        $parsed = self::parse($text);
        try {
            $notification = WaveNotification::create([
                'fingerprint' => $fingerprint,
                'text' => $text,
                'payer_name' => $parsed['name'] ?? null,
                'payer_phone' => $parsed['phone'] ?? null,
                'amount' => $parsed['amount'] ?? null,
                'posted_at' => self::date($data['posted_at'] ?? null),
                'paid_at' => $parsed['paid_at'] ?? null,
                'outcome' => $parsed === null ? WaveNotification::IGNORED : WaveNotification::UNMATCHED,
            ]);
        } catch (UniqueConstraintViolationException) {
            // Deux envois du téléphone au même instant
            return WaveNotification::query()->where('fingerprint', $fingerprint)->firstOrFail();
        }

        return $parsed === null ? $notification : $this->match($notification);
    }

    /**
     * « Paiement À DISTANCE reçu: Mahamadou Adamu (0709980885) a payé 200F le 06/12/2026 08h45. »
     *
     * @return array{name: string, phone: string, amount: int, paid_at: ?Carbon}|null null : ce n'est pas un paiement reçu
     */
    public static function parse(string $text): ?array
    {
        // Espaces insécables des montants (« 25 000F »)
        $text = preg_replace('/[\x{00A0}\x{202F}\x{2009}]/u', ' ', $text) ?? $text;
        if (! preg_match('/re[çc]u\s*:\s*(?<name>[^()]{1,120}?)\s*\((?<phone>\+?[\d ]{8,20})\)\s*a\s+pay[ée]\s*(?<amount>\d[\d .]*)\s*F(?:CFA)?\b/iu', $text, $m)) {
            return null;
        }
        $amount = (int) preg_replace('/\D/', '', $m['amount']);
        $phone = PhoneNumber::normalize($m['phone']);
        if ($amount <= 0 || $phone === null) {
            return null;
        }
        // « le 06/12/2026 08h45 » : heure du paiement chez Wave (à la minute)
        $paidAt = null;
        if (preg_match('/\ble\s+(\d{1,2})\/(\d{1,2})\/(\d{4})(?:\s+(?:à\s+)?(\d{1,2})\s*[h:]\s*(\d{2}))?/iu', $text, $d) && checkdate((int) $d[2], (int) $d[1], (int) $d[3])
            && (int) ($d[4] ?? 0) < 24 && (int) ($d[5] ?? 0) < 60) {
            $paidAt = Carbon::create((int) $d[3], (int) $d[2], (int) $d[1], (int) ($d[4] ?? 0), (int) ($d[5] ?? 0), 0, self::WAVE_TIMEZONE)->utc();
        }

        return ['name' => trim($m['name']), 'phone' => $phone, 'amount' => $amount, 'paid_at' => $paidAt];
    }

    private function match(WaveNotification $notification): WaveNotification
    {
        // Factures créées avant le paiement, depuis moins de 48 heures. L'heure écrite par Wave fait foi (à la minute :
        // 2 minutes de marge) ; sans elle, l'heure d'arrivée sur le téléphone (10 minutes de marge pour son horloge)
        $paidAt = $notification->paid_at ?? $notification->posted_at ?? now();
        $margin = $notification->paid_at ? 2 : 10;
        $candidates = $this->pending()
            ->where('amount', $notification->amount)
            ->where('created_at', '>=', now()->subHours(self::WINDOW_HOURS))
            ->where('created_at', '<=', $paidAt->copy()->addMinutes($margin))
            ->latest('id')->get()
            ->filter(fn (SubscriptionInvoice $i) => PhoneNumber::normalize($i->raw['payer_phone'] ?? null) === $notification->payer_phone)
            ->values();

        if ($candidates->isEmpty()) {
            return $notification;
        }
        // Le même achat lancé deux fois par la même boutique : c'est un seul paiement, la dernière facture est payée.
        // Deux achats différents (ou deux boutiques) : au validateur de choisir
        if ($candidates->map(fn (SubscriptionInvoice $i) => $i->store_id.'|'.($i->raw['description'] ?? ''))->unique()->count() > 1) {
            $notification->update(['outcome' => WaveNotification::AMBIGUOUS]);

            return $notification;
        }

        $invoice = $this->billing->decide($candidates->first(), true, [
            'validated_by' => 'passerelle', 'wave_notification_id' => $notification->id, 'wave_paid_at' => $notification->paid_at?->toIso8601String(),
        ]);
        if ($invoice->status !== 'paid') {
            return $notification;
        }
        $notification->update(['outcome' => WaveNotification::MATCHED, 'subscription_invoice_id' => $invoice->id]);
        // Les autres factures du même achat n'attendent plus rien
        SubscriptionInvoice::withoutGlobalScopes()->whereKey($candidates->skip(1)->modelKeys())->where('status', 'pending')->update(['status' => 'cancelled']);

        return $notification;
    }

    /**
     * Ce qui fait sonner le téléphone des paiements : les factures déclarées payées (« J'ai payé ») qui attendent
     * encore la décision.
     *
     * @return list<array{id: string, title: string, amount: string, line: string, since: ?string}>
     */
    public function alarms(): array
    {
        return $this->claimed()->map(fn (SubscriptionInvoice $i) => [
            'id' => 'p'.$i->id,
            'title' => 'Paiement Wave à valider',
            'amount' => Money::format($i->amount),
            'line' => trim(($i->store?->name ?? '').' · '.($i->raw['description'] ?? $i->number).' · depuis le '.($i->raw['payer_phone'] ?? '?'), ' ·'),
            'since' => $i->raw['claimed_at'],
        ])->values()->all();
    }

    /**
     * Réponse donnée sur le téléphone des paiements (« p12 » : facture 12). null : cette facture n'attend plus rien.
     */
    public function decide(string $id, bool $received): ?SubscriptionInvoice
    {
        $invoice = $this->pending()->find((int) substr($id, 1));
        if ($invoice === null || $id[0] !== 'p') {
            return null;
        }

        return $this->billing->decide($invoice, $received, ['validated_by' => 'telephone']);
    }

    /**
     * Relances du validateur (chaque minute) : une facture déclarée payée et toujours pas décidée est rappelée 5, 15,
     * 30 et 60 minutes après « J'ai payé ». Renvoie le nombre de relances parties.
     */
    public function remind(): int
    {
        $sent = 0;
        foreach ($this->claimed() as $invoice) {
            $minutes = Carbon::parse($invoice->raw['claimed_at'])->diffInMinutes(now());
            $due = count(array_filter(self::REMINDERS, fn (int $after) => $after <= $minutes));
            $done = collect($invoice->raw['alerts'] ?? [])->where('claimed', true)->count() - 1;
            if ($due > max(0, $done)) {
                try {
                    $this->alerts->alert($invoice, claimed: true);
                    $sent++;
                } catch (Throwable $e) {
                    report($e);
                }
            }
        }

        return $sent;
    }

    /**
     * Dernières notifications reçues, pour la console.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function recent(int $limit = 20): Collection
    {
        return WaveNotification::query()->with(['invoice:id,number,store_id', 'invoice.store:id,name'])->latest('id')->limit($limit)->get()
            ->map(fn (WaveNotification $n) => [
                'id' => $n->id, 'outcome' => $n->outcome, 'text' => $n->text, 'payer_name' => $n->payer_name,
                'payer_phone' => $n->payer_phone ? PhoneNumber::display($n->payer_phone) : null, 'amount' => $n->amount,
                'received_at' => $n->created_at->toIso8601String(),
                'paid_at' => $n->paid_at?->toIso8601String(),
                'invoice' => $n->invoice?->number,
                'store' => $n->invoice?->store?->name,
            ])->values();
    }

    /** Factures par lien Wave en attente */
    private function pending()
    {
        return SubscriptionInvoice::withoutGlobalScopes()->where('provider', 'wave_link')->where('status', 'pending');
    }

    /**
     * Factures déclarées payées depuis moins d'une heure et dix minutes, les plus anciennes d'abord.
     *
     * @return Collection<int, SubscriptionInvoice>
     */
    private function claimed(): Collection
    {
        $since = now()->subMinutes(max(self::REMINDERS) + 10);

        return $this->pending()->where('created_at', '>=', now()->subHours(self::WINDOW_HOURS))->with('store:id,name')->oldest('id')->get()
            ->filter(fn (SubscriptionInvoice $i) => filled($i->raw['claimed_at'] ?? null) && Carbon::parse($i->raw['claimed_at'])->gte($since))
            ->sortBy(fn (SubscriptionInvoice $i) => $i->raw['claimed_at'])->values();
    }

    private static function date(?string $value): ?Carbon
    {
        try {
            return filled($value) ? Carbon::parse($value) : null;
        } catch (Throwable) {
            return null;
        }
    }
}
