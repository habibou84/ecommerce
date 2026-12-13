<?php

namespace Tests\Feature;

use App\Models\AdminAction;
use App\Models\BagOrder;
use App\Models\Store;
use App\Models\User;
use App\Notifications\BagOrderNotice;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Sachets personnalisés : réglages de la console (prix par format et par palier, acompte, minimum), maquette et
 * logo, bon à tirer, acompte puis solde annoncés par Wave et confirmés, production jusqu'à la livraison, annulation.
 */
class SachetsTest extends TestCase
{
    private const CONSOLE = 'http://admin.localhost';

    private Store $store;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        Storage::fake('public');
        config(['platform.billing.wave_link' => 'https://pay.wave.com/m/M_jibiat/c/ci/']);
        $this->admin = User::factory()->create(['phone' => '+2250701020304']);
        $this->admin->forceFill(['is_super_admin' => true] + self::consoleTwoFactor())->save();
        $this->store = $this->createStore(['slug' => 'awa', 'name' => 'Awa Mode']);
    }

    private function console(string $method, string $path, array $data = []): TestResponse
    {
        return $this->actingAs($this->admin)->withSession(['console_admin' => $this->admin->id, 'console_since' => now()->timestamp])
            ->apiOn(self::CONSOLE, $method, 'console/'.$path, $data);
    }

    private function shop(string $method, string $path, array $data = [], ?Store $store = null): TestResponse
    {
        $store ??= $this->store;
        $this->actingAs($store->owner);

        return $this->storeApi($store, $method, $path, $data);
    }

    private function open(int $depositRate = 50): void
    {
        // Fermé tant que la console ne l'ouvre pas
        $this->shop('GET', 'sachets')->assertOk()->assertJsonPath('data.open', false)->assertJsonPath('data.formats', []);
        $this->console('PUT', 'sachets/settings', ['enabled' => true, 'deposit_rate' => 50, 'min_quantity' => 200, 'prices' => ['S' => [], 'M' => [], 'L' => []]])
            ->assertStatus(422)->assertJsonPath('errors.prices.0', 'Indiquez le prix d\'au moins un format.');
        $this->console('PUT', 'sachets/settings', ['enabled' => true, 'deposit_rate' => 50, 'min_quantity' => 200, 'prices' => [
            'S' => [['from' => 200, 'price' => 150], ['from' => 200, 'price' => 140]], 'M' => [], 'L' => [],
        ]])->assertStatus(422);
        $this->console('PUT', 'sachets/settings', ['enabled' => true, 'deposit_rate' => $depositRate, 'min_quantity' => 200, 'prices' => [
            'S' => [['from' => 1000, 'price' => 120], ['from' => 200, 'price' => 150]],
            'M' => [['from' => 200, 'price' => 200], ['from' => 1000, 'price' => 160]],
            'L' => [],
        ]])->assertOk()->assertJsonPath('data.open', true)->assertJsonPath('data.settings.prices.S.0.from', 200);
    }

    /**
     * @return array<string, mixed>
     */
    private function orderData(array $overrides = []): array
    {
        return array_merge([
            'company' => 'Awa Mode', 'tagline' => 'Mode & accessoires', 'social' => '@awamode', 'whatsapp' => '07 07 07 07 07',
            'bag_color' => 'blanc', 'logo_color' => '#6b2d5c', 'logo_path' => null,
            'lines' => [['format' => 'S', 'quantity' => 300], ['format' => 'M', 'quantity' => 400]],
            'payer_phone' => '0708080808', 'rights' => true, 'approved' => true,
        ], $overrides);
    }

    public function test_a_merchant_designs_approves_and_pays_deposit_then_balance(): void
    {
        $this->open();
        $this->shop('GET', 'auth/me')->assertJsonPath('data.sachets', true);
        $this->shop('GET', 'sachets')->assertJsonPath('data.open', true)->assertJsonCount(2, 'data.formats')
            ->assertJsonPath('data.formats.1.code', 'M')->assertJsonPath('data.defaults.company', 'Awa Mode')->assertJsonPath('data.min_quantity', 200);

        // Devis : le palier dépend de la quantité totale
        $this->shop('POST', 'sachets/quote', ['lines' => [['format' => 'S', 'quantity' => 600], ['format' => 'M', 'quantity' => 400]]])->assertOk()
            ->assertJsonPath('data.total', 600 * 120 + 400 * 160)->assertJsonPath('data.deposit', 68000);

        // Logo envoyé : l'original est gardé pour l'imprimeur
        $logo = $this->shop('POST', 'sachets/logo', ['image' => UploadedFile::fake()->image('logo.png', 800, 800)])->assertOk()->json('data');
        $this->assertStringStartsWith("stores/{$this->store->id}/sachets/", $logo['path']);
        Storage::disk('public')->assertExists("{$logo['path']}/original.png");

        // Refus : quantités hors pas, sous le minimum, bon à tirer non validé, format non proposé
        $this->shop('POST', 'sachets/orders', $this->orderData(['lines' => [['format' => 'S', 'quantity' => 275]]]))->assertStatus(422)
            ->assertJsonPath('errors.lines.0', 'Les quantités se commandent par 50.');
        $this->shop('POST', 'sachets/orders', $this->orderData(['lines' => [['format' => 'S', 'quantity' => 150]]]))->assertStatus(422)
            ->assertJsonPath('errors.lines.0', 'Commandez au moins 200 sachets au total.');
        $this->shop('POST', 'sachets/orders', $this->orderData(['approved' => false]))->assertStatus(422)
            ->assertJsonPath('errors.approved.0', 'Validez la maquette (bon à tirer) avant de commander.');
        $this->shop('POST', 'sachets/orders', $this->orderData(['lines' => [['format' => 'L', 'quantity' => 300]]]))->assertStatus(422);

        $order = $this->shop('POST', 'sachets/orders', $this->orderData(['logo_path' => $logo['path']]))->assertCreated()
            ->assertJsonPath('data.status', 'awaiting_deposit')->assertJsonPath('data.total', 300 * 150 + 400 * 200)
            ->assertJsonPath('data.deposit', 62500)->assertJsonPath('data.due.kind', 'deposit')
            ->assertJsonPath('data.due.wave_url', 'https://pay.wave.com/m/M_jibiat/c/ci/?amount=62500')
            ->assertJsonPath('data.design.logo_color', '#6B2D5C')->assertJsonPath('data.can_cancel', true)->json('data');
        $this->assertMatchesRegularExpression('/^SAC-\d{4}-\d{6}$/', $order['number']);
        // Logo figé dans la commande : une copie, original compris
        $frozen = BagOrder::sole()->design['logo_path'];
        $this->assertNotSame($logo['path'], $frozen);
        Storage::disk('public')->assertExists("{$frozen}/original.png");

        // Acompte annoncé puis confirmé : la production démarre, l'e-commerçant ne peut plus annuler
        $this->shop('POST', "sachets/orders/{$order['id']}/paid")->assertOk()->assertJsonPath('data.due.claimed', true)->assertJsonPath('data.deposit_status', 'claimed');
        $this->console('GET', 'sachets?status=open')->assertJsonPath('data.totals.to_check', 1)->assertJsonPath('data.orders.0.store.name', 'Awa Mode')
            ->assertJsonPath('data.orders.0.payer_phone', '07 08 08 08 08')->assertJsonPath('data.orders.0.logo_file_url', Storage::disk('public')->url("{$frozen}/original.png"));
        $this->console('POST', "sachets/orders/{$order['id']}/paid", ['kind' => 'balance', 'paid' => true])->assertStatus(422);
        $this->console('POST', "sachets/orders/{$order['id']}/paid", ['kind' => 'deposit', 'paid' => true])->assertOk()
            ->assertJsonPath('data.orders.0.status', 'in_production')->assertJsonPath('data.totals.in_production', 1);
        $this->shop('POST', "sachets/orders/{$order['id']}/cancel")->assertStatus(422);
        $this->shop('GET', 'sachets')->assertJsonPath('data.orders.0.due.kind', 'balance')->assertJsonPath('data.orders.0.due.amount', 62500);

        // Production, livraison, solde
        $this->console('POST', "sachets/orders/{$order['id']}/status", ['status' => 'in_production'])->assertStatus(422);
        $this->console('POST', "sachets/orders/{$order['id']}/status", ['status' => 'shipping'])->assertOk();
        $this->shop('POST', "sachets/orders/{$order['id']}/paid")->assertOk()->assertJsonPath('data.balance_status', 'claimed');
        $this->console('POST', "sachets/orders/{$order['id']}/status", ['status' => 'delivered'])->assertOk();
        $this->console('POST', "sachets/orders/{$order['id']}/paid", ['kind' => 'deposit', 'paid' => false])->assertStatus(422);
        $this->console('POST', "sachets/orders/{$order['id']}/paid", ['kind' => 'balance', 'paid' => true])->assertOk()
            ->assertJsonPath('data.totals.sales', 125000)->assertJsonPath('data.totals.open', 0);
        $done = BagOrder::sole();
        $this->assertSame(['delivered', 'paid', 'paid'], [$done->status, $done->deposit_status, $done->balance_status]);
        $this->assertNull($done->due());
        $this->console('POST', "sachets/orders/{$order['id']}/status", ['status' => 'cancelled'])->assertStatus(422);

        // Acompte reçu, en livraison, livrée, solde reçu : prévenu à chaque fois ; tout est au journal
        Notification::assertSentToTimes($this->store->owner, BagOrderNotice::class, 4);
        $this->assertSame(1, AdminAction::where('action', 'sachets_settings')->count());
        $this->assertSame(4, AdminAction::where('action', 'like', 'sachets_order%')->count());
    }

    public function test_cancellation_tenancy_and_full_deposit(): void
    {
        $this->open(depositRate: 100);
        $koffi = $this->createStore(['slug' => 'koffi']);

        // Logo d'une autre boutique : refusé
        $foreign = $this->shop('POST', 'sachets/logo', ['image' => UploadedFile::fake()->image('logo.png', 400, 400)], $koffi)->json('data.path');
        $this->shop('POST', 'sachets/orders', $this->orderData(['logo_path' => $foreign]))->assertStatus(422)
            ->assertJsonPath('errors.logo_path.0', 'Logo introuvable : envoyez-le à nouveau.');

        // Acompte de 100 % : pas de solde ; 1 000 sachets au total : prix du second palier
        $order = $this->shop('POST', 'sachets/orders', $this->orderData(['lines' => [['format' => 'S', 'quantity' => 1000]]]))->assertCreated()
            ->assertJsonPath('data.total', 120000)->assertJsonPath('data.deposit', 120000)->assertJsonPath('data.balance', 0)
            ->assertJsonPath('data.balance_status', 'paid')->json('data');

        // Une autre boutique ne voit ni n'annule la commande
        $this->shop('GET', 'sachets', [], $koffi)->assertJsonPath('data.orders', []);
        $this->shop('POST', "sachets/orders/{$order['id']}/cancel", [], $koffi)->assertNotFound();

        // Annulée par l'e-commerçant avant l'acompte ; plus de paiement attendu
        $this->shop('POST', "sachets/orders/{$order['id']}/cancel")->assertOk()->assertJsonPath('data.status', 'cancelled')->assertJsonPath('data.due', null);
        $this->console('POST', "sachets/orders/{$order['id']}/paid", ['kind' => 'deposit', 'paid' => true])->assertStatus(422);

        // Fermé dans la console : plus proposé
        $this->console('PUT', 'sachets/settings', ['enabled' => false, 'deposit_rate' => 50, 'min_quantity' => 200, 'prices' => ['S' => [], 'M' => [], 'L' => []]])->assertOk();
        $this->shop('POST', 'sachets/orders', $this->orderData())->assertStatus(422);
    }
}
