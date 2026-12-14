<?php

namespace Tests\Feature\Billing;

use App\Enums\SubscriptionStatus;
use App\Models\PlatformSetting;
use App\Models\Store;
use App\Models\SubscriptionInvoice;
use App\Models\User;
use App\Models\WaveNotification;
use App\Notifications\PaymentPhoneAlert;
use App\Notifications\WavePaymentToValidate;
use App\Services\Billing\PaymentPhone;
use App\Services\Billing\WaveNotifications;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Téléphone des paiements de la plateforme (application Passerelle) : la notification de Wave Business valide seule la
 * facture du même numéro et du même montant ; le téléphone signe ses envois, donne de ses nouvelles, sonne pour un
 * paiement déclaré payé et y répond avec son code.
 */
class PaymentPhoneTest extends TestCase
{
    private const CONSOLE = 'http://admin.localhost';

    private const URL = 'http://api.localhost/webhooks/wave-notifications';

    private Store $store;

    private string $token;

    /** @var array<string, array{0: \OpenSSLAsymmetricKey, 1: string}> */
    private array $phones = [];

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        $admin = User::factory()->create(['phone' => '+2250701020304', 'password' => 'motdepasse', 'name' => 'Équipe Jibiat']);
        $admin->forceFill(['is_super_admin' => true])->save();
        $this->store = $this->createStore(['slug' => 'awa', 'name' => 'Awa Mode']);

        $this->signIn();
        $this->console('PUT', 'payments/settings', ['provider' => 'wave_link', 'wave_link' => 'https://pay.wave.com/m/M_ci_test/c/ci/',
            'validator_email' => 'paiements@jibiat.com', 'validator_phone' => '0507016739'])->assertOk();
        config(['mail.default' => 'array']);
        $this->console('POST', 'payments/gateway', ['current_password' => 'faux'])->assertStatus(422);
        $code = $this->console('POST', 'payments/gateway', ['current_password' => 'motdepasse'])->assertOk()
            ->assertJsonPath('data.gateway.linked', true)->assertJsonPath('data.gateway.protected', false)->json('data.gateway_code');
        [$url, $this->token] = explode('#', $code);
        $this->assertSame(self::URL, $url);
        // Le code de liaison n'est gardé que haché
        $this->assertStringNotContainsString($this->token, (string) PlatformSetting::find('gateway.token')->value);
    }

    private function console(string $method, string $path, array $data = []): TestResponse
    {
        return $this->apiOn(self::CONSOLE, $method, 'console/'.$path, $data);
    }

    private function signIn(): void
    {
        $this->logout();
        $this->signInConsole('07 01 02 03 04');
    }

    /** L'e-commerçant lance un paiement Wave : facture en attente */
    private function checkout(string $plan = 'pro', string $phone = '0708091011', ?Store $store = null): SubscriptionInvoice
    {
        $store ??= $this->store;
        $this->logout();
        $this->actingAs($store->owner);
        $number = $this->storeApi($store, 'POST', 'billing/checkout', ['plan' => $plan, 'cycle' => 'monthly', 'method' => 'wave', 'payer_phone' => $phone])
            ->assertCreated()->json('data.number');

        return SubscriptionInvoice::withoutGlobalScopes()->where('number', $number)->sole();
    }

    /** Envoi signé par le téléphone $phone ; $shift : décalage de son horloge (secondes) */
    private function phone(array $body, string $phone = 'relie', int $shift = 0, ?string $token = null): TestResponse
    {
        $this->logout();
        if (! isset($this->phones[$phone])) {
            $private = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
            $this->phones[$phone] = [$private, preg_replace('/-----[A-Z ]+-----|\s/', '', openssl_pkey_get_details($private)['key'])];
        }
        [$private, $public] = $this->phones[$phone];
        $time = (string) (now()->getTimestamp() + $shift);
        openssl_sign($time."\n".json_encode($body), $signature, $private, OPENSSL_ALGO_SHA256);

        return $this->postJson(self::URL, $body, ['Authorization' => 'Bearer '.($token ?? $this->token), 'X-Passerelle-Time' => $time,
            'X-Passerelle-Key' => $public, 'X-Passerelle-Signature' => base64_encode($signature)]);
    }

    private function wave(string $amount = '12 500F', string $phone = '0708091011', ?Carbon $paidAt = null, string $key = 'k'): TestResponse
    {
        $at = ($paidAt ?? now())->copy()->setTimezone('Africa/Abidjan')->format('d/m/Y H\hi');

        return $this->phone(['title' => 'Paiement réussi!', 'text' => "Paiement À DISTANCE reçu: Awa Koné ({$phone}) a payé {$amount} le {$at}.",
            'key' => $key.'|'.$amount.$phone.$at, 'posted_at' => now()->toIso8601String()]);
    }

    public function test_the_wave_notification_validates_the_invoice_of_the_same_number_and_amount(): void
    {
        $invoice = $this->checkout();
        $this->travel(1)->minutes();

        // Autre numéro, autre montant : rien n'est validé
        $this->wave('12 500F', '0700000000')->assertOk()->assertJsonPath('data.outcome', 'unmatched');
        $this->wave('3 500F')->assertOk()->assertJsonPath('data.outcome', 'unmatched');
        // Ce qui n'est pas un paiement reçu n'est pas lu
        $this->phone(['text' => 'Votre solde est de 12 500F.', 'key' => 's'])->assertOk()->assertJsonPath('data.outcome', 'ignored');
        $this->assertSame('pending', $invoice->fresh()->status);

        // Même numéro, même montant : l'abonnement s'active sans personne
        $this->wave()->assertOk()->assertJsonPath('data.outcome', 'matched');
        $invoice->refresh();
        $this->assertSame(['paid', 'passerelle'], [$invoice->status, $invoice->raw['validated_by']]);
        $sub = $this->store->currentSubscription()->first();
        $this->assertSame([SubscriptionStatus::Active, 'pro'], [$sub->status, $sub->plan->code]);

        // La même notification renvoyée par le téléphone ne compte qu'une fois
        $this->wave()->assertOk()->assertJsonPath('data.outcome', 'matched');
        $this->assertSame(1, WaveNotification::where('outcome', 'matched')->count());

        // La console montre ce qui a été reçu
        $this->signIn();
        $this->console('GET', 'payments/notifications')->assertOk()->assertJsonCount(4, 'data')
            ->assertJsonPath('data.0.outcome', 'matched')->assertJsonPath('data.0.invoice', $invoice->number)->assertJsonPath('data.0.store', 'Awa Mode');
        $this->console('GET', 'payments/pending')->assertJsonCount(0, 'data');
    }

    public function test_in_doubt_nothing_is_validated(): void
    {
        // Paiement fait avant la facture : il ne la paie pas
        $paid = now()->subMinutes(30);
        $invoice = $this->checkout();
        $this->wave('12 500F', '0708091011', $paid)->assertJsonPath('data.outcome', 'unmatched');

        // Deux boutiques, même numéro et même montant : au validateur de choisir
        $other = $this->createStore(['slug' => 'binta', 'name' => 'Binta Shop']);
        $second = $this->checkout('pro', '0708091011', $other);
        $this->travel(1)->minutes();
        $this->wave()->assertJsonPath('data.outcome', 'ambiguous');
        $this->assertSame(['pending', 'pending'], [$invoice->fresh()->status, $second->fresh()->status]);

        // Le même achat lancé deux fois par la même boutique : un seul paiement, la dernière facture est payée
        $this->signIn();
        $this->console('POST', "payments/{$second->id}/decide", ['decision' => 'missing'])->assertOk();
        $again = $this->checkout();
        $this->travel(1)->minutes();
        $this->wave('12 500F', '0708091011', null, 'k2')->assertJsonPath('data.outcome', 'matched');
        $this->assertSame(['cancelled', 'paid'], [$invoice->fresh()->status, $again->fresh()->status]);
    }

    public function test_the_link_code_alone_is_not_enough(): void
    {
        $invoice = $this->checkout();
        $this->travel(1)->minutes();
        $text = ['text' => 'Paiement reçu: Awa Koné (0708091011) a payé 12 500F.', 'key' => 'x'];

        // Sans code de liaison, ou sans signature : refusé
        $this->phone($text, 'relie', 0, 'faux')->assertUnauthorized();
        $this->logout();
        $this->postJson(self::URL, $text, ['Authorization' => 'Bearer '.$this->token])->assertUnauthorized();

        // Le téléphone relié signe son premier envoi : sa clé est retenue
        $this->phone(['test' => true])->assertOk()->assertJsonPath('data.outcome', 'test')->assertJsonPath('data.pin_set', false);
        $this->signIn();
        $this->console('GET', 'payments/settings')->assertJsonPath('data.gateway.protected', true)->assertJsonPath('data.gateway.seen_at', fn ($v) => $v !== null)
            ->assertJsonMissingPath('data.gateway.token')->assertJsonMissingPath('data.gateway.key');

        // Code de liaison volé : un autre téléphone, un envoi modifié ou une horloge décalée ne passent pas
        $this->phone($text, 'voleur')->assertUnauthorized();
        $this->phone(['heartbeat' => true], 'relie', -3600)->assertStatus(409)->assertJsonPath('server_time', now()->getTimestamp());
        $this->logout();
        $this->postJson(self::URL, $text, ['Authorization' => 'Bearer '.$this->token, 'X-Passerelle-Time' => (string) now()->getTimestamp(),
            'X-Passerelle-Key' => $this->phones['relie'][1], 'X-Passerelle-Signature' => 'AAAA'])->assertUnauthorized();
        $this->assertSame('pending', $invoice->fresh()->status);

        // Le vrai téléphone valide toujours
        $this->phone($text)->assertOk()->assertJsonPath('data.outcome', 'matched');

        // Autre téléphone relié depuis la console : l'ancien n'est plus écouté ; délié : plus personne
        $this->signIn();
        $token = explode('#', $this->console('POST', 'payments/gateway', ['current_password' => 'motdepasse'])->assertOk()->json('data.gateway_code'))[1];
        $this->phone(['heartbeat' => true])->assertUnauthorized();
        $this->phone(['heartbeat' => true], 'nouveau', 0, $token)->assertOk();
        $this->signIn();
        $this->console('DELETE', 'payments/gateway')->assertOk()->assertJsonPath('data.gateway.linked', false);
        $this->phone(['heartbeat' => true], 'nouveau', 0, $token)->assertUnauthorized();
    }

    public function test_the_phone_rings_for_a_declared_payment_and_answers_with_its_code(): void
    {
        $invoice = $this->checkout();
        $beat = fn () => $this->phone(['heartbeat' => true, 'battery' => 80, 'charging' => true, 'listener' => true, 'version' => '3.1'])->assertOk();
        $decide = fn (string $what, ?string $pin, string $decision = 'received') => $this->phone(['decide' => $what, 'decision' => $decision, 'pin' => $pin]);

        // Pas encore déclaré payé : le téléphone ne sonne pas
        $beat()->assertJsonPath('data.alarms', [])->assertJsonPath('data.pin_set', false);
        $this->logout();
        $this->actingAs($this->store->owner);
        $this->storeApi($this->store, 'POST', "billing/invoices/{$invoice->number}/paid")->assertOk();
        $beat()->assertJsonCount(1, 'data.alarms')->assertJsonPath('data.alarms.0.id', "p{$invoice->id}")->assertJsonPath('data.alarms.0.amount', '12 500 F')
            ->assertJsonPath('data.alarms.0.line', fn (string $line) => str_contains($line, 'Awa Mode'));

        // Répondre demande le code choisi sur le téléphone ; le changer demande l'ancien
        $decide("p{$invoice->id}", '4821')->assertStatus(409)->assertJsonPath('code', 'pin_missing');
        $this->phone(['set_pin' => '12'])->assertStatus(422);
        $this->phone(['set_pin' => '4821'])->assertOk()->assertJsonPath('data.outcome', 'pin_set');
        $this->phone(['set_pin' => '1111'])->assertForbidden();
        $this->assertStringNotContainsString('4821', (string) PlatformSetting::find('gateway.pin')->value);
        $decide("p{$invoice->id}", null)->assertForbidden();
        $decide("p{$invoice->id}", '0000')->assertForbidden()->assertJsonPath('code', 'pin_wrong');
        $this->assertSame('pending', $invoice->fresh()->status);
        $decide('p999999', '4821')->assertNotFound();

        // « Reçu » avec le bon code : l'abonnement s'active, la sonnerie s'arrête
        $decide("p{$invoice->id}", '4821')->assertOk()->assertJsonPath('data.outcome', 'decided')->assertJsonPath('data.status', 'received');
        $this->assertSame(['paid', 'telephone'], [$invoice->fresh()->status, $invoice->fresh()->raw['validated_by']]);
        $beat()->assertJsonPath('data.alarms', [])->assertJsonPath('data.pin_set', true);

        // Cinq codes faux : la réponse est bloquée, même avec le bon code
        $other = $this->checkout('starter');
        foreach (range(1, PaymentPhone::PIN_ATTEMPTS) as $try) {
            $decide("p{$other->id}", '9999')->assertForbidden();
        }
        $decide("p{$other->id}", '4821')->assertStatus(429)->assertJsonPath('code', 'pin_locked');
        $this->assertSame('pending', $other->fresh()->status);
    }

    public function test_the_validator_is_reminded_until_the_declared_payment_is_decided(): void
    {
        $invoice = $this->checkout();
        $notifications = fn () => app(WaveNotifications::class);
        $this->assertSame(0, $notifications()->remind());
        $this->storeApi($this->store, 'POST', "billing/invoices/{$invoice->number}/paid")->assertOk();
        Notification::assertSentOnDemandTimes(WavePaymentToValidate::class, 2);

        // Relances 5, 15, 30 et 60 minutes après « J'ai payé », une seule à chaque fois
        $this->travel(4)->minutes();
        $this->assertSame(0, $notifications()->remind());
        $this->travel(2)->minutes();
        $this->assertSame(1, $notifications()->remind());
        $this->assertSame(0, $notifications()->remind());
        $this->travel(10)->minutes();
        $this->assertSame(1, $notifications()->remind());
        Notification::assertSentOnDemandTimes(WavePaymentToValidate::class, 4);

        // Décidé : plus de relance
        $this->signIn();
        $this->console('POST', "payments/{$invoice->id}/decide", ['decision' => 'received'])->assertOk();
        $this->travel(20)->minutes();
        $this->assertSame(0, $notifications()->remind());
    }

    public function test_the_validator_is_told_when_the_phone_goes_wrong(): void
    {
        $phone = fn () => app(PaymentPhone::class);
        $beat = fn (array $data) => $this->phone(['heartbeat' => true, ...$data])->assertOk()->assertJsonPath('data.outcome', 'heartbeat');

        // Relié mais jamais vu : pas encore surveillé
        $this->assertFalse($phone()->watch());
        $beat(['battery' => 80, 'charging' => true, 'listener' => true, 'version' => '3.1']);
        $this->signIn();
        $this->console('GET', 'payments/settings')->assertJsonPath('data.gateway.monitored', true)->assertJsonPath('data.gateway.battery', 80)
            ->assertJsonPath('data.gateway.problems', [])->assertJsonPath('data.gateway.app_url', 'https://jibiat.com/app/passerelle.apk');
        $this->assertFalse($phone()->watch());

        // Débranché, batterie faible : une alerte par e-mail au validateur, pas deux
        $beat(['battery' => 12, 'charging' => false, 'listener' => true]);
        $this->assertTrue($phone()->watch());
        $this->assertFalse($phone()->watch());
        Notification::assertSentOnDemand(PaymentPhoneAlert::class, fn (PaymentPhoneAlert $n, $channels, AnonymousNotifiable $to) => $to->routes['mail'] === 'paiements@jibiat.com'
            && str_contains($n->toMail($to)->render(), 'Batterie à 12 %'));

        // Plus de nouvelles : signalé tout de suite, rappelé une heure plus tard
        $this->travel(PaymentPhone::SILENT_MINUTES + 1)->minutes();
        $this->assertTrue($phone()->watch());
        $this->signIn();
        $this->console('GET', 'payments/settings')->assertJsonPath('data.gateway.problems.0.code', 'silent');
        $this->travel(30)->minutes();
        $this->assertFalse($phone()->watch());
        $this->travel(31)->minutes();
        $this->assertTrue($phone()->watch());

        // De retour : un message, puis plus rien
        $beat(['battery' => 60, 'charging' => true, 'listener' => true]);
        $this->assertTrue($phone()->watch());
        $this->assertFalse($phone()->watch());
        Notification::assertSentOnDemand(PaymentPhoneAlert::class, fn (PaymentPhoneAlert $n, $channels, AnonymousNotifiable $to) => str_contains($n->toMail($to)->render(), 'de nouveau en ligne'));
    }

    public function test_reading_the_wave_business_text(): void
    {
        $parsed = WaveNotifications::parse("Paiement À DISTANCE reçu: Mahamadou Adamu (0709980885) a payé 25\u{00A0}000F le 06/12/2026 08h45.");
        $this->assertSame(['Mahamadou Adamu', '+2250709980885', 25000, '2026-12-06 08:45'], [$parsed['name'], $parsed['phone'], $parsed['amount'], $parsed['paid_at']->format('Y-m-d H:i')]);
        $this->assertNull(WaveNotifications::parse('Vous avez envoyé 5 000F à Awa (0709980885).'));
        $this->assertNull(WaveNotifications::parse('Paiement reçu: Awa (07) a payé 0F.'));
    }
}
