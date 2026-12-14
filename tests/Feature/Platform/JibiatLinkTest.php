<?php

namespace Tests\Feature\Platform;

use App\Exceptions\BusinessRuleException;
use App\Models\AdminAction;
use App\Models\PlatformSetting;
use App\Models\User;
use App\Services\Catalog\DeliveryAppImporter;
use App\Services\Platform\JibiatLink;
use App\Services\Shipping\CarrierDirectConnect;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Jibiat\Socle\Contract\Contract;
use Jibiat\Socle\Webhooks\WebhookSignature;
use Tests\TestCase;

/**
 * Console › Réglages › Liaison avec Jibiat : secrets partagés et adresses réglés dans la console, gardés chiffrés,
 * jamais renvoyés ni notés dans le Journal ; sans valeur dans la console, celle du fichier .env sert.
 */
class JibiatLinkTest extends TestCase
{
    private const CONSOLE = 'http://admin.localhost';

    private const SECRET = 'secret-de-la-console-0123456789abcdef';

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.jibiat.premium_secret' => null, 'services.jibiat.connect_secret' => null]);
        $this->admin = User::factory()->create(['phone' => '+2250701020304']);
        $this->admin->forceFill(['is_super_admin' => true] + self::consoleTwoFactor())->save();
    }

    private function console(string $method, string $path = '', array $data = []): TestResponse
    {
        return $this->actingAs($this->admin)->withSession(['console_admin' => $this->admin->id, 'console_since' => now()->timestamp])
            ->apiOn(self::CONSOLE, $method, 'console/jibiat-link'.$path, $data);
    }

    private function link(): JibiatLink
    {
        return app(JibiatLink::class);
    }

    /** Appel de Jibiat signé avec ce secret (lecture des cartes Premium d'une entreprise) */
    private function partnerCall(string $secret): TestResponse
    {
        $path = '/api/partners/v1/premium-cards?company=rapide';
        $at = time();
        auth()->forgetGuards();

        return $this->flushSession()->withHeaders([
            Contract::PARTNER_TIMESTAMP_HEADER => (string) $at,
            Contract::PARTNER_SIGNATURE_HEADER => WebhookSignature::sign($secret, $at, $path),
        ])->getJson('http://api.localhost'.$path);
    }

    public function test_nothing_set_shows_server_values(): void
    {
        $this->console('GET')->assertOk()
            ->assertJsonPath('data.premium_secret.ready', false)
            ->assertJsonPath('data.connect_secret.ready', false)
            ->assertJsonPath('data.domains.value', 'jibiat.com')
            ->assertJsonPath('data.domains.source', 'env')
            ->assertJsonPath('data.directory_url.value', 'https://jibiat.com/api/public/directory');
        $this->assertSame('', CarrierDirectConnect::secret());
    }

    public function test_secrets_are_kept_encrypted_never_returned_and_used(): void
    {
        $response = $this->console('PUT', '', ['premium_secret' => self::SECRET, 'connect_secret' => self::SECRET.'-connexion'])->assertOk()
            ->assertJsonPath('data.premium_secret.ready', true)
            ->assertJsonPath('data.premium_secret.source', 'console')
            ->assertJsonPath('data.premium_secret.fingerprint', JibiatLink::fingerprint(self::SECRET))
            ->assertJsonPath('data.connect_secret.source', 'console');
        $this->assertStringNotContainsString(self::SECRET, $response->getContent());
        $this->assertMatchesRegularExpression('/^[0-9A-F]{4}-[0-9A-F]{4}$/', $response->json('data.premium_secret.fingerprint'));

        // Chiffrés en base ; le Journal note les réglages changés, pas leur valeur
        $this->assertStringNotContainsString(self::SECRET, (string) PlatformSetting::find('jibiat_link.premium_secret')->value);
        $action = AdminAction::where('action', 'jibiat_link_updated')->sole();
        $this->assertSame(['fields' => ['premium_secret', 'connect_secret']], $action->data);

        // Un champ vide ne change rien
        $this->console('PUT', '', ['premium_secret' => '', 'domains' => null])->assertOk()->assertJsonPath('data.premium_secret.source', 'console');
        $this->assertSame(1, AdminAction::where('action', 'jibiat_link_updated')->count());
        $this->assertSame(self::SECRET, $this->link()->premiumSecret());
        $this->assertSame(self::SECRET.'-connexion', CarrierDirectConnect::secret());

        // Les appels de Jibiat sont vérifiés avec le secret de la console
        $this->partnerCall('un-autre-secret-0123456789abcdefghij')->assertUnauthorized();
        $this->assertNotSame(401, $this->partnerCall(self::SECRET)->status());
    }

    public function test_console_value_wins_over_server_and_reset_returns_to_it(): void
    {
        config(['services.jibiat.connect_secret' => 'secret-du-fichier-env']);
        $this->console('GET')->assertJsonPath('data.connect_secret.source', 'env')
            ->assertJsonPath('data.connect_secret.fingerprint', JibiatLink::fingerprint('secret-du-fichier-env'));

        $this->console('PUT', '', ['connect_secret' => self::SECRET])->assertOk()->assertJsonPath('data.connect_secret.source', 'console');
        $this->assertSame(self::SECRET, CarrierDirectConnect::secret());

        $this->console('DELETE', '/connect_secret')->assertOk()->assertJsonPath('data.connect_secret.source', 'env');
        $this->assertSame('secret-du-fichier-env', CarrierDirectConnect::secret());
        $this->assertSame(['fields' => ['connect_secret']], AdminAction::where('action', 'jibiat_link_reset')->sole()->data);
        $this->console('DELETE', '/autre')->assertNotFound();
    }

    public function test_secret_unreadable_after_a_server_key_change_falls_back(): void
    {
        PlatformSetting::put('jibiat_link.premium_secret', 'chiffre-avec-une-autre-cle');
        $this->console('GET')->assertOk()
            ->assertJsonPath('data.premium_secret.ready', false)
            ->assertJsonPath('data.premium_secret.unreadable', true);
        $this->assertNull($this->link()->premiumSecret());
    }

    public function test_weak_secrets_and_bad_addresses_are_refused(): void
    {
        $this->console('PUT', '', ['premium_secret' => 'trop-court'])->assertJsonValidationErrors('premium_secret');
        $this->console('PUT', '', ['connect_secret' => str_repeat('a', 20).' '.str_repeat('b', 20)])->assertJsonValidationErrors('connect_secret');
        foreach (['*.jibiat.com', 'https://jibiat.com', 'jibiat.com/api', 'localhost', '169.254.169.254', 'jibiat.com, com'] as $bad) {
            $this->console('PUT', '', ['domains' => $bad])->assertJsonValidationErrors('domains');
        }
        foreach (['http://jibiat.com/api/public/directory', 'https://localhost/annuaire', 'https://utilisateur@jibiat.com/annuaire', 'https://jibiat.com/annuaire?x=1', 'jibiat.com'] as $bad) {
            $this->console('PUT', '', ['directory_url' => $bad])->assertJsonValidationErrors('directory_url');
        }
        $this->assertSame(0, PlatformSetting::where('key', 'like', 'jibiat_link.%')->count());
    }

    public function test_addresses_set_in_console_are_used(): void
    {
        $this->console('PUT', '', ['domains' => 'Preprod.Jibiat.com, livraison.exemple.ci', 'directory_url' => 'https://preprod.jibiat.com/api/public/directory/'])->assertOk()
            ->assertJsonPath('data.domains.value', 'preprod.jibiat.com, livraison.exemple.ci')
            ->assertJsonPath('data.domains.source', 'console')
            ->assertJsonPath('data.domains.server', 'jibiat.com')
            ->assertJsonPath('data.directory_url.value', 'https://preprod.jibiat.com/api/public/directory');

        // Entreprises que les boutiques peuvent interroger
        $importer = app(DeliveryAppImporter::class);
        $this->assertSame('https://rapide.preprod.jibiat.com/api/public/v1', $importer->apiUrl('rapide.preprod.jibiat.com'));
        try {
            $importer->apiUrl('rapide.jibiat.com');
            $this->fail('Domaine hors de la liste accepté.');
        } catch (BusinessRuleException) {
            // attendu
        }

        // Annuaire lu à l'adresse de la console
        Http::fake(['preprod.jibiat.com/*' => Http::response(Contract::example('directory'))]);
        $store = $this->createStore(['slug' => 'awa']);
        $this->actingAs($store->owner);
        $this->storeApi($store, 'GET', 'carriers/directory')->assertOk();
        Http::assertSent(fn ($request) => $request->url() === 'https://preprod.jibiat.com/api/public/directory');

        $this->console('DELETE', '/domains')->assertOk()->assertJsonPath('data.domains.source', 'env');
        $this->assertSame('https://rapide.jibiat.com/api/public/v1', $importer->apiUrl('rapide.jibiat.com'));
    }

    public function test_the_link_is_for_console_administrators(): void
    {
        $store = $this->createStore(['slug' => 'awa']);
        // Un gérant de boutique n'est pas reconnu par la console
        $this->actingAs($store->owner)->apiOn(self::CONSOLE, 'GET', 'console/jibiat-link')->assertUnauthorized();
        $this->actingAs($store->owner)->apiOn(self::CONSOLE, 'PUT', 'console/jibiat-link', ['premium_secret' => self::SECRET])->assertUnauthorized();
        $this->assertSame(0, PlatformSetting::where('key', 'like', 'jibiat_link.%')->count());
        $this->assertNull($this->link()->premiumSecret());
    }
}
