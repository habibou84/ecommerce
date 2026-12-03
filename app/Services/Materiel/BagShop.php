<?php

namespace App\Services\Materiel;

use App\Enums\Permission;
use App\Exceptions\BusinessRuleException;
use App\Models\BagOrder;
use App\Models\PlatformSetting;
use App\Models\Store;
use App\Models\User;
use App\Notifications\BagOrderNotice;
use App\Notifications\MaterielOrderToHandle;
use App\Services\Accounts\TeamNotifier;
use App\Services\Billing\BillingSettings;
use App\Services\Catalog\ImageStore;
use App\Support\Tenancy;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Jibiat\Socle\PhoneNumber;
use Throwable;

/**
 * Sachets personnalisés : l'e-commerçant compose son sachet (logo, nom, quelques informations), choisit les formats
 * et les quantités, valide le bon à tirer et paie un acompte par Wave ; la console confirme les paiements et fait
 * avancer la production jusqu'à la livraison. Les prix (par format, dégressifs selon la quantité totale), le taux
 * d'acompte et la quantité minimale sont réglés dans la console.
 */
class BagShop
{
    /** Formats proposés, du plus petit au plus grand */
    public const FORMATS = [
        'S' => ['size' => '20 × 30 cm', 'usage' => 'Bijoux, cosmétiques, accessoires'],
        'M' => ['size' => '30 × 40 cm', 'usage' => 'Vêtements, tissus'],
        'L' => ['size' => '40 × 50 cm', 'usage' => 'Chaussures, articles volumineux'],
    ];

    /** Couleurs du sachet : seul le logo garde la couleur de la marque */
    public const COLORS = ['blanc' => ['label' => 'Blanc', 'hex' => '#FFFFFF'], 'creme' => ['label' => 'Crème', 'hex' => '#F3EFE7'], 'kraft' => ['label' => 'Kraft', 'hex' => '#D8BC94']];

    /** Quantités par format : multiples de ce pas */
    public const STEP = 50;

    /** Étapes que la console fait avancer après l'acompte, dans l'ordre */
    public const FLOW = ['in_production', 'shipping', 'delivered'];

    public function __construct(
        private readonly BillingSettings $billing,
        private readonly TeamNotifier $notifier,
        private readonly ImageStore $images,
    ) {}

    /**
     * @return array{enabled: bool, deposit_rate: int, min_quantity: int, prices: array<string, list<array{from: int, price: int}>>}
     */
    public function settings(): array
    {
        $s = PlatformSetting::group('sachets');
        $prices = json_decode($s['prices'] ?? '{}', true) ?: [];

        return [
            'enabled' => ($s['enabled'] ?? '0') === '1',
            'deposit_rate' => (int) ($s['deposit_rate'] ?? 50),
            'min_quantity' => (int) ($s['min_quantity'] ?? 200),
            'prices' => collect(self::FORMATS)->map(fn ($f, $code) => array_values($prices[$code] ?? []))->all(),
        ];
    }

    /**
     * @param  array{enabled: bool, deposit_rate: int, min_quantity: int, prices: array<string, list<array{from: int, price: int}>>}  $data
     */
    public function updateSettings(array $data): array
    {
        $prices = [];
        foreach (array_keys(self::FORMATS) as $code) {
            $tiers = collect($data['prices'][$code] ?? [])->map(fn ($t) => ['from' => (int) $t['from'], 'price' => (int) $t['price']])
                ->sortBy('from')->values();
            if ($tiers->pluck('from')->duplicates()->isNotEmpty()) {
                throw new BusinessRuleException("Format {$code} : deux paliers commencent à la même quantité.", "prices.{$code}");
            }
            $prices[$code] = $tiers->all();
        }
        if ($data['enabled'] && collect($prices)->every(fn ($t) => $t === [])) {
            throw new BusinessRuleException('Indiquez le prix d\'au moins un format.', 'prices');
        }
        PlatformSetting::put('sachets.enabled', $data['enabled'] ? '1' : '0');
        PlatformSetting::put('sachets.deposit_rate', (string) $data['deposit_rate']);
        PlatformSetting::put('sachets.min_quantity', (string) $data['min_quantity']);
        PlatformSetting::put('sachets.prices', json_encode($prices));

        return $this->settings();
    }

    /**
     * Wave de la plateforme réglé (lien ou QR code) : les acomptes se paient par Wave.
     */
    public function wave(): bool
    {
        return $this->billing->waveLink() !== null || $this->billing->qrUrl() !== null;
    }

    /**
     * Les sachets sont proposés : ouverts dans la console, Wave réglé, au moins un format avec un prix.
     */
    public function open(): bool
    {
        $s = $this->settings();

        return $s['enabled'] && $this->wave() && collect($s['prices'])->contains(fn ($t) => $t !== []);
    }

    /**
     * Formats proposés à l'e-commerçant, avec leurs paliers de prix.
     *
     * @return list<array{code: string, size: string, usage: string, tiers: list<array{from: int, price: int}>}>
     */
    public function formats(): array
    {
        $prices = $this->settings()['prices'];

        return collect(self::FORMATS)->filter(fn ($f, $code) => $prices[$code] !== [])
            ->map(fn ($f, $code) => ['code' => $code] + $f + ['tiers' => $prices[$code]])->values()->all();
    }

    /**
     * Prix d'un sachet d'un format, selon la quantité totale de la commande (palier atteint ; en dessous du premier
     * palier, le prix du premier).
     */
    public function unitPrice(string $format, int $totalQuantity): ?int
    {
        $tiers = $this->settings()['prices'][$format] ?? [];
        if ($tiers === []) {
            return null;
        }
        $reached = collect($tiers)->filter(fn ($t) => $t['from'] <= $totalQuantity)->last() ?? $tiers[0];

        return $reached['price'];
    }

    /**
     * Devis : lignes par format, quantité, total et acompte.
     *
     * @param  list<array{format: string, quantity: int}>  $lines
     * @return array{lines: list<array{format: string, size: string, quantity: int, unit_price: int, total: int}>, quantity: int, total: int, deposit: int}
     */
    public function quote(array $lines): array
    {
        $quantities = collect($lines)->filter(fn ($l) => (int) $l['quantity'] > 0)->groupBy('format')->map(fn ($ls) => (int) $ls->sum('quantity'));
        $quantity = (int) $quantities->sum();
        $priced = [];
        foreach (array_keys(self::FORMATS) as $code) {
            if (! $quantities->has($code)) {
                continue;
            }
            $unit = $this->unitPrice($code, $quantity) ?? throw new BusinessRuleException("Le format {$code} n'est pas proposé.", 'lines');
            $priced[] = ['format' => $code, 'size' => self::FORMATS[$code]['size'], 'quantity' => $quantities[$code], 'unit_price' => $unit, 'total' => $unit * $quantities[$code]];
        }
        if ($quantities->keys()->diff(array_keys(self::FORMATS))->isNotEmpty()) {
            throw new BusinessRuleException('Format inconnu.', 'lines');
        }
        $total = array_sum(array_column($priced, 'total'));

        return ['lines' => $priced, 'quantity' => $quantity, 'total' => $total, 'deposit' => $this->depositFor($total)];
    }

    /**
     * Acompte arrondi à la centaine supérieure, jamais plus que le total.
     */
    public function depositFor(int $total): int
    {
        $rate = $this->settings()['deposit_rate'];

        return min($total, (int) (ceil($total * $rate / 100 / 100) * 100));
    }

    /**
     * Logo envoyé pour les sachets : l'original est gardé tel quel pour l'imprimeur, à côté des aperçus.
     *
     * @return array{path: string, url: string}
     */
    public function storeLogo(Store $store, UploadedFile $file): array
    {
        $stored = $this->images->store($file, $store->id, 'sachets');
        $extension = strtolower($file->getClientOriginalExtension() ?: $file->extension() ?: 'png');
        $extension = in_array($extension, ['png', 'jpg', 'jpeg', 'webp'], true) ? $extension : 'png';
        $this->disk()->putFileAs($stored['path'], $file, "original.{$extension}", 'public');

        return ['path' => $stored['path'], 'url' => $this->images->urls($stored['path'])['medium']];
    }

    /**
     * Bon à tirer validé : la commande est enregistrée, l'acompte est à payer par Wave.
     *
     * @param  array{company: string, tagline?: ?string, social?: ?string, whatsapp?: ?string, bag_color: string, logo_color: string, logo_path?: ?string, lines: list<array{format: string, quantity: int}>, payer_phone: string}  $data
     */
    public function order(Store $store, User $user, array $data): BagOrder
    {
        if (! $this->open()) {
            throw new BusinessRuleException('Les sachets personnalisés ne sont pas proposés pour le moment.');
        }
        foreach ($data['lines'] as $line) {
            if ($line['quantity'] % self::STEP !== 0) {
                throw new BusinessRuleException('Les quantités se commandent par '.self::STEP.'.', 'lines');
            }
        }
        $quote = $this->quote($data['lines']);
        $min = $this->settings()['min_quantity'];
        if ($quote['quantity'] < $min) {
            throw new BusinessRuleException("Commandez au moins {$min} sachets au total.", 'lines');
        }
        $payer = PhoneNumber::normalize($data['payer_phone']) ?? throw new BusinessRuleException('Indiquez le numéro Wave qui va payer.', 'payer_phone');
        $logo = $this->freezeLogo($store, $data['logo_path'] ?? null);

        $order = DB::transaction(function () use ($store, $user, $data, $quote, $payer, $logo) {
            $order = BagOrder::create([
                'store_id' => $store->id, 'user_id' => $user->id, 'status' => 'awaiting_deposit',
                'design' => [
                    'company' => trim($data['company']),
                    'tagline' => filled($data['tagline'] ?? null) ? trim($data['tagline']) : null,
                    'social' => filled($data['social'] ?? null) ? trim($data['social']) : null,
                    'whatsapp' => filled($data['whatsapp'] ?? null) ? trim($data['whatsapp']) : null,
                    'bag_color' => $data['bag_color'],
                    'logo_color' => strtoupper($data['logo_color']),
                    'logo_path' => $logo,
                ],
                'lines' => $quote['lines'], 'quantity' => $quote['quantity'], 'total' => $quote['total'], 'deposit' => $quote['deposit'],
                'deposit_status' => 'unpaid', 'balance_status' => $quote['deposit'] >= $quote['total'] ? 'paid' : 'unpaid',
                'payer_phone' => $payer, 'approved_at' => now(),
            ]);
            $order->forceFill(['number' => 'SAC-'.now()->format('Y').'-'.str_pad((string) $order->id, 6, '0', STR_PAD_LEFT)])->save();

            return $order;
        });
        $this->alert($order, claimed: false);

        return $order;
    }

    /**
     * « J'ai payé » : l'acompte (ou le solde) est annoncé, le validateur est prévenu.
     */
    public function claim(BagOrder $order): BagOrder
    {
        $due = $order->due();
        if ($due === null || $order->{"{$due}_status"} !== 'unpaid') {
            return $order;
        }
        $order->update(["{$due}_status" => 'claimed', "{$due}_claimed_at" => now()]);
        $this->alert($order, claimed: true);

        return $order;
    }

    /**
     * Annulation : par l'e-commerçant tant que l'acompte n'est pas reçu, par la console tant que ce n'est pas livré.
     */
    public function cancel(BagOrder $order, bool $byConsole = false): BagOrder
    {
        if ($order->status === 'cancelled') {
            return $order;
        }
        if ($order->status === 'delivered') {
            throw new BusinessRuleException('Une commande livrée ne s\'annule pas.');
        }
        if (! $byConsole && $order->status !== 'awaiting_deposit') {
            throw new BusinessRuleException('La production a commencé : contactez le support pour annuler.');
        }
        $order->update(['status' => 'cancelled']);
        if ($byConsole) {
            $this->tell($order, 'Commande de sachets annulée', "Votre commande de sachets {$order->number} a été annulée. Contactez le support si vous avez une question.");
        }

        return $order;
    }

    /**
     * Paiement reçu (acompte ou solde), ou cette mention retirée par erreur. L'acompte reçu lance la production.
     */
    public function markPaid(BagOrder $order, string $kind, bool $paid): BagOrder
    {
        if ($order->status === 'cancelled') {
            throw new BusinessRuleException('Cette commande est annulée.');
        }
        if ($kind === 'balance' && $order->deposit_status !== 'paid') {
            throw new BusinessRuleException('Confirmez d\'abord l\'acompte.');
        }
        if (! $paid) {
            if ($kind === 'deposit' && $order->status !== 'in_production') {
                throw new BusinessRuleException('La production est déjà avancée : l\'acompte ne peut plus être retiré.');
            }
            $order->update(["{$kind}_status" => $order->{"{$kind}_claimed_at"} ? 'claimed' : 'unpaid', "{$kind}_paid_at" => null]
                + ($kind === 'deposit' ? ['status' => 'awaiting_deposit'] : []));

            return $order;
        }
        $amount = $kind === 'deposit' ? $order->deposit : $order->balance();
        $order->update(["{$kind}_status" => 'paid', "{$kind}_paid_at" => now()]
            + ($kind === 'deposit' && $order->status === 'awaiting_deposit' ? ['status' => 'in_production'] : []));
        $this->tell($order, $kind === 'deposit' ? 'Acompte reçu : vos sachets sont en production' : 'Solde reçu',
            ($kind === 'deposit' ? "Acompte de {$this->money($amount)} reçu pour la commande {$order->number}. Vos sachets partent en production." : "Solde de {$this->money($amount)} reçu pour la commande {$order->number}. Merci !"));

        return $order;
    }

    /**
     * La console fait avancer la production (en livraison, livrée) ; l'e-commerçant est prévenu.
     */
    public function advance(BagOrder $order, string $status): BagOrder
    {
        $from = array_search($order->status, self::FLOW, true);
        $to = array_search($status, self::FLOW, true);
        if ($from === false || $to === false || $to <= $from) {
            throw new BusinessRuleException('Étape impossible pour cette commande.', 'status');
        }
        $order->update(['status' => $status]
            + ($status === 'shipping' ? ['shipped_at' => now()] : [])
            + ($status === 'delivered' ? ['delivered_at' => now(), 'shipped_at' => $order->shipped_at ?? now()] : []));
        $due = $order->balance_status !== 'paid' && $order->balance() > 0 ? " Solde à payer : {$this->money($order->balance())}." : '';
        $this->tell($order, 'Commande de sachets', match ($status) {
            'shipping' => "Vos sachets ({$order->number}) sont imprimés et en route.{$due}",
            default => "Vos sachets ({$order->number}) sont livrés. Merci !{$due}",
        });

        return $order;
    }

    /**
     * @return array<string, mixed>
     */
    public function present(BagOrder $o, bool $console = false): array
    {
        $design = $o->design;
        $due = $o->due();
        $amount = match ($due) {
            'deposit' => $o->deposit,
            'balance' => $o->balance(),
            default => null,
        };
        $data = [
            'id' => $o->id, 'number' => $o->number, 'status' => $o->status, 'status_label' => BagOrder::STATUSES[$o->status] ?? $o->status,
            'design' => collect($design)->except('logo_path')->all() + [
                'logo_url' => $design['logo_path'] ? $this->images->urls($design['logo_path'])['medium'] : null,
                'bag_hex' => self::COLORS[$design['bag_color']]['hex'] ?? '#FFFFFF',
            ],
            'lines' => $o->lines, 'quantity' => $o->quantity, 'total' => $o->total, 'deposit' => $o->deposit, 'balance' => $o->balance(),
            'deposit_status' => $o->deposit_status, 'deposit_status_label' => BagOrder::PAYMENT_STATUSES[$o->deposit_status],
            'balance_status' => $o->balance_status, 'balance_status_label' => BagOrder::PAYMENT_STATUSES[$o->balance_status],
            'due' => $due === null ? null : [
                'kind' => $due, 'label' => $due === 'deposit' ? 'Acompte' : 'Solde', 'amount' => $amount,
                'claimed' => $o->{"{$due}_status"} === 'claimed',
                'wave_url' => $this->waveUrl($amount), 'wave_qr_url' => $this->billing->qrUrl(),
            ],
            'can_cancel' => $o->status === 'awaiting_deposit',
            'approved_at' => $o->approved_at->toIso8601String(), 'created_at' => $o->created_at->toIso8601String(),
        ];

        return $console ? $data + [
            'store' => $o->store ? ['id' => $o->store->id, 'name' => $o->store->name] : null,
            'payer_phone' => $o->payer_phone ? PhoneNumber::display($o->payer_phone) : null,
            'contact_whatsapp' => $o->payer_phone ? preg_replace('/\D/', '', $o->payer_phone) : null,
            'logo_file_url' => $design['logo_path'] ? $this->printFileUrl($design['logo_path']) : null,
        ] : $data;
    }

    /**
     * Fichier du logo pour l'imprimeur : l'original envoyé, sinon la plus grande déclinaison.
     */
    public function printFileUrl(string $path): string
    {
        foreach (['png', 'jpg', 'jpeg', 'webp'] as $extension) {
            if ($this->disk()->exists("{$path}/original.{$extension}")) {
                return $this->disk()->url("{$path}/original.{$extension}");
            }
        }

        return $this->images->urls($path)['large'];
    }

    /**
     * Logo figé dans la commande : une copie, pour qu'un changement de logo ensuite ne touche pas un sachet validé.
     * Seul un logo de cette boutique est accepté (envoyé pour les sachets, ou celui de la boutique).
     */
    private function freezeLogo(Store $store, ?string $path): ?string
    {
        if (blank($path)) {
            return null;
        }
        if (! str_starts_with($path, "stores/{$store->id}/") || str_contains($path, '..') || ! $this->disk()->exists("{$path}/large.webp")) {
            throw new BusinessRuleException('Logo introuvable : envoyez-le à nouveau.', 'logo_path');
        }
        $copy = $this->images->copy($path, $store->id, 'sachets');
        foreach (['png', 'jpg', 'jpeg', 'webp'] as $extension) {
            if ($this->disk()->exists("{$path}/original.{$extension}")) {
                $this->disk()->copy("{$path}/original.{$extension}", "{$copy}/original.{$extension}");
                $this->disk()->setVisibility("{$copy}/original.{$extension}", 'public');
            }
        }

        return $copy;
    }

    private function waveUrl(int $amount): ?string
    {
        $link = $this->billing->waveLink();

        return match (true) {
            $link === null => null,
            str_contains($link, '{montant}') => str_replace('{montant}', (string) $amount, $link),
            default => $link.(str_contains($link, '?') ? '&' : '?').'amount='.$amount,
        };
    }

    private function tell(BagOrder $order, string $title, string $body): void
    {
        if (($store = $order->store) !== null) {
            $this->notifier->notify($store, Permission::BillingManage->value, new BagOrderNotice($store->id, $title, $body));
        }
    }

    /**
     * E-mail au validateur des paiements de la plateforme (si l'envoi des e-mails est réglé).
     */
    private function alert(BagOrder $order, bool $claimed): void
    {
        $email = $this->billing->validatorEmail();
        $mailer = $this->billing->mailer();
        if ($email === null || $mailer === null) {
            return;
        }
        $due = $order->due() ?? 'deposit';
        try {
            Notification::route('mail', $email)->notifyNow(new MaterielOrderToHandle([
                'number' => $order->number, 'store' => $order->store?->name ?? '—',
                'total' => $this->money($due === 'deposit' ? $order->deposit : $order->balance()).' ('.($due === 'deposit' ? 'acompte' : 'solde').' sur '.$this->money($order->total).')',
                'method' => 'Wave', 'payer' => $order->payer_phone ? PhoneNumber::display($order->payer_phone) : null,
                'lines' => collect($order->lines)->map(fn ($l) => "{$l['quantity']} sachets {$l['format']} ({$l['size']})")->prepend('Sachets personnalisés « '.$order->design['company'].' »')->all(),
                'delivery' => 'Après production', 'console_url' => Tenancy::consoleUrl('/console/sachets'), 'claimed' => $claimed,
            ], $mailer['mailer'], $mailer['from']));
        } catch (Throwable $e) {
            Log::warning('Alerte de commande de sachets non envoyée', ['order' => $order->number, 'error' => $e->getMessage()]);
        }
    }

    private function disk(): Filesystem
    {
        return Storage::disk(config('filesystems.catalog_disk', 'public'));
    }

    private function money(int $amount): string
    {
        return number_format($amount, 0, ',', ' ').' F';
    }
}
