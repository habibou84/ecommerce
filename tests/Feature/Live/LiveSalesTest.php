<?php

namespace Tests\Feature\Live;

use App\Models\ConversationMessage;
use App\Models\LiveReservation;
use App\Models\LiveSession;
use App\Models\Order;
use App\Models\Place;
use App\Models\Product;
use App\Models\StockLevel;
use App\Models\Store;
use App\Models\WhatsappAccount;
use App\Services\Ai\AiClient;
use App\Services\Catalog\CatalogWriter;
use App\Services\Live\LiveImages;
use App\Services\Live\LiveSales;
use App\Services\Live\LiveScreens;
use App\Services\Places\Places;
use App\Services\Platform\Features;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\LiveProductsHavePhotos;
use Tests\Support\FakeAiClient;
use Tests\TestCase;

/**
 * Vente en live : préparation (codes, prix, pièces), réservation sur la page du live (commande créée), par WhatsApp
 * (code, puis quartier), liste d'attente servie dans l'ordre, pièce libérée sans quartier à temps, bilan.
 */
class LiveSalesTest extends TestCase
{
    use LiveProductsHavePhotos;

    private Store $store;

    private Product $robe;

    private Product $sac;

    /** @var list<string> */
    private array $whatsapp = [];

    /** @var list<string> */
    private array $paces = [];

    /** Images envoyées par le WhatsApp relié (adresse, légende) */
    private array $images = [];

    private FakeAiClient $ai;

    /** Image PNG de 1 × 1 pixel (capture simulée) */
    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';

    /** Les derniers messages envoyés (les articles gardés, puis la question de l'adresse) */
    private function recent(int $count = 2): string
    {
        return implode("\n", array_slice($this->whatsapp, -$count));
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->giveProductsPhotos();
        config(['services.whatsapp_bridge' => ['url' => 'http://127.0.0.1:3210', 'token' => 'bridge-secret']]);
        Http::preventStrayRequests();
        Http::fake([
            'http://127.0.0.1:3210/sessions/*/start' => Http::response(['session' => 'x', 'status' => 'qr', 'qr' => 'data:image/png;base64,QR']),
            'http://127.0.0.1:3210/sessions/*/media' => fn () => Http::response(['mime' => 'image/png', 'data' => self::PNG]),
            'http://127.0.0.1:3210/sessions/*/send' => function ($request) {
                $this->whatsapp[] = $request->data()['text'] ?? '';
                $this->paces[] = $request->data()['pace'] ?? 'normal';
                isset($request->data()['image']) && $this->images[] = ['image' => $request->data()['image'], 'caption' => $request->data()['text'] ?? ''];

                return Http::response(['id' => 'qr-'.count($this->whatsapp)], 202);
            },
            'http://127.0.0.1:3210/sessions/*' => Http::response(['status' => 'connected', 'phone' => '+2250700000001']),
        ]);
        $this->ai = new FakeAiClient;
        $this->app->instance(AiClient::class, $this->ai);
        $this->store = $this->createStore(['slug' => 'awa', 'name' => 'Awa Mode']);
        // WhatsApp par QR code autorisé pour la boutique (console)
        app(Features::class)->decide($this->store, 'whatsapp_qr', 'on', 'Autorisée pour le test');
        // L'assistant IA n'est compris dans aucune offre : actions rechargées
        $this->store->forceFill(['ai_credits' => 100])->save();
        app(Places::class)->provisionDefaultZone($this->store);
        $this->robe = app(CatalogWriter::class)->save($this->store, null, ['title' => 'Robe wax', 'variants' => [['price' => 15000, 'on_hand' => 10]]]);
        $this->sac = app(CatalogWriter::class)->save($this->store, null, ['title' => 'Sac cabas', 'variants' => [['price' => 8000, 'on_hand' => 10]]]);
        $this->actingAs($this->store->owner);
    }

    private function prepare(int $robes = 1): int
    {
        $id = $this->storeApi($this->store, 'POST', 'lives', ['title' => 'Live du soir', 'hold_minutes' => 30, 'items' => [
            ['variant_id' => $this->robe->variants()->value('id'), 'price' => 12000, 'quantity' => $robes],
            ['variant_id' => $this->sac->variants()->value('id'), 'quantity' => 5],
        ]])->assertCreated()->assertJsonPath('data.items.0.code', 'A1')->assertJsonPath('data.items.1.code', 'A2')
            ->assertJsonPath('data.items.1.price', 8000)->json('data.id');
        $this->storeApi($this->store, 'POST', "lives/{$id}/start")->assertOk()->assertJsonPath('data.status', 'live');

        return $id;
    }

    private function page(string $method, string $path, array $data = []): TestResponse
    {
        return $this->withHeaders(['X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'application/json'])->json($method, $this->storeUrl($this->store, $path), $data);
    }

    private function bridge(array $event): TestResponse
    {
        $body = json_encode($event + ['session' => 'store-'.$this->store->id]);

        return $this->call('POST', 'http://api.localhost/webhooks/whatsapp-bridge', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_BRIDGE_SIGNATURE' => hash_hmac('sha256', $body, 'bridge-secret'),
        ], $body);
    }

    private function message(string $id, string $text, string $from = '2250506070809'): void
    {
        $this->bridge(['type' => 'message', 'id' => $id, 'from' => $from, 'name' => 'Fatou', 'kind' => 'text', 'text' => $text, 'at' => now()->timestamp])->assertOk();
    }

    private function place(string $name): Place
    {
        return Place::whereNull('store_id')->where('name', $name)->firstOrFail();
    }

    public function test_the_live_page_reserves_in_two_taps_and_creates_the_order(): void
    {
        $this->get($this->storeUrl($this->store, '/live'))->assertOk()->assertSee('Pas de live en ce moment');
        $id = $this->prepare(robes: 1);
        // Aucun WhatsApp relié : la page « Vendre en live » propose de le relier
        $this->storeApi($this->store, 'GET', 'lives')->assertOk()->assertJsonPath('meta.whatsapp', null)->assertJsonPath('meta.whatsapp_phone', null);
        // Numéro relié : affiché dans « Préparer un live » et dans les infos du live, avec le mode sans carte
        $account = WhatsappAccount::create(['store_id' => $this->store->id, 'phone_number_id' => '1', 'display_phone' => '+225 07 00 00 00 01', 'access_token' => 't', 'status' => 'active', 'payment_missing_at' => now()]);
        $this->storeApi($this->store, 'GET', 'lives')->assertJsonPath('meta.whatsapp', 'official')
            ->assertJsonPath('meta.whatsapp_phone', '+225 07 00 00 00 01')->assertJsonPath('meta.whatsapp_no_card', true);
        $this->storeApi($this->store, 'GET', "lives/{$id}")->assertJsonPath('data.whatsapp_phone', '+225 07 00 00 00 01');
        $account->delete();
        $items = $this->page('GET', '/live/etat')->assertOk()->assertJsonPath('data.items.0.remaining', 1)->json('data.items');
        $this->get($this->storeUrl($this->store, '/live'))->assertOk()->assertSee('EN DIRECT')->assertSee('A1')->assertSee('Propulsé par')->assertSee('Jibiat Marchand');

        $angre = $this->place('Angré');
        $this->page('GET', '/live/lieux?q=angre')->assertOk()->assertJsonPath('data.0.id', $angre->id);
        // Prix de la livraison du quartier choisi, et toutes les communes avec leur prix
        $this->page('GET', '/live/livraison?place_id='.$angre->id)->assertOk()->assertJsonPath('data.fee', 1500)->assertJsonPath('data.expedition', false);
        $this->assertContains('Cocody', array_column($this->page('GET', '/live/tarifs')->assertOk()->json('data.communes'), 'name'));

        // Le nom est facultatif : numéro et quartier suffisent
        $this->page('POST', '/live/reserver', ['item_id' => $items[0]['id'], 'phone' => '05 06 07 08 09', 'place_id' => $angre->id, 'address' => 'Face pharmacie'])
            ->assertOk()->assertJsonPath('data.status', 'ordered');
        $order = Order::forStore($this->store->id)->with('items')->sole();
        $this->assertSame(['live', '+2250506070809', $angre->id, 12000], [$order->source->value, $order->customer_phone, $order->shipping_place_id, (int) $order->items->sum('total')]);
        $this->assertStringContainsString('A1', $order->internal_note);

        // Même client, même article : pas de deuxième commande ; un autre client passe en liste d'attente
        $this->page('POST', '/live/reserver', ['item_id' => $items[0]['id'], 'name' => 'Fatou', 'phone' => '0506070809', 'place_id' => $angre->id])->assertOk();
        $this->assertSame(1, Order::count());
        $this->page('POST', '/live/reserver', ['item_id' => $items[0]['id'], 'name' => 'Awa', 'phone' => '0701020304', 'place_id' => $angre->id])
            ->assertOk()->assertJsonPath('data.status', 'waiting');
        $this->page('GET', '/live/etat')->assertJsonPath('data.items.0.remaining', 0)->assertJsonPath('data.items.0.waiting', 1);
        $this->page('POST', '/live/reserver', ['item_id' => $items[0]['id'], 'name' => 'X', 'phone' => '12', 'place_id' => $angre->id])->assertStatus(422);

        // La commande de Fatou est annulée : la pièce va à Awa, dont la commande est créée
        $order->forceFill(['status' => 'cancelled'])->save();
        app(LiveSales::class)->promote(LiveReservation::where('customer_phone', '+2250701020304')->sole()->item);
        $this->assertSame(['ordered'], LiveReservation::where('customer_phone', '+2250701020304')->pluck('status')->all());
        $this->assertSame(2, Order::count());

        // Fin du live : la page ne propose plus rien, le bilan reste
        $this->storeApi($this->store, 'POST', "lives/{$id}/end")->assertOk()->assertJsonPath('data.summary.orders', 2);
        $this->page('POST', '/live/reserver', ['item_id' => $items[1]['id'], 'name' => 'Fatou', 'phone' => '0506070809', 'place_id' => $angre->id])->assertNotFound();
    }

    public function test_an_item_out_of_stock_in_the_shop_goes_to_the_waiting_list(): void
    {
        $id = $this->prepare(robes: 1);
        $items = $this->page('GET', '/live/etat')->json('data.items');
        $angre = $this->place('Angré');
        // Quartier gardé d'une ancienne visite, pas livré par la boutique : la cliente doit le choisir à nouveau
        $this->page('POST', '/live/reserver', ['items' => [['item_id' => $items[1]['id'], 'quantity' => 1]], 'phone' => '0506070809', 'place_id' => 999999])
            ->assertStatus(422)->assertJsonValidationErrors('place_id');

        // Plus de stock pour le sac dans la boutique (même s'il reste des pièces dans le live) : liste d'attente
        StockLevel::whereIn('variant_id', $this->sac->variants()->pluck('id'))->update(['on_hand' => 0]);
        $this->page('POST', '/live/reserver', ['items' => [['item_id' => $items[1]['id'], 'quantity' => 1]], 'phone' => '0506070809', 'place_id' => $angre->id])
            ->assertOk()->assertJsonPath('data.status', 'waiting');
        $this->assertSame(0, Order::count());
    }

    public function test_an_order_that_cannot_be_created_shows_why_and_can_be_retried(): void
    {
        $id = $this->prepare(robes: 1);
        $angre = $this->place('Angré');
        // Pièce gardée sans quartier, puis le stock part ailleurs : le quartier arrive, la commande ne peut pas être créée
        $this->storeApi($this->store, 'POST', "lives/{$id}/reservations", ['code' => 'A2', 'name' => 'Fatou', 'phone' => '0506070809'])->assertOk();
        StockLevel::whereIn('variant_id', $this->sac->variants()->pluck('id'))->update(['on_hand' => 0]);
        $reservation = $this->storeApi($this->store, 'GET', "lives/{$id}")->json('data.reservations.0');
        $failed = $this->storeApi($this->store, 'POST', "lives/{$id}/reservations/{$reservation['id']}/place", ['place_id' => $angre->id])->assertStatus(422)->json('message');
        $this->assertStringStartsWith('Commande pas créée : Stock insuffisant', $failed);
        // L'équipe voit pourquoi, et le quartier est gardé
        $reservation = $this->storeApi($this->store, 'GET', "lives/{$id}")->assertJsonPath('data.reservations.0.status', 'reserved')
            ->assertJsonPath('data.reservations.0.shipping_place_id', $angre->id)->json('data.reservations.0');
        $this->assertStringStartsWith('Stock insuffisant', $reservation['order_error']);

        // Stock remis : « Créer la commande » réussit, la raison disparaît
        StockLevel::whereIn('variant_id', $this->sac->variants()->pluck('id'))->update(['on_hand' => 10]);
        $this->storeApi($this->store, 'POST', "lives/{$id}/reservations/{$reservation['id']}/place", ['place_id' => $angre->id])
            ->assertOk()->assertJsonPath('data.reservations.0.status', 'ordered')->assertJsonPath('data.reservations.0.order_error', null);
        $this->assertSame(1, Order::count());
    }

    public function test_flash_price_for_a_few_minutes_is_kept_by_the_reservation(): void
    {
        $id = $this->prepare(robes: 3);
        $items = $this->storeApi($this->store, 'GET', "lives/{$id}")->json('data.items');
        $angre = $this->place('Angré');

        // Prix live plus bas que le prix du live, pour 5 minutes : l'article est montré, le chrono part
        $this->storeApi($this->store, 'POST', "lives/{$id}/items/{$items[0]['id']}/flash", ['price' => 12000, 'minutes' => 5])->assertStatus(422);
        $state = $this->storeApi($this->store, 'POST', "lives/{$id}/items/{$items[0]['id']}/flash", ['price' => 9900, 'minutes' => 5])->assertOk()
            ->assertJsonPath('data.items.0.price', 9900)->assertJsonPath('data.items.0.flash.was', 12000)->assertJsonPath('data.featured_item_id', $items[0]['id']);
        $this->assertNotNull($state->json('data.items.0.flash.ends_at'));
        $this->page('GET', '/live/etat')->assertJsonPath('data.items.0.price', 9900);
        $live = app(LiveScreens::class)->live(LiveSession::findOrFail($id));
        $this->assertSame([9900, 15000], [$live['items'][0]['price'], $live['items'][0]['was']]); // prix catalogue barré
        $this->assertNotNull($live['items'][0]['flash_ends_at']);

        // Prise pendant le chrono : commande au prix flash ; après le chrono, retour au prix du live
        $this->page('POST', '/live/reserver', ['item_id' => $items[0]['id'], 'name' => 'Fatou', 'phone' => '0506070809', 'place_id' => $angre->id])->assertOk();
        $this->assertSame(9900, (int) Order::forStore($this->store->id)->with('items')->sole()->items->sum('total'));
        $this->travel(6)->minutes();
        $this->page('GET', '/live/etat')->assertJsonPath('data.items.0.price', 12000);
        $this->page('POST', '/live/reserver', ['item_id' => $items[0]['id'], 'name' => 'Awa', 'phone' => '0701020304', 'place_id' => $angre->id])->assertOk();
        $this->assertSame([9900, 12000], LiveReservation::orderBy('id')->pluck('unit_price')->map(fn ($p) => (int) $p)->all());
        $this->assertSame(21900, $this->storeApi($this->store, 'GET', "lives/{$id}")->json('data.summary.amount'));

        // Arrêter une vente flash en cours
        $this->storeApi($this->store, 'POST', "lives/{$id}/items/{$items[1]['id']}/flash", ['price' => 7000, 'minutes' => 2])->assertOk()->assertJsonPath('data.items.1.price', 7000);
        $this->storeApi($this->store, 'POST', "lives/{$id}/items/{$items[1]['id']}/flash", ['price' => null])->assertOk()->assertJsonPath('data.items.1.price', 8000);
    }

    public function test_stream_link_featured_item_summary_and_redo(): void
    {
        $robe = $this->robe->variants()->value('id');
        $this->storeApi($this->store, 'POST', 'lives', ['title' => 'Live', 'stream_url' => 'pas un lien', 'items' => [['variant_id' => $robe, 'quantity' => 1]]])
            ->assertStatus(422)->assertJsonValidationErrors('stream_url');
        $id = $this->storeApi($this->store, 'POST', 'lives', ['title' => 'Live du soir', 'stream_url' => 'https://www.tiktok.com/@awamode/live', 'items' => [
            ['variant_id' => $robe, 'price' => 12000, 'quantity' => 1],
            ['variant_id' => $this->sac->variants()->value('id'), 'quantity' => 5],
        ]])->assertCreated()->assertJsonPath('data.stream_url', 'https://www.tiktok.com/@awamode/live')->json('data.id');
        $this->storeApi($this->store, 'POST', "lives/{$id}/start")->assertOk();
        $items = $this->storeApi($this->store, 'GET', "lives/{$id}")->json('data.items');

        // Article montré : mis en avant sur la page du client ; un article d'un autre live est refusé
        $this->storeApi($this->store, 'POST', "lives/{$id}/feature", ['item_id' => 999999])->assertStatus(422);
        $this->storeApi($this->store, 'POST', "lives/{$id}/feature", ['item_id' => $items[1]['id']])->assertOk()->assertJsonPath('data.featured_item_id', $items[1]['id']);
        $this->page('GET', '/live/etat')->assertJsonPath('data.featured_item_id', $items[1]['id'])->assertJsonPath('data.stream_url', 'https://www.tiktok.com/@awamode/live')
            ->assertJsonPath('data.summary', null);
        $this->get($this->storeUrl($this->store, '/live'))->assertOk()->assertSee('Regarder le live')->assertSee('Présenté en ce moment');

        // Bilan : articles épuisés, comparaison avec le live précédent
        $this->page('POST', '/live/reserver', ['item_id' => $items[0]['id'], 'name' => 'Fatou', 'phone' => '0506070809', 'place_id' => $this->place('Angré')->id])->assertOk();
        $this->storeApi($this->store, 'POST', "lives/{$id}/end")->assertOk()->assertJsonPath('data.summary.sold_out', 1)
            ->assertJsonPath('data.summary.amount', 12000)->assertJsonPath('data.previous_amount', null);
        $this->storeApi($this->store, 'POST', "lives/{$id}/feature", ['item_id' => null])->assertStatus(422);
        $this->storeApi($this->store, 'GET', 'lives')->assertJsonPath('data.0.minutes', 0);

        // Refaire ce live : nouveau live en préparation, mêmes articles et prix, même lien
        $copy = $this->storeApi($this->store, 'POST', "lives/{$id}/duplicate")->assertCreated()
            ->assertJsonPath('data.status', 'draft')->assertJsonPath('data.items.0.price', 12000)->assertJsonPath('data.items.1.code', 'A2')
            ->assertJsonPath('data.stream_url', 'https://www.tiktok.com/@awamode/live')->json('data.id');
        $this->storeApi($this->store, 'POST', "lives/{$copy}/start")->assertOk();
        $this->storeApi($this->store, 'POST', "lives/{$copy}/end")->assertOk()->assertJsonPath('data.previous_amount', 12000);
    }

    public function test_the_dashboard_puts_the_live_first(): void
    {
        // Aucun live : invitation à en préparer un
        $this->storeApi($this->store, 'GET', 'dashboard')->assertOk()->assertJsonPath('data.live.state', 'idle')
            ->assertJsonPath('data.live.session', null)->assertJsonPath('data.live.last', null);

        // Live préparé, pas encore lancé
        $draft = $this->storeApi($this->store, 'POST', 'lives', ['title' => 'Arrivage wax', 'hold_minutes' => 30, 'items' => [
            ['variant_id' => $this->robe->variants()->value('id'), 'quantity' => 1],
        ]])->assertCreated()->json('data.id');
        $this->storeApi($this->store, 'GET', 'dashboard')->assertJsonPath('data.live.state', 'ready')
            ->assertJsonPath('data.live.session.id', $draft)->assertJsonPath('data.live.session.items_count', 1);

        // En direct : montant vendu, réservations, articles épuisés
        $this->storeApi($this->store, 'POST', "lives/{$draft}/start")->assertOk();
        $item = $this->page('GET', '/live/etat')->json('data.items.0.id');
        $this->page('POST', '/live/reserver', ['item_id' => $item, 'name' => 'Fatou', 'phone' => '0506070809', 'place_id' => $this->place('Angré')->id])->assertOk();
        $this->storeApi($this->store, 'GET', 'dashboard')->assertJsonPath('data.live.state', 'live')
            ->assertJsonPath('data.live.session.summary.amount', 15000)->assertJsonPath('data.live.session.summary.reservations', 1)
            ->assertJsonPath('data.live.session.sold_out', 1);

        // Terminé : de nouveau l'invitation, avec le résultat du dernier live
        $this->storeApi($this->store, 'POST', "lives/{$draft}/end")->assertOk();
        $this->storeApi($this->store, 'GET', 'dashboard')->assertJsonPath('data.live.state', 'idle')
            ->assertJsonPath('data.live.last.id', $draft)->assertJsonPath('data.live.last.orders', 1)->assertJsonPath('data.live.last.amount', 15000);
    }

    public function test_the_live_page_takes_several_items_and_pieces_in_one_order(): void
    {
        $this->prepare(robes: 1);
        [$robe, $sac] = $this->page('GET', '/live/etat')->json('data.items');
        $angre = $this->place('Angré');
        $customer = ['name' => 'Fatou', 'phone' => '0506070809', 'place_id' => $angre->id];

        // Une robe et trois sacs : une seule commande, une ligne par article
        $this->page('POST', '/live/reserver', $customer + ['items' => [['item_id' => $robe['id'], 'quantity' => 1], ['item_id' => $sac['id'], 'quantity' => 3]]])
            ->assertOk()->assertJsonPath('data.status', 'ordered')->assertJsonPath('data.reserved', 4)->assertJsonPath('data.waiting', [])
            ->assertJsonPath('message', fn ($m) => str_contains($m, '4 articles'));
        $order = Order::forStore($this->store->id)->with('items')->sole();
        $this->assertSame([12000 + 3 * 8000, [1, 3]], [(int) $order->items->sum('total'), $order->items->sortBy('quantity')->pluck('quantity')->map(fn ($q) => (int) $q)->values()->all()]);
        $this->assertStringContainsString('A1, A2 ×3', $order->internal_note);
        $this->page('GET', '/live/etat')->assertJsonPath('data.items.0.remaining', 0)->assertJsonPath('data.items.1.remaining', 2);

        // Autre client : la robe est partie, deux sacs sur trois restent : commande des deux, le reste en attente
        $this->page('POST', '/live/reserver', ['name' => 'Awa', 'phone' => '0701020304', 'place_id' => $angre->id,
            'items' => [['item_id' => $robe['id'], 'quantity' => 1], ['item_id' => $sac['id'], 'quantity' => 3]]])
            ->assertOk()->assertJsonPath('data.reserved', 2)->assertJsonPath('data.waiting', ['A1', 'A2'])
            ->assertJsonPath('message', fn ($m) => str_contains($m, 'Déjà parti : A1, A2'));
        $this->assertSame([2, 16000], [Order::count(), (int) Order::latest('id')->first()->items->sum('total')]);
        $this->page('GET', '/live/etat')->assertJsonPath('data.items.0.waiting', 1)->assertJsonPath('data.items.1.waiting', 1);

        // Tout est parti : liste d'attente seulement ; trop de pièces ou article inconnu refusés
        $this->page('POST', '/live/reserver', $customer + ['items' => [['item_id' => $sac['id'], 'quantity' => 1]]])
            ->assertOk()->assertJsonPath('data.status', 'waiting')->assertJsonPath('data.order', null);
        $this->page('POST', '/live/reserver', $customer + ['items' => [['item_id' => $sac['id'], 'quantity' => 11]]])->assertStatus(422);
        $this->page('POST', '/live/reserver', $customer + ['items' => [['item_id' => 999999, 'quantity' => 1]]])->assertStatus(422);
        $this->assertSame(2, Order::count());
    }

    public function test_fake_reservations_cannot_empty_the_live(): void
    {
        // Attaque : réserver tout le stock du live depuis la page publique, puis recommencer en boucle
        $this->prepare(robes: 1);
        [, $sac] = $this->page('GET', '/live/etat')->json('data.items');
        $angre = $this->place('Angré');
        $customer = ['phone' => '0506070809', 'place_id' => $angre->id];
        $this->page('POST', '/live/reserver', $customer + ['items' => [['item_id' => $sac['id'], 'quantity' => 2]]])->assertOk();

        // Un même numéro ne dépasse pas le maximum par article (comme sur WhatsApp)…
        $max = 10;
        $this->page('POST', '/live/reserver', $customer + ['items' => [['item_id' => $sac['id'], 'quantity' => 10]]])->assertOk();
        $this->assertSame($max, LiveReservation::where('customer_phone', '+2250506070809')->count());
        $this->page('POST', '/live/reserver', $customer + ['items' => [['item_id' => $sac['id'], 'quantity' => 1]]])
            ->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, 'déjà réservé'));

        // … ni ne réserve en série
        $other = ['phone' => '0701020304', 'place_id' => $angre->id];
        for ($i = 0; $i < LiveSales::PAGE_MAX_PER_PHONE_HOUR; $i++) {
            $this->travel(61)->seconds(); // hors de la limite par adresse IP (5 par minute), pour tester celle du numéro
            $this->page('POST', '/live/reserver', $other + ['items' => [['item_id' => $sac['id'], 'quantity' => 1]]])->assertOk();
        }
        $this->travel(61)->seconds();
        $this->page('POST', '/live/reserver', $other + ['items' => [['item_id' => $sac['id'], 'quantity' => 1]]])
            ->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, 'Trop de réservations'));
    }

    public function test_items_are_added_during_the_live_without_changing_announced_codes(): void
    {
        $id = $this->prepare(robes: 1);
        [$robe] = $this->page('GET', '/live/etat')->json('data.items');
        $angre = $this->place('Angré');
        $this->page('POST', '/live/reserver', ['item_id' => $robe['id'], 'name' => 'Fatou', 'phone' => '0506070809', 'place_id' => $angre->id])->assertOk();
        $this->page('POST', '/live/reserver', ['item_id' => $robe['id'], 'name' => 'Awa', 'phone' => '0701020304', 'place_id' => $angre->id])
            ->assertJsonPath('data.status', 'waiting');
        $foulard = app(CatalogWriter::class)->save($this->store, null, ['title' => 'Foulard', 'variants' => [['price' => 4500, 'on_hand' => 10]]]);

        // Modifier la liste pendant le live renumérotait les codes : refusé, on ajoute à la place
        $this->storeApi($this->store, 'PUT', "lives/{$id}", ['title' => 'Live du soir', 'items' => [['variant_id' => $foulard->variants()->value('id'), 'quantity' => 1]]])
            ->assertStatus(422);

        // Nouvel article : code suivant (A3) ; deux robes en plus : A1 garde son code et Awa est servie
        $this->storeApi($this->store, 'POST', "lives/{$id}/items", ['items' => [
            ['variant_id' => $foulard->variants()->value('id'), 'price' => 4000, 'quantity' => 3],
            ['variant_id' => $this->robe->variants()->value('id'), 'quantity' => 2],
        ]])->assertOk()->assertJsonPath('meta.codes', ['A3', 'A1'])
            ->assertJsonPath('data.items.0.code', 'A1')->assertJsonPath('data.items.0.quantity', 3)->assertJsonPath('data.items.0.remaining', 1)
            ->assertJsonPath('data.items.1.code', 'A2')->assertJsonPath('data.items.2.code', 'A3')->assertJsonPath('data.items.2.price', 4000);
        $this->assertSame(['ordered'], LiveReservation::where('customer_phone', '+2250701020304')->pluck('status')->all());
        $this->page('GET', '/live/etat')->assertJsonPath('data.items.2.remaining', 3);

        // Live terminé : plus d'ajout
        $this->storeApi($this->store, 'POST', "lives/{$id}/end")->assertOk();
        $this->storeApi($this->store, 'POST', "lives/{$id}/items", ['items' => [['variant_id' => $foulard->variants()->value('id'), 'quantity' => 1]]])->assertStatus(422);
    }

    public function test_signs_chosen_by_the_merchant_become_the_codes_without_duplicates(): void
    {
        $robe = $this->robe->variants()->value('id');
        $sac = $this->sac->variants()->value('id');

        // Pancarte choisie pour la robe (écrite en minuscules) ; le sac prend le premier code libre
        $id = $this->storeApi($this->store, 'POST', 'lives', ['title' => 'Live', 'items' => [
            ['variant_id' => $robe, 'quantity' => 2, 'code' => 'b3'],
            ['variant_id' => $sac, 'quantity' => 2],
        ]])->assertCreated()->assertJsonPath('data.items.0.code', 'B3')->assertJsonPath('data.items.1.code', 'A1')->json('data.id');
        [$robeItem, $sacItem] = $this->storeApi($this->store, 'GET', "lives/{$id}")->json('data.items');

        // Deux produits sur la même pancarte, ou une pancarte mal écrite : refusé
        $this->storeApi($this->store, 'POST', 'lives', ['title' => 'Live', 'items' => [
            ['variant_id' => $robe, 'quantity' => 1, 'code' => 'C1'], ['variant_id' => $sac, 'quantity' => 1, 'code' => 'c1'],
        ]])->assertStatus(422)->assertJsonValidationErrors('items.1.code');
        $this->storeApi($this->store, 'POST', 'lives', ['title' => 'Live', 'items' => [['variant_id' => $robe, 'quantity' => 1, 'code' => 'A0']]])
            ->assertStatus(422)->assertJsonValidationErrors('items.0.code');

        // Changer de pancarte avant le live ; pas sur une pancarte déjà prise
        $this->storeApi($this->store, 'POST', "lives/{$id}/items/{$sacItem['id']}/code", ['code' => 'C12'])->assertOk()->assertJsonPath('data.items.1.code', 'C12');
        $this->storeApi($this->store, 'POST', "lives/{$id}/items/{$sacItem['id']}/code", ['code' => 'B3'])->assertStatus(422)->assertJsonValidationErrors('code');

        // Pendant le live : la pancarte d'un article déjà réservé ne change plus
        $this->storeApi($this->store, 'POST', "lives/{$id}/start")->assertOk();
        $this->page('POST', '/live/reserver', ['item_id' => $robeItem['id'], 'name' => 'Fatou', 'phone' => '0506070809', 'place_id' => $this->place('Angré')->id])->assertOk();
        $this->storeApi($this->store, 'POST', "lives/{$id}/items/{$robeItem['id']}/code", ['code' => 'D1'])->assertStatus(422);
        $this->storeApi($this->store, 'POST', "lives/{$id}/items/{$sacItem['id']}/code", ['code' => 'D1'])->assertOk()->assertJsonPath('data.items.1.code', 'D1');

        // Article ajouté pendant le live avec sa pancarte (pas une pancarte déjà utilisée)
        $foulard = app(CatalogWriter::class)->save($this->store, null, ['title' => 'Foulard', 'variants' => [['price' => 4500, 'on_hand' => 10]]])->variants()->value('id');
        $this->storeApi($this->store, 'POST', "lives/{$id}/items", ['items' => [['variant_id' => $foulard, 'quantity' => 1, 'code' => 'B3']]])
            ->assertStatus(422)->assertJsonValidationErrors('items.0.code');
        $this->storeApi($this->store, 'POST', "lives/{$id}/items", ['items' => [['variant_id' => $foulard, 'quantity' => 1, 'code' => 'e7']]])
            ->assertOk()->assertJsonPath('meta.codes', ['E7']);

        // Refaire le live : mêmes pancartes
        $this->storeApi($this->store, 'POST', "lives/{$id}/end")->assertOk();
        $copy = $this->storeApi($this->store, 'POST', "lives/{$id}/duplicate")->assertCreated()->json('data.items');
        $this->assertSame(['B3', 'D1', 'E7'], array_column($copy, 'code'));
    }

    public function test_whatsapp_codes_with_quantities_and_new_codes_join_the_pending_order(): void
    {
        $this->storeApi($this->store, 'POST', 'whatsapp/link')->assertOk();
        $this->bridge(['type' => 'status', 'status' => 'connected', 'phone' => '+2250700000001'])->assertOk();
        $this->prepare(robes: 2);

        $this->assertSame(['A2' => 3, 'A1' => 1], LiveSales::quantities('A2 x3 et A1'));
        $this->assertSame(['A2' => 2, 'A3' => 4], LiveSales::quantities('je prends 2 A2 puis A3 4 pièces'));
        $this->assertSame(['A2' => 3], LiveSales::quantities('3xA2'));
        $this->assertSame(['A1' => 1], LiveSales::quantities('A1, 15000 F, Riviera 3'));

        // « A2 x3 » : trois sacs gardés ; renvoyer le même message ne réserve rien de plus
        $this->message('Q1', 'A2 x3 svp');
        $this->assertStringContainsString('A2 Sac cabas × 3', $this->recent());
        $this->message('Q2', 'A2 x3 svp');
        $this->assertSame(3, LiveReservation::count());

        $this->message('Q3', 'Yopougon, carrefour Siporex');
        $order = Order::forStore($this->store->id)->with('items')->sole();
        $this->assertSame([3, 24000], [(int) $order->items->sole()->quantity, (int) $order->items->sum('total')]);

        // Nouveau code après la commande : ajouté à la même commande, sans redemander le quartier
        $this->message('Q4', '2 A1');
        $this->assertStringContainsString("COMMANDE N° {$order->reference()}", end($this->whatsapp));
        $this->assertStringContainsString('Total à payer', end($this->whatsapp));
        $this->assertSame(1, Order::count());
        $order->refresh()->load('items');
        $this->assertSame([24000 + 2 * 12000, 'Yopougon, carrefour Siporex'], [(int) $order->items->sum('total'), $order->shipping_address]);
        $this->assertSame(['ordered'], LiveReservation::distinct()->pluck('status')->all());

        // Commande confirmée par l'équipe mais pas encore partie : une pièce de plus s'y ajoute (une seule livraison),
        // et le même message renvoyé n'ajoute rien
        $order->forceFill(['status' => 'confirmed'])->save();
        $before = LiveReservation::where('customer_phone', '+2250506070809')->count();
        $this->message('Q5', 'A2 x4');
        $this->assertStringContainsString("✅ *COMMANDE MISE À JOUR*\n🧾 *COMMANDE N° {$order->reference()}*", end($this->whatsapp));
        $this->assertSame([1, $before + 1], [Order::count(), LiveReservation::where('customer_phone', '+2250506070809')->count()]);
        $this->message('Q6', 'A2 x4');
        $this->assertSame($before + 1, LiveReservation::where('customer_phone', '+2250506070809')->count());
    }

    public function test_one_code_per_product_with_sizes_and_colours_read_or_asked_on_whatsapp(): void
    {
        $this->storeApi($this->store, 'POST', 'whatsapp/link')->assertOk();
        $this->bridge(['type' => 'status', 'status' => 'connected', 'phone' => '+2250700000001'])->assertOk();
        $ensemble = app(CatalogWriter::class)->save($this->store, null, [
            'title' => 'Ensemble pagne',
            'options' => [['name' => 'Taille', 'values' => ['S', 'M', 'L']], ['name' => 'Couleur', 'values' => ['Rouge', 'Bleu']]],
            'variants' => [
                ['options' => ['S', 'Rouge'], 'price' => 20000, 'on_hand' => 5],
                ['options' => ['M', 'Rouge'], 'price' => 20000, 'on_hand' => 5],
                ['options' => ['L', 'Rouge'], 'price' => 20000, 'on_hand' => 5],
                ['options' => ['L', 'Bleu'], 'price' => 20000, 'on_hand' => 5],
            ],
        ]);
        $variant = fn (string $title) => $ensemble->variants()->where('title', $title)->value('id');

        // Préparation : la robe puis toutes les variantes de l'ensemble → un seul code pour l'ensemble (A2)
        $id = $this->storeApi($this->store, 'POST', 'lives', ['title' => 'Live tailles', 'items' => [
            ['variant_id' => $this->robe->variants()->value('id'), 'quantity' => 2],
            ['variant_id' => $variant('S / Rouge'), 'quantity' => 2],
            ['variant_id' => $variant('M / Rouge'), 'quantity' => 1],
            ['variant_id' => $variant('L / Rouge'), 'quantity' => 1],
            ['variant_id' => $variant('L / Bleu'), 'quantity' => 1],
        ]])->assertCreated()->json('data.id');
        $this->assertSame(['A1', 'A2', 'A2', 'A2', 'A2'], array_column($this->storeApi($this->store, 'GET', "lives/{$id}")->json('data.items'), 'code'));
        $this->storeApi($this->store, 'POST', "lives/{$id}/start")->assertOk();

        // Tout dit dans le message : « A2 rouge L » garde la bonne variante
        $this->message('V1', 'A2 rouge L svp');
        $this->assertStringContainsString('L / Rouge', $this->recent());
        $this->assertSame('L / Rouge', LiveReservation::with('item.variant')->sole()->item->variant->title);

        // Seulement le code : « Quelle taille ? » avec ce qui reste (la L rouge est partie : L reste en bleu)
        $this->message('V2', 'A2', '2250701020304');
        $this->assertStringContainsString('Quelle taille ?', end($this->whatsapp));
        $this->assertStringContainsString('S, M ou L', end($this->whatsapp));
        $this->message('V3', 'L', '2250701020304');
        // Une seule variante L reste (bleue) : gardée sans demander la couleur
        $this->assertSame('L / Bleu', LiveReservation::with('item.variant')->where('customer_phone', '+2250701020304')->sole()->item->variant->title);

        // Taille puis couleur demandées l'une après l'autre ; une réponse hors des choix est rappelée
        $this->message('V4', 'A2', '2250702030405');
        $this->message('V5', 'XXL', '2250702030405');
        $this->assertStringContainsString('Répondez avec un de ces choix', end($this->whatsapp));
        $this->message('V6', 's', '2250702030405');
        $this->assertSame('S / Rouge', LiveReservation::with('item.variant')->where('customer_phone', '+2250702030405')->sole()->item->variant->title);

        // Écran : une carte pour l'ensemble, tailles avec les pièces qui restent ; dernière pièce prise : affichée
        $live = app(LiveScreens::class)->live(LiveSession::findOrFail($id));
        $this->assertSame(['A1', 'A2'], array_column($live['items'], 'code'));
        $sizes = $live['items'][1]['options'][0];
        $this->assertSame(['Taille', ['S' => 1, 'M' => 1, 'L' => 0]], [$sizes['name'], array_column($sizes['values'], 'remaining', 'value')]);
        $this->assertSame(2, $live['items'][1]['remaining']);
        $this->assertStringContainsString('vient de prendre A2 (S, Rouge)', $live['ticker'][0]['text']);

        // Page du live : une carte par produit avec les tailles à toucher
        $this->get($this->storeUrl($this->store, '/live'))->assertOk()->assertSee('data-live-group="A2"', false)->assertSee('data-value="M"', false);

        // Prix flash sur la carte : toutes les variantes du produit
        $this->storeApi($this->store, 'POST', "lives/{$id}/items/{$live['items'][1]['id']}/flash", ['price' => 15000, 'minutes' => 5])->assertOk();
        $this->assertSame([15000], array_values(array_unique(array_column(array_filter($this->page('GET', '/live/etat')->json('data.items'), fn ($i) => $i['code'] === 'A2'), 'price'))));
    }

    public function test_codes_still_work_on_whatsapp_after_the_live_then_a_polite_reply(): void
    {
        $this->storeApi($this->store, 'POST', 'whatsapp/link')->assertOk();
        $this->bridge(['type' => 'status', 'status' => 'connected', 'phone' => '+2250700000001'])->assertOk();
        $id = $this->prepare(robes: 2);
        $this->storeApi($this->store, 'POST', "lives/{$id}/end", ['keep_hours' => 24])->assertOk();

        // Le lendemain, une cliente qui a vu le replay écrit le code : pièce gardée comme pendant le live
        $this->travel(12)->hours();
        $this->message('R1', 'A1 svp');
        $this->assertSame(['reserved'], LiveReservation::pluck('status')->all());
        $this->assertStringContainsString('A1', $this->whatsapp[0]);

        // Commandes arrêtées : un code reçoit une réponse polie avec le lien de la boutique (une fois)
        $this->storeApi($this->store, 'POST', "lives/{$id}/stop-orders")->assertOk();
        $count = count($this->whatsapp);
        $this->message('R2', 'A2', '2250707070707');
        $this->assertCount($count + 1, $this->whatsapp);
        $this->assertStringContainsString('Ce live est terminé', end($this->whatsapp));
        $this->assertStringContainsString('awa.localhost', end($this->whatsapp));
        $this->message('R3', 'A2 stp', '2250707070707');
        $this->assertCount($count + 1, $this->whatsapp);
        $this->assertSame(1, LiveReservation::count());
    }

    public function test_whatsapp_codes_reserve_then_the_neighbourhood_creates_the_order(): void
    {
        $this->storeApi($this->store, 'POST', 'whatsapp/link')->assertOk();
        $this->bridge(['type' => 'status', 'status' => 'connected', 'phone' => '+2250700000001'])->assertOk();
        $id = $this->prepare(robes: 1);

        // « a1 et A2 svp » : deux pièces gardées, quartier demandé
        $this->message('M1', 'Je prends a1 et A2 svp');
        $this->assertCount(2, $this->whatsapp);
        $this->assertStringContainsString("DERNIÈRE ÉTAPE : L'ADRESSE", $this->whatsapp[1]);
        $this->assertStringContainsString('A1', $this->whatsapp[0]);
        $this->assertStringContainsString('votre commune + votre quartier', $this->whatsapp[1]);
        $this->assertSame(['reserved', 'reserved'], LiveReservation::orderBy('id')->pluck('status')->all());
        $this->assertSame(0, Order::count());

        // Quelqu'un d'autre veut la A1 : liste d'attente
        $this->message('M2', 'A1', '2250701020304');
        $this->assertStringContainsString('liste d\'attente', end($this->whatsapp));

        // Une question n'est pas un quartier : elle reste à l'équipe
        $this->message('M3a', 'C\'est combien la livraison ?');
        $this->assertSame(0, Order::count());

        // Écran de la vendeuse : messages du live, codes lus, question sans réponse à traiter
        $feed = $this->storeApi($this->store, 'GET', "lives/{$id}")->assertOk()->json('data.messages');
        $this->assertSame(['C\'est combien la livraison ?', 'A1', 'Je prends a1 et A2 svp'], array_column($feed, 'body'));
        $this->assertSame([[], ['A1'], ['A1', 'A2']], array_column($feed, 'codes'));
        // « C'est combien la livraison ? » : les prix de livraison sont envoyés tout seuls
        $this->assertTrue($feed[0]['answered']);
        $this->assertTrue($feed[2]['answered']);
        $this->assertSame('Fatou', $feed[0]['name']);
        $reservation = $this->storeApi($this->store, 'GET', "lives/{$id}")->json('data.reservations.0');
        $this->assertSame([12000], [$reservation['unit_price'] ?? null]);

        // Le quartier arrive : une seule commande pour les deux articles
        $this->message('M3', 'Yopougon, carrefour Siporex');
        $order = Order::forStore($this->store->id)->with('items')->sole();
        $this->assertSame([20000, 'live', 'Yopougon, carrefour Siporex'], [(int) $order->items->sum('total'), $order->source->value, $order->shipping_address]);
        $this->assertNotNull($order->shipping_place_id);
        $this->assertStringContainsString($order->reference(), end($this->whatsapp));
        $this->assertSame(0, ConversationMessage::where('type', 'auto')->where('body', 'like', '%IA%')->count());

        // Bilan de l'équipe
        $this->storeApi($this->store, 'GET', "lives/{$id}")->assertOk()
            ->assertJsonPath('data.summary.orders', 1)->assertJsonPath('data.summary.amount', 20000)->assertJsonPath('data.summary.waiting', 1);
    }

    public function test_live_sends_every_article_still_available_with_the_page_link(): void
    {
        $this->storeApi($this->store, 'POST', 'whatsapp/link')->assertOk();
        $this->bridge(['type' => 'status', 'status' => 'connected', 'phone' => '+2250700000001'])->assertOk();
        $id = $this->prepare(robes: 1);
        $this->assertTrue(LiveSales::asksForList('Live ?'));
        $this->assertTrue(LiveSales::asksForList('catalogue stp'));
        $this->assertFalse(LiveSales::asksForList('je veux voir le live demain'));
        $this->assertFalse(LiveSales::asksForList('A1'));

        // « LIVE » : les deux articles, le prix, comment répondre et la page du live (ici en texte : l'image ne se fait
        // pas, la liste part alors écrite)
        $this->partialMock(LiveImages::class, fn ($mock) => $mock->shouldReceive('board')->andThrow(new \RuntimeException('GD')));
        $this->message('L1', 'LIVE');
        $list = end($this->whatsapp);
        $this->assertStringContainsString('*A1* · Robe wax · 12', $list);
        $this->assertStringContainsString('*A2* · Sac cabas · 8', $list);
        $this->assertStringContainsString('Répondez avec *le code*', $list);
        $this->assertStringContainsString('/live', $list);
        $this->assertSame(0, LiveReservation::count());

        // Redemandée tout de suite : pas de rafale ; plus tard, la robe partie n'apparaît plus
        $this->message('L2', 'live');
        $this->assertCount(1, $this->whatsapp);
        $this->message('M1', 'A1', '2250701020304');
        $this->travel(3)->minutes();
        $count = count($this->whatsapp);
        $this->message('L3', 'Liste');
        $this->assertCount($count + 1, $this->whatsapp);
        $this->assertStringNotContainsString('*A1*', end($this->whatsapp));
        $this->assertStringContainsString('*A2*', end($this->whatsapp));

        // Écran de la vendeuse : « LIVE » n'est pas une question à répondre
        $feed = $this->storeApi($this->store, 'GET', "lives/{$id}")->json('data.messages');
        $this->assertTrue(collect($feed)->firstWhere('body', 'Liste')['list']);
        $this->assertFalse(collect($feed)->firstWhere('body', 'A1')['list']);

        // Sans live : les modèles de la boutique (catégories)
        $this->storeApi($this->store, 'POST', "lives/{$id}/end")->assertOk();
        $this->travel(3)->minutes();
        $this->message('L4', 'catalogue');
        $this->assertStringContainsString('Voici nos catégories', end($this->whatsapp));
        // Modèles éteints par la boutique : le lien de la boutique, comme avant
        $this->store->forceFill(['whatsapp_models' => false])->save();
        $this->travel(3)->minutes();
        $this->message('L5', 'catalogue');
        $this->assertStringContainsString('pas de live en ce moment', end($this->whatsapp));
    }

    public function test_a_misspelled_neighbourhood_is_understood_and_an_unknown_one_gets_an_answer(): void
    {
        $this->storeApi($this->store, 'POST', 'whatsapp/link')->assertOk();
        $this->bridge(['type' => 'status', 'status' => 'connected', 'phone' => '+2250700000001'])->assertOk();
        $id = $this->prepare(robes: 2);

        // Lieu pas reconnu : la cliente le sait, une seule fois ; la vendeuse voit « quartier à vérifier »
        $this->message('M1', 'A1');
        $this->message('M2', 'près du grand marché');
        $this->assertStringContainsString('Quartier non reconnu', end($this->whatsapp));
        $count = count($this->whatsapp);
        $this->message('M3', 'derrière la pharmacie');
        $this->assertCount($count, $this->whatsapp);
        $feed = $this->storeApi($this->store, 'GET', "lives/{$id}")->json('data.messages');
        $this->assertTrue(collect($feed)->firstWhere('body', 'près du grand marché')['place_check']);
        $this->assertFalse(collect($feed)->firstWhere('body', 'A1')['place_check']);
        // Une question sur la livraison : le prix du lieu nommé, sans toucher à la pièce gardée
        $this->message('M4', 'vous livrez à Bingerville ?');
        $this->assertCount($count + 1, $this->whatsapp);
        $this->assertStringContainsString('Bingerville', end($this->whatsapp));

        // Faute de frappe : « Yopugon » est compris, la commande est créée
        $this->message('M5', 'Yopugon');
        $order = Order::forStore($this->store->id)->sole();
        $this->assertSame('Yopougon', $order->shippingPlace?->name ?? Place::find($order->shipping_place_id)->name);

        // Une autre cliente dont la réponse n'est pas comprise : la vendeuse choisit le quartier
        $this->message('M6', 'A2', '2250701020304');
        $this->message('M7', 'chez ma tante', '2250701020304');
        $kept = LiveReservation::where('customer_phone', '+2250701020304')->sole();
        $this->storeApi($this->store, 'POST', "lives/{$id}/reservations/{$kept->id}/place", ['place_id' => $this->place('Angré')->id, 'address' => 'Angré, chez sa tante'])
            ->assertOk();
        $this->assertSame('ordered', $kept->fresh()->status);
        $this->assertSame(2, Order::forStore($this->store->id)->count());
    }

    public function test_the_qr_code_whatsapp_gets_a_recap_and_can_confirm_change_or_cancel(): void
    {
        $this->storeApi($this->store, 'POST', 'whatsapp/link')->assertOk();
        $this->bridge(['type' => 'status', 'status' => 'connected', 'phone' => '+2250700000001'])->assertOk();
        $id = $this->prepare(robes: 1);

        // Commande : récapitulatif avec la livraison, le total et les réponses possibles
        $this->message('R1', 'A1');
        $this->message('R2', 'Angré');
        $order = Order::forStore($this->store->id)->sole();
        // Un seul message : l'image (miniatures) avec tout le récapitulatif et les réponses en légende
        $this->assertStringEndsWith('.jpg', end($this->images)['image']);
        $recap = end($this->images)['caption'];
        $this->assertStringContainsString("🧾 *COMMANDE N° {$order->reference()}*", $recap);
        $this->assertStringContainsString('Vérifiez les photos avant de confirmer', $recap);
        $this->assertStringContainsString('Total à payer', $recap);
        $this->assertStringContainsString("*1* ✅ Je confirme\n*2* ➕ Ajouter un article\n*3* 📍 Changer l'adresse\n*4* ❌ Annuler", $recap);

        // 3 / ADRESSE : le nouveau lieu change l'adresse (nouveau récapitulatif)
        $this->message('R3', 'adresse');
        $this->assertStringContainsString('NOUVELLE ADRESSE', end($this->whatsapp));
        $this->message('R4', 'Yopugon');
        $this->assertSame('Yopougon', Place::find($order->fresh()->shipping_place_id)->name);
        $this->assertStringContainsString('Total à payer', end($this->images)['caption']);

        // 4 / ANNULER : à redire une fois ; la robe revient au live et Awa, sur la liste d'attente, est servie
        $this->message('W1', 'A1', '2250701020304');
        $this->message('R5', '4');
        $this->assertStringContainsString('ANNULER* encore une fois', end($this->whatsapp));
        $this->assertSame('pending_confirmation', $order->fresh()->status->value);
        $this->message('R6', 'Annuler');
        $this->assertSame('cancelled', $order->fresh()->status->value);
        $this->assertStringContainsString('COMMANDE ANNULÉE', end($this->whatsapp));
        $this->assertSame('reserved', LiveReservation::where('customer_phone', '+2250701020304')->sole()->status);
        $this->assertSame('cancelled', $this->storeApi($this->store, 'GET', "lives/{$id}")->json('data.reservations.1.order.status'));

        // 1 / OUI : confirmé
        $this->message('W2', 'Cocody', '2250701020304');
        $this->message('W3', 'oui', '2250701020304');
        $this->assertSame('confirmed', Order::where('customer_phone', '+2250701020304')->sole()->status->value);
        $this->assertStringContainsString('COMMANDE CONFIRMÉE', $this->whatsapp[count($this->whatsapp) - 2]);
        $this->assertStringStartsWith('📷 *Voici les photos de votre commande', end($this->images)['caption']);

        // « LIVE » : un article par ligne, séparés par une ligne vide
        $this->travel(3)->minutes();
        $this->message('L1', 'live', '2250709090909');
        $this->assertSame('🔴 Encore disponibles en ce moment', end($this->images)['caption']);
        $this->assertStringContainsString('Répondez avec *le code*', end($this->whatsapp));
    }

    public function test_a_kept_piece_without_neighbourhood_goes_to_the_waiting_list(): void
    {
        $this->storeApi($this->store, 'POST', 'whatsapp/link')->assertOk();
        $this->bridge(['type' => 'status', 'status' => 'connected', 'phone' => '+2250700000001'])->assertOk();
        $id = $this->prepare(robes: 1);
        $this->message('M1', 'A1');
        $this->message('M2', 'A1', '2250701020304');

        // Mode assistant : pseudo vu dans les commentaires, sans numéro → attente aussi
        $this->storeApi($this->store, 'POST', "lives/{$id}/reservations", ['code' => 'a1', 'name' => 'mimi_225'])->assertOk();
        $this->storeApi($this->store, 'POST', "lives/{$id}/reservations", ['code' => 'Z9', 'name' => 'mimi_225'])->assertStatus(422);

        $this->travel(31)->minutes();
        $this->artisan('live:expire')->assertSuccessful();
        $this->assertSame(['expired', 'reserved', 'waiting'], LiveReservation::orderBy('id')->pluck('status')->all());
        $this->assertStringContainsString('s\'est libérée', end($this->whatsapp));

        // Le suivant répond avec son quartier : commande
        $this->message('M3', 'Angré 8e tranche', '2250701020304');
        $this->assertSame('+2250701020304', Order::sole()->customer_phone);

        // Retirer un article réservé : refusé ; annuler la place de mimi
        $this->storeApi($this->store, 'PUT', "lives/{$id}", ['title' => 'Live du soir', 'items' => [['variant_id' => $this->sac->variants()->value('id'), 'quantity' => 5]]])->assertStatus(422);
        $mimi = LiveReservation::where('customer_name', 'mimi_225')->sole();
        $this->storeApi($this->store, 'POST', "lives/{$id}/reservations/{$mimi->id}/cancel")->assertOk();
        $this->assertSame('cancelled', $mimi->fresh()->status);
    }

    public function test_a_screenshot_sent_on_whatsapp_is_read_and_reserves_the_article(): void
    {
        $this->storeApi($this->store, 'POST', 'whatsapp/link')->assertOk();
        $this->bridge(['type' => 'status', 'status' => 'connected', 'phone' => '+2250700000001'])->assertOk();
        $id = $this->prepare(robes: 1);

        // Capture où l'on voit « A2 » : lue par l'IA, l'article est réservé et le quartier demandé (réponse espacée)
        $this->ai->respond(['code' => 'A2']);
        $this->bridge(['type' => 'message', 'id' => 'IMG1', 'from' => '2250506070809', 'name' => 'Fatou', 'kind' => 'image', 'text' => null, 'at' => now()->timestamp])->assertOk();
        $this->assertSame(['reserved'], LiveReservation::pluck('status')->all());
        $this->assertSame('A2', LiveReservation::sole()->item->code);
        $this->assertStringContainsString('A2', $this->recent());
        $this->assertSame('slow', end($this->paces));
        $this->assertStringContainsString('A1 : ', $this->ai->calls[0]['system']);

        // Légende avec le code : pas besoin de l'IA
        $this->bridge(['type' => 'message', 'id' => 'IMG2', 'from' => '2250701020304', 'kind' => 'image', 'text' => 'A1 svp', 'at' => now()->timestamp])->assertOk();
        $this->assertCount(1, $this->ai->calls);
        $this->assertSame(2, LiveReservation::count());

        // Code illisible : on demande au client de l'écrire
        $this->ai->respond(['code' => null]);
        $this->bridge(['type' => 'message', 'id' => 'IMG3', 'from' => '2250708091011', 'kind' => 'image', 'text' => null, 'at' => now()->timestamp])->assertOk();
        $this->assertStringContainsString('pas trouvé le code', end($this->whatsapp));
        $this->assertSame(2, LiveReservation::count());

        // Écran de l'équipe : WhatsApp relié par QR code
        $this->storeApi($this->store, 'GET', "lives/{$id}")->assertJsonPath('data.whatsapp', 'link');
        $this->storeApi($this->store, 'GET', 'lives')->assertJsonPath('meta.whatsapp', 'link');

        // Sans live en cours, une photo reste un message ordinaire
        $this->storeApi($this->store, 'POST', "lives/{$id}/end")->assertOk();
        $this->bridge(['type' => 'message', 'id' => 'IMG4', 'from' => '2250506070809', 'kind' => 'image', 'text' => null, 'at' => now()->timestamp])->assertOk();
        $this->assertCount(2, $this->ai->calls);
    }
}
