<?php

namespace Tests\Feature\Couriers;

use App\Enums\OrderStatus;
use App\Enums\PaymentKind;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\Role;
use App\Models\CashCollection;
use App\Models\Courier;
use App\Models\CourierEarning;
use App\Models\CourierPayRule;
use App\Models\DeliveryZone;
use App\Models\Order;
use App\Models\ParcelLabel;
use App\Models\Payment;
use App\Models\PaymentAccount;
use App\Models\PaymentLink;
use App\Models\Place;
use App\Models\Plan;
use App\Models\Product;
use App\Models\Shipment;
use App\Models\StockLevel;
use App\Models\Store;
use App\Models\Subscription;
use App\Models\User;
use App\Models\WhatsappAccount;
use App\Services\Catalog\CatalogWriter;
use App\Services\Orders\OrderAlerts;
use App\Services\Orders\OrderDesk;
use App\Services\Orders\OrderDocuments;
use App\Services\Orders\ParcelLabels;
use App\Services\Places\PlaceLocator;
use App\Services\Places\Places;
use App\Services\WhatsApp\CustomerMessenger;
use Illuminate\Http\UploadedFile;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Jibiat\Socle\Money;
use Jibiat\Socle\PhoneNumber;
use Tests\TestCase;

class CourierTest extends TestCase
{
    private Store $store;

    private Product $robe;

    protected function setUp(): void
    {
        parent::setUp();
        // Avant l'heure limite (14 h) : les commandes du jour se livrent le jour même, quelle que soit l'heure des tests
        $this->travelTo(today()->setTime(10, 0));
        Storage::fake('local');
        $this->store = $this->createStore(['slug' => 'awa', 'name' => 'Awa Mode']);
        // Offre Pro : jusqu'à 5 livreurs (l'offre gratuite n'en permet qu'un)
        Subscription::create(['store_id' => $this->store->id, 'plan_id' => Plan::where('code', 'pro')->value('id'), 'status' => 'active', 'billing_cycle' => 'monthly', 'current_period_start' => now(), 'current_period_end' => now()->addMonth()]);
        app(Places::class)->provisionDefaultZone($this->store);
        $this->robe = app(CatalogWriter::class)->save($this->store, null, [
            'title' => 'Robe wax', 'variants' => [['price' => 15000, 'on_hand' => 5]],
        ]);
        $this->actingAs($this->store->owner);
    }

    private function zone(): DeliveryZone
    {
        return DeliveryZone::forStore($this->store->id)->sole();
    }

    /**
     * Livreur ajouté puis inscrit par son lien d'invitation (nouveau compte, code SMS).
     */
    private function onboardCourier(string $phone = '0102030405', string $name = 'Koffi', array $extra = []): array
    {
        $created = $this->storeApi($this->store, 'POST', 'couriers', ['name' => $name, 'phone' => $phone, 'place_ids' => [$this->zone()->places()->value('places.id')], ...$extra])->assertCreated();
        $token = basename($created->json('invitation_url'));

        $this->logout();
        $start = $this->storeApi($this->store, 'POST', "invitations/{$token}/accept", ['name' => $name, 'password' => 'motdepasse'])->assertStatus(202)->json();
        $this->storeApi($this->store, 'POST', "verifications/{$start['verification']['token']}/confirm", ['code' => $start['demo_code']])
            ->assertOk()->assertJsonPath('redirect', '/livreur');

        $courier = Courier::findOrFail($created->json('data.id'));
        $user = $courier->user;
        $this->logout();
        $this->actingAs($this->store->owner);

        return [$courier, $user];
    }

    private function order(): Order
    {
        return app(OrderDesk::class)->create($this->store, [
            'source' => 'whatsapp', 'customer_name' => 'Fatou Diallo', 'customer_phone' => '+2250506070809',
            'delivery_method' => 'delivery', 'shipping_place_id' => Place::whereNull('store_id')->where('name', 'Angré')->value('id'),
            'shipping_address' => 'Cité Arcades', 'confirmed' => true,
            'items' => [['variant_id' => $this->robe->variants[0]->id, 'quantity' => 2]],
        ], $this->store->owner);
    }

    private function assign(Order $order, Courier $courier): Shipment
    {
        $id = $this->storeApi($this->store, 'POST', "orders/{$order->id}/shipments", ['courier_id' => $courier->id])->assertCreated()->json('data.id');

        return Shipment::findOrFail($id);
    }

    private function asCourier(User $user): void
    {
        $this->logout();
        $this->actingAs($user);
    }

    private function step(Shipment $shipment, array $data): TestResponse
    {
        return $this->storeApi($this->store, 'POST', "courier/missions/{$shipment->id}/steps", $data);
    }

    private function stock(): array
    {
        $level = StockLevel::where('variant_id', $this->robe->variants[0]->id)->first();

        return [$level->on_hand, $level->reserved];
    }

    public function test_a_courier_is_invited_and_lands_on_the_courier_app(): void
    {
        [$courier, $user] = $this->onboardCourier();

        $this->assertSame(['active', $user->id], [$courier->status, $courier->user_id]);
        $this->assertSame([$this->zone()->places()->value('places.id')], $courier->places->pluck('id')->all());

        $this->asCourier($user);
        $this->storeApi($this->store, 'GET', 'courier/me')->assertOk()->assertJsonPath('data.name', 'Koffi')->assertJsonPath('data.cash_held', 0);
        $this->storeApi($this->store, 'GET', 'auth/me')->assertOk()->assertJsonPath('data.role.value', 'courier')->assertJsonPath('data.permissions', []);
        // Le livreur n'accède pas à la gestion
        $this->storeApi($this->store, 'GET', 'orders')->assertForbidden();
        $this->storeApi($this->store, 'GET', 'couriers')->assertForbidden();

        $this->storeApi($this->store, 'PATCH', 'courier/availability', ['is_available' => false])->assertOk();
        $this->assertFalse($courier->fresh()->is_available);
    }

    public function test_payment_at_the_door_by_mobile_money(): void
    {
        [$courier, $user] = $this->onboardCourier();
        $order = $this->order();
        $shipment = $this->assign($order, $courier);

        $this->asCourier($user);
        $this->step($shipment, ['status' => 'in_transit'])->assertOk();
        // Pas de compte de paiement en ligne : pas de paiement à la porte
        $this->storeApi($this->store, 'GET', "courier/missions/{$shipment->id}")->assertJsonPath('data.door_payment', false)->assertJsonPath('data.amount_due', $order->total);
        $this->storeApi($this->store, 'POST', "courier/missions/{$shipment->id}/door-payment")->assertStatus(422);

        PaymentAccount::create(['store_id' => $this->store->id, 'provider' => 'wave', 'credentials' => ['api_key' => 'k', 'webhook_secret' => 's'], 'status' => 'active'])
            ->routes()->create(['store_id' => $this->store->id, 'method' => 'wave', 'priority' => 1]);
        $this->storeApi($this->store, 'GET', "courier/missions/{$shipment->id}")->assertJsonPath('data.door_payment', true);
        $door = $this->storeApi($this->store, 'POST', "courier/missions/{$shipment->id}/door-payment")->assertCreated()
            ->assertJsonPath('data.amount', $order->total)->json('data');
        $this->assertStringStartsWith('data:image/svg+xml;base64,', $door['qr']);
        $this->assertStringStartsWith('https://wa.me/2250506070809?text=', $door['whatsapp_url']);
        $link = PaymentLink::sole();
        $this->assertSame([$this->store->url('/payer/'.$link->token), 'open', $user->id], [$door['url'], $link->status, $link->created_by]);
        $this->get($door['url'])->assertOk();

        // Le client paie par Wave (confirmé par le prestataire) : plus rien à encaisser, pas d'espèces chez le livreur
        app(OrderDesk::class)->recordPayment($order->fresh(), ['amount' => $order->total, 'method' => PaymentMethod::Wave, 'kind' => PaymentKind::Online], null);
        $this->storeApi($this->store, 'GET', "courier/missions/{$shipment->id}")->assertJsonPath('data.amount_due', 0)->assertJsonPath('data.door_payment', false);
        $this->step($shipment, ['status' => 'out_for_delivery'])->assertOk();
        $this->step($shipment, ['status' => 'delivered', 'collected_amount' => 0])->assertOk();

        $this->assertSame(OrderStatus::Completed, $order->fresh()->status);
        $this->assertSame(0, CashCollection::count());
        $this->storeApi($this->store, 'GET', 'courier/me')->assertJsonPath('data.cash_held', 0);
    }

    public function test_wave_at_the_door_is_paid_on_the_shop_account_and_validated_by_the_shop(): void
    {
        [$courier, $user] = $this->onboardCourier();
        $order = $this->order();
        $shipment = $this->assign($order, $courier);
        $mission = "courier/missions/{$shipment->id}";

        $this->asCourier($user);
        $this->step($shipment, ['status' => 'in_transit'])->assertOk();
        // Plus de déclaration à la main : « payé par Wave » sur parole est refusé
        foreach (['wave', 'orange_money', 'mtn_momo', 'moov_money'] as $method) {
            $this->step($shipment, ['status' => 'delivered', 'code' => $shipment->delivery_code, 'payment_method' => $method])->assertStatus(422);
        }
        $this->assertSame(0, Payment::count());
        // Pas de lien Wave : pas de paiement Wave à la porte
        $this->storeApi($this->store, 'GET', $mission)->assertJsonPath('data.wave_door.available', false);
        $this->storeApi($this->store, 'POST', "{$mission}/wave-payment")->assertStatus(422);

        $this->store->forceFill(['wave_link' => 'https://pay.wave.com/m/M_ci_abc/c/ci/'])->save();
        $this->storeApi($this->store, 'GET', $mission)->assertJsonPath('data.wave_door.available', true)->assertJsonPath('data.wave_door.pending', null);
        $qr = $this->storeApi($this->store, 'POST', "{$mission}/wave-payment")->assertOk()->assertJsonPath('data.amount', $order->total)->json('data');
        $this->assertSame('https://pay.wave.com/m/M_ci_abc/c/ci/?amount='.$order->total, $qr['url']);
        $this->assertStringStartsWith('data:image/svg+xml;base64,', $qr['qr']);
        $this->assertSame(0, Payment::count());

        // « Le client a payé » : rien n'est payé, la boutique est prévenue, le livreur ne peut pas livrer
        $this->storeApi($this->store, 'POST', "{$mission}/wave-payment/declare")->assertCreated()
            ->assertJsonPath('data.wave_door.pending.amount', $order->total)->assertJsonPath('data.amount_due', $order->total);
        $this->storeApi($this->store, 'POST', "{$mission}/wave-payment/declare")->assertCreated();
        $this->assertSame(['pending', 'wave_door', $order->total], [Payment::sole()->status, Payment::sole()->provider, Payment::sole()->amount]);
        $this->assertSame(PaymentStatus::Unpaid, $order->fresh()->payment_status);
        $this->assertNotNull($this->store->owner->notifications()->get()->first(fn ($n) => ($n->data['kind'] ?? null) === 'order_alert_wave_door'));
        $this->step($shipment, ['status' => 'delivered', 'code' => $shipment->delivery_code, 'payment_method' => 'cash'])->assertStatus(422);

        // La boutique ne voit pas le paiement : le livreur le sait, la commande reste à encaisser
        $this->asCourier($this->store->owner);
        $this->storeApi($this->store, 'GET', "orders/{$order->id}")->assertJsonPath('data.wave_door.amount', $order->total)->assertJsonPath('data.wave_door.courier', $user->name);
        $this->assertSame(1, OrderAlerts::proofs(Order::query())->count());
        $this->storeApi($this->store, 'POST', "orders/{$order->id}/wave-door/reject")->assertOk()->assertJsonPath('data.wave_door', null);
        $this->storeApi($this->store, 'POST', "orders/{$order->id}/wave-door/accept")->assertStatus(422);
        $this->asCourier($user);
        $this->storeApi($this->store, 'GET', $mission)->assertJsonPath('data.wave_door.refused', true)->assertJsonPath('data.wave_door.pending', null)->assertJsonPath('data.amount_due', $order->total);

        // Le client repaie, la boutique valide : la commande est payée, le livreur n'a rien à encaisser
        $this->storeApi($this->store, 'POST', "{$mission}/wave-payment/declare")->assertCreated();
        $this->asCourier($this->store->owner);
        $this->storeApi($this->store, 'POST', "orders/{$order->id}/wave-door/accept")->assertOk()->assertJsonPath('data.wave_door', null)->assertJsonPath('data.payment_status', 'paid');
        $this->asCourier($user);
        $this->storeApi($this->store, 'GET', $mission)->assertJsonPath('data.amount_due', 0)->assertJsonPath('data.wave_door.refused', false);
        $this->step($shipment, ['status' => 'delivered', 'code' => $shipment->delivery_code])->assertOk();

        $this->assertSame(OrderStatus::Completed, $order->fresh()->status);
        $this->assertSame($order->total, $order->fresh()->amount_paid);
        $this->assertSame([PaymentKind::CodMobile, PaymentMethod::Wave], [Payment::where('status', 'succeeded')->sole()->kind, Payment::where('status', 'succeeded')->sole()->method]);
        // Rien en espèces chez le livreur
        $this->assertSame(['wave'], CashCollection::pluck('method')->all());
        $this->storeApi($this->store, 'GET', 'courier/me')->assertJsonPath('data.cash_held', 0);
    }

    public function test_the_courier_withdraws_a_wave_request_when_the_customer_pays_cash(): void
    {
        [$courier, $user] = $this->onboardCourier();
        $order = $this->order();
        $shipment = $this->assign($order, $courier);
        // La boutique colle son lien Wave dans ses réglages de paiement (tout le message de Wave, le lien seul est gardé)
        $this->storeApi($this->store, 'PUT', 'payments/wave-link', ['wave_link' => 'Veuillez payer ici https://pay.wave.com/m/M_ci_abc/c/ci/'])->assertOk()
            ->assertJsonPath('data.wave_link', 'https://pay.wave.com/m/M_ci_abc/c/ci/');
        $this->storeApi($this->store, 'PUT', 'payments/wave-link', ['wave_link' => 'https://exemple.com/payer'])->assertStatus(422);
        $this->assertStringStartsWith('data:image/svg+xml;base64,', $this->storeApi($this->store, 'GET', 'payments/settings')->json('data.wave_qr'));

        $this->asCourier($user);
        $this->step($shipment, ['status' => 'in_transit'])->assertOk();
        $this->storeApi($this->store, 'POST', "courier/missions/{$shipment->id}/wave-payment/declare")->assertCreated();
        $this->storeApi($this->store, 'DELETE', "courier/missions/{$shipment->id}/wave-payment")->assertOk()
            ->assertJsonPath('data.wave_door.pending', null)->assertJsonPath('data.wave_door.refused', false);
        $this->step($shipment, ['status' => 'delivered', 'code' => $shipment->delivery_code, 'payment_method' => 'cash'])->assertOk();

        $this->assertSame($order->total, $order->fresh()->amount_paid);
        $this->assertSame(PaymentKind::CodCash, Payment::where('status', 'succeeded')->sole()->kind);
        $this->storeApi($this->store, 'GET', 'courier/me')->assertJsonPath('data.cash_held', $order->total);
        // La demande retirée ne se valide plus
        $this->asCourier($this->store->owner);
        $this->storeApi($this->store, 'POST', "orders/{$order->id}/wave-door/accept")->assertStatus(422);
    }

    public function test_the_customer_is_told_when_the_courier_leaves(): void
    {
        Http::fake(['graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.1']]])]);
        $account = WhatsappAccount::create(['store_id' => $this->store->id, 'phone_number_id' => '123', 'access_token' => 'tok', 'app_secret' => 's', 'verify_token' => Str::random(20),
            'webhook_uuid' => (string) Str::uuid(), 'templates' => ['courier_on_the_way' => 'jm_livreur_en_route'], 'automations' => ['courier_on_the_way' => true], 'status' => 'active']);
        [$courier, $user] = $this->onboardCourier();
        $order = $this->order();
        $shipment = $this->assign($order, $courier);

        $this->asCourier($user);
        $this->step($shipment, ['status' => 'in_transit'])->assertOk();
        Http::assertNothingSent();
        $this->step($shipment, ['status' => 'out_for_delivery'])->assertOk();

        Http::assertSent(fn ($r) => ($r['template']['name'] ?? null) === 'jm_livreur_en_route' && $r['to'] === '2250506070809'
            && array_column($r['template']['components'][0]['parameters'], 'text') === ['Fatou', $order->reference(), 'Awa Mode', 'Koffi', PhoneNumber::display($courier->phone), Money::format($order->total)]
            && $r['template']['components'][2]['parameters'][0]['payload'] === "eta_ko:{$shipment->id}");
        $mission = $this->storeApi($this->store, 'GET', "courier/missions/{$shipment->id}")->assertOk()->json('data');
        $this->assertNotNull($mission['customer_notified_at']);
        $this->assertNull($mission['customer_response']);
        $this->assertStringContainsString(rawurlencode('Votre livreur Koffi est en route'), $mission['notify_url']);

        // Le client répond « Pas disponible » : le livreur et l'équipe sont prévenus
        app(CustomerMessenger::class)->handleInbound($account, ['entry' => [['changes' => [['value' => [
            'contacts' => [['wa_id' => '2250506070809', 'profile' => ['name' => 'Fatou']]],
            'messages' => [['from' => '2250506070809', 'id' => 'wamid.r', 'timestamp' => (string) time(), 'type' => 'button', 'button' => ['payload' => "eta_ko:{$shipment->id}", 'text' => 'Pas disponible']]],
        ]]]]]]);
        $this->assertSame('unavailable', $shipment->fresh()->customer_response);
        $this->assertTrue(DatabaseNotification::where('notifiable_id', $user->id)->get()->contains(fn ($n) => ($n->data['kind'] ?? null) === 'courier_alert'));
        $this->assertTrue(DatabaseNotification::where('notifiable_id', $this->store->owner_id)->get()->contains(fn ($n) => str_contains($n->data['title'] ?? '', 'Client pas disponible')));
        $this->storeApi($this->store, 'GET', 'courier/missions')->assertJsonPath('data.0.customer_response', 'unavailable');

        // Une réponse d'un autre numéro est ignorée ; « J'attends » remplace la réponse
        app(CustomerMessenger::class)->handleInbound($account, ['entry' => [['changes' => [['value' => [
            'messages' => [['from' => '2250101010101', 'id' => 'wamid.x', 'timestamp' => (string) time(), 'type' => 'button', 'button' => ['payload' => "eta_ok:{$shipment->id}"]]],
        ]]]]]]);
        $this->assertSame('unavailable', $shipment->fresh()->customer_response);
        app(CustomerMessenger::class)->handleInbound($account, ['entry' => [['changes' => [['value' => [
            'messages' => [['from' => '2250506070809', 'id' => 'wamid.y', 'timestamp' => (string) time(), 'type' => 'button', 'button' => ['payload' => "eta_ok:{$shipment->id}"]]],
        ]]]]]]);
        $this->assertSame('available', $shipment->fresh()->customer_response);
    }

    public function test_the_free_plan_allows_one_courier(): void
    {
        Subscription::query()->delete();
        $this->onboardCourier();
        $this->storeApi($this->store, 'POST', 'couriers', ['name' => 'Yao', 'phone' => '0102030499'])
            ->assertStatus(422)->assertJsonPath('message', 'Votre offre Gratuit est limitée à 1 livreurs. Passez à une offre supérieure pour en ajouter.');
    }

    public function test_a_team_member_who_delivers_is_linked_without_invitation(): void
    {
        $manager = $this->addMember($this->store, User::factory()->create(['phone' => '+2250707070707']), Role::Manager);

        $this->storeApi($this->store, 'POST', 'couriers', ['name' => 'Gérant', 'phone' => '07 07 07 07 07'])->assertCreated()
            ->assertJsonPath('invitation_url', null)->assertJsonPath('data.status', 'active');
        $this->storeApi($this->store, 'POST', 'couriers', ['name' => 'Doublon', 'phone' => '0707070707'])->assertStatus(422);

        $this->asCourier($manager);
        $this->storeApi($this->store, 'GET', 'courier/me')->assertOk();
        $this->storeApi($this->store, 'GET', 'orders')->assertOk(); // garde la gestion
    }

    public function test_full_delivery_with_code_photo_cash_and_earnings(): void
    {
        $this->store->forceFill(['require_delivery_code' => true])->save();
        $rule = CourierPayRule::create(['store_id' => $this->store->id, 'name' => 'Par course', 'type' => 'per_delivery', 'amount' => 1000, 'failed_attempt_amount' => 300]);
        [$courier, $user] = $this->onboardCourier(extra: ['pay_rule_id' => $rule->id]);
        [$other, $otherUser] = $this->onboardCourier('0102030499', 'Yao');

        $order = $this->order();
        $quotes = $this->storeApi($this->store, 'GET', "orders/{$order->id}/shipping-quotes")->assertOk();
        $this->assertSame($courier->id, $quotes->json('couriers.0.id'));
        $this->assertTrue($quotes->json('couriers.0.covers_zone'));

        $shipment = $this->assign($order, $courier);
        $this->assertSame(['awaiting_pickup', OrderStatus::Processing], [$shipment->status->value, $order->fresh()->status]);
        $this->assertMatchesRegularExpression('/^\d{4}$/', $shipment->delivery_code);
        $this->assertSame('courier_mission', DatabaseNotification::where('notifiable_id', $user->id)->first()->data['kind']);

        // Le client voit le code sur sa page de suivi
        $this->get($this->storeUrl($this->store, '/suivi/'.$order->tracking_token))->assertSee($shipment->delivery_code)->assertSee('livreur Koffi');

        // Le QR de l'étiquette collée sur le colis ne mène pas au lien de suivi : pas de code, ni téléphone, ni montant
        $label = app(OrderDocuments::class)->label($order->fresh());
        $this->assertStringStartsWith('%PDF', $label->getContent());
        $order->refresh();
        $this->assertNotNull($order->label_token);
        $this->assertNotSame($order->tracking_token, $order->label_token);
        $this->assertSame($this->storeUrl($this->store, '/colis/'.$order->label_token), $order->labelUrl());
        $parcel = $this->get($this->storeUrl($this->store, '/colis/'.$order->label_token))->assertOk()
            ->assertSee('Colis de la commande '.$order->reference())->assertSee('livreur Koffi')
            ->assertDontSee($shipment->delivery_code)->assertDontSee('Code à donner')->assertDontSee($order->tracking_token);
        $this->assertStringNotContainsString(substr((string) $order->customer_phone, -8), $parcel->getContent());
        $this->assertStringNotContainsString((string) $order->customer_name, $parcel->getContent());
        $this->get($this->storeUrl($this->store, '/colis/'.str_repeat('x', 24)))->assertNotFound();

        // Un autre livreur ne voit pas la mission
        $this->asCourier($otherUser);
        $this->storeApi($this->store, 'GET', 'courier/missions')->assertJsonCount(0, 'data');
        $this->step($shipment, ['status' => 'in_transit'])->assertNotFound();

        $this->asCourier($user);
        $this->storeApi($this->store, 'GET', 'courier/missions')->assertJsonPath('data.0.reference', '#1001-1');
        $this->storeApi($this->store, 'GET', "courier/missions/{$shipment->id}")->assertOk()
            ->assertJsonPath('data.cod_amount', 31500)->assertJsonPath('data.requires_code', true)
            ->assertJsonPath('data.next_steps', ['in_transit'])->assertJsonMissingPath('data.delivery_code');

        $this->step($shipment, ['status' => 'delivered'])->assertStatus(422);
        $this->step($shipment, ['status' => 'in_transit'])->assertOk();
        $this->assertSame([OrderStatus::Shipped, [3, 0]], [$order->fresh()->status, $this->stock()]);
        $this->step($shipment, ['status' => 'out_for_delivery'])->assertOk();

        $this->step($shipment, ['status' => 'delivered', 'code' => '0000'])->assertStatus(422)->assertJsonValidationErrors('code');
        $this->step($shipment, ['status' => 'delivered', 'code' => $shipment->delivery_code, 'payment_method' => 'cash',
            'photo' => UploadedFile::fake()->image('colis.jpg')])->assertOk()->assertJsonPath('data.status', 'delivered');

        $order->refresh();
        $this->assertSame([OrderStatus::Completed, 0, 'cod_cash'], [$order->status, $order->amountDue(), $order->payments()->first()->kind->value]);
        $this->assertSame(31500, CashCollection::where('courier_id', $courier->id)->sum('amount'));
        $this->assertSame(1000, (int) CourierEarning::where('courier_id', $courier->id)->sum('amount'));
        Storage::disk('local')->assertExists($shipment->fresh()->proof_photo_path);

        $this->storeApi($this->store, 'GET', 'courier/me')->assertJsonPath('data.cash_held', 31500)->assertJsonPath('data.unpaid', 1000)
            ->assertJsonPath('data.today.delivered', 1)->assertJsonPath('data.today.collected', 31500)->assertJsonPath('data.today.earned', 1000)
            ->assertJsonPath('data.today.failed', 0)->assertJsonPath('data.today.remitted', 0);

        // La gestion voit la preuve
        $this->asCourier($this->store->owner);
        $this->storeApi($this->store, 'GET', "orders/{$order->id}")->assertJsonPath('data.shipments.0.courier.name', 'Koffi')
            ->assertJsonPath('data.shipments.0.proof_photo_url', "/api/v1/shipments/{$shipment->id}/proof");
        $this->storeApi($this->store, 'GET', "shipments/{$shipment->id}/proof")->assertOk();
    }

    public function test_failed_attempt_rescheduling_and_return_to_the_shop(): void
    {
        $rule = CourierPayRule::create(['store_id' => $this->store->id, 'name' => 'Par course', 'type' => 'per_delivery', 'amount' => 1000, 'failed_attempt_amount' => 300]);
        [$courier, $user] = $this->onboardCourier(extra: ['pay_rule_id' => $rule->id]);
        $order = $this->order();
        $shipment = $this->assign($order, $courier);

        $this->asCourier($user);
        $this->step($shipment, ['status' => 'in_transit'])->assertOk();
        $this->step($shipment, ['status' => 'failed'])->assertStatus(422)->assertJsonValidationErrors('reason');
        $this->step($shipment, ['status' => 'failed', 'reason' => 'Client absent', 'rescheduled_to' => today()->addDay()->toDateString()])
            ->assertOk()->assertJsonPath('data.status', 'rescheduled')->assertJsonPath('data.attempts_count', 1);
        $this->assertContains('shipment_rescheduled', DatabaseNotification::all()->pluck('data.kind'));

        // Reportée à demain : rien à faire aujourd'hui, la course se fait le jour choisi
        $this->step($shipment, ['status' => 'out_for_delivery'])->assertStatus(422);
        $this->travel(1)->days();
        $this->step($shipment, ['status' => 'out_for_delivery'])->assertOk();
        $this->step($shipment, ['status' => 'failed', 'reason' => 'Refus du client'])->assertOk()->assertJsonPath('data.status', 'failed')
            ->assertJsonPath('data.awaiting_decision', true);
        // L'alerte nomme le livreur (pas « Entreprise de livraison »)
        $this->assertContains($courier->name.' : Refus du client', DatabaseNotification::all()->pluck('data.body'));
        // Échec sans nouvelle date : le marchand décide, le livreur ne peut plus rien faire
        $this->storeApi($this->store, 'GET', "courier/missions/{$shipment->id}")->assertJsonPath('data.next_steps', []);
        $this->step($shipment, ['status' => 'returning'])->assertStatus(422);
        $this->assertSame(600, (int) CourierEarning::where('courier_id', $courier->id)->sum('amount'));
        $this->storeApi($this->store, 'GET', 'courier/me')->assertJsonPath('data.today.failed', 1)->assertJsonPath('data.today.earned', 300);

        // Le marchand fait revenir le colis : le livreur est prévenu, la course passe « à retourner »
        $this->asCourier($this->store->owner);
        $this->storeApi($this->store, 'GET', "orders/{$order->id}")->assertJsonPath('data.shipments.0.needs_decision', true)
            ->assertJsonPath('data.shipments.0.carrier_actions.decide', true);
        $this->storeApi($this->store, 'POST', "shipments/{$shipment->id}/decision", ['decision' => 'return'])->assertOk()->assertJsonPath('data.status', 'returning');
        $this->assertTrue(DatabaseNotification::where('notifiable_id', $user->id)->get()->contains(fn ($n) => str_contains($n->data['title'], 'Colis à rapporter à la boutique')));
        // Pas de seconde paie de tentative pour une décision de la boutique
        $this->assertSame(600, (int) CourierEarning::where('courier_id', $courier->id)->sum('amount'));

        // Le gérant réceptionne le colis : remise en stock
        $this->storeApi($this->store, 'POST', "shipments/{$shipment->id}/status", ['status' => 'returned'])->assertOk();
        $this->assertSame([OrderStatus::Returned, [5, 0]], [$order->fresh()->status, $this->stock()]);
    }

    public function test_steps_done_without_network_are_sent_later_with_their_real_time(): void
    {
        Http::fake(['graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.1']]])]);
        WhatsappAccount::create(['store_id' => $this->store->id, 'phone_number_id' => '123', 'access_token' => 'tok', 'app_secret' => 's', 'verify_token' => Str::random(20),
            'webhook_uuid' => (string) Str::uuid(), 'templates' => ['courier_on_the_way' => 'jm_livreur_en_route'], 'automations' => ['courier_on_the_way' => true], 'status' => 'active']);
        [$courier, $user] = $this->onboardCourier();
        $order = $this->order();
        $shipment = $this->assign($order, $courier);
        $this->asCourier($user);

        // Le téléphone garde le détail des missions en cours
        $this->storeApi($this->store, 'GET', 'courier/missions?full=1')->assertOk()
            ->assertJsonPath('data.0.customer_phone', '+2250506070809')->assertJsonPath('data.0.next_steps', ['in_transit'])->assertJsonPath('data.0.items.0.quantity', 2);

        // Étapes faites dans la matinée sans réseau, envoyées à midi dans l'ordre
        $this->travelTo(today()->setTime(12, 0));
        $pickup = (string) Str::uuid();
        $this->step($shipment, ['status' => 'in_transit', 'offline_id' => $pickup, 'occurred_at' => today()->setTime(9, 0)->toIso8601String()])->assertOk();
        $this->step($shipment, ['status' => 'out_for_delivery', 'offline_id' => (string) Str::uuid(), 'occurred_at' => today()->setTime(9, 30)->toIso8601String()])->assertOk();
        // Message « livreur en route » trop tardif : il ne part pas
        Http::assertNothingSent();
        $this->step($shipment, ['status' => 'delivered', 'payment_method' => 'cash', 'offline_id' => (string) Str::uuid(),
            'occurred_at' => today()->setTime(10, 15)->toIso8601String()])->assertOk()->assertJsonPath('data.status', 'delivered');

        $shipment->refresh();
        $this->assertSame(['09:00', '10:15'], [$shipment->picked_up_at->format('H:i'), $shipment->delivered_at->format('H:i')]);
        $this->assertSame('10:15', CashCollection::where('shipment_id', $shipment->id)->sole()->collected_at->format('H:i'));

        // Réponse perdue, le téléphone renvoie la même étape : déjà faite, pas d'erreur
        $this->step($shipment, ['status' => 'in_transit', 'offline_id' => $pickup, 'occurred_at' => today()->setTime(9, 0)->toIso8601String()])
            ->assertOk()->assertJsonPath('data.status', 'delivered');
        // Sans identifiant, la même étape est refusée
        $this->step($shipment, ['status' => 'in_transit'])->assertStatus(422);
    }

    public function test_an_offline_time_is_never_in_the_future(): void
    {
        [$courier, $user] = $this->onboardCourier();
        $shipment = $this->assign($this->order(), $courier);
        $this->asCourier($user);

        $this->step($shipment, ['status' => 'in_transit', 'offline_id' => (string) Str::uuid(), 'occurred_at' => now()->addDay()->toIso8601String()])->assertOk();
        $this->assertTrue($shipment->fresh()->picked_up_at->lte(now()));
    }

    public function test_day_route_order_and_position_shared_with_the_shop(): void
    {
        [$courier, $user] = $this->onboardCourier();
        $first = $this->assign($this->order(), $courier);
        $second = $this->assign($this->order(), $courier);
        $second->order->forceFill(['shipping_latitude' => 5.3954, 'shipping_longitude' => -3.9885])->save();

        $this->asCourier($user);
        // Étiquette pré-imprimée collée sur le colis : le livreur la retrouve dans ses courses, même sans réseau
        app(ParcelLabels::class)->createBatch($this->store, null, 'mini', 50);
        $label = ParcelLabel::forStore($this->store->id)->first();
        app(ParcelLabels::class)->attach($second->order, $label->code, null);
        $missions = $this->storeApi($this->store, 'GET', 'courier/missions?full=1')->assertOk()->json('data');
        $this->assertSame([[], [$label->code]], array_column($missions, 'labels'));
        $this->assertSame(['Cocody', 'Cocody'], array_column($missions, 'commune'));
        $this->assertSame([null, 5.3954], array_column($missions, 'latitude'));
        $this->storeApi($this->store, 'GET', 'courier/me')->assertJsonPath('data.tracking', false);

        // Le livreur choisit l'ordre de sa tournée ; une mission qui n'est pas à lui est ignorée
        $this->storeApi($this->store, 'PUT', 'courier/route', ['ids' => [$second->id, 999999, $first->id]])->assertOk()->assertJsonPath('data.saved', 2);
        $this->assertSame([2, 1], [$first->fresh()->route_position, $second->fresh()->route_position]);

        // Position : gardée seulement si la boutique l'a activé
        $this->storeApi($this->store, 'POST', 'courier/location', ['latitude' => 5.36, 'longitude' => -3.98])->assertOk()->assertJsonPath('data.shared', false);
        $this->assertNull($courier->fresh()->last_located_at);

        $this->asCourier($this->store->owner);
        $this->storeApi($this->store, 'PATCH', 'couriers/settings', ['courier_tracking' => true])->assertOk()->assertJsonPath('data.courier_tracking', true);
        $this->asCourier($user);
        $this->storeApi($this->store, 'GET', 'courier/me')->assertJsonPath('data.tracking', true);
        $this->storeApi($this->store, 'POST', 'courier/location', ['latitude' => 5.36, 'longitude' => -3.98])->assertOk()->assertJsonPath('data.shared', true);

        $this->asCourier($this->store->owner);
        $this->storeApi($this->store, 'GET', 'couriers')->assertJsonPath('settings.courier_tracking', true)
            ->assertJsonPath('data.0.location.latitude', 5.36);
        // Désactivée : la position est effacée
        $this->storeApi($this->store, 'PATCH', 'couriers/settings', ['courier_tracking' => false])->assertOk();
        $this->assertNull($courier->fresh()->last_latitude);
        $this->storeApi($this->store, 'GET', 'couriers')->assertJsonPath('data.0.location', null);
    }

    public function test_the_courier_declares_a_remittance_and_the_shop_confirms_it(): void
    {
        [$courier, $user] = $this->onboardCourier();
        $shipment = $this->assign($this->order(), $courier);
        $this->asCourier($user);

        // Rien à verser : refusé
        $this->storeApi($this->store, 'POST', 'courier/remittances', ['amount' => 1000, 'method' => 'cash'])->assertStatus(422);

        $this->step($shipment, ['status' => 'in_transit'])->assertOk();
        $this->step($shipment, ['status' => 'delivered', 'payment_method' => 'cash'])->assertOk();
        $this->storeApi($this->store, 'GET', 'courier/cash')->assertJsonPath('data.stores.0.held', 31500);

        // Wave sans référence : refusé ; avec la référence et la photo du reçu : déclaré, la boutique est prévenue
        $this->storeApi($this->store, 'POST', 'courier/remittances', ['amount' => 30000, 'method' => 'wave'])->assertStatus(422)->assertJsonValidationErrors('reference');
        $this->storeApi($this->store, 'POST', 'courier/remittances', ['amount' => 30000, 'method' => 'wave', 'reference' => 'T-123ABC', 'photo' => UploadedFile::fake()->image('recu.jpg')])
            ->assertCreated()->assertJsonPath('data.status', 'pending');
        $this->assertTrue(DatabaseNotification::where('notifiable_id', $this->store->owner_id)->get()->contains(fn ($n) => ($n->data['kind'] ?? null) === 'remittance_declared'));
        // Un seul versement en attente à la fois
        $this->storeApi($this->store, 'POST', 'courier/remittances', ['amount' => 1500, 'method' => 'cash'])->assertStatus(422);

        // La boutique confirme : versement enregistré avec le manque, le livreur est prévenu
        $this->asCourier($this->store->owner);
        $pending = $this->storeApi($this->store, 'GET', 'cash')->assertOk()->assertJsonPath('declarations.0.reference', 'T-123ABC')
            ->assertJsonPath('declarations.0.held', 31500)->json('declarations.0');
        $this->storeApi($this->store, 'GET', substr($pending['proof_url'], strlen('/api/v1/')))->assertOk();
        $this->storeApi($this->store, 'POST', "cash/declarations/{$pending['id']}/confirm")->assertOk()
            ->assertJsonPath('data.received_amount', 30000)->assertJsonPath('data.difference', -1500);
        $this->storeApi($this->store, 'POST', "cash/declarations/{$pending['id']}/confirm")->assertStatus(422);
        $this->assertSame(0, $courier->fresh()->cashHeld());
        $this->assertTrue(DatabaseNotification::where('notifiable_id', $user->id)->get()->contains(fn ($n) => ($n->data['kind'] ?? null) === 'remittance_confirmed'));

        $this->asCourier($user);
        $this->storeApi($this->store, 'GET', 'courier/cash')->assertJsonPath('data.held', 0)
            ->assertJsonPath('data.declarations.0.status', 'confirmed')->assertJsonPath('data.declarations.0.difference', -1500);
    }

    public function test_the_shop_can_reject_a_declared_remittance(): void
    {
        [$courier, $user] = $this->onboardCourier();
        $shipment = $this->assign($this->order(), $courier);
        $this->asCourier($user);
        $this->step($shipment, ['status' => 'in_transit'])->assertOk();
        $this->step($shipment, ['status' => 'delivered', 'payment_method' => 'cash'])->assertOk();
        $id = $this->storeApi($this->store, 'POST', 'courier/remittances', ['amount' => 31500, 'method' => 'cash'])->assertCreated()->json('data.id');

        $this->asCourier($this->store->owner);
        $this->storeApi($this->store, 'POST', "cash/declarations/{$id}/reject")->assertStatus(422);
        $this->storeApi($this->store, 'POST', "cash/declarations/{$id}/reject", ['reason' => 'Rien reçu à la caisse'])->assertOk();
        $this->assertSame(31500, $courier->fresh()->cashHeld());

        $this->asCourier($user);
        $this->storeApi($this->store, 'GET', 'courier/cash')->assertJsonPath('data.declarations.0.status', 'rejected')
            ->assertJsonPath('data.declarations.0.reject_reason', 'Rien reçu à la caisse');
        // Refusé : il peut en déclarer un nouveau
        $this->storeApi($this->store, 'POST', 'courier/remittances', ['amount' => 31500, 'method' => 'cash'])->assertCreated();
    }

    public function test_the_courier_accepts_or_declines_a_mission(): void
    {
        [$koffi, $koffiUser] = $this->onboardCourier();
        [$yao, $yaoUser] = $this->onboardCourier('0102030499', 'Yao');
        $order = $this->order();
        $shipment = $this->assign($order, $koffi);

        // La boutique voit que la mission n'est ni vue ni acceptée
        $this->storeApi($this->store, 'GET', "orders/{$order->id}")->assertJsonPath('data.shipments.0.courier.seen_at', null)
            ->assertJsonPath('data.shipments.0.courier.accepted_at', null);

        $this->asCourier($koffiUser);
        $this->storeApi($this->store, 'GET', 'courier/missions')->assertJsonPath('data.0.acceptance', 'pending');
        $this->storeApi($this->store, 'POST', "courier/missions/{$shipment->id}/accept")->assertOk()->assertJsonPath('data.acceptance', 'accepted');

        $this->asCourier($this->store->owner);
        $courier = $this->storeApi($this->store, 'GET', "orders/{$order->id}")->json('data.shipments.0.courier');
        $this->assertNotNull($courier['seen_at']);
        $this->assertNotNull($courier['accepted_at']);

        // Refus avec motif : mission annulée, commande à reconfier, équipe prévenue
        $this->asCourier($koffiUser);
        $this->storeApi($this->store, 'POST', "courier/missions/{$shipment->id}/decline")->assertStatus(422)->assertJsonValidationErrors('reason');
        $this->storeApi($this->store, 'POST', "courier/missions/{$shipment->id}/decline", ['reason' => 'Trop loin'])->assertOk();
        $this->assertSame(['cancelled', OrderStatus::Confirmed], [$shipment->fresh()->status->value, $order->fresh()->status]);
        $this->assertTrue(DatabaseNotification::where('notifiable_id', $this->store->owner_id)->get()
            ->contains(fn ($n) => str_contains($n->data['title'] ?? '', 'Course refusée par Koffi') && str_contains($n->data['body'], 'Trop loin')));
        $this->assertSame([['cancelled', null]], array_map(fn ($m) => [$m['status'], $m['acceptance']], $this->storeApi($this->store, 'GET', 'courier/missions')->json('data')));

        // Affectation automatique : la commande refusée part vers un autre livreur, jamais vers celui qui a refusé
        $this->asCourier($this->store->owner);
        $this->store->forceFill(['assignment_mode' => 'auto'])->save();
        $second = $this->assign($order->fresh(), $koffi);
        $this->asCourier($koffiUser);
        $this->storeApi($this->store, 'POST', "courier/missions/{$second->id}/decline", ['reason' => 'Plus de place'])->assertOk();
        $next = Shipment::where('order_id', $order->id)->latest('id')->first();
        $this->assertSame([$yao->id, 'awaiting_pickup'], [$next->courier_id, $next->status->value]);

        // Récupérer le colis vaut acceptation ; ensuite on ne peut plus refuser
        $this->asCourier($yaoUser);
        $this->step($next, ['status' => 'in_transit'])->assertOk();
        $this->storeApi($this->store, 'GET', "courier/missions/{$next->id}")->assertJsonPath('data.acceptance', 'accepted');
        $this->storeApi($this->store, 'POST', "courier/missions/{$next->id}/decline", ['reason' => 'Trop loin'])->assertStatus(422);
    }

    public function test_the_courier_works_by_day_and_the_shop_reschedules_overdue_courses(): void
    {
        [$courier, $user] = $this->onboardCourier();
        // Course confiée aujourd'hui pour une date passée : elle est pour aujourd'hui
        $old = $this->order();
        $old->forceFill(['scheduled_date' => today()->subDays(3)])->save();
        $first = $this->assign($old, $courier);
        $this->assertTrue($old->fresh()->scheduled_date->isToday());
        // Course de demain : le colis peut déjà être récupéré la veille, rien d'autre
        $next = $this->order();
        $next->forceFill(['scheduled_date' => today()->addDay()])->save();
        $later = $this->assign($next, $courier);

        $this->asCourier($user);
        $missions = collect($this->storeApi($this->store, 'GET', 'courier/missions')->assertOk()->json('data'))->keyBy('id');
        $this->assertSame([today()->toDateString(), today()->addDay()->toDateString()], [$missions[$first->id]['due_day'], $missions[$later->id]['due_day']]);
        $this->storeApi($this->store, 'GET', "courier/missions/{$later->id}")->assertJsonPath('data.next_steps', ['in_transit']);
        $this->step($first, ['status' => 'in_transit'])->assertOk();
        $this->step($later, ['status' => 'in_transit'])->assertOk();
        $this->step($later, ['status' => 'out_for_delivery'])->assertStatus(422);

        // Lendemain : la course d'hier pas livrée est dépassée, il n'y touche plus
        $this->travel(1)->days();
        $this->storeApi($this->store, 'GET', "courier/missions/{$first->id}")->assertJsonPath('data.overdue', true)->assertJsonPath('data.next_steps', []);
        $this->step($first, ['status' => 'out_for_delivery'])->assertStatus(422)->assertJsonPath('message', 'La date de livraison ('.today()->subDay()->format('d/m').') est passée : le marchand doit d\'abord choisir une nouvelle date.');
        $this->step($later, ['status' => 'out_for_delivery'])->assertOk();

        // Hier : ce qu'il a fait ce jour-là
        $past = $this->storeApi($this->store, 'GET', 'courier/missions?day='.today()->subDay()->toDateString())->assertOk();
        $this->assertEqualsCanonicalizing([$first->id, $later->id], array_column($past->json('data'), 'id'));
        $this->assertSame(['picked_up', 'picked_up'], array_column($past->json('data'), 'outcome'));

        // Le marchand reporte la course dépassée à aujourd'hui : le livreur est prévenu et peut la livrer
        $this->asCourier($this->store->owner);
        $this->storeApi($this->store, 'GET', "orders/{$old->id}")->assertJsonPath('data.shipments.0.carrier_reschedule.missed_day', today()->subDay()->toDateString())
            ->assertJsonPath('data.shipments.0.carrier_reschedule.in_hand', true);
        $this->storeApi($this->store, 'POST', "shipments/{$first->id}/reschedule", ['date' => today()->toDateString()])->assertOk();
        $this->assertTrue(DatabaseNotification::where('notifiable_id', $user->id)->get()->contains(fn ($n) => str_contains($n->data['title'], 'Course reportée à aujourd\'hui')));
        $this->asCourier($user);
        $this->step($first, ['status' => 'out_for_delivery'])->assertOk();

        // Échec sans date, le marchand fait relivrer demain : la course revient dans « à livrer » demain
        $this->step($first, ['status' => 'failed', 'reason' => 'Client absent'])->assertOk()->assertJsonPath('data.awaiting_decision', true);
        $this->asCourier($this->store->owner);
        $this->storeApi($this->store, 'POST', "shipments/{$first->id}/decision", ['decision' => 'redeliver', 'date' => today()->addDay()->toDateString()])
            ->assertOk()->assertJsonPath('data.status', 'rescheduled');
        $this->asCourier($user);
        $this->storeApi($this->store, 'GET', "courier/missions/{$first->id}")->assertJsonPath('data.due_day', today()->addDay()->toDateString())
            ->assertJsonPath('data.next_steps', []);

        // Colis pas encore ramassé : le marchand change la date sur la commande, la course suit et le livreur est prévenu
        $this->asCourier($this->store->owner);
        $third = $this->assign(app(OrderDesk::class)->create($this->store, [
            'source' => 'whatsapp', 'customer_name' => 'Awa', 'customer_phone' => '+2250506070810', 'delivery_method' => 'delivery',
            'shipping_place_id' => Place::whereNull('store_id')->where('name', 'Angré')->value('id'), 'shipping_address' => 'Cité', 'confirmed' => true,
            'items' => [['variant_id' => $this->robe->variants[0]->id, 'quantity' => 1]],
        ], $this->store->owner), $courier);
        $this->storeApi($this->store, 'PUT', "orders/{$third->order_id}", ['scheduled_date' => today()->addDays(2)->toDateString()])->assertOk();
        $this->assertTrue(DatabaseNotification::where('notifiable_id', $user->id)->get()->contains(fn ($n) => str_contains($n->data['title'], 'Course reportée au '.today()->addDays(2)->format('d/m'))));
        $this->asCourier($user);
        $this->storeApi($this->store, 'GET', "courier/missions/{$third->id}")->assertJsonPath('data.due_day', today()->addDays(2)->toDateString())
            ->assertJsonPath('data.next_steps', []);
    }

    public function test_courses_are_placed_on_the_map_and_the_courier_saves_the_customer_position(): void
    {
        [$courier, $user] = $this->onboardCourier();
        $angre = Place::whereNull('store_id')->where('name', 'Angré')->firstOrFail();
        $first = $this->assign($this->order(), $courier);

        // Ni point de la commande, ni quartier placé : pas de point
        $this->asCourier($user);
        $this->storeApi($this->store, 'GET', "courier/missions/{$first->id}")->assertJsonPath('data.point', null);
        // Quartier placé : centre du quartier, approximatif
        $angre->forceFill(['latitude' => 5.395, 'longitude' => -3.988])->save();
        $this->storeApi($this->store, 'GET', 'courier/missions')->assertJsonPath('data.0.point', ['lat' => 5.395, 'lng' => -3.988, 'exact' => false]);

        // Pas encore récupéré : pas de position ; position imprécise refusée
        $this->storeApi($this->store, 'POST', "courier/missions/{$first->id}/position", ['latitude' => 5.39, 'longitude' => -3.98])->assertStatus(422);
        $this->step($first, ['status' => 'in_transit'])->assertOk();
        $this->storeApi($this->store, 'POST', "courier/missions/{$first->id}/position", ['latitude' => 5.39, 'longitude' => -3.98, 'accuracy' => 400])->assertStatus(422);
        $this->storeApi($this->store, 'POST', "courier/missions/{$first->id}/position", ['latitude' => 5.3912345, 'longitude' => -3.9811111, 'accuracy' => 8])
            ->assertOk()->assertJsonPath('data.point', ['lat' => 5.391235, 'lng' => -3.981111, 'exact' => true]);

        // Commande suivante du même client à la même adresse : placée exactement, sans rien refaire
        $this->asCourier($this->store->owner);
        $next = app(OrderDesk::class)->create($this->store, [
            'source' => 'whatsapp', 'customer_name' => 'Fatou Diallo', 'customer_phone' => '+2250506070809', 'delivery_method' => 'delivery',
            'shipping_place_id' => $angre->id, 'shipping_address' => 'Cité Arcades', 'confirmed' => true,
            'items' => [['variant_id' => $this->robe->variants[0]->id, 'quantity' => 1]],
        ], $this->store->owner);
        $second = $this->assign($next, $courier);
        $this->asCourier($user);
        $this->storeApi($this->store, 'GET', "courier/missions/{$second->id}")->assertJsonPath('data.point', ['lat' => 5.391235, 'lng' => -3.981111, 'exact' => true]);
    }

    public function test_quarters_are_located_in_openstreetmap_and_locations_get_a_pin(): void
    {
        Http::fake(['nominatim.openstreetmap.org/*' => Http::sequence()
            ->push([['lat' => '5.3600', 'lon' => '-4.0083']])
            ->push([['lat' => '48.85', 'lon' => '2.35']]) // hors de Côte d'Ivoire : écarté
            ->whenEmpty(Http::response([]))]);
        $before = Place::whereNotNull('latitude')->count();
        $result = app(PlaceLocator::class)->locateMissing(3, 0);
        $this->assertSame(['located' => 1, 'missed' => 2], $result);
        $this->assertSame($before + 1, Place::whereNotNull('latitude')->count());
        // Déjà cherchés ce mois-ci : pas cherchés de nouveau
        Http::assertSentCount(3);
        $this->assertSame(3, Place::whereNotNull('located_at')->count());

        // Épingle d'un emplacement : point de départ du livreur
        $location = $this->storeApi($this->store, 'GET', 'stock/locations')->json('data.0');
        $this->storeApi($this->store, 'PUT', "stock/locations/{$location['id']}", ['name' => $location['name'], 'type' => $location['type'], 'latitude' => 5.35, 'longitude' => -3.99])
            ->assertOk()->assertJsonPath('data.latitude', 5.35);
        $this->storeApi($this->store, 'PUT', "stock/locations/{$location['id']}", ['name' => $location['name'], 'type' => $location['type'], 'latitude' => 5.35])
            ->assertStatus(422)->assertJsonValidationErrors('longitude');
    }

    public function test_unanswered_missions_are_reminded_once(): void
    {
        [$courier, $user] = $this->onboardCourier();
        $shipment = $this->assign($this->order(), $courier);

        $this->artisan('couriers:remind')->assertSuccessful();
        $this->assertFalse(DatabaseNotification::all()->contains(fn ($n) => str_contains($n->data['title'] ?? '', 'pas encore acceptée')));

        $this->travel(16)->minutes();
        $this->artisan('couriers:remind')->expectsOutputToContain('1 mission(s)')->assertSuccessful();
        $this->artisan('couriers:remind')->expectsOutputToContain('0 mission(s)')->assertSuccessful();
        $this->assertTrue(DatabaseNotification::where('notifiable_id', $this->store->owner_id)->get()->contains(fn ($n) => str_contains($n->data['title'] ?? '', 'Course pas encore acceptée')));
        $this->assertTrue(DatabaseNotification::where('notifiable_id', $user->id)->get()->contains(fn ($n) => str_contains($n->data['title'] ?? '', 'en attente de votre réponse')));
    }

    public function test_reassignment_and_cancellation(): void
    {
        [$koffi, $koffiUser] = $this->onboardCourier();
        [$yao, $yaoUser] = $this->onboardCourier('0102030499', 'Yao');
        $order = $this->order();
        $shipment = $this->assign($order, $koffi);

        $this->storeApi($this->store, 'POST', "shipments/{$shipment->id}/assign", ['courier_id' => $yao->id])->assertOk()->assertJsonPath('data.courier.name', 'Yao');
        $this->asCourier($koffiUser);
        $this->storeApi($this->store, 'GET', 'courier/missions')->assertJsonCount(0, 'data');
        $this->asCourier($yaoUser);
        $this->storeApi($this->store, 'GET', 'courier/missions')->assertJsonCount(1, 'data');

        // Désactivation impossible tant qu'il a une mission
        $this->asCourier($this->store->owner);
        $this->storeApi($this->store, 'POST', "couriers/{$yao->id}/deactivate")->assertStatus(422);

        $this->storeApi($this->store, 'POST', "shipments/{$shipment->id}/cancel")->assertOk()->assertJsonPath('data.status', 'cancelled');
        $this->assertSame(OrderStatus::Confirmed, $order->fresh()->status);

        $this->storeApi($this->store, 'POST', "couriers/{$yao->id}/deactivate")->assertOk();
        $this->asCourier($yaoUser);
        $this->storeApi($this->store, 'GET', 'courier/me')->assertForbidden();
    }

    public function test_courier_paid_the_whole_delivery_fee(): void
    {
        // Règle « frais de livraison » : le livreur reçoit ce que le client a payé pour la livraison (1 500 F ici) ;
        // livraison offerte : le montant de secours (300 F)
        $rule = $this->storeApi($this->store, 'POST', 'courier-pay-rules', ['name' => 'Frais de livraison', 'type' => 'delivery_fee', 'amount' => 300])->assertCreated()->json('data.id');
        [$courier, $user] = $this->onboardCourier(extra: ['pay_rule_id' => $rule]);

        $paid = $this->order();
        $free = $this->order();
        $free->forceFill(['shipping_fee' => 0])->save();
        $this->assertSame(1500, $paid->shipping_fee);
        foreach ([$paid, $free] as $order) {
            $shipment = $this->assign($order, $courier);
            $this->asCourier($user);
            $this->step($shipment, ['status' => 'in_transit'])->assertOk();
            $this->step($shipment, ['status' => 'delivered', 'payment_method' => 'cash'])->assertOk();
            $this->asCourier($this->store->owner);
        }

        $this->storeApi($this->store, 'GET', "couriers/{$courier->id}/earnings")->assertJsonPath('unpaid', 1500 + 300);
        $this->storeApi($this->store, 'POST', 'courier-pay-rules', ['name' => 'Autre', 'type' => 'au_kilo', 'amount' => 1])->assertStatus(422);
    }

    public function test_cash_desk_and_payroll(): void
    {
        $rule = CourierPayRule::create(['store_id' => $this->store->id, 'name' => 'Par zone', 'type' => 'per_zone', 'amount' => 800, 'zone_amounts' => [(string) $this->zone()->id => 1200]]);
        [$courier, $user] = $this->onboardCourier(extra: ['pay_rule_id' => $rule->id, 'cash_limit' => 20000]);

        foreach ([$this->order(), $this->order()] as $order) {
            $shipment = $this->assign($order, $courier);
            $this->asCourier($user);
            $this->step($shipment, ['status' => 'in_transit'])->assertOk();
            $this->step($shipment, ['status' => 'delivered', 'payment_method' => 'cash'])->assertOk();
            $this->asCourier($this->store->owner);
        }

        $this->storeApi($this->store, 'GET', 'cash')->assertOk()
            ->assertJsonPath('data.0.held', 31500 * 2)->assertJsonPath('data.0.over_limit', true)->assertJsonPath('data.0.collections_count', 2);
        $this->storeApi($this->store, 'GET', "cash/couriers/{$courier->id}")->assertJsonCount(2, 'data')->assertJsonPath('data.0.reference', '#1001');

        // Versement avec 500 F de manquant
        $this->storeApi($this->store, 'POST', "cash/couriers/{$courier->id}/remittances", ['received_amount' => 62500, 'method' => 'cash'])
            ->assertCreated()->assertJsonPath('data.expected_amount', 63000)->assertJsonPath('data.difference', -500);
        $this->assertSame(0, $courier->fresh()->cashHeld());
        $this->storeApi($this->store, 'POST', "cash/couriers/{$courier->id}/remittances", ['received_amount' => 100, 'method' => 'cash'])->assertStatus(422);
        $this->storeApi($this->store, 'GET', 'cash')->assertJsonPath('remittances.0.difference', -500);

        // Paie : 2 × 1 200 F (zone), prime, avance
        $this->storeApi($this->store, 'POST', "couriers/{$courier->id}/earnings", ['type' => 'bonus', 'amount' => 2000, 'note' => 'Semaine chargée'])->assertCreated();
        $this->storeApi($this->store, 'POST', "couriers/{$courier->id}/earnings", ['type' => 'advance', 'amount' => 1500])->assertCreated()->assertJsonPath('data.amount', -1500);
        $this->storeApi($this->store, 'GET', "couriers/{$courier->id}/earnings")->assertJsonPath('unpaid', 2400 + 2000 - 1500)->assertJsonCount(4, 'data');

        $payout = $this->storeApi($this->store, 'POST', "couriers/{$courier->id}/payouts")->assertCreated()->assertJsonPath('data.total', 2900)->json('data');
        $this->storeApi($this->store, 'POST', "couriers/{$courier->id}/payouts")->assertStatus(422);
        $this->storeApi($this->store, 'POST', "courier-payouts/{$payout['id']}/cancel")->assertOk();
        $payout = $this->storeApi($this->store, 'POST', "couriers/{$courier->id}/payouts")->assertCreated()->json('data');
        $this->storeApi($this->store, 'POST', "courier-payouts/{$payout['id']}/pay", ['method' => 'wave', 'reference' => 'WV-1'])->assertOk()->assertJsonPath('data.status', 'paid');
        $this->storeApi($this->store, 'POST', "courier-payouts/{$payout['id']}/cancel")->assertStatus(422);

        $this->asCourier($user);
        $this->storeApi($this->store, 'GET', 'courier/earnings')->assertJsonPath('data.unpaid', 0);
        $this->storeApi($this->store, 'GET', 'courier/cash')->assertJsonPath('data.held', 0)->assertJsonPath('data.remittances.0.difference', -500);

        // Caissier : caisse oui, livreurs non
        $cashier = $this->addMember($this->store, User::factory()->create(), Role::Cashier);
        $this->asCourier($cashier);
        $this->storeApi($this->store, 'GET', 'cash')->assertOk();
        $this->storeApi($this->store, 'GET', 'couriers')->assertForbidden();
    }
}
