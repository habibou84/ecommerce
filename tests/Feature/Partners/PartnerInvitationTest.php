<?php

namespace Tests\Feature\Partners;

use App\Jobs\ConnectInvitingPartner;
use App\Models\AdminAction;
use App\Models\CarrierConnection;
use App\Models\CarrierRequest;
use App\Models\Plan;
use App\Models\ReferralCommission;
use App\Models\Store;
use App\Models\SubscriptionInvoice;
use App\Models\User;
use App\Services\Billing\Billing;
use App\Services\Partners\PartnerReferrals;
use App\Services\Shipping\CarrierDirectory;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Jibiat\Socle\Contract\Contract;
use Jibiat\Socle\Webhooks\WebhookSignature;
use Tests\TestCase;

/**
 * Invitation d'un e-commerçant par une entreprise de livraison (contrat socle 1.25, corps écrits à la main tant que
 * le socle installé est en 1.24) : l'entreprise n'a pas besoin d'être dans l'annuaire (fiche courte), elle est
 * connectée à la boutique dès l'inscription (connexion directe avec « invited »), et la console décide de lui
 * verser ou non une part de l'abonnement (conditions publiques : referral-terms).
 */
class PartnerInvitationTest extends TestCase
{
    private const SECRET = 'secret-connexion-directe';

    private const DIRECTORY = 'https://jibiat.com/api/public/directory';

    private const API = 'https://discrete.jibiat.com/api/public/v1';

    private const DIRECT = 'https://discrete.jibiat.com/api/public/connect/direct';

    private const KEY = 'lv_abcd1234_aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    private const CONSOLE = 'http://admin.localhost';

    /** @var array<string, \Closure> */
    private array $remote = [];

    /** @var list<array<string, mixed>> comptes reçus par l'entreprise (merchant-app) */
    private array $reports = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.jibiat.connect_secret' => self::SECRET]);
        Http::preventStrayRequests();
        Http::fake(function (HttpRequest $request) {
            foreach ($this->remote as $pattern => $response) {
                [$method, $url] = str_contains($pattern, ' ') ? explode(' ', $pattern, 2) : [null, $pattern];
                if (($method === null || $method === $request->method()) && Str::is($url, $request->url())) {
                    return $response($request);
                }
            }

            return Http::response(['message' => 'Introuvable'], 404);
        });

        // « discrete » : entreprise active de Jibiat, absente de l'annuaire, connue par sa fiche courte
        $me = Contract::example('me');
        $me['data']['company'] = ['name' => 'Discrète Livraison', 'slug' => 'discrete', 'url' => 'https://discrete.jibiat.com', 'phone' => '+2252722000001'];
        $this->stub([
            self::DIRECTORY => fn () => Http::response(Contract::example('directory')),
            self::DIRECTORY.'/discrete' => fn () => Http::response(['data' => self::card()]),
            self::API.'/me' => fn () => Http::response($me),
            self::API.'/zones' => fn () => Http::response(Contract::example('zones')),
            self::API.'/webhooks' => fn () => Http::response(['secret' => 'whsec_secret'] + Contract::example('webhook-created'), 201),
            'PUT '.self::API.'/merchant-app' => function (HttpRequest $request) {
                $this->reports[] = $request->data();

                return Http::response(['data' => [...$request->data(), 'reported_at' => now()->toIso8601String()]]);
            },
        ]);
    }

    /**
     * Fiche courte d'une entreprise (GET …/api/public/directory/{slug}, contrat 1.25).
     *
     * @return array<string, mixed>
     */
    private static function card(): array
    {
        return [
            'slug' => 'discrete', 'name' => 'Discrète Livraison', 'url' => 'https://discrete.jibiat.com',
            'connect_url' => 'https://discrete.jibiat.com/connecter', 'logo_url' => null, 'phone' => '+2252722000001',
            'direct' => true, 'listed' => false,
        ];
    }

    /**
     * @param  array<string, \Closure>  $routes
     */
    private function stub(array $routes): void
    {
        $this->remote = $routes + $this->remote;
    }

    /**
     * Réponse de l'entreprise à la connexion directe (connect-direct), pour la demande reçue.
     */
    private function answer(string $status, array $extra = []): \Closure
    {
        return fn (HttpRequest $request) => Http::response(['data' => [
            'request_id' => $request['request_id'], 'status' => $status,
            'company' => ['name' => 'Discrète Livraison', 'slug' => 'discrete', 'url' => 'https://discrete.jibiat.com'],
            'connection' => $status === 'connected' ? ['api_key' => self::KEY, 'scopes' => ['orders:read', 'orders:write', 'webhooks:write'], 'merchant' => ['id' => 12, 'business_name' => 'Awa Mode']] : null,
            'decide_before' => null, 'reason' => null, 'message' => null, ...$extra,
        ]], 201);
    }

    /**
     * Inscription complète d'un nouveau marchand avec le lien d'invitation (numéro vérifié par SMS).
     */
    private function signUp(string $partner = 'discrete', string $slug = 'awa-mode'): Store
    {
        $start = $this->platformApi('POST', 'signup', [
            'store_name' => 'Awa Mode', 'slug' => $slug, 'name' => 'Awa Koné', 'phone' => '07 08 09 10 11', 'password' => 'motdepasse', 'partner' => $partner,
        ])->assertStatus(202);
        $this->platformApi('POST', 'verifications/'.$start->json('verification.token').'/confirm', ['code' => $start->json('demo_code')])->assertCreated();

        return Store::where('slug', $slug)->sole();
    }

    private function paidInvoice(Store $store, int $amount = 12500): SubscriptionInvoice
    {
        $invoice = SubscriptionInvoice::create([
            'store_id' => $store->id, 'kind' => 'subscription', 'plan_id' => Plan::where('code', 'pro')->value('id'), 'number' => 'F-'.uniqid(),
            'billing_cycle' => 'monthly', 'amount' => $amount, 'status' => 'pending', 'provider' => 'wave_link', 'method' => 'wave', 'idempotency_key' => (string) Str::uuid(),
        ]);

        return app(Billing::class)->decide($invoice, true);
    }

    public function test_a_company_outside_the_directory_invites_with_its_short_card(): void
    {
        $this->platformApi('GET', 'signup/partner?slug=discrete')->assertOk()
            ->assertJsonPath('data.slug', 'discrete')->assertJsonPath('data.name', 'Discrète Livraison')
            ->assertJsonPath('data.logo_url', null)->assertJsonPath('data.trial', "2 mois de l'offre Pro");
        // Ni dans l'annuaire ni connue de Jibiat (ou Jibiat plus ancien : 404 pour tout)
        $this->platformApi('GET', 'signup/partner?slug=inconnue')->assertOk()->assertJsonPath('data', null);
        // Adresse qui n'en est pas une : aucun appel
        $this->platformApi('GET', 'signup/partner?slug='.urlencode('../quotes'))->assertOk()->assertJsonPath('data', null);
        Http::assertNotSent(fn (HttpRequest $r) => str_contains($r->url(), 'quotes'));

        // La fiche (comme le « inconnue ») est gardée en cache : un seul appel chacune
        $this->platformApi('GET', 'signup/partner?slug=discrete')->assertOk()->assertJsonPath('data.slug', 'discrete');
        $this->platformApi('GET', 'signup/partner?slug=inconnue')->assertOk()->assertJsonPath('data', null);
        Http::assertSentCount(3); // annuaire, fiche « discrete », fiche « inconnue »

        // Boutique parrainée, essai allongé
        $this->stub(['POST '.self::DIRECT => $this->answer('pending')]);
        $store = $this->signUp();
        $this->assertSame('discrete', $store->referred_by);
        $this->assertTrue($store->currentSubscription->trial_ends_at->between(now()->addDays(60)->subMinute(), now()->addDays(60)->addMinute()));

        // Inconnue : essai habituel, sans parrain
        $user = User::where('phone', '+2250708091011')->sole();
        $this->platformApi('POST', 'signup', ['store_name' => 'Awa Deux', 'slug' => 'awa-deux', 'name' => 'Awa Koné', 'phone' => '07 08 09 10 11', 'password' => 'motdepasse', 'partner' => 'inconnue'])->assertCreated();
        $other = Store::where('slug', 'awa-deux')->sole();
        $this->assertNull($other->referred_by);
        $this->assertSame($user->id, $other->owner_id);

        // Console : l'entreprise hors annuaire a son nom et son téléphone
        $partners = app(PartnerReferrals::class)->partners();
        $this->assertSame(['discrete', 'Discrète Livraison', '+2252722000001'], [$partners[0]['partner'], $partners[0]['name'], $partners[0]['phone']]);
    }

    public function test_the_inviting_company_is_connected_as_soon_as_the_store_is_created(): void
    {
        $this->stub(['POST '.self::DIRECT => $this->answer('connected')]);

        $store = $this->signUp();

        // Demande signée, avec « invited » et le téléphone vérifié du propriétaire
        Http::assertSent(function (HttpRequest $r) {
            if ($r->url() !== self::DIRECT) {
                return false;
            }
            $this->assertTrue(WebhookSignature::verify(self::SECRET, $r->header(Contract::PARTNER_TIMESTAMP_HEADER)[0], $r->body(), $r->header(Contract::PARTNER_SIGNATURE_HEADER)[0]));
            // Le champ nouveau mis à part, le corps reste celui du contrat installé
            $this->assertSame([], Contract::validate('connect-direct-request', array_diff_key($r->data(), ['invited' => 1])));

            return $r['invited'] === true && $r['owner']['phone'] === '+2250708091011' && $r['store']['name'] === 'Awa Mode';
        });

        // Connexion active sans autre geste : zones, webhook, et l'entreprise a reçu le compte de sa boutique parrainée
        $connection = CarrierConnection::forStore($store->id)->sole();
        $this->assertTrue($connection->isActive());
        $this->assertSame(self::KEY, $connection->api_key);
        $this->assertSame('Discrète Livraison', $connection->name);
        $this->assertSame('connected', CarrierRequest::forStore($store->id)->sole()->status);
        $this->assertCount(1, $this->reports);
        $this->assertSame('Awa Mode', $this->reports[0]['store_name']);
        $this->assertTrue($this->reports[0]['referred']);

        // Écran Livraison : l'entreprise hors annuaire y figure, connectée, comme celle qui a invité
        $this->actingAs($store->owner);
        $this->storeApi($store, 'GET', 'carriers/directory')->assertOk()
            ->assertJsonPath('data.0.slug', 'discrete')->assertJsonPath('data.0.partner', true)->assertJsonPath('data.0.connected', true);

        // Rejoué : rien n'est redemandé
        ConnectInvitingPartner::dispatchSync($store->id);
        $this->assertSame(1, CarrierRequest::forStore($store->id)->count());
        $this->assertSame(1, CarrierConnection::forStore($store->id)->count());
    }

    public function test_an_ordinary_request_does_not_carry_the_invited_field(): void
    {
        $this->stub(['POST '.self::DIRECT => $this->answer('pending')]);
        $store = $this->createStore(['slug' => 'awa', 'name' => 'Awa Mode']);
        $store->owner->forceFill(['phone' => '+2250708091011', 'phone_verified_at' => now()])->save();
        $this->actingAs($store->owner);

        $this->storeApi($store, 'POST', 'carriers/connect/direct', ['slug' => 'discrete'])->assertCreated()->assertJsonPath('data.status', 'pending');
        Http::assertSent(fn (HttpRequest $r) => $r->url() === self::DIRECT && ! array_key_exists('invited', $r->data()));

        // Demande déjà ouverte chez l'entreprise qui a invité : le job n'en envoie pas une seconde
        $store->forceFill(['referred_by' => 'discrete'])->save();
        ConnectInvitingPartner::dispatchSync($store->id);
        $this->assertSame(1, CarrierRequest::forStore($store->id)->count());
        $this->storeApi($store, 'GET', 'carriers/directory')->assertOk()
            ->assertJsonPath('data.0.slug', 'discrete')->assertJsonPath('data.0.connected', false)->assertJsonPath('data.0.request.status', 'pending');
    }

    public function test_signup_succeeds_when_jibiat_does_not_answer_the_connection(): void
    {
        // La fiche est lue, mais l'entreprise ne répond pas à la demande de connexion
        $this->stub(['POST '.self::DIRECT => fn () => throw new ConnectionException('Délai dépassé')]);

        $store = $this->signUp();
        $this->assertSame('discrete', $store->referred_by);
        $this->assertSame(0, CarrierConnection::forStore($store->id)->count());
        $this->assertSame(0, CarrierRequest::forStore($store->id)->count()); // rien ne reste ouvert : la file réessaie

        // Propriétaire sans numéro vérifié : abandon sans erreur, sans appel
        $store->owner->forceFill(['phone_verified_at' => null])->save();
        $before = count(Http::recorded());
        ConnectInvitingPartner::dispatchSync($store->id);
        $this->assertCount($before, Http::recorded());

        // L'entreprise refuse (numéro d'un membre de son équipe) : rien ne casse, la demande garde le motif
        $store->owner->forceFill(['phone_verified_at' => now()])->save();
        $this->stub(['POST '.self::DIRECT => $this->answer('declined', ['reason' => 'Ce numéro est celui d\'un membre de l\'équipe.'])]);
        ConnectInvitingPartner::dispatchSync($store->id);
        $this->assertSame('declined', CarrierRequest::forStore($store->id)->sole()->status);
    }

    public function test_signup_succeeds_when_the_directory_of_jibiat_is_unreachable(): void
    {
        $this->stub([
            self::DIRECTORY => fn () => throw new ConnectionException('Annuaire injoignable'),
            self::DIRECTORY.'/*' => fn () => throw new ConnectionException('Annuaire injoignable'),
        ]);

        $this->assertNull(app(CarrierDirectory::class)->find('discrete'));
        $this->platformApi('GET', 'signup/partner?slug=discrete')->assertOk()->assertJsonPath('data', null);

        // Inscription menée au bout : sans parrain, essai habituel
        $store = $this->signUp();
        $this->assertNull($store->referred_by);
        $this->assertTrue($store->currentSubscription->trial_ends_at->between(now()->addDays(30)->subMinute(), now()->addDays(30)->addMinute()));

        // La panne n'est pas gardée en cache : dès que Jibiat répond, l'entreprise est reconnue
        $this->remote = array_diff_key($this->remote, [self::DIRECTORY.'/*' => 1]);
        $this->assertSame('Discrète Livraison', app(CarrierDirectory::class)->find('discrete')['name']);
    }

    public function test_the_console_stops_the_share_without_touching_what_is_already_earned(): void
    {
        $terms = 'http://api.localhost/api/partners/v1/referral-terms';
        $store = $this->createStore(['slug' => 'awa', 'name' => 'Awa Mode']);
        $store->forceFill(['referred_by' => 'discrete'])->save();
        $referrals = app(PartnerReferrals::class);

        // Part active (réglage d'origine) : comportement inchangé
        $this->getJson($terms)->assertOk()->assertExactJson(['data' => ['enabled' => true, 'rate' => 0.2, 'months' => 12, 'bonus_days' => 30]]);
        $this->paidInvoice($store);
        $this->assertSame(2500, ReferralCommission::sole()->amount);
        $this->assertSame(0.2, $referrals->report($store)['commission']['rate']);

        // La console coupe la part
        $admin = User::factory()->create(['phone' => '+2250701020304', 'password' => 'motdepasse']);
        $admin->forceFill(['is_super_admin' => true])->save();
        $this->signInConsole('07 01 02 03 04');
        $this->apiOn(self::CONSOLE, 'PUT', 'console/referrals/settings', ['rate' => 0.2, 'months' => 12])->assertStatus(422); // « enabled » requis
        $this->apiOn(self::CONSOLE, 'PUT', 'console/referrals/settings', ['enabled' => false, 'rate' => 0.2, 'months' => 12])->assertOk()
            ->assertJsonPath('data.settings.enabled', false)->assertJsonPath('data.settings.rate', 0.2)
            ->assertJsonPath('data.partners.0.due', 2500);
        $this->assertFalse(AdminAction::where('action', 'referral_settings_updated')->sole()->data['enabled']);

        // Plus aucune part sur les paiements suivants ; conditions publiques et rapport à 0 ; le gagné reste dû
        $this->paidInvoice($store);
        $this->assertSame(1, ReferralCommission::count());
        $this->getJson($terms)->assertOk()->assertExactJson(['data' => ['enabled' => false, 'rate' => 0, 'months' => 12, 'bonus_days' => 30]]);
        $commission = $referrals->report($store)['commission'];
        $this->assertSame([0, 12, 2500, 2500, 0], [$commission['rate'], $commission['months'], $commission['earned_total'], $commission['earned_month'], $commission['paid_total']]);
        $this->assertSame([], Contract::validate('merchant-app', ['data' => [...$referrals->report($store), 'reported_at' => now()->toIso8601String()]]));
        $this->apiOn(self::CONSOLE, 'POST', 'console/referrals/discrete/pay', ['method' => 'wave'])->assertOk()
            ->assertJsonPath('data.partners.0.due', 0)->assertJsonPath('data.partners.0.paid_total', 2500);

        // Taux à 0 : comme coupée, et la durée du parrainage ne démarre pas sur des parts à 0
        $fresh = $this->createStore(['slug' => 'binta', 'name' => 'Binta Shop']);
        $fresh->forceFill(['referred_by' => 'discrete'])->save();
        $this->apiOn(self::CONSOLE, 'PUT', 'console/referrals/settings', ['enabled' => true, 'rate' => 0, 'months' => 12])->assertOk();
        $this->paidInvoice($fresh);
        $this->assertSame(0, ReferralCommission::where('store_id', $fresh->id)->count());
        $this->assertNull($referrals->endsAt($fresh));
        $this->getJson($terms)->assertOk()->assertJsonPath('data.enabled', false)->assertJsonPath('data.rate', 0);

        // Part rétablie : comptée de nouveau
        $this->apiOn(self::CONSOLE, 'PUT', 'console/referrals/settings', ['enabled' => true, 'rate' => 0.1, 'months' => 12])->assertOk()->assertJsonPath('data.settings.enabled', true);
        $this->paidInvoice($fresh, 10000);
        $this->assertSame(1000, ReferralCommission::where('store_id', $fresh->id)->sole()->amount);
        $this->getJson($terms)->assertOk()->assertJsonPath('data.enabled', true)->assertJsonPath('data.rate', 0.1);

        // Sans clé ni signature, mais seulement sur l'hôte de l'API
        $this->getJson('http://localhost/api/partners/v1/referral-terms')->assertNotFound();
    }
}
