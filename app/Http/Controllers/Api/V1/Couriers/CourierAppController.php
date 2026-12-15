<?php

namespace App\Http\Controllers\Api\V1\Couriers;

use App\Exceptions\BusinessRuleException;
use App\Http\Controllers\Controller;
use App\Models\CashCollection;
use App\Models\Courier;
use App\Models\CourierAssignment;
use App\Models\CourierEarning;
use App\Models\CourierRemittance;
use App\Models\CourierRemittanceDeclaration;
use App\Models\CustomerAddress;
use App\Models\Order;
use App\Models\OrderReturn;
use App\Models\ParcelLabel;
use App\Models\Scopes\StoreScope;
use App\Models\Shipment;
use App\Models\ShipmentEvent;
use App\Services\Couriers\CourierDays;
use App\Services\Couriers\CourierDesk;
use App\Services\Couriers\CourierPayroll;
use App\Services\Couriers\CourierPoints;
use App\Services\Couriers\MissionResponses;
use App\Services\Couriers\RemittanceDeclarations;
use App\Services\Couriers\SharedCouriers;
use App\Services\Couriers\WaveAtDoor;
use App\Services\Orders\MessageTexts;
use App\Services\Payments\PaymentDesk;
use App\Services\Places\DeliveryRates;
use chillerlan\QRCode\QRCode;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Jibiat\Socle\Money;
use Jibiat\Socle\PhoneNumber;

/**
 * API de l'application livreur (/livreur) : ses missions, leurs étapes, son argent.
 *
 * Un livreur partagé entre plusieurs boutiques (abonnement commun) voit ici ses missions, ses espèces et ses gains
 * de toutes ces boutiques, quelle que soit l'adresse depuis laquelle il ouvre l'application.
 */
class CourierAppController extends Controller
{
    private const ACTIVE = SharedCouriers::ACTIVE_MISSIONS;

    /** Affectations en cours des missions affichées (vue, acceptée) */
    private array $assignments = [];

    public function __construct(private readonly SharedCouriers $shared, private readonly MissionResponses $responses) {}

    public function me(Request $request, CourierPayroll $payroll): JsonResponse
    {
        $courier = $this->courier($request);
        $all = $this->couriers($request);
        $ids = $all->pluck('id');

        return response()->json(['data' => [
            'id' => $courier->id,
            'name' => $courier->name,
            'is_available' => $courier->is_available,
            'store' => ['name' => $courier->store->name, 'phone' => $courier->store->phone],
            'stores' => $all->map(fn (Courier $c) => ['courier_id' => $c->id, 'name' => $c->store->name, 'phone' => $c->store->phone, 'is_available' => $c->is_available])->values(),
            'cash_held' => (int) $all->sum(fn (Courier $c) => $this->shared->held($c)),
            'cash_limit' => $courier->cash_limit,
            // Dernière réponse de la boutique à un versement déclaré (point sur « Ma caisse » tant qu'il ne l'a pas vue)
            'remittance_decided_at' => CourierRemittanceDeclaration::withoutGlobalScope(StoreScope::class)->whereIn('courier_id', $ids)->max('decided_at'),
            // Position envoyée pendant la tournée : une de ses boutiques l'a demandé
            'tracking' => $all->contains(fn (Courier $c) => $c->store->courier_tracking),
            'unpaid' => (int) $all->sum(fn (Courier $c) => $payroll->unpaid($c)),
            'today' => [
                'delivered' => $this->shipments()->whereIn('courier_id', $ids)->whereDate('delivered_at', today())->count(),
                'collected' => (int) CashCollection::withoutGlobalScope(StoreScope::class)->whereIn('courier_id', $ids)->whereDate('collected_at', today())->sum('amount'),
                // Résumé de fin de journée : échecs, argent versé, paie gagnée aujourd'hui
                'failed' => ShipmentEvent::withoutGlobalScope(StoreScope::class)->where('source', 'courier')->whereIn('status', ['failed', 'rescheduled'])
                    ->whereDate('occurred_at', today())->whereIn('shipment_id', $this->shipments()->whereIn('courier_id', $ids)->select('id'))->count(),
                'remitted' => (int) CourierRemittance::withoutGlobalScope(StoreScope::class)->whereIn('courier_id', $ids)->whereDate('received_at', today())->sum('received_amount'),
                'earned' => (int) CourierEarning::withoutGlobalScope(StoreScope::class)->whereIn('courier_id', $ids)->whereDate('created_at', today())->sum('amount'),
            ],
        ]]);
    }

    public function availability(Request $request): JsonResponse
    {
        $ids = $this->couriers($request)->pluck('id');
        // Pour toutes ses boutiques, ou pour une seule (courier_id)
        $data = $request->validate(['is_available' => ['required', 'boolean'], 'courier_id' => ['nullable', 'integer', Rule::in($ids->all())]]);
        Courier::withoutGlobalScope(StoreScope::class)->whereIn('id', isset($data['courier_id']) ? [$data['courier_id']] : $ids)->update(['is_available' => $data['is_available']]);

        return response()->json(['data' => ['is_available' => $data['is_available']]]);
    }

    /**
     * Missions en cours, puis celles terminées aujourd'hui.
     */
    public function missions(Request $request): JsonResponse
    {
        // Jour passé : ce qu'il a fait ce jour-là (lecture seule) et son bilan
        $day = $request->validate(['day' => ['nullable', 'date_format:Y-m-d', 'before:today']])['day'] ?? null;
        if ($day !== null) {
            return $this->pastDay($request, Carbon::parse($day));
        }

        $missions = $this->shipments()->with(['order' => fn ($q) => $q->withoutGlobalScope(StoreScope::class), 'order.store', 'order.place.parent', 'origin' => fn ($q) => $q->withoutGlobalScopes()])->whereIn('courier_id', $this->couriers($request)->pluck('id'))
            ->where(fn ($q) => $q->whereIn('status', self::ACTIVE)->orWhereDate('updated_at', today()))
            ->orderByRaw("CASE status WHEN 'out_for_delivery' THEN 0 WHEN 'in_transit' THEN 1 WHEN 'awaiting_pickup' THEN 2 WHEN 'rescheduled' THEN 3 WHEN 'failed' THEN 4 WHEN 'returning' THEN 5 ELSE 6 END")
            ->orderBy('requested_at')->orderBy('id')->get();

        // Colis pas encore ramassé dont la date est passée : il n'y a plus accès, la boutique choisit une nouvelle date
        $missions = $missions->reject(fn (Shipment $s) => $s->status->value === 'awaiting_pickup' && CourierDays::isOverdue($s))->values();
        $several = $this->couriers($request)->count() > 1;
        $this->responses->markSeen($missions);
        $this->loadAssignments($missions);

        // Avec full=1, le détail de chaque mission en cours : le téléphone le garde pour travailler sans réseau
        if ($request->boolean('full')) {
            return response()->json(['data' => $missions->map(fn (Shipment $s) => in_array($s->status->value, self::ACTIVE, true)
                ? $this->detail($s) : $this->summary($s, $several))]);
        }

        return response()->json(['data' => $missions->map(fn (Shipment $s) => $this->summary($s, $several))]);
    }

    /**
     * Un jour passé : les courses livrées, en échec, retournées ou ramassées ce jour-là, et le bilan du jour.
     */
    private function pastDay(Request $request, Carbon $day): JsonResponse
    {
        $ids = $this->couriers($request)->pluck('id');
        $date = $day->toDateString();
        // Échecs notés par le livreur ce jour-là
        $failed = ShipmentEvent::withoutGlobalScope(StoreScope::class)->where('source', 'courier')->whereIn('status', ['failed', 'rescheduled'])
            ->whereDate('occurred_at', $date)->whereIn('shipment_id', $this->shipments()->whereIn('courier_id', $ids)->select('id'))
            ->pluck('shipment_id')->unique();
        $missions = $this->shipments()->with(['order' => fn ($q) => $q->withoutGlobalScope(StoreScope::class), 'order.store', 'order.place.parent'])
            ->whereIn('courier_id', $ids)
            ->where(fn ($q) => $q->whereDate('delivered_at', $date)->orWhereDate('returned_at', $date)->orWhereDate('picked_up_at', $date)->orWhereIn('id', $failed))
            ->orderBy('id')->get();
        $several = $this->couriers($request)->count() > 1;

        return response()->json([
            'data' => $missions->map(fn (Shipment $s) => $this->summary($s, $several) + [
                // Ce qui s'est passé ce jour-là : range la course dans l'onglet du jour
                'outcome' => match (true) {
                    $s->delivered_at?->toDateString() === $date => 'delivered',
                    $s->returned_at?->toDateString() === $date => 'returned',
                    $failed->contains($s->id) => 'failed',
                    default => 'picked_up',
                },
            ]),
            'meta' => [
                'day' => $date,
                'delivered' => $missions->filter(fn (Shipment $s) => $s->delivered_at?->toDateString() === $date)->count(),
                'failed' => $failed->count(),
                'collected' => (int) CashCollection::withoutGlobalScope(StoreScope::class)->whereIn('courier_id', $ids)->whereDate('collected_at', $date)->sum('amount'),
            ],
        ]);
    }

    public function show(Request $request, int $shipment): JsonResponse
    {
        $mission = $this->mission($request, $shipment);
        $this->responses->markSeen(collect([$mission]));
        $this->loadAssignments(collect([$mission]));

        return response()->json(['data' => $this->detail($mission)]);
    }

    /**
     * Chez le client, le livreur enregistre sa position : elle va sur la commande et sur l'adresse du client, pour
     * placer exactement ses prochaines commandes sur la carte (pour tous les livreurs de la boutique).
     */
    public function savePosition(Request $request, int $shipment): JsonResponse
    {
        $data = $request->validate([
            'latitude' => ['required', 'numeric', 'between:-90,90'],
            'longitude' => ['required', 'numeric', 'between:-180,180'],
            'accuracy' => ['nullable', 'numeric', 'min:0'],
        ]);
        if (($data['accuracy'] ?? 0) > 150) {
            throw new BusinessRuleException('Position trop imprécise ('.(int) $data['accuracy'].' m) : sortez à découvert ou attendez quelques secondes, puis réessayez.', 'latitude');
        }
        $mission = $this->mission($request, $shipment);
        if (in_array($mission->status->value, ['awaiting_pickup', 'cancelled', 'returned', 'lost'], true)) {
            throw new BusinessRuleException('Enregistrez la position une fois chez le client, avec le colis.');
        }
        $order = $mission->order;
        $point = ['latitude' => round((float) $data['latitude'], 6), 'longitude' => round((float) $data['longitude'], 6)];
        SharedCouriers::within($order->store, function () use ($order, $point) {
            $order->forceFill(['shipping_latitude' => $point['latitude'], 'shipping_longitude' => $point['longitude']])->save();
            if ($order->customer_id !== null) {
                $address = CustomerAddress::withoutGlobalScopes()->where('store_id', $order->store_id)->where('customer_id', $order->customer_id)
                    ->where('place_id', $order->shipping_place_id)->where('address_line', $order->shipping_address)->first()
                    ?? new CustomerAddress(['store_id' => $order->store_id, 'customer_id' => $order->customer_id, 'place_id' => $order->shipping_place_id,
                        'address_line' => $order->shipping_address, 'landmark' => $order->shipping_landmark, 'recipient_name' => $order->shipping_name,
                        'phone' => $order->shipping_phone, 'is_default' => false]);
                $address->forceFill($point)->save();
            }
        });

        return response()->json(['data' => SharedCouriers::within($order->store, fn () => $this->summary($mission->load('order.place.parent', 'origin'), true))]);
    }

    /**
     * Le livreur accepte la mission : la boutique le voit.
     */
    public function accept(Request $request, int $shipment): JsonResponse
    {
        $mission = $this->mission($request, $shipment);
        $courier = $this->couriers($request)->firstWhere('id', $mission->courier_id);
        SharedCouriers::within($mission->order->store, fn () => $this->responses->accept($mission, $courier));
        $this->loadAssignments(collect([$mission]));

        return response()->json(['data' => $this->summary($mission, true)]);
    }

    /**
     * Le livreur refuse la mission (avant le ramassage), avec un motif : elle repart vers un autre livreur.
     */
    public function decline(Request $request, int $shipment): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:255']], [], ['reason' => 'motif']);
        $mission = $this->mission($request, $shipment);
        $courier = $this->couriers($request)->firstWhere('id', $mission->courier_id);
        SharedCouriers::within($mission->order->store, fn () => $this->responses->decline($mission, $courier, $data['reason']));

        return response()->json(['message' => 'Course refusée : le marchand est prévenu.']);
    }

    /**
     * Tout ce qu'il faut pour livrer : client, adresse, articles, montant, étapes possibles.
     */
    private function detail(Shipment $mission): array
    {
        $model = SharedCouriers::within($mission->order->store, fn () => $mission->load(['order.items', 'order.place.parent', 'origin']));
        $order = $model->order;

        return $this->summary($model, true) + [
            'store_phone' => $order->store->phone,
            'customer_phone' => $order->shipping_phone ?? $order->customer_phone,
            'customer_phone_display' => PhoneNumber::display($order->shipping_phone ?? $order->customer_phone),
            'customer_phone2' => $order->shipping_phone2,
            'address' => $order->shipping_address,
            'landmark' => $order->shipping_landmark,
            // Point GPS donné par le client (commande en ligne) : itinéraire et ordre de la tournée
            'latitude' => $order->shipping_latitude !== null ? (float) $order->shipping_latitude : null,
            'longitude' => $order->shipping_longitude !== null ? (float) $order->shipping_longitude : null,
            'customer_note' => $order->customer_note,
            'note' => $model->note,
            'pickup' => $model->origin ? ['name' => $model->origin->name, 'address' => $model->origin->address] : null,
            'items' => $order->items->map(fn ($i) => ['label' => $i->label(), 'quantity' => $i->quantity]),
            'requires_code' => $model->delivery_code !== null && ! $order->isExpedition(),
            // Étiquettes pré-imprimées collées sur le colis : le livreur scanne le colis, même sans réseau
            'labels' => ParcelLabel::forStore($order->store_id)->where('order_id', $order->id)->pluck('code')->values(),
            // Expédition : colis à déposer à la gare, compagnies proposées
            'expedition' => $order->isExpedition() ? [
                'city' => $order->expeditionCity?->name,
                'payer' => $order->expedition_payer,
                // Ce que le livreur gagne pour ce dépôt (sa règle de paie) ; le prix convenu avec le client reste au marchand
                'pay' => SharedCouriers::within($order->store, fn () => $model->courier?->payRule?->amountFor(null, true)),
                'companies' => SharedCouriers::within($order->store, fn () => app(DeliveryRates::class)->companies()),
            ] : null,
            'failure_reason' => $model->failure_reason,
            'rescheduled_to' => $model->rescheduled_to?->toDateString(),
            'next_steps' => CourierDesk::nextSteps($model),
            // Échange : articles à reprendre au client en lui remettant le colis
            'take_back' => SharedCouriers::within($order->store, fn () => OrderReturn::forStore($order->store_id)->where('exchange_order_id', $order->id)
                ->where('status', 'pending')->with('items.orderItem')->get()
                ->flatMap(fn (OrderReturn $r) => $r->items->map(fn ($l) => ['label' => $l->orderItem?->label(), 'quantity' => $l->quantity]))->values()),
            // Message « livreur en route » : envoyé par la boutique, réponse du client, ou à envoyer soi-même
            'customer_notified_at' => $model->customer_notified_at?->toIso8601String(),
            'customer_response' => $model->customer_response,
            'customer_response_at' => $model->customer_response_at?->toIso8601String(),
            'notify_url' => 'https://wa.me/'.ltrim((string) ($order->shipping_phone ?? $order->customer_phone), '+').'?text='
                .rawurlencode(SharedCouriers::within($order->store, fn () => app(MessageTexts::class)->render($order, 'courier_on_the_way'))),
            // Reste à payer (0 si le client a payé en ligne, à la porte ou avant) et paiement à la porte possible
            'amount_due' => $order->amountDue(),
            'door_payment' => $order->amountDue() > 0 && SharedCouriers::within($order->store, fn () => app(PaymentDesk::class)->availableMethods($order->store)) !== [],
            // Wave de la boutique : QR code à faire scanner, puis attente de la validation du marchand
            'wave_door' => SharedCouriers::within($order->store, fn () => $this->waveState($order)),
        ];
    }

    /**
     * Tournée du jour : ordre des arrêts choisi par le livreur (ses missions en cours, dans l'ordre donné).
     */
    public function route(Request $request): JsonResponse
    {
        $data = $request->validate(['ids' => ['required', 'array', 'max:200'], 'ids.*' => ['integer', 'distinct']]);
        $missions = $this->shipments()->whereIn('courier_id', $this->couriers($request)->pluck('id'))->whereIn('status', self::ACTIVE)
            ->whereIn('id', $data['ids'])->pluck('id')->all();

        foreach (array_values(array_intersect($data['ids'], $missions)) as $i => $id) {
            $this->shipments()->whereKey($id)->update(['route_position' => $i + 1]);
        }

        return response()->json(['data' => ['saved' => count($missions)]]);
    }

    /**
     * Position du livreur pendant sa tournée, gardée pour les boutiques qui l'ont activé (la dernière seulement).
     */
    public function location(Request $request): JsonResponse
    {
        $data = $request->validate(['latitude' => ['required', 'numeric', 'between:-90,90'], 'longitude' => ['required', 'numeric', 'between:-180,180']]);
        $ids = $this->couriers($request)->filter(fn (Courier $c) => $c->store->courier_tracking)->pluck('id');
        Courier::withoutGlobalScope(StoreScope::class)->whereIn('id', $ids)
            ->update(['last_latitude' => $data['latitude'], 'last_longitude' => $data['longitude'], 'last_located_at' => now()]);

        return response()->json(['data' => ['shared' => $ids->isNotEmpty()]]);
    }

    /**
     * Paiement à la porte : lien de paiement mobile money (Wave, Orange Money…) à faire scanner au client (QR code)
     * ou à lui envoyer ; la commande passe à « payée » dès que le prestataire confirme, sans espèces à rapporter.
     */
    public function doorPayment(Request $request, int $shipment, PaymentDesk $payments): JsonResponse
    {
        $mission = $this->mission($request, $shipment);
        if (! in_array($mission->status->value, ['in_transit', 'out_for_delivery', 'rescheduled', 'failed'], true)) {
            throw new BusinessRuleException('Le paiement à la porte se fait pendant la livraison.');
        }
        $order = $mission->order;
        $courier = $this->couriers($request)->firstWhere('id', $mission->courier_id);
        $link = SharedCouriers::within($order->store, fn () => $payments->createLink($order, null, 'Paiement à la livraison', $courier->user, 24));
        $url = $order->store->url('/payer/'.$link->token);
        $text = 'Bonjour'.($order->customer_name ? ' '.Str::before($order->customer_name, ' ') : '').", voici le lien pour payer votre commande {$order->reference()} chez {$order->store->name} (".Money::format($link->amount).") : {$url}";
        $phone = ltrim((string) ($order->shipping_phone ?? $order->customer_phone), '+');

        return response()->json(['data' => [
            'url' => $url,
            'amount' => $link->amount,
            'qr' => (new QRCode)->render($url),
            'whatsapp_url' => 'https://wa.me/'.$phone.'?text='.rawurlencode($text),
            'sms_url' => 'sms:+'.$phone.'?body='.rawurlencode($text),
        ]], 201);
    }

    /**
     * Paiement Wave sur le compte de la boutique : QR code du lien Wave du marchand, montant déjà rempli.
     */
    public function waveQr(Request $request, int $shipment, WaveAtDoor $wave): JsonResponse
    {
        $mission = $this->mission($request, $shipment);

        return response()->json(['data' => SharedCouriers::within($mission->order->store, fn () => $wave->qr($mission))]);
    }

    /**
     * « Le client a payé » : la boutique est prévenue et vérifie dans son Wave ; le livreur attend sa réponse.
     */
    public function waveDeclare(Request $request, int $shipment, WaveAtDoor $wave): JsonResponse
    {
        $mission = $this->mission($request, $shipment);
        $courier = $this->couriers($request)->firstWhere('id', $mission->courier_id);
        SharedCouriers::within($mission->order->store, fn () => $wave->declare($mission, $courier));

        return response()->json(['data' => $this->detail($mission->fresh())], 201);
    }

    /**
     * Le client paie finalement en espèces : la demande de validation est retirée.
     */
    public function waveWithdraw(Request $request, int $shipment, WaveAtDoor $wave): JsonResponse
    {
        $mission = $this->mission($request, $shipment);
        SharedCouriers::within($mission->order->store, fn () => $wave->withdraw($mission));

        return response()->json(['data' => $this->detail($mission->fresh())]);
    }

    /**
     * @return array{available: bool, pending: ?array{amount: int, declared_at: string}, refused: bool}
     */
    private function waveState(Order $order): array
    {
        $wave = app(WaveAtDoor::class);
        $pending = $wave->pending($order);

        return [
            'available' => $wave->available($order),
            'pending' => $pending ? ['amount' => $pending->amount, 'declared_at' => $pending->created_at->toIso8601String()] : null,
            'refused' => $order->amountDue() > 0 && $wave->refused($order) !== null,
        ];
    }

    public function step(Request $request, int $shipment, CourierDesk $desk): JsonResponse
    {
        $data = $request->validate([
            'status' => ['required', Rule::in(['in_transit', 'out_for_delivery', 'delivered', 'failed', 'returning'])],
            'code' => ['nullable', 'string', 'max:10'],
            'payment_method' => ['nullable', 'string', 'max:20'],
            'collected_amount' => ['nullable', 'integer', 'min:0'],
            'reason' => ['nullable', 'string', 'max:255'],
            'rescheduled_to' => ['nullable', 'date'],
            'note' => ['nullable', 'string', 'max:255'],
            'photo' => ['nullable', 'file', 'image', 'max:8192'],
            // Expédition : dépôt à la gare (compagnie, frais payés, ticket, avancés de sa poche)
            'expedition_company' => ['nullable', 'string', 'max:60'],
            'expedition_fee' => ['nullable', 'integer', 'min:0', 'max:1000000'],
            'expedition_ticket' => ['nullable', 'string', 'max:60'],
            'expedition_advanced' => ['nullable', 'boolean'],
            // Étape faite sans réseau : identifiant donné par le téléphone et heure réelle de l'étape
            'offline_id' => ['nullable', 'uuid'],
            'occurred_at' => ['nullable', 'date'],
        ], [], ['code' => 'code', 'reason' => 'motif', 'photo' => 'photo']);

        // La mission peut appartenir à une autre de ses boutiques : elle avance dans le contexte de cette boutique
        $mission = $this->mission($request, $shipment);
        $courier = $this->couriers($request)->firstWhere('id', $mission->courier_id);

        // Étape renvoyée par le téléphone (réponse perdue en route) : déjà enregistrée, rien ne se refait
        $replay = isset($data['offline_id']) ? 'courier-step:'.$courier->user_id.':'.$data['offline_id'] : null;
        if ($replay !== null && Cache::has($replay)) {
            return response()->json(['data' => $this->summary($mission, true)]);
        }
        // Heure réelle de l'étape, jamais dans le futur ni plus de trois jours en arrière
        if (isset($data['occurred_at'])) {
            $data['occurred_at'] = Carbon::parse($data['occurred_at'])->max(now()->subDays(3))->min(now())->toIso8601String();
        }

        $model = SharedCouriers::within($mission->order->store, fn () => $desk->update($mission, $courier, $data['status'], $data, $request->file('photo')));
        if ($replay !== null) {
            Cache::put($replay, $model->id, now()->addDays(7));
        }

        return response()->json(['data' => $this->summary($model, true)]);
    }

    /**
     * Ses encaissements non versés et ses derniers versements.
     */
    public function cash(Request $request): JsonResponse
    {
        $all = $this->couriers($request);
        $ids = $all->pluck('id');
        $several = $all->count() > 1;

        return response()->json(['data' => [
            'held' => (int) $all->sum(fn (Courier $c) => $this->shared->held($c)),
            'collections' => CashCollection::withoutGlobalScope(StoreScope::class)->with(['shipment' => fn ($q) => $q->withoutGlobalScope(StoreScope::class), 'shipment.order' => fn ($q) => $q->withoutGlobalScope(StoreScope::class), 'shipment.order.store'])
                ->whereIn('courier_id', $ids)->whereNull('remittance_id')->where('method', 'cash')->orderByDesc('collected_at')->get()
                ->map(fn ($c) => ['reference' => $c->shipment->order->reference(), 'store' => $several ? $c->shipment->order->store->name : null, 'amount' => $c->amount, 'collected_at' => $c->collected_at->toIso8601String()]),
            'remittances' => CourierRemittance::withoutGlobalScope(StoreScope::class)->whereIn('courier_id', $ids)->latest('received_at')->limit(10)->get()
                ->map(fn ($r) => ['received_amount' => $r->received_amount, 'difference' => $r->difference, 'received_at' => $r->received_at->toIso8601String()]),
            // Espèces par boutique (à qui verser) et versements déclarés
            'stores' => $all->map(fn (Courier $c) => ['courier_id' => $c->id, 'store' => $c->store->name, 'held' => $this->shared->held($c)])->values(),
            'declarations' => CourierRemittanceDeclaration::withoutGlobalScope(StoreScope::class)->with(['courier.store', 'remittance'])->whereIn('courier_id', $ids)
                ->latest('id')->limit(10)->get()->map(fn ($d) => $this->declaration($d, $several)),
        ]]);
    }

    /**
     * Le livreur déclare un versement à une de ses boutiques (espèces remises, ou envoi mobile money avec la référence).
     */
    public function declareRemittance(Request $request, RemittanceDeclarations $declarations): JsonResponse
    {
        $all = $this->couriers($request);
        $data = $request->validate([
            'courier_id' => ['nullable', 'integer', Rule::in($all->pluck('id')->all())],
            'amount' => ['required', 'integer', 'min:1', 'max:100000000'],
            'method' => ['required', Rule::in(array_keys(CourierRemittanceDeclaration::METHODS))],
            'reference' => ['nullable', 'string', 'max:80'],
            'note' => ['nullable', 'string', 'max:255'],
            'photo' => ['nullable', 'file', 'image', 'max:8192'],
        ], [], ['amount' => 'montant', 'reference' => 'référence', 'photo' => 'photo']);

        $courier = $all->firstWhere('id', $data['courier_id'] ?? $this->courier($request)->id);
        $declaration = SharedCouriers::within($courier->store, fn () => $declarations->declare($courier, $data, $request->file('photo')));

        return response()->json(['data' => $this->declaration($declaration->setRelation('courier', $courier), true)], 201);
    }

    public function earnings(Request $request, CourierPayroll $payroll): JsonResponse
    {
        $all = $this->couriers($request);
        $names = $all->mapWithKeys(fn (Courier $c) => [$c->id => $c->store->name]);
        $several = $all->count() > 1;

        return response()->json(['data' => [
            'unpaid' => (int) $all->sum(fn (Courier $c) => $payroll->unpaid($c)),
            'lines' => CourierEarning::withoutGlobalScope(StoreScope::class)->with(['shipment' => fn ($q) => $q->withoutGlobalScope(StoreScope::class), 'shipment.order' => fn ($q) => $q->withoutGlobalScope(StoreScope::class), 'shipment.order.store'])
                ->whereIn('courier_id', $all->pluck('id'))->whereNull('payout_id')->latest('id')->limit(100)->get()
                ->map(fn ($e) => ['type_label' => CourierEarning::TYPES[$e->type] ?? $e->type, 'amount' => $e->amount, 'reference' => $e->shipment?->reference(),
                    'store' => $several ? $names[$e->courier_id] : null, 'created_at' => $e->created_at->toIso8601String()]),
        ]]);
    }

    /**
     * @param  Collection<int, Shipment>  $missions
     */
    private function loadAssignments(Collection $missions): void
    {
        $this->assignments = CourierAssignment::withoutGlobalScope(StoreScope::class)->whereIn('shipment_id', $missions->pluck('id'))
            ->where('status', 'assigned')->get()->keyBy('shipment_id')->all();
    }

    private function declaration(CourierRemittanceDeclaration $d, bool $withStore): array
    {
        return [
            'id' => $d->id,
            'store' => $withStore ? $d->courier->store->name : null,
            'amount' => $d->amount,
            'method' => $d->method,
            'method_label' => CourierRemittanceDeclaration::METHODS[$d->method],
            'reference' => $d->reference,
            'status' => $d->status,
            'received_amount' => $d->remittance?->received_amount,
            'difference' => $d->remittance?->difference,
            'reject_reason' => $d->reject_reason,
            'created_at' => $d->created_at->toIso8601String(),
        ];
    }

    private function courier(Request $request): Courier
    {
        return $request->attributes->get('courier');
    }

    /**
     * Ses fiches de livreur : celle de la boutique de l'adresse et celles de toutes ses autres boutiques (du même
     * commerçant ou non) — son espace livreur réunit leurs courses ; l'argent reste séparé par boutique.
     *
     * @return Collection<int, Courier>
     */
    private function couriers(Request $request): Collection
    {
        if (! $request->attributes->has('couriers')) {
            $request->attributes->set('couriers', $this->shared->ofPerson($this->courier($request)));
        }

        return $request->attributes->get('couriers');
    }

    /**
     * Livraisons de toutes ses boutiques (le filtre automatique sur la boutique de l'adresse est levé).
     */
    private function shipments(): Builder
    {
        return Shipment::withoutGlobalScope(StoreScope::class);
    }

    private function mission(Request $request, int $id): Shipment
    {
        return $this->shipments()->with(['order' => fn ($q) => $q->withoutGlobalScope(StoreScope::class), 'order.store'])
            ->whereIn('courier_id', $this->couriers($request)->pluck('id'))->findOrFail($id);
    }

    private function summary(Shipment $s, bool $withStore = false): array
    {
        $order = $s->order;

        return [
            'store' => $withStore ? $order->store->name : null,
            'id' => $s->id,
            'reference' => $s->reference(),
            'status' => $s->status->value,
            'status_label' => $s->status->label(),
            'customer_name' => $order->shipping_name ?? $order->customer_name,
            'place' => $order->shipping_place_label,
            'expedition_city' => $order->isExpedition() ? $order->expeditionCity?->name : null,
            'cod_amount' => $s->cod_amount,
            'customer_response' => $s->customer_response,
            'collected_amount' => $s->collected_amount,
            'attempts_count' => $s->attempts_count,
            'scheduled_date' => $order->scheduled_date?->toDateString(),
            'rescheduled_to' => $s->rescheduled_to?->toDateString(),
            // Tournée : commune et quartier pour regrouper les arrêts, ordre choisi par le livreur
            'commune' => $order->place ? ($order->place->type === 'neighborhood' ? $order->place->parent?->name : $order->place->name) : null,
            'route_position' => $s->route_position,
            // Réponse du livreur : à accepter tant qu'il n'a ni accepté ni récupéré le colis
            'acceptance' => isset($this->assignments[$s->id]) ? ($this->assignments[$s->id]->accepted_at ? 'accepted' : 'pending') : null,
            'assigned_at' => isset($this->assignments[$s->id]) ? $this->assignments[$s->id]->assigned_at->toIso8601String() : null,
            // Jour de la course (date de report, sinon date de livraison ; sans date : aujourd'hui) et ses onglets
            'due_day' => (CourierDays::dueDay($s) ?? today())->toDateString(),
            // Date passée sans livraison : la boutique doit choisir une nouvelle date, il n'y touche plus
            'overdue' => CourierDays::isOverdue($s),
            // Échec sans nouvelle date : en attente de la décision de la boutique (relivrer ou retour)
            'awaiting_decision' => $s->status->value === 'failed',
            // Carte de la tournée : point de la course (exact, ou centre du quartier) et point de départ (lieu de ramassage)
            'point' => CourierPoints::of($s),
            'origin_point' => $s->origin?->latitude !== null ? ['lat' => $s->origin->latitude, 'lng' => $s->origin->longitude, 'name' => $s->origin->name] : null,
            // Envoi automatique avec délai : sans réponse avant cette heure, la course passe au livreur suivant
            'answer_by' => $this->answerBy($s),
        ];
    }

    private function answerBy(Shipment $s): ?string
    {
        $assignment = $this->assignments[$s->id] ?? null;
        $store = $s->order->store;
        if ($assignment === null || $assignment->accepted_at !== null || $s->status->value !== 'awaiting_pickup'
            || $store->assignment_mode !== 'auto' || ! $store->mission_timeout_minutes) {
            return null;
        }

        return $assignment->assigned_at->copy()->addMinutes($store->mission_timeout_minutes)->toIso8601String();
    }
}
