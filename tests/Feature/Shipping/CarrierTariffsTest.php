<?php

namespace Tests\Feature\Shipping;

use App\Enums\Role;
use App\Models\CarrierTariffRequest;
use App\Models\Order;
use App\Models\Place;
use App\Models\StockLevel;
use App\Models\StockLocation;
use App\Models\Store;
use App\Services\Catalog\CatalogWriter;
use App\Services\Places\Places;
use App\Services\Shipping\CarrierConnections;
use App\Services\Shipping\CarrierTariffs;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Jibiat\Socle\Contract\Contract;
use Jibiat\Socle\Webhooks\WebhookSignature;
use Tests\TestCase;

/**
 * Tarifs des entreprises de Jibiat selon le point de départ (contrat socle 1.24), simulés avec les exemples du
 * contrat : liste en lecture seule avant et après la connexion, demande de tarifs, et entreprise écartée quand elle
 * ne ramasse pas au point de départ.
 */
class CarrierTariffsTest extends TestCase
{
    private const SECRET = 'secret-connexion-directe';

    private const API = 'https://rapide.jibiat.com/api/public/v1';

    private const KEY = 'lv_abcd1234_aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    private Store $store;

    private Place $angre;

    /** @var array<string, \Closure> */
    private array $remote = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.jibiat.connect_secret' => self::SECRET]);
        Http::preventStrayRequests();
        Http::fake(function (HttpRequest $request) {
            foreach ($this->remote as $pattern => $response) {
                [$method, $url] = str_contains($pattern, ' ') ? explode(' ', $pattern, 2) : [null, $pattern];
                if (($method === null || $method === $request->method()) && Str::is($url, Str::before($request->url(), '?'))) {
                    return $response($request);
                }
            }

            return Http::response(['message' => 'Introuvable'], 404);
        });
        // Adresse de la boutique sans quartier reconnaissable : seul le quartier enregistré compte
        $this->store = $this->createStore(['slug' => 'awa', 'name' => 'Awa Mode', 'address' => 'Derrière la pharmacie']);
        app(Places::class)->provisionDefaultZone($this->store);
        $this->store->owner->forceFill(['phone' => '+2250708091011', 'phone_verified_at' => now()->subMonth()])->save();
        $this->actingAs($this->store->owner);
        $this->angre = Place::whereNull('store_id')->where('name', 'Angré')->firstOrFail();

        $this->remote = [
            'https://jibiat.com/api/public/directory' => fn () => Http::response(Contract::example('directory')),
            'GET https://jibiat.com/api/public/directory/rapide/tariffs' => fn () => Http::response(Contract::example('tariffs')),
            self::API.'/me' => fn () => Http::response(Contract::example('me')),
            self::API.'/zones' => fn () => Http::response(Contract::example('zones')),
            self::API.'/webhooks' => fn () => Http::response(['secret' => 'whsec_secret'] + Contract::example('webhook-created'), 201),
        ];
    }

    private function departure(): StockLocation
    {
        $id = $this->storeApi($this->store, 'GET', 'stock/locations')->assertOk()->json('data.0.id');
        $this->storeApi($this->store, 'PUT', "stock/locations/{$id}", ['name' => 'Boutique', 'type' => 'shop', 'place_id' => $this->angre->id])
            ->assertOk()->assertJsonPath('data.place.id', $this->angre->id);

        return StockLocation::findOrFail($id);
    }

    public function test_tariffs_of_a_company_are_shown_before_connecting_from_the_departure_place(): void
    {
        // Adresse de ramassage sans quartier : la liste demande le point de départ, sans prix
        $this->remote['GET https://jibiat.com/api/public/directory/rapide/tariffs'] = fn (HttpRequest $r) => Http::response(
            str_contains($r->url(), 'pickup_place') ? Contract::example('tariffs') : Contract::example('tariffs-undefined'));
        $this->storeApi($this->store, 'GET', 'carrier-tariffs?slug=rapide')->assertOk()
            ->assertJsonPath('data.needs_place', true)->assertJsonPath('data.pickup', null)->assertJsonCount(0, 'data.lines');

        $location = $this->departure();
        $response = $this->storeApi($this->store, 'GET', "carrier-tariffs?slug=rapide&location_id={$location->id}")->assertOk();
        $response->assertJsonPath('data.connected', false)->assertJsonPath('data.defined', true)->assertJsonPath('data.needs_place', false)
            ->assertJsonPath('data.pickup.covered', true)->assertJsonPath('data.lines.0', ['zone' => 'Cocody', 'price' => 1000, 'is_shipping' => false])
            ->assertJsonPath('data.departures.0.place', 'Angré, Cocody');
        Http::assertSent(fn (HttpRequest $r) => str_starts_with($r->url(), 'https://jibiat.com/api/public/directory/rapide/tariffs') && ($r->data()['pickup_place'] ?? null) === 'abidjan-cocody-angre');

        // Entreprise inconnue de l'annuaire
        $this->storeApi($this->store, 'GET', 'carrier-tariffs?slug=inconnue')->assertNotFound();
    }

    public function test_a_company_without_tariffs_can_be_asked_and_the_store_is_told_when_they_come(): void
    {
        $location = $this->departure();
        $this->remote['GET https://jibiat.com/api/public/directory/rapide/tariffs'] = fn () => Http::response(Contract::example('tariffs-undefined'));
        $this->remote['POST https://rapide.jibiat.com/api/public/connect/direct/tariff-requests'] = fn () => Http::response(Contract::example('tariff-request-received'));

        $this->storeApi($this->store, 'GET', 'carrier-tariffs?slug=rapide')->assertOk()
            ->assertJsonPath('data.defined', false)->assertJsonPath('data.requested_at', null);

        $this->storeApi($this->store, 'POST', 'carrier-tariffs/requests', ['slug' => 'rapide', 'location_id' => $location->id])->assertCreated();
        Http::assertSent(function (HttpRequest $r) {
            if (! str_ends_with($r->url(), '/connect/direct/tariff-requests')) {
                return false;
            }
            $this->assertSame([], Contract::validate('tariff-request', $r->data()));
            $this->assertSame('abidjan-cocody-angre', $r['pickup_place']);
            $this->assertSame('Awa Mode', $r['store']['name']);

            return WebhookSignature::sign(self::SECRET, (int) $r->header(Contract::PARTNER_TIMESTAMP_HEADER)[0], $r->body()) === $r->header(Contract::PARTNER_SIGNATURE_HEADER)[0];
        });

        // Demande déjà faite : pas de deuxième envoi, l'écran le dit
        $this->storeApi($this->store, 'POST', 'carrier-tariffs/requests', ['slug' => 'rapide'])->assertOk();
        $this->assertSame(1, CarrierTariffRequest::count());
        $this->assertNotNull($this->storeApi($this->store, 'GET', 'carrier-tariffs?slug=rapide')->json('data.requested_at'));

        // Toujours rien chez l'entreprise : personne n'est dérangé
        $this->assertSame(0, app(CarrierTariffs::class)->watch());

        // Tarifs définis : l'équipe est prévenue une fois, la demande est close
        $this->remote['GET https://jibiat.com/api/public/directory/rapide/tariffs'] = fn () => Http::response(Contract::example('tariffs'));
        $this->assertSame(1, app(CarrierTariffs::class)->watch());
        $this->assertSame(0, app(CarrierTariffs::class)->watch());
        $this->assertStringContainsString('a défini ses tarifs', DatabaseNotification::latest()->firstOrFail()->data['title']);
        $this->assertNull($this->storeApi($this->store, 'GET', 'carrier-tariffs?slug=rapide')->json('data.requested_at'));
    }

    public function test_after_connecting_the_store_reads_its_own_prices_and_types_none(): void
    {
        $location = $this->departure();
        $connection = app(CarrierConnections::class)->connectDeliveryApp($this->store, 'https://rapide.jibiat.com', self::KEY);
        $this->remote['GET '.self::API.'/tariffs'] = fn () => Http::response(Contract::example('tariffs'));

        $this->storeApi($this->store, 'GET', "carrier-tariffs?carrier={$connection->id}&location_id={$location->id}")->assertOk()
            ->assertJsonPath('data.connected', true)->assertJsonPath('data.available', true)->assertJsonPath('data.lines.1.zone', 'Yopougon')->assertJsonPath('data.lines.2.price', null);
        Http::assertSent(fn (HttpRequest $r) => str_starts_with($r->url(), self::API.'/tariffs') && ($r->data()['pickup_place'] ?? null) === 'abidjan-cocody-angre');

        // Entreprise pas encore à jour : pas de liste, sans erreur
        cache()->flush();
        $this->remote['GET '.self::API.'/tariffs'] = fn () => Http::response(['message' => 'Introuvable'], 404);
        $this->storeApi($this->store, 'GET', "carrier-tariffs?carrier={$connection->id}")->assertOk()->assertJsonPath('data.available', false);
    }

    public function test_a_company_that_does_not_pick_up_at_the_departure_cannot_be_chosen_in_the_order_form(): void
    {
        $location = $this->departure();
        $connection = app(CarrierConnections::class)->connectDeliveryApp($this->store, 'https://rapide.jibiat.com', self::KEY);
        $this->remote['POST https://jibiat.com/api/public/directory/quotes'] = function (HttpRequest $r) {
            $quotes = Contract::example('directory-quotes');
            // L'autre entreprise de l'annuaire livrerait ce lieu mais ne ramasse pas au point de départ
            $quotes['data'][2]['slug'] = Contract::example('directory')['data'][1]['slug'];

            return Http::response($quotes);
        };
        $this->remote['POST '.self::API.'/quotes'] = fn () => Http::response(Contract::example('quote'));

        // Ramassage possible : prix du trajet depuis le point de départ
        $options = $this->storeApi($this->store, 'POST', 'orders/delivery-options', ['place_id' => $this->angre->id, 'location_id' => $location->id])->assertOk();
        $options->assertJsonPath('data.departure.location_id', $location->id)->assertJsonPath('data.departure.place', 'Angré, Cocody')->assertJsonPath('data.departure.needs_place', false);
        $carrier = collect($options->json('data.carriers'))->firstWhere('id', $connection->id);
        $this->assertTrue($carrier['covered']);
        $this->assertTrue($carrier['pickup_covered']);
        Http::assertSent(function (HttpRequest $r) {
            if ($r->url() !== self::API.'/quotes') {
                return false;
            }
            $this->assertSame([], Contract::validateRequest('POST', '/quotes', $r->data()));

            return $r['pickup_place'] === 'abidjan-cocody-angre';
        });
        $refused = collect($options->json('data.directory'))->firstWhere('pickup_covered', false);
        $this->assertNotNull($refused);
        $this->assertStringContainsString('Ne ramasse pas', $refused['message']);

        // L'entreprise connectée refuse le point de départ : dit, et plus de prix
        cache()->flush();
        $this->remote['POST '.self::API.'/quotes'] = fn () => Http::response(['message' => 'Pas de ramassage à Angré.', 'errors' => ['pickup_place' => ['Pas de ramassage à Angré.']]], 422);
        $carrier = collect($this->storeApi($this->store, 'POST', 'orders/delivery-options', ['place_id' => $this->angre->id, 'location_id' => $location->id])->json('data.carriers'))->firstWhere('id', $connection->id);
        $this->assertFalse($carrier['covered']);
        $this->assertFalse($carrier['pickup_covered']);
        $this->assertNull($carrier['fee']);
        $this->assertSame('Pas de ramassage à Angré.', $carrier['error']);
    }

    public function test_the_commune_of_the_departure_is_chosen_from_the_official_list_inside_the_order_form(): void
    {
        $location = StockLocation::findOrFail($this->storeApi($this->store, 'GET', 'stock/locations')->assertOk()->json('data.0.id'));
        $this->storeApi($this->store, 'POST', 'orders/delivery-options', ['place_id' => $this->angre->id])
            ->assertOk()->assertJsonPath('data.departure.needs_place', true);

        // Liste officielle : les communes avec leurs quartiers, puis les villes sans commune
        $list = collect($this->storeApi($this->store, 'GET', 'places/departure')->assertOk()->json('data'));
        $cocody = $list->firstWhere('name', 'Cocody');
        $this->assertSame('Abidjan', $cocody['city']);
        $this->assertContains($this->angre->id, array_column($cocody['quarters'], 'id'));
        $this->assertNull($list->firstWhere('name', 'Abidjan'));
        $this->assertSame(Place::whereNull('store_id')->where('type', 'commune')->count(), $list->whereNotNull('city')->count());
        $this->assertNull($list->firstWhere('name', 'Bouaké')['city']);

        // La commune suffit : enregistrée sur l'adresse, elle n'est plus demandée
        $this->storeApi($this->store, 'PUT', 'orders/delivery-options/departure', ['location_id' => $location->id, 'place_id' => $cocody['id']])
            ->assertOk()->assertJsonPath('data.place', 'Cocody');
        $this->storeApi($this->store, 'POST', 'orders/delivery-options', ['place_id' => $this->angre->id])
            ->assertOk()->assertJsonPath('data.departure.needs_place', false)->assertJsonPath('data.departure.place', 'Cocody');
        // Le quartier la précise
        $this->storeApi($this->store, 'PUT', 'orders/delivery-options/departure', ['location_id' => $location->id, 'place_id' => $this->angre->id])
            ->assertOk()->assertJsonPath('data.place', 'Angré, Cocody');
        $this->assertSame($this->angre->id, $location->fresh()->place_id);

        // Hors de la liste officielle : refusé ; sans le droit de saisir des commandes : refusé
        $own = Place::create(['country' => 'CI', 'parent_id' => $cocody['id'], 'type' => 'neighborhood', 'name' => 'Chez moi', 'slug' => 'chez-moi', 'store_id' => $this->store->id, 'is_active' => true]);
        $this->storeApi($this->store, 'PUT', 'orders/delivery-options/departure', ['location_id' => $location->id, 'place_id' => $own->id])->assertStatus(422);
        $this->actingAs($this->addMember($this->store, null, Role::ConfirmationAgent));
        $this->storeApi($this->store, 'PUT', 'orders/delivery-options/departure', ['location_id' => $location->id, 'place_id' => $cocody['id']])->assertForbidden();
        $this->assertSame($this->angre->id, $location->fresh()->place_id);
    }

    public function test_a_course_leaves_with_the_place_of_its_departure(): void
    {
        $location = $this->departure();
        $connection = app(CarrierConnections::class)->connectDeliveryApp($this->store, 'https://rapide.jibiat.com', self::KEY);
        $this->remote['POST '.self::API.'/quotes'] = fn () => Http::response(Contract::example('quote'));
        $this->remote['POST '.self::API.'/orders'] = fn () => Http::response(['data' => Contract::example('order-pending')['data']], 201);
        $robe = app(CatalogWriter::class)->save($this->store, null, ['title' => 'Robe wax', 'variants' => [['price' => 15000, 'on_hand' => 5]]]);

        $this->storeApi($this->store, 'POST', 'orders', [
            'source' => 'whatsapp', 'customer_phone' => '0506070809', 'delivery_method' => 'delivery', 'shipping_place_id' => $this->angre->id,
            'items' => [['variant_id' => $robe->variants()->first()->id, 'quantity' => 1]], 'confirmed' => true,
            'planned_carrier_connection_id' => $connection->id, 'shipping_fee' => 1500, 'location_id' => $location->id,
        ])->assertCreated();

        Http::assertSent(function (HttpRequest $r) {
            if ($r->url() !== self::API.'/orders') {
                return false;
            }
            $this->assertSame([], Contract::validateRequest('POST', '/orders', $r->data()));

            return $r['pickup_place'] === 'abidjan-cocody-angre';
        });
    }

    public function test_the_departure_can_be_added_or_changed_without_leaving_the_order_form(): void
    {
        $first = $this->departure();
        $marcory = Place::whereNull('store_id')->where('type', 'commune')->where('name', 'Marcory')->firstOrFail();

        // Nouveau point de départ : son nom et sa commune suffisent, il est proposé tout de suite
        $this->storeApi($this->store, 'POST', 'orders/delivery-options/departures', ['name' => 'Dépôt Marcory'])->assertStatus(422);
        $id = $this->storeApi($this->store, 'POST', 'orders/delivery-options/departures', ['name' => 'Dépôt Marcory', 'place_id' => $marcory->id, 'address' => 'Près du marché'])
            ->assertCreated()->assertJsonPath('data.place', 'Marcory')->json('data.location_id');
        $this->storeApi($this->store, 'POST', 'orders/delivery-options/departures', ['name' => 'dépôt marcory', 'place_id' => $marcory->id])->assertStatus(422);
        $options = $this->storeApi($this->store, 'POST', 'orders/delivery-options', ['place_id' => $this->angre->id, 'location_id' => $id])->assertOk()
            ->assertJsonPath('data.departure.location_id', $id)->assertJsonPath('data.departure.place_id', $marcory->id);
        $this->assertSame(['Boutique', 'Dépôt Marcory'], array_column($options->json('data.departure.options'), 'name'));

        // Sa commune se change depuis la commande, même déjà renseignée
        $this->storeApi($this->store, 'PUT', 'orders/delivery-options/departure', ['location_id' => $id, 'place_id' => $this->angre->id])
            ->assertOk()->assertJsonPath('data.place', 'Angré, Cocody');

        // Le stock est suivi par adresse : la nouvelle n'en a pas, la commande le dit
        $robe = app(CatalogWriter::class)->save($this->store, null, ['title' => 'Robe wax', 'variants' => [['price' => 15000, 'on_hand' => 5]]]);
        $variant = $robe->variants()->first();
        $order = ['source' => 'whatsapp', 'customer_phone' => '0506070809', 'delivery_method' => 'delivery', 'shipping_place_id' => $this->angre->id,
            'items' => [['variant_id' => $variant->id, 'quantity' => 2]], 'shipping_fee' => 1500];
        $refused = $this->storeApi($this->store, 'POST', 'orders', $order + ['location_id' => $id])->assertStatus(422);
        $this->assertStringContainsString('Point de départ : Dépôt Marcory.', $refused->json('message'));

        // Commande existante : changer le point de départ déplace le stock réservé
        $orderId = $this->storeApi($this->store, 'POST', 'orders', $order)->assertCreated()->json('data.id');
        $reserved = fn (int $location) => (int) StockLevel::where('variant_id', $variant->id)->where('location_id', $location)->value('reserved');
        $this->assertSame(2, $reserved($first->id));
        $this->storeApi($this->store, 'PUT', "orders/{$orderId}", ['location_id' => $id])->assertStatus(422);
        $this->assertSame(2, $reserved($first->id));
        StockLevel::updateOrCreate(['variant_id' => $variant->id, 'location_id' => $id], ['store_id' => $this->store->id, 'on_hand' => 3, 'reserved' => 0]);
        $this->storeApi($this->store, 'PUT', "orders/{$orderId}", ['location_id' => $id])->assertOk();
        $this->assertSame(0, $reserved($first->id));
        $this->assertSame(2, $reserved($id));
        $this->assertSame($id, Order::findOrFail($orderId)->location_id);
    }
}
