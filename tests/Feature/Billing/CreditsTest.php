<?php

namespace Tests\Feature\Billing;

use App\Exceptions\BusinessRuleException;
use App\Models\LiveItem;
use App\Models\LiveSession;
use App\Models\Place;
use App\Models\Plan;
use App\Models\PlatformSetting;
use App\Models\Store;
use App\Models\SubscriptionInvoice;
use App\Models\User;
use App\Notifications\WavePaymentToValidate;
use App\Services\Billing\BillingSettings;
use App\Services\Billing\Credits;
use App\Services\Catalog\CatalogWriter;
use App\Services\Live\LiveSales;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\LiveProductsHavePhotos;
use Tests\TestCase;

/**
 * Packs de commandes Pro et d'actions IA, en plus de la formule : payés par le moyen de console › Paiements (PayDunya,
 * lien marchand Wave validé), réglages et cadeaux depuis la console › Tarifs. Bilan des lives. Le compteur lui-même :
 * ProOrdersTest.
 */
class CreditsTest extends TestCase
{
    use LiveProductsHavePhotos;

    private const CONSOLE = 'http://admin.localhost';

    private Store $store;

    private int $variant;

    private int $phone = 1000;

    protected function setUp(): void
    {
        parent::setUp();
        $this->giveProductsPhotos();
        Http::preventStrayRequests();
        $this->store = $this->createStore(['slug' => 'awa', 'name' => 'Awa Mode']);
        $product = app(CatalogWriter::class)->save($this->store, null, ['title' => 'Robe wax', 'variants' => [['price' => 15000, 'on_hand' => 500]]]);
        $this->variant = $product->variants()->value('id');
        $this->actingAs($this->store->owner);
    }

    private function newLive(): int
    {
        LiveSession::forStore($this->store->id)->where('status', 'live')->update(['status' => 'ended', 'ended_at' => now()]);

        return $this->storeApi($this->store, 'POST', 'lives', ['title' => 'Live', 'hold_minutes' => 30, 'items' => [['variant_id' => $this->variant, 'quantity' => 300]]])
            ->assertCreated()->json('data.id');
    }

    private function start(int $id): TestResponse
    {
        return $this->storeApi($this->store, 'POST', "lives/{$id}/start");
    }

    /** Des commandes créées pendant le live (quartier donné : la commande se crée tout de suite) */
    private function orders(int $live, int $count): void
    {
        $item = LiveItem::where('live_session_id', $live)->firstOrFail();
        $place = Place::whereNull('store_id')->where('name', 'Yopougon')->firstOrFail();
        for ($i = 0; $i < $count; $i++) {
            app(LiveSales::class)->reserve($item, ['name' => 'Cliente', 'phone' => '+22507'.str_pad((string) ++$this->phone, 8, '0', STR_PAD_LEFT), 'place_id' => $place->id], 'page');
        }
    }

    private function console(string $method, string $path, array $data = []): TestResponse
    {
        return $this->apiOn(self::CONSOLE, $method, 'console/'.$path, $data);
    }

    public function test_orders_stay_open_24h_after_the_live_and_count_in_the_same_live(): void
    {
        app(Credits::class)->update(['welcome_orders' => 0]);
        $this->store->forceFill(['order_credits' => 100])->save();
        $live = $this->newLive();
        $this->start($live)->assertOk();
        $this->orders($live, 8);

        // « Terminer le live » en gardant les commandes actives 24 h : chaque commande est déjà comptée
        $this->storeApi($this->store, 'POST', "lives/{$live}/end", ['keep_hours' => 12])->assertStatus(422);
        $this->storeApi($this->store, 'POST', "lives/{$live}/end", ['keep_hours' => 24])->assertOk()
            ->assertJsonPath('data.status', 'ended')->assertJsonPath('data.orders_after', 0)
            ->assertJsonPath('data.orders_until', fn ($at) => abs(now()->addDay()->diffInMinutes($at)) < 2);
        $this->assertNull(LiveSession::find($live)->billed_at);
        $this->assertSame(92, $this->store->fresh()->order_credits);
        $this->assertSame($live, LiveSales::ordering($this->store->id)?->id);
        $this->assertNull(LiveSales::current($this->store->id));

        // Le lendemain matin, les codes marchent encore : commandes comptées dans ce live
        $this->travel(10)->hours();
        $this->orders($live, 5);
        $this->storeApi($this->store, 'GET', "lives/{$live}")->assertOk()
            ->assertJsonPath('data.orders_after', 5)->assertJsonPath('data.billing.orders', 13)->assertJsonPath('data.billing.left', 87);

        // À l'heure dite, les commandes s'arrêtent et le live est compté une fois
        $this->travel(15)->hours();
        $this->assertNull(LiveSales::ordering($this->store->id));
        $this->expectsReserveRefused($live);
        $this->artisan('live:expire')->assertSuccessful();
        $this->assertSame([13, 13], [LiveSession::find($live)->billed_orders, LiveSession::find($live)->billed_amount]);
        $this->assertSame(87, $this->store->fresh()->order_credits);
    }

    public function test_stopping_orders_early_or_starting_a_new_live_counts_the_live(): void
    {
        app(Credits::class)->update(['welcome_orders' => 0]);
        $this->store->forceFill(['order_credits' => 100])->save();
        $live = $this->newLive();
        $this->start($live)->assertOk();
        $this->orders($live, 12);
        $this->storeApi($this->store, 'POST', "lives/{$live}/end", ['keep_hours' => 48])->assertOk();
        $this->storeApi($this->store, 'POST', "lives/{$live}/stop-orders")->assertOk()
            ->assertJsonPath('data.orders_until', null)->assertJsonPath('data.billing.billed', true)->assertJsonPath('data.billing.orders', 12);
        $this->expectsReserveRefused($live);

        // Commandes encore actives quand un nouveau live commence : l'ancien s'arrête et il est compté
        $second = $this->newLive();
        $this->start($second)->assertOk();
        $this->orders($second, 3);
        $this->storeApi($this->store, 'POST', "lives/{$second}/end", ['keep_hours' => 24])->assertOk();
        $third = $this->newLive();
        $this->start($third)->assertOk();
        $this->assertNotNull(LiveSession::find($second)->billed_at);
        $this->assertSame($third, LiveSales::ordering($this->store->id)->id);
    }

    private function expectsReserveRefused(int $live): void
    {
        try {
            $this->orders($live, 1);
            $this->fail('Réservation acceptée alors que les commandes sont arrêtées.');
        } catch (BusinessRuleException $e) {
            $this->assertStringContainsString('pas en cours', $e->getMessage());
        }
    }

    /** Abonnement payé en cours, sans commandes Pro dans la formule sauf indication : seuls les packs comptent */
    private function subscribed(int $orders = 0, string $plan = 'pro'): void
    {
        $model = Plan::where('code', $plan)->sole();
        $model->update(['limits' => ['pro_orders' => $orders] + $model->limits]);
        $this->store->subscriptions()->update(['status' => 'active', 'trial_ends_at' => null, 'billing_cycle' => 'monthly', 'plan_id' => $model->id,
            'current_period_start' => now(), 'current_period_end' => now()->addDays(30)]);
    }

    public function test_a_subscriber_buys_a_pack_by_paydunya_with_ai_included(): void
    {
        // Moyen de console › Paiements : PayDunya (les packs suivent celui des abonnements)
        config(['platform.billing.provider' => 'paydunya', 'platform.billing.credentials' => ['master_key' => 'mk', 'private_key' => 'pk', 'token' => 'tk'], 'platform.billing.mode' => 'test']);

        // Pendant l'essai : une formule d'abord, pas de pack
        $this->storeApi($this->store, 'GET', 'credits')->assertOk()->assertJsonPath('data.orders', 50)->assertJsonPath('data.trial', true)->assertJsonPath('data.can_buy', false);
        $this->storeApi($this->store, 'POST', 'credits/checkout', ['pack' => 2])->assertStatus(422)->assertJsonValidationErrors('plan');

        // Formule de 5 commandes, toutes prises en live
        $this->subscribed(5);
        $ai = (int) $this->store->fresh()->ai_credits;
        $live = $this->newLive();
        $this->start($live)->assertOk();
        $this->orders($live, 5);
        $this->storeApi($this->store, 'GET', 'credits')->assertJsonPath('data.orders', 0)->assertJsonPath('data.used', 5)->assertJsonPath('data.included', 5)
            ->assertJsonPath('data.next', 'pay')->assertJsonPath('data.usage.live', 5)->assertJsonPath('data.packs.1.orders', 300)->assertJsonPath('data.packs.1.unit', 20);
        $this->storeApi($this->store, 'POST', "lives/{$live}/end")->assertOk();
        $second = $this->newLive();
        $this->start($second)->assertStatus(422)->assertJsonValidationErrors('payment');
        $this->assertSame('draft', LiveSession::find($second)->status);

        // Pack de 300 commandes (6 000 F) : commandes et IA ajoutées ensemble
        Http::fake([
            'https://app.paydunya.com/sandbox-api/v1/checkout-invoice/create' => Http::response(['response_code' => '00', 'response_text' => 'https://app.paydunya.com/sandbox-checkout/invoice/pack_1', 'token' => 'pack_1']),
            'https://app.paydunya.com/sandbox-api/v1/checkout-invoice/confirm/pack_1' => Http::response(['response_code' => '00', 'status' => 'completed', 'invoice' => ['total_amount' => 6000]]),
        ]);
        $this->storeApi($this->store, 'POST', 'credits/checkout', ['pack' => 7])->assertStatus(422);
        $pay = $this->storeApi($this->store, 'POST', 'credits/checkout', ['pack' => 2])->assertCreated()
            ->assertJsonPath('data.checkout_url', 'https://app.paydunya.com/sandbox-checkout/invoice/pack_1');
        $invoice = SubscriptionInvoice::where('number', $pay->json('data.number'))->sole();
        $this->assertSame(['paydunya', 6000, 'pending', 'credits_pack', 300, 300], [$invoice->provider, $invoice->amount, $invoice->status, $invoice->kind, $invoice->credit_orders, $invoice->ai_actions]);
        Http::assertSent(fn ($r) => str_ends_with($r->url(), 'checkout-invoice/create') && str_contains((string) ($r['actions']['return_url'] ?? ''), '/gestion/solde?paiement='));

        $this->storeApi($this->store, 'POST', "credits/{$invoice->number}/confirm")->assertOk()
            ->assertJsonPath('data.status', 'paid')->assertJsonPath('data.orders', 300)->assertJsonPath('data.extra', 300)->assertJsonPath('data.extra_ai', $ai + 300)
            ->assertJsonPath('data.next', 'ok')->assertJsonPath('data.payments.0.label', 'Pack de 300 commandes + 300 IA');
        $this->start($second)->assertOk()->assertJsonPath('data.status', 'live');

        // Les packs restent à part des factures de l'abonnement
        $this->assertNotContains($invoice->number, collect($this->storeApi($this->store, 'GET', 'billing')->json('data.invoices'))->pluck('number')->all());
    }

    public function test_unlimited_month_and_lives_left_open_are_closed_and_counted(): void
    {
        $credits = app(Credits::class);
        $credits->update(['welcome_orders' => 0]);
        $this->store->forceFill(['live_month_until' => now()->addDays(10), 'order_credits' => 0])->save();
        $live = $this->newLive();
        $this->start($live)->assertOk();
        $this->orders($live, 40);
        $this->storeApi($this->store, 'POST', "lives/{$live}/end")->assertOk();
        $this->assertSame(['month', 0, 0], [LiveSession::find($live)->billing, LiveSession::find($live)->billed_amount, $this->store->fresh()->order_credits]);
        $this->storeApi($this->store, 'GET', 'credits')->assertJsonPath('data.next', 'covered')->assertJsonPath('data.low', false);

        // Live oublié ouvert : fermé et compté au bout de 12 h
        $this->store->forceFill(['live_month_until' => null, 'order_credits' => 20])->save();
        $open = $this->newLive();
        $this->start($open)->assertOk();
        $this->orders($open, 12);
        $this->travel(13)->hours();
        $this->assertSame(1, $credits->closeStale());
        $this->assertSame(['ended', 12], [LiveSession::find($open)->status, LiveSession::find($open)->billed_amount]);
        $this->assertSame(8, $this->store->fresh()->order_credits);
    }

    public function test_the_console_sets_prices_and_offers_orders_or_ai(): void
    {
        $admin = User::factory()->create(['phone' => '+2250701020304', 'password' => 'motdepasse']);
        $admin->forceFill(['is_super_admin' => true])->save();
        $this->logout();
        $this->signInConsole('07 01 02 03 04');

        $this->console('GET', 'tarifs')->assertOk()->assertJsonPath('data.grace_days', 3)->assertJsonPath('data.welcome_orders', 50)
            ->assertJsonPath('data.packs.0.price', 2500)->assertJsonPath('data.packs.1.advised', true);
        $packs = $this->console('GET', 'tarifs')->json('data.packs');
        $packs[0]['price'] = 3000;
        $this->console('PUT', 'tarifs', ['packs' => $packs, 'grace_days' => 5])->assertOk()
            ->assertJsonPath('data.packs.0.price', 3000)->assertJsonPath('data.grace_days', 5);
        $this->assertSame(30, app(Credits::class)->packs()[0]['unit']);

        $this->console('POST', "stores/{$this->store->id}/credits", ['orders' => 40, 'ai' => 10])->assertOk()->assertJsonPath('data.orders', 90);
        $this->console('POST', "stores/{$this->store->id}/credits", [])->assertStatus(422);
        $this->assertSame(['offered', 0, 40], [SubscriptionInvoice::where('kind', 'credits_pack')->sole()->status, SubscriptionInvoice::where('kind', 'credits_pack')->sole()->amount, SubscriptionInvoice::where('kind', 'credits_pack')->sole()->credit_orders]);
        $this->console('GET', "stores/{$this->store->id}")->assertJsonPath('data.credits.orders', 40)->assertJsonPath('data.credits.left', 90);
    }

    public function test_old_settings_with_three_packs_are_kept(): void
    {
        PlatformSetting::put('billing.credits', json_encode(['paid' => true, 'pack1_orders' => 50, 'pack1_price' => 1500, 'pack1_ai' => 10,
            'pack2_orders' => 200, 'pack2_price' => 5000, 'pack2_ai' => 200, 'pack3_orders' => 800, 'pack3_price' => 16000, 'pack3_ai' => 900]));

        $this->assertSame([
            ['index' => 1, 'orders' => 50, 'price' => 1500, 'ai' => 10, 'unit' => 30, 'advised' => false],
            ['index' => 2, 'orders' => 200, 'price' => 5000, 'ai' => 200, 'unit' => 25, 'advised' => true],
            ['index' => 3, 'orders' => 800, 'price' => 16000, 'ai' => 900, 'unit' => 20, 'advised' => false],
        ], app(Credits::class)->packs());
        // Réglage d'un autre champ : la liste est enregistrée telle quelle
        app(Credits::class)->update(['alert_at' => 5]);
        $this->assertSame([50, 200, 800], array_column(app(Credits::class)->packs(), 'orders'));
    }

    public function test_the_console_adds_hides_removes_and_advises_packs(): void
    {
        $admin = User::factory()->create(['phone' => '+2250701020304', 'password' => 'motdepasse']);
        $admin->forceFill(['is_super_admin' => true])->save();
        $this->logout();
        $this->signInConsole('07 01 02 03 04');
        $packs = $this->console('GET', 'tarifs')->assertJsonPath('data.max_packs', Credits::MAX_PACKS)->json('data.packs');

        // Un 4e pack (nouveau numéro), le pack 1 masqué, le conseil passe au nouveau pack, le pack 3 retiré
        $packs[0]['active'] = false;
        $packs[1]['advised'] = false;
        unset($packs[2]);
        $packs[] = ['orders' => 5000, 'price' => 60000, 'ai' => 5000, 'advised' => true];
        $this->console('PUT', 'tarifs', ['packs' => array_values($packs)])->assertOk()
            ->assertJsonPath('data.packs.2.id', 4)->assertJsonPath('data.packs.2.advised', true)->assertJsonPath('data.packs.0.active', false);
        $this->assertSame([[2, false], [4, true]], array_map(fn ($p) => [$p['index'], $p['advised']], app(Credits::class)->packs()));

        // Refusé : deux conseillés, même taille, aucun pack affiché, trop de packs
        $two = $this->console('GET', 'tarifs')->json('data.packs');
        $two[1]['advised'] = true;
        $this->console('PUT', 'tarifs', ['packs' => $two])->assertStatus(422)->assertJsonValidationErrors('packs');
        $this->console('PUT', 'tarifs', ['packs' => [['orders' => 100, 'price' => 2500, 'ai' => 0], ['orders' => 100, 'price' => 2000, 'ai' => 0]]])->assertStatus(422)->assertJsonValidationErrors('packs');
        $this->console('PUT', 'tarifs', ['packs' => [['orders' => 100, 'price' => 2500, 'ai' => 0, 'active' => false]]])->assertStatus(422)->assertJsonValidationErrors('packs');
        $many = array_map(fn ($i) => ['orders' => $i * 100, 'price' => $i * 2000, 'ai' => 0], range(1, Credits::MAX_PACKS + 1));
        $this->console('PUT', 'tarifs', ['packs' => $many])->assertStatus(422)->assertJsonValidationErrors('packs');

        // La boutique voit le nouveau pack conseillé et peut l'acheter, pas le pack masqué ni le pack retiré
        $this->logout();
        $this->actingAs($this->store->owner);
        $this->subscribed(1000);
        $this->storeApi($this->store, 'GET', 'credits')->assertJsonCount(2, 'data.packs')->assertJsonPath('data.packs.1.advised', true);
        config(['platform.billing.provider' => 'paydunya', 'platform.billing.credentials' => ['master_key' => 'mk', 'private_key' => 'pk', 'token' => 'tk'], 'platform.billing.mode' => 'test']);
        Http::fake(['https://app.paydunya.com/sandbox-api/v1/checkout-invoice/create' => Http::response(['response_code' => '00', 'response_text' => 'https://app.paydunya.com/sandbox-checkout/invoice/p4', 'token' => 'p4'])]);
        $this->storeApi($this->store, 'POST', 'credits/checkout', ['pack' => 1])->assertStatus(422);
        $this->storeApi($this->store, 'POST', 'credits/checkout', ['pack' => 3])->assertStatus(422);
        $pay = $this->storeApi($this->store, 'POST', 'credits/checkout', ['pack' => 4])->assertCreated();
        $invoice = SubscriptionInvoice::where('number', $pay->json('data.number'))->sole();
        $this->assertSame([60000, 5000, 5000], [$invoice->amount, $invoice->credit_orders, $invoice->ai_actions]);
    }

    public function test_a_pack_is_paid_by_the_wave_merchant_link_chosen_in_the_console(): void
    {
        $this->subscribed(30);
        // Console › Paiements : lien marchand Wave (l'ancien réglage PayDunya des recharges ne compte plus)
        config(['platform.billing.provider' => 'wave_link', 'platform.billing.wave_link' => 'https://pay.wave.com/m/M_ci_test/c/ci/', 'platform.billing.credentials' => []]);
        app(BillingSettings::class)->update(['validator_email' => 'paiements@jibiat.com']);
        Notification::fake();

        $this->storeApi($this->store, 'GET', 'credits')->assertOk()->assertJsonPath('data.manual_payment', true)->assertJsonPath('data.orders', 30);
        // Le numéro Wave qui paie est demandé
        $this->storeApi($this->store, 'POST', 'credits/checkout', ['pack' => 2])->assertStatus(422)->assertJsonValidationErrors('payer_phone');
        $pay = $this->storeApi($this->store, 'POST', 'credits/checkout', ['pack' => 2, 'payer_phone' => '0708091011'])->assertCreated()
            ->assertJsonPath('data.manual', true)->assertJsonPath('data.checkout_url', 'https://pay.wave.com/m/M_ci_test/c/ci/?amount=6000')
            ->assertJsonPath('data.invoice.plan', 'Pack de 300 commandes + 300 IA')->assertJsonPath('data.invoice.cycle_label', 'recharge');
        $number = $pay->json('data.number');
        $invoice = SubscriptionInvoice::where('number', $number)->sole();
        $this->assertSame(['wave_link', 'pending', 'credits_pack', '07 08 09 10 11'], [$invoice->provider, $invoice->status, $invoice->kind, $invoice->raw['payer_phone']]);
        Notification::assertSentOnDemand(WavePaymentToValidate::class);

        // « J'ai payé » : en attente de vérification, rien n'est encore ajouté
        $this->storeApi($this->store, 'POST', "credits/{$number}/paid")->assertOk()->assertJsonPath('data.orders', 30)
            ->assertJsonPath('data.payments.0.manual', true)->assertJsonPath('data.payments.0.claimed_at', fn ($v) => $v !== null);
        // L'écran relit la recharge en attendant la décision
        $this->storeApi($this->store, 'POST', "credits/{$number}/confirm")->assertOk()->assertJsonPath('data.status', 'pending');

        // Le validateur confirme dans la console : commandes et IA ajoutées
        $admin = User::factory()->create(['phone' => '+2250701020304', 'password' => 'motdepasse']);
        $admin->forceFill(['is_super_admin' => true])->save();
        $this->logout();
        $this->signInConsole('07 01 02 03 04');
        $this->console('GET', 'tarifs')->assertJsonPath('data.provider', 'wave_link')->assertJsonPath('data.provider_ready', true);
        $pending = $this->console('GET', 'payments/pending')->assertOk()->assertJsonPath('data.0.number', $number)->assertJsonPath('data.0.plan', 'Pack de 300 commandes + 300 IA');
        $this->console('POST', 'payments/'.$pending->json('data.0.id').'/decide', ['decision' => 'received'])->assertOk()->assertJsonPath('data.status', 'paid');
        $this->assertSame([300, 'paid'], [(int) $this->store->fresh()->order_credits, $invoice->fresh()->status]);
        // L'écran de la boutique voit la recharge validée, et le solde à jour
        $this->logout();
        $this->actingAs($this->store->owner);
        $this->storeApi($this->store, 'POST', "credits/{$number}/confirm")->assertOk()->assertJsonPath('data.status', 'paid')->assertJsonPath('data.orders', 330);
    }
}
