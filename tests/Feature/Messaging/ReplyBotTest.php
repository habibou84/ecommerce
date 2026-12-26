<?php

namespace Tests\Feature\Messaging;

use App\Models\Boost;
use App\Models\Collection;
use App\Models\Conversation;
use App\Models\ConversationMessage;
use App\Models\Order;
use App\Models\Place;
use App\Models\Product;
use App\Models\ReplyScenario;
use App\Models\Store;
use App\Models\WhatsappAccount;
use App\Services\Billing\Credits;
use App\Services\Catalog\CatalogWriter;
use App\Services\Messaging\ReplyBot;
use App\Services\Places\Places;
use App\Services\Platform\Features;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\LiveProductsHavePhotos;
use Tests\TestCase;

/**
 * Bot de réponses sans IA : accueil, prix d'un article avec photo et boutons, « Commander », livraison, suivi de
 * commande, message pas compris puis le vendeur, silence quand l'équipe répond, client venu d'une pub du boost.
 */
class ReplyBotTest extends TestCase
{
    use LiveProductsHavePhotos;

    private Store $store;

    private Product $robe;

    private Product $body;

    private WhatsappAccount $account;

    /** @var list<array<string, mixed>> */
    private array $out = [];

    private int $id = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->giveProductsPhotos();
        Http::preventStrayRequests();
        Http::fake(['https://graph.facebook.com/v25.0/*' => function (Request $request) {
            $this->out[] = $request->data();

            return Http::response(['messaging_product' => 'whatsapp', 'messages' => [['id' => 'wamid.out'.count($this->out)]]]);
        }]);
        $this->store = $this->createStore(['slug' => 'awa', 'name' => 'Awa Mode']);
        app(Places::class)->provisionDefaultZone($this->store);
        $this->robe = app(CatalogWriter::class)->save($this->store, null, ['title' => 'Robe wax', 'options' => [['name' => 'Taille', 'values' => ['S', 'M', 'L']]], 'variants' => [
            ['options' => ['S'], 'price' => 15000, 'on_hand' => 3], ['options' => ['M'], 'price' => 15000, 'on_hand' => 3], ['options' => ['L'], 'price' => 15000, 'on_hand' => 0],
        ]]);
        $this->body = app(CatalogWriter::class)->save($this->store, null, ['title' => 'Body coton', 'variants' => [['price' => 6000, 'on_hand' => 30]]]);
        $this->actingAs($this->store->owner);
        $this->storeApi($this->store, 'PUT', 'whatsapp', [
            'phone_number_id' => '1098765', 'waba_id' => '2233', 'display_phone' => '+2250700000001', 'access_token' => 'EAAG-token', 'app_secret' => 'app-secret',
        ])->assertOk();
        $this->account = WhatsappAccount::sole();
        $this->storeApi($this->store, 'PUT', 'whatsapp/bot', ['enabled' => true])->assertOk()->assertJsonPath('data.enabled', true);
        $this->out = [];
    }

    private function inbound(array $message, string $from = '2250506070809'): TestResponse
    {
        $message += ['from' => $from, 'id' => 'wamid.in'.(++$this->id), 'timestamp' => (string) now()->timestamp];
        $body = json_encode(['object' => 'whatsapp_business_account', 'entry' => [['id' => '2233', 'changes' => [['field' => 'messages', 'value' => [
            'messages' => [$message], 'contacts' => [['wa_id' => $from, 'profile' => ['name' => 'Fatou Diallo']]],
        ]]]]]]);

        return $this->call('POST', 'http://api.localhost/webhooks/whatsapp/'.$this->account->webhook_uuid, [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, 'app-secret'),
        ], $body)->assertOk();
    }

    private function text(string $body, array $extra = []): void
    {
        $this->inbound(['type' => 'text', 'text' => ['body' => $body]] + $extra);
    }

    private function tap(string $id, string $title): void
    {
        $this->inbound(['type' => 'interactive', 'interactive' => ['type' => 'button_reply', 'button_reply' => ['id' => $id, 'title' => $title]]]);
    }

    private function sent(): array
    {
        [$out, $this->out] = [$this->out, []];

        return $out;
    }

    /** @return list<string> */
    private static function buttonIds(array $message): array
    {
        return collect($message['interactive']['action']['buttons'] ?? [])->pluck('reply.id')->all();
    }

    public function test_the_first_message_gets_the_welcome_menu(): void
    {
        $this->text('Bonjour');
        [$welcome] = $this->sent();
        $this->assertSame('button', $welcome['interactive']['type']);
        $this->assertStringContainsString('Bienvenue chez Awa Mode', $welcome['interactive']['body']['text']);
        $this->assertSame(['bot:models', 'bot:delivery', 'bot:seller'], self::buttonIds($welcome));
        $this->assertSame('auto', ConversationMessage::query()->where('direction', 'out')->latest('id')->value('type'));
        $this->assertSame(1, ReplyScenario::query()->where('kind', 'welcome')->value('uses'));

        // « Nos modèles » touché : les catégories de la boutique
        $this->tap('bot:models', '👗 Nos modèles');
        [$menu] = $this->sent();
        $this->assertSame('list', $menu['interactive']['type']);
    }

    public function test_a_price_question_shows_the_product_with_its_photo_and_order_opens_the_models_flow(): void
    {
        $this->text('Bonjour, la robe wax c\'est combien ?');
        [$card] = $this->sent();
        $this->assertSame('image', $card['interactive']['header']['type']);
        $body = $card['interactive']['body']['text'];
        $this->assertStringContainsString('*Robe wax* est à 15', $body);
        $this->assertStringContainsString('Tailles disponibles : S, M', $body);
        $this->assertSame(['bot:order:'.$this->robe->id, 'bot:delivery', 'bot:seller'], self::buttonIds($card));

        // « Commander » : la taille, comme dans la commande des modèles
        $this->tap('bot:order:'.$this->robe->id, '🛍️ Commander');
        [$sizes] = $this->sent();
        $this->assertSame(['S', 'M'], collect($sizes['interactive']['action']['buttons'])->pluck('reply.title')->all());

        // « prix ? » ensuite, sans nom : le même article
        $this->text('et le prix ?');
        [$again] = $this->sent();
        $this->assertStringContainsString('*Robe wax*', $again['interactive']['body']['text']);
    }

    public function test_order_status_reads_the_latest_order_of_the_customer(): void
    {
        $id = $this->storeApi($this->store, 'POST', 'orders', [
            'source' => 'whatsapp', 'customer_name' => 'Fatou', 'customer_phone' => '0506070809', 'confirmed' => true, 'delivery_method' => 'pickup',
            'items' => [['variant_id' => $this->robe->variants[0]->id, 'quantity' => 1]],
        ])->assertCreated()->json('data.id');
        $order = Order::findOrFail($id);
        $this->out = [];
        $this->text('Bonsoir, ma commande est où ?');
        [$reply] = $this->sent();
        $this->assertStringContainsString('Votre commande '.$order->reference().' : *'.$order->status->label().'*', $reply['interactive']['body']['text']);
        $this->assertSame(['bot:seller'], self::buttonIds($reply));
    }

    public function test_a_message_not_understood_gets_the_menu_then_the_seller_and_silence(): void
    {
        $this->text('Bonjour');
        $this->sent();
        $this->text('azerty qwerty');
        [$menu] = $this->sent();
        $this->assertStringContainsString("Je n'ai pas bien compris", $menu['interactive']['body']['text']);

        $this->text('uiop jklm');
        [$handoff] = $this->sent();
        $this->assertStringContainsString('Quelqu\'un de Awa Mode vous répond', $handoff['text']['body']);
        $this->assertSame(1, app(ReplyBot::class)->today($this->store)['handoffs']);

        // Le bot se tait ensuite
        $this->text('la robe wax c\'est combien ?');
        $this->assertSame([], $this->sent());
    }

    public function test_the_bot_waits_when_the_team_has_just_answered(): void
    {
        $this->text('Bonjour');
        $this->sent();
        $conversation = Conversation::sole();
        ConversationMessage::create(['store_id' => $this->store->id, 'conversation_id' => $conversation->id, 'direction' => 'out', 'type' => 'text',
            'body' => 'Bonjour Fatou, je suis là', 'status' => 'sent', 'sent_at' => now(), 'user_id' => $this->store->owner->id]);
        $this->text('la robe wax c\'est combien ?');
        $this->assertSame([], $this->sent());
    }

    public function test_a_customer_from_a_boost_ad_gets_the_product_of_the_ad(): void
    {
        Boost::create(['store_id' => $this->store->id, 'kind' => 'product', 'product_ids' => [$this->robe->id], 'name' => 'Robe wax', 'daily_budget' => 2000, 'days' => 5,
            'message' => 'Robe wax', 'status' => 'active', 'ad_account_id' => 'act_1', 'page_id' => '42', 'ad_id' => '120001', 'ends_at' => now()->addDays(5)]);
        $this->text('Bonjour, je suis intéressée', ['referral' => ['source_type' => 'ad', 'source_id' => '120001', 'source_url' => 'https://fb.me/x']]);
        [$card] = $this->sent();
        $this->assertStringContainsString('*Robe wax* : 15', $card['interactive']['body']['text']);
        $this->assertSame('bot:order:'.$this->robe->id, self::buttonIds($card)[0]);
        $this->assertSame(Boost::sole()->id, Conversation::sole()->boost_id);

        // Pub de plusieurs articles : elle ne dit pas lequel, le bot suit le message du client
        Boost::sole()->update(['product_ids' => [$this->robe->id, $this->body->id]]);
        $this->text('le body coton c\'est combien ?', ['from' => '2250101010101', 'referral' => ['source_type' => 'ad', 'source_id' => '120001']]);
        $this->assertStringContainsString('Body coton', json_encode($this->sent()));
    }

    public function test_a_custom_scenario_answers_its_words_and_the_bot_stays_off_when_switched_off(): void
    {
        $this->storeApi($this->store, 'POST', 'whatsapp/bot/scenarios', [
            'title' => 'Paiement', 'keywords' => ['wave', 'orange money'], 'body' => 'On accepte Wave et le paiement à la livraison.',
            'buttons' => [['label' => '👗 Nos modèles', 'action' => 'models']],
        ])->assertOk();
        $this->text('vous prenez Orange Money ?');
        [$reply] = $this->sent();
        $this->assertStringContainsString('On accepte Wave', $reply['interactive']['body']['text']);

        $custom = ReplyScenario::query()->where('kind', 'custom')->sole();
        $this->storeApi($this->store, 'DELETE', 'whatsapp/bot/scenarios/'.$custom->id)->assertOk();
        $welcome = ReplyScenario::query()->where('kind', 'welcome')->sole();
        $this->storeApi($this->store, 'DELETE', 'whatsapp/bot/scenarios/'.$welcome->id)->assertStatus(422);
        $this->storeApi($this->store, 'PUT', 'whatsapp/bot/scenarios/'.$welcome->id, [
            'title' => 'Accueil', 'keywords' => [], 'body' => 'Salut', 'buttons' => [['label' => 'Un', 'action' => 'models'], ['label' => 'Deux', 'action' => 'delivery'], ['label' => 'Trois', 'action' => 'status'], ['label' => 'Quatre', 'action' => 'seller']],
        ])->assertStatus(422)->assertJsonValidationErrors('buttons');

        $this->storeApi($this->store, 'PUT', 'whatsapp/bot', ['enabled' => false])->assertOk();
        $this->text('la robe wax c\'est combien ?', ['from' => '2250101010101']);
        $this->assertSame([], $this->sent());
    }

    public function test_the_settings_keep_the_bot_and_the_console_can_hide_it(): void
    {
        $this->storeApi($this->store, 'PUT', 'whatsapp/sales', ['enabled' => false, 'when' => 'always', 'from' => '08:00', 'to' => '20:00', 'per_hour' => 10])->assertOk();
        $this->assertTrue($this->store->fresh()->auto_replies['bot']);
        $this->storeApi($this->store, 'GET', 'whatsapp/bot')->assertOk()
            ->assertJsonPath('data.scenarios.0.kind', 'welcome')->assertJsonPath('data.scenarios.2.kind', 'models')->assertJsonCount(8, 'data.scenarios');

        app(Features::class)->set(ReplyBot::FEATURE, 'hidden');
        $this->storeApi($this->store, 'GET', 'whatsapp/bot')->assertForbidden();
        $this->assertFalse(ReplyBot::on($this->store->fresh()));
    }

    public function test_on_the_whatsapp_linked_by_qr_code_buttons_become_numbered_choices(): void
    {
        $texts = [];
        config(['services.whatsapp_bridge' => ['url' => 'http://127.0.0.1:3210', 'token' => 'bridge-secret']]);
        Http::fake([
            'http://127.0.0.1:3210/sessions/*/start' => Http::response(['session' => 'x', 'status' => 'qr', 'qr' => 'data:image/png;base64,QR']),
            'http://127.0.0.1:3210/sessions/*/send' => function (Request $request) use (&$texts) {
                $texts[] = $request['text'] ?? $request['caption'] ?? '';

                return Http::response(['id' => 'qr-'.count($texts)], 202);
            },
            'http://127.0.0.1:3210/sessions/*' => Http::response(['status' => 'connected']),
        ]);
        app(Features::class)->decide($this->store, 'whatsapp_qr', 'on', 'Autorisée pour le test');
        $this->storeApi($this->store, 'POST', 'whatsapp/link')->assertOk();
        $event = fn (array $e) => $this->call('POST', 'http://api.localhost/webhooks/whatsapp-bridge', [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_X_BRIDGE_SIGNATURE' => hash_hmac('sha256', $body = json_encode($e + ['session' => 'store-'.$this->store->id]), 'bridge-secret'),
        ], $body)->assertOk();
        $event(['type' => 'status', 'status' => 'connected', 'phone' => '+2250700000001', 'name' => 'Awa Mode']);

        $event(['type' => 'message', 'id' => 'Q1', 'from' => '+2250506070809', 'name' => 'Fatou', 'kind' => 'text', 'text' => 'Bonsoir']);
        $this->assertStringContainsString("*1* 👗 Nos modèles\n*2* 🛵 Livraison\n*3* 📞 Le vendeur", $texts[0] ?? '');
        $this->assertSame([], $this->sent());

        // « 3 » : le vendeur
        $event(['type' => 'message', 'id' => 'Q2', 'from' => '+2250506070809', 'kind' => 'text', 'text' => '3']);
        $this->assertStringContainsString('Quelqu\'un de Awa Mode vous répond', end($texts));
    }

    public function test_our_models_is_a_scenario_of_the_bot_with_its_text_and_hidden_categories(): void
    {
        $robes = Collection::create(['store_id' => $this->store->id, 'title' => 'Robes', 'slug' => 'robes']);
        $robes->products()->attach($this->robe->id, ['position' => 1]);
        $bodies = Collection::create(['store_id' => $this->store->id, 'title' => 'Bodies', 'slug' => 'bodies']);
        $bodies->products()->attach($this->body->id, ['position' => 1]);
        $models = collect($this->storeApi($this->store, 'GET', 'whatsapp/bot')->assertOk()->assertJsonPath('data.collections.0.title', 'Bodies')->json('data.scenarios'))->firstWhere('kind', 'models');
        $this->assertTrue($models['enabled']);

        // Texte changé, « Bodies » cachée, un mot en plus
        $this->storeApi($this->store, 'PUT', 'whatsapp/bot/scenarios/'.$models['id'], [
            'title' => 'Nos modèles', 'keywords' => ['modeles', 'les tenues'], 'body' => 'Voici les tenues de {boutique} 😍', 'buttons' => [], 'hidden_collections' => [(string) $bodies->id],
        ])->assertOk();
        $this->text('Bonsoir, je veux voir les tenues');
        [$menu] = $this->sent();
        $this->assertSame('Voici les tenues de Awa Mode 😍', $menu['interactive']['body']['text']);
        $titles = collect($menu['interactive']['action']['sections'][0]['rows'])->pluck('title')->all();
        $this->assertContains('Robes', $titles);
        $this->assertNotContains('Bodies', $titles);

        // Éteint : l'interrupteur des modèles suit, « modèles » ne montre plus rien
        $this->storeApi($this->store, 'PUT', 'whatsapp/bot/scenarios/'.$models['id'], [
            'title' => 'Nos modèles', 'enabled' => false, 'keywords' => ['modeles'], 'body' => 'Voici', 'buttons' => [],
        ])->assertOk();
        $this->assertFalse($this->store->fresh()->whatsapp_models);
        $this->assertSame([(string) $bodies->id], ReplyScenario::query()->where('kind', 'models')->value('options')['hidden_collections']);
        $this->text('modèles', ['from' => '2250101010101']);
        $this->assertStringNotContainsString('Voici', json_encode($this->sent(), JSON_UNESCAPED_UNICODE));

        // L'ancien interrupteur rallume le scénario
        $this->storeApi($this->store, 'PUT', 'whatsapp/models', ['enabled' => true])->assertOk();
        $this->assertTrue(ReplyScenario::query()->where('kind', 'models')->value('enabled'));
    }

    public function test_an_order_taken_by_the_bot_is_counted_like_the_other_whatsapp_orders(): void
    {
        app(Credits::class)->update(['welcome_orders' => 0]);
        $this->store->forceFill(['order_credits' => 10])->save();

        // Prix → « Commander » → taille → terminer → quartier → « Je confirme »
        $this->text('la robe wax c\'est combien ?');
        $this->tap('bot:order:'.$this->robe->id, '🛍️ Commander');
        $this->tap('models:var:'.$this->robe->variants->firstWhere('title', 'M')->id, 'M');
        $this->tap('models:done', '✅ Terminer');
        $angre = Place::whereNull('store_id')->where('name', 'Angré')->firstOrFail();
        $this->inbound(['type' => 'interactive', 'interactive' => ['type' => 'list_reply', 'list_reply' => ['id' => 'live:place:'.$angre->id, 'title' => 'Angré']]]);
        $order = Order::sole();
        $this->assertSame('models', $order->credit_channel);
        $this->tap('live:confirm:'.$order->id, '✅ Je confirme');
        $order->refresh();
        $this->assertSame('confirmed', $order->status->value);
        // Comptée une fois, « chatbot » (canal models)
        $this->assertSame(9, $this->store->fresh()->order_credits);
        $this->storeApi($this->store, 'GET', 'credits')->assertOk()->assertJsonPath('data.usage.models', 1);
    }

    public function test_the_bot_stops_when_there_are_no_orders_left(): void
    {
        app(Credits::class)->update(['welcome_orders' => 0]);
        $this->store->forceFill(['order_credits' => 0])->save();
        $this->text('la robe wax c\'est combien ?');
        $this->assertSame([], $this->sent());

        // Un pack arrive : il répond de nouveau
        $this->store->forceFill(['order_credits' => 5])->save();
        $this->text('la robe wax c\'est combien ?');
        $this->assertNotSame([], $this->sent());
    }
}
