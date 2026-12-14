<?php

namespace App\Http\Controllers\Api\V1\Console;

use App\Enums\StoreStatus;
use App\Http\Controllers\Controller;
use App\Models\AccessoryOrder;
use App\Models\BagOrder;
use App\Models\FeatureOverride;
use App\Models\PlaceReport;
use App\Models\ReferralCommission;
use App\Models\Store;
use App\Models\Subscription;
use App\Models\SubscriptionInvoice;
use App\Models\SupportConversation;
use App\Models\WhatsappAccount;
use App\Services\Platform\BackupStatus;
use App\Services\Platform\Features;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Console › À traiter : tout ce qui attend une action de l'équipe, du plus urgent au moins urgent.
 * Niveaux : urgent (argent ou personne en attente, plateforme en panne), week (à faire cette semaine), info (à voir).
 */
class ConsoleTodoController extends Controller
{
    public const URGENT = 'urgent';

    public const WEEK = 'week';

    public const INFO = 'info';

    public function index(): JsonResponse
    {
        $now = now()->toImmutable();
        $names = fn (Collection $rows) => $rows->filter()->unique()->take(4)->implode(' · ').($rows->filter()->unique()->count() > 4 ? ' …' : '');
        $items = [];
        $add = function (string $key, string $level, int $count, string $title, string $detail, string $href) use (&$items) {
            if ($count > 0) {
                $items[] = compact('key', 'level', 'count', 'title', 'detail', 'href');
            }
        };

        // Finance : paiements Wave annoncés par les boutiques (abonnement, matériel, sachets)
        $wave = SubscriptionInvoice::withoutGlobalScopes()->with('store:id,name')->where('provider', 'wave_link')->where('status', 'pending')->oldest('id')->get();
        $add('wave_payments', self::URGENT, $wave->count(), $wave->count().' paiement(s) Wave à valider',
            $wave->isEmpty() ? '' : 'Le plus ancien : '.($wave->first()->store?->name ?? 'boutique').', '.$wave->first()->created_at->diffForHumans(), '/console/paiements');
        $accessories = AccessoryOrder::with('store:id,name')->where('payment_status', 'claimed')->where('status', '!=', 'cancelled')->oldest('id')->get();
        $add('accessory_payments', self::URGENT, $accessories->count(), $accessories->count().' paiement(s) de matériel à vérifier', $names($accessories->map(fn (AccessoryOrder $o) => $o->store?->name)), '/console/materiel');
        $bags = BagOrder::with('store:id,name')->where('status', '!=', 'cancelled')->where(fn ($q) => $q->where('deposit_status', 'claimed')->orWhere('balance_status', 'claimed'))->oldest('id')->get();
        $add('bag_payments', self::URGENT, $bags->count(), $bags->count().' paiement(s) de sachets à vérifier', $names($bags->map(fn (BagOrder $o) => $o->store?->name)), '/console/sachets');

        // Clients : quelqu'un attend un humain sur le WhatsApp du support
        $help = SupportConversation::whereNotNull('help_requested_at')->oldest('help_requested_at')->get(['contact_name', 'contact', 'help_requested_at']);
        $add('support_help', self::URGENT, $help->count(), $help->count().' personne(s) attendent une réponse sur WhatsApp',
            $help->isEmpty() ? '' : 'Depuis '.$help->first()->help_requested_at->diffForHumans(null, true).' : '.$names($help->map(fn (SupportConversation $c) => $c->contact_name ?: $c->contact)), '/console/whatsapp');

        // Plateforme : planificateur arrêté, sauvegardes en erreur, tâches en échec
        $heartbeat = Cache::get(ConsoleHealthController::HEARTBEAT);
        $add('scheduler', self::URGENT, $heartbeat !== null && Carbon::parse($heartbeat)->gt($now->subMinutes(5)) ? 0 : 1, 'Le planificateur ne tourne plus',
            'Rappels, facturation et fins d\'essai sont à l\'arrêt.', '/console/sante');
        $backups = collect(['nightly' => 'sauvegarde de la nuit', 'offsite' => 'copie hors du serveur', 'restore' => 'test de restauration'])
            ->filter(fn (string $label, string $key) => app(BackupStatus::class)->{$key}()[0] === 'error');
        $add('backups', self::URGENT, $backups->count(), 'Sauvegardes en erreur', ucfirst($backups->implode(', ')).'.', '/console/sante');
        $failed = DB::table('failed_jobs')->count();
        $add('failed_jobs', self::WEEK, $failed, $failed.' tâche(s) en échec', 'À relancer ou à effacer dans Santé.', '/console/sante');

        // Offre : commandes de matériel et de sachets à préparer, commissions à payer, fonctions offertes qui se terminent
        $open = AccessoryOrder::whereNotIn('status', ['delivered', 'cancelled'])->count();
        $add('accessory_orders', self::WEEK, $open, $open.' commande(s) de matériel en cours', 'À préparer, expédier ou livrer.', '/console/materiel');
        $openBags = BagOrder::whereNotIn('status', ['delivered', 'cancelled'])->count();
        $add('bag_orders', self::WEEK, $openBags, $openBags.' commande(s) de sachets en cours', 'À fabriquer ou à livrer.', '/console/sachets');
        $due = ReferralCommission::whereNull('referral_payout_id');
        $partners = (clone $due)->distinct()->count('partner');
        $add('referrals', self::WEEK, $partners, $partners.' partenaire(s) à payer', number_format((int) $due->sum('amount'), 0, ',', ' ').' F de commissions de parrainage.', '/console/parrainage');
        $ending = FeatureOverride::query()->with('store:id,name')->current()->where('state', FeatureOverride::ON)->whereNotNull('until')
            ->where('until', '<=', $now->addDays(7)->toDateString())->orderBy('until')->get();
        $add('feature_offers', self::WEEK, $ending->count(), $ending->count().' fonction(s) offerte(s) se terminent cette semaine',
            $names($ending->map(fn (FeatureOverride $o) => (Features::FEATURES[$o->feature]['label'] ?? $o->feature).' ('.($o->store?->name ?? 'boutique').', '.$o->until->format('d/m').')')),
            $ending->unique('store_id')->count() === 1 ? '/console/boutiques/'.$ending->first()->store_id.'?onglet=fonctions' : '/console/fonctions');

        // Clients : essais qui se terminent, numéros WhatsApp bloqués chez Meta, messages non lus, boutiques qui décrochent
        $trials = Subscription::with('store:id,name')->where('status', 'trialing')->whereBetween('trial_ends_at', [$now, $now->addDays(7)])->orderBy('trial_ends_at')->get();
        $add('trials', self::WEEK, $trials->count(), $trials->count().' essai(s) se terminent cette semaine',
            $names($trials->map(fn (Subscription $s) => ($s->store?->name ?? 'boutique').' ('.$s->trial_ends_at->format('d/m').')')),
            $trials->count() === 1 ? '/console/boutiques/'.$trials->first()->store_id.'?onglet=abonnement' : '/console/boutiques?statut=trial');
        $blocked = WhatsappAccount::withoutGlobalScopes()->with('store:id,name')->whereIn('meta_state', ['blocked', 'partial'])->get();
        $add('whatsapp_blocked', self::WEEK, $blocked->count(), $blocked->count().' numéro(s) WhatsApp de boutiques à débloquer', $names($blocked->map(fn (WhatsappAccount $a) => $a->store?->name)), '/console/whatsapp-boutiques');
        $unread = SupportConversation::where('unread_count', '>', 0)->whereNull('help_requested_at')->count();
        $add('support_unread', self::INFO, $unread, $unread.' conversation(s) WhatsApp non lue(s)', 'Le robot a répondu ; à relire.', '/console/whatsapp');
        $since = $now->subDays(7);
        $dropping = Store::query()->where('status', StoreStatus::Active->value)->where('created_at', '<', $since)
            ->whereHas('orders', fn ($q) => $q->withoutGlobalScopes())
            ->whereDoesntHave('orders', fn ($q) => $q->withoutGlobalScopes()->where('created_at', '>=', $since))->orderBy('name')->limit(20)->get(['id', 'name']);
        $add('dropping', self::INFO, $dropping->count(), $dropping->count().' boutique(s) sans commande depuis 7 jours', $names($dropping->pluck('name')),
            $dropping->count() === 1 ? '/console/boutiques/'.$dropping->first()->id : '/console/boutiques?statut=active');

        // Plateforme : lieux signalés par les boutiques (liste en bas de l'écran)
        $places = PlaceReport::where('status', 'pending')->count();
        $add('place_reports', self::INFO, $places, $places.' lieu(x) signalé(s) à ajouter', 'Communes et quartiers proposés par les boutiques, en bas de cette page.', '/console/a-traiter');

        $order = [self::URGENT => 0, self::WEEK => 1, self::INFO => 2];
        usort($items, fn (array $a, array $b) => $order[$a['level']] <=> $order[$b['level']]);
        $count = fn (string $level) => (int) collect($items)->where('level', $level)->sum('count');

        return response()->json(['data' => $items, 'meta' => [
            'urgent' => $count(self::URGENT), 'week' => $count(self::WEEK), 'info' => $count(self::INFO),
            // Pastille du menu : ce qui demande une action (urgent et semaine)
            'badge' => $count(self::URGENT) + $count(self::WEEK),
            // Pastilles des écrans Paiements et WhatsApp
            'pending_payments' => $wave->count(),
            'unread_messages' => SupportConversation::where('unread_count', '>', 0)->count(),
        ]]);
    }
}
