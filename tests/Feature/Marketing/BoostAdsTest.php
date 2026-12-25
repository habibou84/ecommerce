<?php

namespace Tests\Feature\Marketing;

use App\Enums\CancelReason;
use App\Enums\OrderStatus;
use App\Models\Boost;
use App\Models\Collection;
use App\Models\Conversation;
use App\Models\Order;
use App\Models\Place;
use App\Models\Product;
use App\Models\SocialAccount;
use App\Models\SocialPost;
use App\Models\StockLevel;
use App\Models\Store;
use App\Models\WhatsappLink;
use App\Services\Ai\Assistant;
use App\Services\Billing\Credits;
use App\Services\Catalog\CatalogWriter;
use App\Services\Marketing\BoostAds;
use App\Services\Marketing\MetaAds;
use App\Services\Orders\OrderDesk;
use App\Services\Places\Places;
use App\Services\Platform\Features;
use App\Services\WhatsApp\Inbox;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\LiveProductsHavePhotos;
use Tests\TestCase;

/**
 * Assistant Boost : la pub créée chez Meta depuis l'application (un produit, un carrousel, le catalogue), suivie,
 * mise en pause ou prolongée ; commandes venues de la pub comptées et retirées du solde ; conseils et textes IA.
 */
class BoostAdsTest extends TestCase
{
    use LiveProductsHavePhotos;

    private Store $store;

    private Product $robe;

    private Product $sac;

    protected function setUp(): void
    {
        parent::setUp();
        $this->giveProductsPhotos();
        config(['services.meta.app_id' => '7777', 'services.meta.app_secret' => 'platform-secret']);
        Http::preventStrayRequests();
        $this->store = $this->createStore(['slug' => 'awa', 'name' => 'Awa Mode']);
        app(Places::class)->provisionDefaultZone($this->store);
        $this->robe = app(CatalogWriter::class)->save($this->store, null, ['title' => 'Robe wax', 'variants' => [['price' => 15000, 'on_hand' => 20]]]);
        $this->sac = app(CatalogWriter::class)->save($this->store, null, ['title' => 'Sac en pagne', 'variants' => [['price' => 8000, 'on_hand' => 20]]]);
        $this->store->forceFill(['marketing' => ['meta_pixel_id' => '222222', 'meta_catalog_id' => '333333', 'meta_business_id' => '111']])->save();
        SocialAccount::create(['store_id' => $this->store->id, 'network' => MetaAds::NETWORK, 'external_id' => '111', 'name' => 'Awa SARL', 'access_token' => 'long-token', 'status' => 'active']);
        $this->actingAs($this->store->owner);
    }

    private function fakeMeta(array $extra = []): void
    {
        Http::fake($extra + [
            'graph.facebook.com/*/111/owned_ad_accounts*' => Http::response(['data' => [
                ['id' => 'act_9', 'name' => 'Vieux compte', 'account_status' => 2, 'currency' => 'XOF'],
                ['id' => 'act_5', 'name' => 'Awa Pub', 'account_status' => 1, 'currency' => 'EUR', 'funding_source' => '777'],
            ]]),
            'graph.facebook.com/*/111/client_ad_accounts*' => Http::response(['data' => []]),
            'graph.facebook.com/*/me/adaccounts*' => Http::response(['data' => []]),
            'graph.facebook.com/*/111/owned_pages*' => Http::response(['data' => [['id' => '444', 'name' => 'Awa Mode']]]),
            'graph.facebook.com/*/111/client_pages*' => Http::response(['data' => []]),
            'graph.facebook.com/*/me/accounts*' => Http::response(['data' => []]),
            'graph.facebook.com/*/444?*' => Http::response(['id' => '444']),
            'graph.facebook.com/*/act_5/delivery_estimate*' => Http::response(['data' => [['estimate_mau_lower_bound' => 120000, 'estimate_mau_upper_bound' => 150000]]]),
            'graph.facebook.com/*/333333/product_sets' => Http::response(['id' => 'set1']),
            'graph.facebook.com/*/act_5/campaigns' => Http::response(['id' => 'camp1']),
            'graph.facebook.com/*/act_5/adsets' => Http::response(['id' => 'adset1']),
            'graph.facebook.com/*/act_5/adcreatives' => Http::response(['id' => 'crea1']),
            'graph.facebook.com/*/act_5/ads' => Http::response(['id' => 'ad1']),
            'graph.facebook.com/*/camp1/insights*' => Http::response(['data' => [['spend' => '12.50', 'clicks' => '312', 'impressions' => '9000']]]),
            'graph.facebook.com/*/ad1?*' => Http::response(['effective_status' => 'ACTIVE']),
            'graph.facebook.com/*/camp1' => Http::response(['success' => true]),
            'graph.facebook.com/*/adset1' => Http::response(['success' => true]),
        ]);
    }

    private function launch(array $data = []): TestResponse
    {
        return $this->storeApi($this->store, 'POST', 'marketing/boosts', $data + [
            'kind' => 'product', 'product_ids' => [$this->robe->id], 'daily_budget' => 2500, 'days' => 7, 'zones' => ['cocody', 'yopougon'],
            'age_min' => 18, 'age_max' => 45, 'gender' => 'women', 'message' => 'La robe wax est disponible !', 'ad_account_id' => 'act_5', 'page_id' => '444',
        ]);
    }

    private function sent(string $path): Request
    {
        $found = null;
        Http::assertSent(function (Request $r) use ($path, &$found) {
            if ($r->method() === 'POST' && str_ends_with(parse_url($r->url(), PHP_URL_PATH), $path)) {
                $found = $r;

                return true;
            }

            return false;
        });

        return $found;
    }

    public function test_one_product_boost_is_created_at_meta_and_followed_with_its_orders(): void
    {
        $this->fakeMeta();
        app(Credits::class)->update(['paid' => true, 'boost_weight' => 2]);
        $this->store->forceFill(['order_credits' => 50, 'credits_welcomed_at' => now()])->save();

        // Ce qu'il faut : compte utilisable (actif, devise prise en charge) d'abord, page, public estimé
        $setup = $this->storeApi($this->store, 'GET', 'marketing/boost/setup')->assertOk()->json('data');
        $this->assertSame(['act_5', 'act_9'], array_column($setup['ad_accounts'], 'id'));
        $this->assertTrue($setup['ad_accounts'][0]['usable'] && $setup['ad_accounts'][0]['card']);
        $this->assertSame('444', $setup['pages'][0]['id']);
        $this->assertSame(['counted' => true, 'weight' => 2, 'orders' => 50], $setup['fee']);
        $this->storeApi($this->store, 'POST', 'marketing/boost/audience', ['ad_account_id' => 'act_5', 'zones' => ['cocody'], 'age_min' => 18, 'age_max' => 45, 'gender' => 'all'])
            ->assertOk()->assertJsonPath('data', ['lower' => 120000, 'upper' => 150000]);

        $boost = $this->launch()->assertCreated()->assertJsonPath('data.status', 'review')->assertJsonPath('data.budget_total', 17500)->json('data');

        // Campagne ventes (pixel relié), budget converti en centimes d'euro, cercles autour des communes, femmes
        $this->assertSame('OUTCOME_SALES', $this->sent('/act_5/campaigns')['objective']);
        $adset = $this->sent('/act_5/adsets');
        $this->assertSame(381, $adset['daily_budget']);
        $this->assertSame(['pixel_id' => '222222', 'custom_event_type' => 'PURCHASE'], $adset['promoted_object']);
        $this->assertCount(2, $adset['targeting']['geo_locations']['custom_locations']);
        $this->assertSame([2], $adset['targeting']['genders']);
        // Photo du produit, lien suivi vers sa page avec la marque du boost
        $link = $this->sent('/act_5/adcreatives')['object_story_spec']['link_data'];
        $this->assertSame('444', $this->sent('/act_5/adcreatives')['object_story_spec']['page_id']);
        $this->assertStringContainsString('/produits/'.$this->robe->slug.'?', $link['link']);
        $this->assertStringContainsString('utm_content=b'.$boost['id'], $link['link']);
        $this->assertSame('ACTIVE', $this->sent('/camp1')['status']);

        // Une commande venue de la pub (et une autre sans) : comptée et retirée du solde (2 commandes chacune ici)
        $this->order(['utm_source' => 'facebook', 'utm_content' => 'b'.$boost['id']]);
        $this->order(['utm_source' => 'facebook']);
        $this->artisan('boosts:sync')->assertSuccessful();
        $row = $this->storeApi($this->store, 'GET', 'marketing/boosts')->assertOk()->json('data.0');
        $this->assertSame(['active', 8199, 312, 1, 2], [$row['status'], $row['spend'], $row['clicks'], $row['orders'], $row['credits_used']]);
        $this->assertSame(48, $this->store->fresh()->order_credits);
        // 8 199 F de pub pour 1 commande, sans prix d'achat saisi : le conseil demande le prix d'achat
        $this->assertSame(['kind' => 'cost', 'margin' => null], $row['advice']);
        // Relu sans nouvelle commande : rien de plus retiré
        app(BoostAds::class)->sync(Boost::find($boost['id']));
        $this->assertSame(48, $this->store->fresh()->order_credits);
        $this->storeApi($this->store, 'GET', 'credits')->assertJsonPath('data.usage.boosts.0.orders', -2);

        // Pause, prolongation de 3 jours, arrêt
        $this->storeApi($this->store, 'POST', "marketing/boosts/{$boost['id']}/action", ['action' => 'pause'])->assertOk();
        $this->assertSame('PAUSED', $this->sent('/camp1')['status']);
        $this->storeApi($this->store, 'POST', "marketing/boosts/{$boost['id']}/action", ['action' => 'extend', 'days' => 3])->assertOk()->assertJsonPath('data.days', 10);
        $this->sent('/adset1');
        $this->storeApi($this->store, 'POST', "marketing/boosts/{$boost['id']}/action", ['action' => 'stop'])->assertOk();
        $this->assertSame('ended', Boost::find($boost['id'])->status);
    }

    public function test_a_duplicate_product_set_at_meta_is_reused(): void
    {
        $this->fakeMeta(['graph.facebook.com/*/333333/product_sets*' => fn (Request $r) => $r->method() === 'POST'
            ? Http::response(['error' => ['error_user_msg' => 'Erreur lors de la création d\'un ensemble de produits car un ensemble de produits doublon existe déjà']], 400)
            : Http::response(['data' => [
                ['id' => 'autre', 'name' => 'Autre', 'filter' => '{"color":{"eq":"red"}}'],
                ['id' => 'set7', 'name' => 'Boost 1 · tout le catalogue', 'filter' => '{"availability":{"eq":"in stock"}}'],
            ]])]);
        app(Credits::class)->update(['paid' => true, 'boost_weight' => 2]);
        $this->store->forceFill(['order_credits' => 50, 'credits_welcomed_at' => now()])->save();

        $this->launch(['kind' => 'catalog', 'product_ids' => null])->assertCreated();

        $this->assertSame('set7', $this->sent('/act_5/adsets')['promoted_object']['product_set_id']);
    }

    public function test_a_page_without_instagram_gets_a_facebook_only_ad(): void
    {
        $this->fakeMeta();
        app(Credits::class)->update(['paid' => true, 'boost_weight' => 2]);
        $this->store->forceFill(['order_credits' => 50, 'credits_welcomed_at' => now()])->save();

        $this->launch()->assertCreated();

        $this->assertSame(['facebook'], $this->sent('/act_5/adsets')['targeting']['publisher_platforms']);
        $this->assertArrayNotHasKey('instagram_user_id', $this->sent('/act_5/adcreatives')->data());
    }

    public function test_a_page_with_instagram_sends_its_account_with_the_ad(): void
    {
        $this->fakeMeta(['graph.facebook.com/*/444?*' => Http::response(['id' => '444', 'instagram_business_account' => ['id' => '9090']])]);
        app(Credits::class)->update(['paid' => true, 'boost_weight' => 2]);
        $this->store->forceFill(['order_credits' => 50, 'credits_welcomed_at' => now()])->save();

        $this->launch()->assertCreated();

        $this->assertSame('9090', $this->sent('/act_5/adcreatives')['instagram_user_id']);
        $this->assertArrayNotHasKey('publisher_platforms', $this->sent('/act_5/adsets')['targeting']);
    }

    public function test_a_boost_aims_at_paid_sales_once_meta_receives_enough_of_them(): void
    {
        $this->fakeMeta();
        // Pas assez de ventes encaissées envoyées : la pub vise les commandes
        $this->storeApi($this->store, 'GET', 'marketing/boost/setup')->assertOk()->assertJsonPath('data.goal', ['delivered' => false, 'sent' => 0, 'needed' => 50]);

        StockLevel::query()->update(['on_hand' => 100]);
        foreach (range(1, 50) as $i) {
            $this->order([])->forceFill(['delivered_conversion_sent_at' => now()->subDays(3)])->save();
        }
        $this->storeApi($this->store, 'GET', 'marketing/boost/setup')->assertOk()->assertJsonPath('data.goal.delivered', true);
        $this->launch()->assertCreated()->assertJsonPath('data.goal', 'delivered');
        $this->assertSame(['pixel_id' => '222222', 'custom_event_type' => 'OTHER', 'custom_event_str' => 'PurchaseDelivered'], $this->sent('/act_5/adsets')['promoted_object']);

        // Le catalogue reste sur les commandes
        $this->launch(['kind' => 'catalog', 'product_ids' => []])->assertCreated()->assertJsonPath('data.goal', 'purchase');
    }

    public function test_a_boost_falls_back_to_orders_when_meta_refuses_the_paid_sales_event(): void
    {
        $tries = [];
        $this->fakeMeta(['graph.facebook.com/*/act_5/adsets' => function (Request $r) use (&$tries) {
            $tries[] = $r['promoted_object']['custom_event_type'];

            return $r['promoted_object']['custom_event_type'] === 'OTHER' ? Http::response(['error' => ['message' => 'Invalid parameter']], 400) : Http::response(['id' => 'adset1']);
        }]);
        StockLevel::query()->update(['on_hand' => 100]);
        foreach (range(1, 50) as $i) {
            $this->order([])->forceFill(['delivered_conversion_sent_at' => now()->subDays(3)])->save();
        }

        $this->launch()->assertCreated()->assertJsonPath('data.goal', 'purchase')->assertJsonPath('data.status', 'review');
        $this->assertSame(['OTHER', 'PURCHASE'], $tries);
    }

    public function test_the_real_outcome_counts_only_delivered_and_paid_orders(): void
    {
        $this->fakeMeta();
        $boost = Boost::find($this->launch()->assertCreated()->json('data.id'));
        $boost->update(['status' => 'active']);
        $desk = app(OrderDesk::class);
        $utm = ['utm_source' => 'facebook', 'utm_content' => $boost->tag()];
        $confirmed = fn () => $desk->transition($this->order($utm), OrderStatus::Confirmed, $this->store->owner);

        // Trois commandes venues de la pub : une livrée et payée, une annulée, une en cours ; une livrée sans la pub
        $desk->transition($confirmed(), OrderStatus::Completed, $this->store->owner, ['collect_payment' => true]);
        $desk->cancel($confirmed(), CancelReason::Other, null, $this->store->owner);
        $confirmed();
        $desk->transition($desk->transition($this->order([]), OrderStatus::Confirmed, $this->store->owner), OrderStatus::Completed, $this->store->owner, ['collect_payment' => true]);

        // Sans prix d'achat : pas de bilan
        $paid = Order::where('status', 'completed')->where('utm->utm_content', $boost->tag())->first();
        $outcome = $this->storeApi($this->store, 'GET', 'marketing/boosts')->assertOk()->json('data.0.outcome');
        $this->assertSame(['paid' => 1, 'paid_sales' => $paid->total, 'lost' => 1, 'pending' => 1, 'cost_per_paid' => 8199, 'profit' => null, 'final' => false], $outcome);

        // Prix d'achat connu : marge de la vente encaissée (15 000 − 10 000) moins la pub relue chez Meta (8 199 F) ; définitif une fois tout réglé
        Order::where('utm->utm_content', $boost->tag())->update(['cost_total' => 10000]);
        Order::where('utm->utm_content', $boost->tag())->where('status', 'confirmed')->update(['status' => 'returned']);
        $boost->update(['status' => 'ended']);
        $outcome = $this->storeApi($this->store, 'GET', 'marketing/boosts')->assertOk()->json('data.0.outcome');
        $this->assertSame([1, 2, 0, -3199, true], [$outcome['paid'], $outcome['lost'], $outcome['pending'], $outcome['profit'], $outcome['final']]);
    }

    public function test_a_boost_can_start_at_a_chosen_time_and_says_so_until_then(): void
    {
        $this->travelTo('2027-03-15 10:00:00');
        $this->fakeMeta(['graph.facebook.com/*/camp1/insights*' => Http::response(['data' => []])]);
        $this->launch(['starts_at' => '2027-03-15T09:00'])->assertStatus(422);
        $this->launch(['starts_at' => '2027-06-30T09:00'])->assertStatus(422);
        $this->launch(['starts_at' => 'demain'])->assertStatus(422);
        $this->assertSame(0, Boost::count());

        $id = $this->launch(['starts_at' => '2027-03-19T18:00'])->assertCreated()
            ->assertJsonPath('data.starts_at', '2027-03-19T18:00:00+00:00')->assertJsonPath('data.ends_at', '2027-03-26T18:00:00+00:00')
            ->assertJsonPath('data.day', 1)->assertJsonPath('data.days_left', 7)->json('data.id');
        $adset = $this->sent('/act_5/adsets');
        $this->assertSame(['2027-03-19T18:00:00+00:00', '2027-03-26T18:00:00+00:00'], [$adset['start_time'], $adset['end_time']]);

        // Acceptée par Meta avant l'heure : programmée, pas encore « commencée » ; pause, reprise et prolongation la laissent programmée
        $ads = app(BoostAds::class);
        $this->assertSame('scheduled', $ads->sync(Boost::find($id))->status);
        $this->storeApi($this->store, 'POST', "marketing/boosts/{$id}/action", ['action' => 'resume'])->assertOk()->assertJsonPath('data.status', 'scheduled');
        $this->storeApi($this->store, 'POST', "marketing/boosts/{$id}/action", ['action' => 'extend', 'days' => 3])->assertOk()
            ->assertJsonPath('data.status', 'scheduled')->assertJsonPath('data.days', 10)->assertJsonPath('data.budget_total', 25000);
        $this->assertSame(0, $this->store->owner->notifications()->count());

        // L'heure venue : en cours, l'équipe est prévenue, premier jour compté depuis le départ
        $this->travelTo('2027-03-20 19:00:00');
        $this->artisan('boosts:sync')->assertSuccessful();
        $this->storeApi($this->store, 'GET', 'marketing/boosts')->assertOk()->assertJsonPath('data.0.status', 'active')->assertJsonPath('data.0.day', 2);
        $this->assertSame(1, $this->store->owner->notifications()->count());
    }

    public function test_the_start_is_read_in_the_time_of_the_store(): void
    {
        $this->travelTo('2027-03-15 10:00:00');
        $this->fakeMeta();
        $this->store->forceFill(['timezone' => 'Africa/Douala'])->save();
        $this->launch(['starts_at' => '2027-03-19T18:00'])->assertCreated()->assertJsonPath('data.starts_at', '2027-03-19T17:00:00+00:00');
    }

    public function test_the_daily_budget_can_be_changed_while_the_boost_runs(): void
    {
        $this->travelTo('2027-03-15 10:00:00');
        $this->fakeMeta();
        $id = $this->launch(['daily_budget' => 1500])->assertCreated()->assertJsonPath('data.budget_total', 10500)->json('data.id');
        $this->travelTo('2027-03-19 12:00:00'); // reste 2 jours et 22 heures : 3 jours de budget
        $change = fn (int $budget) => $this->storeApi($this->store, 'POST', "marketing/boosts/{$id}/action", ['action' => 'budget', 'daily_budget' => $budget]);

        // Converti en centimes d'euro chez Meta ; total : 8 199 F déjà dépensés + 3 jours à 3 000 F
        $change(3000)->assertOk()->assertJsonPath('data.daily_budget', 3000)->assertJsonPath('data.days_left', 3)->assertJsonPath('data.budget_total', 17199);
        $this->assertSame(457, $this->sent('/adset1')['daily_budget']);
        $this->storeApi($this->store, 'POST', "marketing/boosts/{$id}/action", ['action' => 'extend', 'days' => 2])->assertOk()->assertJsonPath('data.budget_total', 23199);

        $change(100)->assertStatus(422);
        $this->storeApi($this->store, 'POST', "marketing/boosts/{$id}/action", ['action' => 'budget'])->assertStatus(422);
        Boost::find($id)->update(['status' => 'ended']);
        $change(2000)->assertStatus(422);
        $this->assertSame(3000, Boost::find($id)->daily_budget);
    }

    public function test_a_budget_refused_by_meta_changes_nothing(): void
    {
        $this->fakeMeta(['graph.facebook.com/*/adset1' => Http::response(['error' => ['message' => 'Budget trop bas']], 400)]);
        $id = $this->launch()->assertCreated()->json('data.id');
        $this->storeApi($this->store, 'POST', "marketing/boosts/{$id}/action", ['action' => 'budget', 'daily_budget' => 500])
            ->assertStatus(422)->assertJsonPath('message', 'Meta : Budget trop bas');
        $this->assertSame([2500, null], [Boost::find($id)->daily_budget, Boost::find($id)->budget_max]);
    }

    /** Clics lus chez Meta, par âge et sexe, puis par emplacement */
    private function fakeReactions(array $people, array $positions): void
    {
        $this->fakeMeta(['graph.facebook.com/*/camp1/insights*' => fn (Request $r) => Http::response(['data' => match ($r['breakdowns'] ?? null) {
            'age,gender' => $people,
            'publisher_platform,platform_position' => $positions,
            default => [],
        }])]);
    }

    public function test_who_reacts_to_the_ad_is_read_at_meta(): void
    {
        $row = fn (string $age, string $gender, int $clicks) => ['age' => $age, 'gender' => $gender, 'clicks' => (string) $clicks];
        $this->fakeReactions(
            [$row('18-24', 'female', 20), $row('25-34', 'female', 50), $row('55-64', 'female', 5), $row('65+', 'female', 5), $row('25-34', 'male', 10), $row('35-44', 'male', 10)],
            [
                ['publisher_platform' => 'facebook', 'platform_position' => 'feed', 'clicks' => '60'],
                ['publisher_platform' => 'instagram', 'platform_position' => 'feed', 'clicks' => '25'],
                ['publisher_platform' => 'facebook', 'platform_position' => 'facebook_reels', 'clicks' => '10'],
                ['publisher_platform' => 'instagram', 'platform_position' => 'instagram_stories', 'clicks' => '5'],
            ],
        );
        $id = $this->launch()->assertCreated()->json('data.id');

        $data = $this->storeApi($this->store, 'GET', "marketing/boosts/{$id}/insights")->assertOk()->json('data');
        $this->assertTrue($data['available']);
        $this->assertSame(100, $data['clicks']);
        $this->assertSame(['18-24' => 20, '25-34' => 60, '35-44' => 10, '45+' => 10], array_column($data['ages'], 'clicks', 'key'));
        $this->assertSame(['women' => 80, 'men' => 20], array_column($data['genders'], 'clicks', 'key'));
        $this->assertSame(['facebook' => 60, 'instagram' => 25, 'stories' => 15], array_column($data['places'], 'clicks', 'key'));
        $this->assertSame(['gender' => 'women', 'age' => [25, 34]], $data['best']);

        // Le boost d'une autre boutique reste invisible
        $other = $this->createStore(['slug' => 'binta', 'name' => 'Binta']);
        $this->actingAs($other->owner);
        $this->storeApi($other, 'GET', "marketing/boosts/{$id}/insights")->assertNotFound();
    }

    public function test_too_few_clicks_or_no_details_give_no_conclusion(): void
    {
        $this->fakeReactions([['age' => '25-34', 'gender' => 'female', 'clicks' => '12']], []);
        $id = $this->launch()->assertCreated()->json('data.id');
        $this->storeApi($this->store, 'GET', "marketing/boosts/{$id}/insights")->assertOk()->assertJsonPath('data.available', true)->assertJsonPath('data.best', null);
    }

    public function test_an_account_without_details_says_so(): void
    {
        $this->fakeReactions([], []);
        $id = $this->launch()->assertCreated()->json('data.id');
        $this->storeApi($this->store, 'GET', "marketing/boosts/{$id}/insights")->assertOk()->assertJsonPath('data.available', false)->assertJsonPath('data.best', null);
    }

    public function test_carousel_and_catalog_boosts(): void
    {
        $this->fakeMeta();
        // Carrousel : une carte par produit, chacune vers sa page
        $this->launch(['kind' => 'products', 'product_ids' => [$this->sac->id]])->assertStatus(422);
        $this->launch(['kind' => 'products', 'product_ids' => [$this->sac->id, $this->robe->id], 'zones' => [], 'gender' => 'all'])->assertCreated();
        $creative = $this->sent('/act_5/adcreatives');
        $cards = $creative['object_story_spec']['link_data']['child_attachments'];
        $this->assertSame(['Sac en pagne', 'Robe wax'], array_column($cards, 'name'));
        $this->assertStringContainsString('utm_campaign=boost-'.$this->sac->id, $cards[0]['link']);
        $this->assertSame(['countries' => ['CI']], $this->sent('/act_5/adsets')['targeting']['geo_locations']);

        // Catalogue d'une collection : ensemble de produits de la collection, pub dynamique
        $collection = Collection::create(['store_id' => $this->store->id, 'title' => 'Robes', 'slug' => 'robes']);
        $collection->products()->attach($this->robe->id, ['position' => 1]);
        $this->launch(['kind' => 'catalog', 'collection_id' => $collection->id, 'product_ids' => null])->assertCreated()->assertJsonPath('data.name', 'Catalogue · Robes');
        $filter = json_decode($this->sent('/333333/product_sets')['filter'], true);
        $this->assertCount(1, $filter['and'][1]['retailer_id']['is_any']);
        $this->assertSame(['product_catalog_id' => '333333'], $this->sent('/act_5/campaigns')['promoted_object']);
        $this->assertSame('set1', $this->sent('/act_5/adsets')['promoted_object']['product_set_id']);
        $this->assertSame('{{product.name}}', $this->sent('/act_5/adcreatives')['object_story_spec']['template_data']['name']);
    }

    public function test_meta_refusal_is_reported_and_the_campaign_removed(): void
    {
        $this->fakeMeta(['graph.facebook.com/*/act_5/adcreatives' => Http::response(['error' => ['message' => 'Page non autorisée']], 400)]);
        $this->launch()->assertStatus(422)->assertJsonPath('message', 'Meta n\'a pas créé la pub : Meta : Page non autorisée (étape : visuel de la pub)');
        $this->assertSame(['failed', 'Meta : Page non autorisée (étape : visuel de la pub)'], [Boost::sole()->status, Boost::sole()->error]);
        $this->assertSame('DELETED', $this->sent('/camp1')['status']);

        // Compte publicitaire inactif ou solde vide : refusé avant Meta
        $this->launch(['ad_account_id' => 'act_9'])->assertStatus(422);
        app(Credits::class)->update(['paid' => true]);
        $this->store->forceFill(['order_credits' => 0, 'credits_welcomed_at' => now()])->save();
        $this->launch()->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, 'solde'));
    }

    public function test_a_failed_boost_can_be_deleted_but_not_one_with_spend(): void
    {
        $this->fakeMeta(['graph.facebook.com/*/act_5/adcreatives' => Http::response(['error' => ['message' => 'Page non autorisée']], 400)]);

        $this->launch()->assertStatus(422);
        $this->storeApi($this->store, 'DELETE', 'marketing/boosts/'.Boost::sole()->id)->assertOk();
        $this->assertSame(0, Boost::count());

        $this->launch()->assertStatus(422);
        $kept = Boost::sole();
        $kept->update(['spend' => 500]);
        $this->storeApi($this->store, 'DELETE', 'marketing/boosts/'.$kept->id)->assertStatus(422);
        $this->assertSame(1, Boost::count());
    }

    public function test_a_boost_deleted_at_meta_ends_in_the_app_and_can_then_be_removed_if_it_has_no_activity(): void
    {
        $this->fakeMeta(['graph.facebook.com/*/ad1?*' => Http::response(['effective_status' => 'DELETED'])]);
        app(Credits::class)->update(['paid' => true, 'boost_weight' => 2]);
        $this->store->forceFill(['order_credits' => 50, 'credits_welcomed_at' => now()])->save();
        $id = $this->launch()->assertCreated()->json('data.id');

        $this->storeApi($this->store, 'GET', 'marketing/boosts')->assertOk()->assertJsonPath('data.0.status', 'ended');
        // Des chiffres déjà relevés : il reste dans la liste
        $this->storeApi($this->store, 'DELETE', 'marketing/boosts/'.$id)->assertStatus(422);

        Boost::find($id)->update(['spend' => 0, 'clicks' => 0, 'impressions' => 0]);
        $this->storeApi($this->store, 'DELETE', 'marketing/boosts/'.$id)->assertOk();
        $this->assertSame(0, Boost::count());
    }

    public function test_a_boost_whose_campaign_was_deleted_at_meta_ends_too(): void
    {
        $this->fakeMeta(['graph.facebook.com/*/ad1?*' => Http::response(['effective_status' => 'CAMPAIGN_PAUSED', 'campaign' => ['effective_status' => 'DELETED']])]);
        app(Credits::class)->update(['paid' => true, 'boost_weight' => 2]);
        $this->store->forceFill(['order_credits' => 50, 'credits_welcomed_at' => now()])->save();
        $this->launch()->assertCreated();

        $this->storeApi($this->store, 'GET', 'marketing/boosts')->assertOk()->assertJsonPath('data.0.status', 'ended');
    }

    public function test_all_failed_boosts_are_cleared_at_once_and_the_others_are_kept(): void
    {
        $this->fakeMeta(['graph.facebook.com/*/act_5/adcreatives' => Http::response(['error' => ['message' => 'Page non autorisée']], 400)]);
        $this->launch()->assertStatus(422);
        $this->launch()->assertStatus(422);
        $this->launch()->assertStatus(422);
        $kept = Boost::query()->latest('id')->first();
        $kept->update(['spend' => 500]);

        $this->storeApi($this->store, 'DELETE', 'marketing/boosts/failed')->assertOk()->assertJsonPath('data.deleted', 2);

        $this->assertSame([$kept->id], Boost::pluck('id')->all());
    }

    public function test_the_assistant_can_be_turned_off_from_the_console(): void
    {
        app(Features::class)->set('boost_ads', 'hidden');
        $this->storeApi($this->store, 'GET', 'marketing/boost/setup')->assertForbidden();
    }

    private function order(array $utm): Order
    {
        $order = app(OrderDesk::class)->create($this->store, [
            'source' => 'whatsapp', 'customer_name' => 'Fatou', 'customer_phone' => '+2250506070809', 'delivery_method' => 'delivery',
            'shipping_place_id' => Place::whereNull('store_id')->where('name', 'Angré')->value('id'),
            'items' => [['variant_id' => $this->robe->variants()->value('id'), 'quantity' => 1]],
        ], $this->store->owner);
        $order->forceFill(['utm' => $utm])->save();

        return $order;
    }

    public function test_advice_follows_the_margin_and_the_best_product_is_suggested(): void
    {
        $this->fakeMeta();
        $this->robe->variants()->update(['cost_price' => 9000]); // marge 6 000 F
        $boost = $this->launch()->assertCreated()->json('data');
        $b = Boost::find($boost['id']);
        $ads = app(BoostAds::class);

        // Pas encore assez de recul : pas de conseil
        $b->forceFill(['status' => 'active', 'spend' => 1000, 'orders' => 0])->save();
        $this->assertNull($ads->advice($b));
        // Deux jours de budget sans commande : pause
        $b->forceFill(['spend' => 5000])->save();
        $this->assertSame('stop', $ads->advice($b)['kind']);
        // 3 500 F de pub par commande pour 6 000 F de marge : prolonger
        $b->forceFill(['spend' => 7000, 'orders' => 2])->save();
        $this->assertSame(['kind' => 'go', 'margin' => 6000], $ads->advice($b));
        // 7 000 F par commande : plus cher que la marge, pause
        $b->forceFill(['spend' => 14000])->save();
        $this->assertSame('stop', $ads->advice($b)['kind']);

        // Produit à booster : il se vend, il a du stock
        $this->order(['utm_source' => 'whatsapp']);
        $this->storeApi($this->store, 'GET', 'marketing/boost')->assertOk()->assertJsonPath('data.suggested_id', $this->robe->id)
            ->assertJsonPath('data.products.0.margin', 6000);
    }

    public function test_three_ad_texts_written_by_the_assistant(): void
    {
        config(['services.anthropic.key' => 'test-key']);
        $this->mock(Assistant::class, function ($mock) {
            $mock->shouldReceive('run')->once()->withArgs(fn ($store, $user, $feature) => $feature === 'boost_text')
                ->andReturn(['texts' => ['Texte 1', 'Texte 2', 'Texte 3', 'Texte 4']]);
        });
        $this->storeApi($this->store, 'POST', 'marketing/boost/texts', ['kind' => 'products', 'product_ids' => [$this->robe->id, $this->sac->id]])
            ->assertOk()->assertJsonPath('data', ['Texte 1', 'Texte 2', 'Texte 3']);
    }

    private function whatsappBoost(): Boost
    {
        return Boost::create(['store_id' => $this->store->id, 'kind' => 'product', 'destination' => 'whatsapp', 'product_ids' => [$this->robe->id], 'name' => 'Robe wax',
            'daily_budget' => 2500, 'days' => 7, 'message' => 'Robe', 'status' => 'active', 'ad_account_id' => 'act_5', 'currency' => 'EUR', 'page_id' => '444',
            'campaign_id' => 'camp1', 'adset_id' => 'adset1', 'ad_id' => 'ad1', 'ends_at' => now()->addDays(6)]);
    }

    public function test_a_whatsapp_boost_opens_a_chat_instead_of_the_shop(): void
    {
        $this->fakeMeta();
        $this->store->forceFill(['marketing' => ['meta_business_id' => '111']])->save(); // sans pixel ni catalogue
        $this->launch(['destination' => 'whatsapp', 'kind' => 'catalog'])->assertStatus(422);
        $this->launch(['destination' => 'whatsapp'])->assertCreated()->assertJsonPath('data.destination', 'whatsapp');

        $this->assertSame('OUTCOME_ENGAGEMENT', $this->sent('/act_5/campaigns')['objective']);
        $adset = $this->sent('/act_5/adsets');
        $this->assertSame(['CONVERSATIONS', 'WHATSAPP', ['page_id' => '444']], [$adset['optimization_goal'], $adset['destination_type'], $adset['promoted_object']]);
        $link = $this->sent('/act_5/adcreatives')['object_story_spec']['link_data'];
        $this->assertSame('https://api.whatsapp.com/send', $link['link']);
        $this->assertSame(['type' => 'WHATSAPP_MESSAGE', 'value' => ['app_destination' => 'WHATSAPP']], $link['call_to_action']);
        $this->assertStringContainsString('Robe wax', $link['page_welcome_message']);

        // Carrousel : chaque carte ouvre WhatsApp
        $this->launch(['destination' => 'whatsapp', 'kind' => 'products', 'product_ids' => [$this->robe->id, $this->sac->id]])->assertCreated();
        Http::assertSent(fn (Request $r) => count($r['object_story_spec']['link_data']['child_attachments'] ?? []) === 2
            && collect($r['object_story_spec']['link_data']['child_attachments'])->every(fn ($c) => $c['call_to_action']['type'] === 'WHATSAPP_MESSAGE'));
    }

    public function test_optional_whatsapp_settings_refused_by_meta_do_not_block_the_ad(): void
    {
        WhatsappLink::create(['store_id' => $this->store->id, 'status' => 'connected', 'phone' => '+2250700000001']);
        $refuse = fn (string $key, string $id) => fn (Request $r) => str_contains($r->body(), $key)
            ? Http::response(['error' => ['message' => 'Invalid parameter']], 400) : Http::response(['id' => $id]);
        $this->fakeMeta([
            'graph.facebook.com/*/act_5/adsets' => $refuse('whatsapp_phone_number', 'adset1'),
            'graph.facebook.com/*/act_5/adcreatives' => $refuse('page_welcome_message', 'crea1'),
        ]);
        $this->storeApi($this->store, 'GET', 'marketing/boost/setup')->assertOk()->assertJsonPath('data.whatsapp', '+2250700000001');
        $this->launch(['destination' => 'whatsapp'])->assertCreated();
        $this->assertSame(['adset1', 'ad1'], [Boost::sole()->adset_id, Boost::sole()->ad_id]);
        Http::assertSent(fn (Request $r) => ($r['promoted_object']['whatsapp_phone_number'] ?? null) === '2250700000001');
    }

    public function test_a_page_without_whatsapp_number_is_explained(): void
    {
        $this->fakeMeta(['graph.facebook.com/*/act_5/adsets' => Http::response(['error' => ['message' => 'Page not linked']], 400)]);
        $this->launch(['destination' => 'whatsapp'])->assertStatus(422);
        $this->assertStringContainsString('reliée à votre numéro WhatsApp', Boost::sole()->error);
        $this->assertSame('failed', Boost::sole()->status);
    }

    public function test_orders_after_a_whatsapp_ad_are_counted_for_it_and_never_charged_twice(): void
    {
        $this->fakeMeta(['graph.facebook.com/*/camp1/insights*' => Http::response(['data' => [['spend' => '12.50', 'clicks' => '312', 'impressions' => '9000',
            'actions' => [['action_type' => 'link_click', 'value' => '312'], ['action_type' => 'onsite_conversion.messaging_conversation_started_7d', 'value' => '20']]]]])]);
        app(Credits::class)->update(['paid' => true, 'boost_weight' => 1]);
        $this->store->forceFill(['order_credits' => 50, 'credits_welcomed_at' => now()])->save();
        $boost = $this->whatsappBoost();
        $link = WhatsappLink::create(['store_id' => $this->store->id, 'status' => 'connected', 'phone' => '+2250700000001']);
        $write = fn (string $id, string $from, ?string $ad) => app(Inbox::class)->receiveLinked($link, ['id' => $id, 'from' => $from, 'kind' => 'text', 'text' => 'Bonjour', 'ad' => $ad]);
        $write('m1', '+2250506070809', 'ad1');
        $write('m2', '+2250506070809', null); // la suite de la discussion garde la pub
        $write('m3', '+2250101010101', 'autre');
        $this->assertSame([$boost->id, null], Conversation::orderBy('id')->pluck('boost_id')->all());

        $create = fn (string $phone, array $data = []) => app(OrderDesk::class)->create($this->store, $data + [
            'source' => 'whatsapp', 'customer_name' => 'Fatou', 'customer_phone' => $phone, 'delivery_method' => 'delivery',
            'shipping_place_id' => Place::whereNull('store_id')->where('name', 'Angré')->value('id'),
            'items' => [['variant_id' => $this->robe->variants()->value('id'), 'quantity' => 1]],
        ], $this->store->owner);
        $this->assertSame('b'.$boost->id, $create('+2250506070809')->utm['utm_content']);
        $create('+2250506070809', ['credit_channel' => 'recap']); // déjà payante par WhatsApp
        $this->assertNull($create('+2250101010101')->utm);
        $this->assertNull($create('+2250506070809', ['source' => 'import'])->utm);

        $boost = app(BoostAds::class)->sync($boost->fresh());
        $this->assertSame([20, 2, 1], [$boost->messages, $boost->orders, $boost->credits_used]);
        $this->assertSame(49, (int) $this->store->fresh()->order_credits);
        $this->assertSame(410, app(BoostAds::class)->present($boost)['cost_per_message']);

        // Plus de 7 jours après la pub : la commande n'est plus rattachée
        $this->travel(8)->days();
        $this->assertNull($create('+2250506070809')->utm);
    }

    public function test_a_whatsapp_boost_with_chats_but_no_order_typed_here_is_not_called_unprofitable(): void
    {
        $boost = $this->whatsappBoost()->fresh();
        $boost->forceFill(['spend' => 6000, 'messages' => 12]);
        $this->assertNull(app(BoostAds::class)->advice($boost));
        $boost->forceFill(['messages' => 0]);
        $this->assertSame('stop', app(BoostAds::class)->advice($boost)['kind']);
    }

    public function test_visitors_who_did_not_buy_are_brought_back(): void
    {
        $made = [];
        $this->fakeMeta([
            'graph.facebook.com/*/act_5/customaudiences*' => function (Request $r) use (&$made) {
                if ($r->method() === 'GET') {
                    return Http::response(['data' => $made]);
                }
                $made[] = ['id' => 'aud'.(count($made) + 1), 'name' => $r['name']];

                return Http::response(['id' => end($made)['id']]);
            },
            'graph.facebook.com/*/aud1?*' => Http::response(['approximate_count_lower_bound' => 1200, 'approximate_count_upper_bound' => 1500]),
        ]);
        $ask = ['ad_account_id' => 'act_5', 'audience' => 'cart', 'audience_days' => 14];
        $this->storeApi($this->store, 'POST', 'marketing/boost/returning', $ask)->assertOk()->assertJsonPath('data', ['lower' => 1200, 'upper' => 1500, 'small' => false]);
        $rule = json_decode($this->sent('/act_5/customaudiences')['rule'], true)['inclusions']['rules'][0];
        $this->assertSame([['id' => '222222', 'type' => 'pixel'], 14 * 86400, 'AddToCart'], [$rule['event_sources'][0], $rule['retention_seconds'], $rule['filter']['filters'][0]['value']]);
        $this->storeApi($this->store, 'POST', 'marketing/boost/returning', ['ad_account_id' => 'act_9'] + $ask)->assertStatus(422);

        // Au lancement : le public déjà préparé est repris, les acheteurs sont exclus, pas de centres d'intérêt
        $this->launch(['audience' => 'cart', 'audience_days' => 14, 'zones' => [], 'interests' => [['id' => '6003', 'name' => 'Mode']]])->assertCreated()
            ->assertJsonPath('data.audience', 'cart')->assertJsonPath('data.interests', []);
        $targeting = $this->sent('/act_5/adsets')['targeting'];
        $this->assertSame([['id' => 'aud1']], $targeting['custom_audiences']);
        $this->assertSame([['id' => 'aud2']], $targeting['excluded_custom_audiences']);
        $this->assertArrayNotHasKey('flexible_spec', $targeting);
        $this->assertCount(2, $made);
        $this->assertStringContainsString('acheteurs', $made[1]['name']);

        // Mémoire vidée : le public est retrouvé par son nom, pas créé en double
        Cache::flush();
        $this->storeApi($this->store, 'POST', 'marketing/boost/returning', $ask)->assertOk();
        $this->assertCount(2, $made);
    }

    public function test_recent_buyers_are_excluded_and_interests_added(): void
    {
        $this->fakeMeta([
            'graph.facebook.com/*/act_5/customaudiences*' => fn (Request $r) => Http::response($r->method() === 'GET' ? ['data' => []] : ['id' => 'aud1']),
            'graph.facebook.com/*/search?*' => Http::response(['data' => [['id' => '6003', 'name' => 'Mode', 'path' => ['x']]]]),
        ]);
        $this->storeApi($this->store, 'GET', 'marketing/boost/interests?q=mode')->assertOk()->assertJsonPath('data', [['id' => '6003', 'name' => 'Mode']]);
        $this->launch(['exclude_buyers' => true, 'interests' => [['id' => '6003', 'name' => 'Mode']]])->assertCreated()
            ->assertJsonPath('data.exclude_buyers', true)->assertJsonPath('data.interests.0.name', 'Mode');
        $targeting = $this->sent('/act_5/adsets')['targeting'];
        $this->assertSame([['interests' => [['id' => '6003', 'name' => 'Mode']]]], $targeting['flexible_spec']);
        $this->assertSame([['id' => 'aud1']], $targeting['excluded_custom_audiences']);
        $this->assertArrayNotHasKey('custom_audiences', $targeting);
    }

    public function test_a_refused_audience_or_a_missing_pixel_is_explained(): void
    {
        $this->fakeMeta(['graph.facebook.com/*/act_5/customaudiences*' => Http::response(['error' => ['message' => 'Terms not accepted']], 400)]);
        $this->launch(['audience' => 'viewed', 'audience_days' => 30])->assertStatus(422);
        $this->assertStringContainsString('conditions des publics', Boost::sole()->error);
        Http::assertNotSent(fn (Request $r) => str_ends_with($r->url(), '/act_5/campaigns'));

        $this->store->forceFill(['marketing' => ['meta_business_id' => '111']])->save();
        $this->launch(['audience' => 'viewed', 'audience_days' => 30])->assertStatus(422);
        $this->launch(['audience' => 'viewed'])->assertStatus(422);
        $this->assertSame(1, Boost::count());
    }

    public function test_an_existing_post_is_boosted_with_its_likes_or_copied(): void
    {
        $refuse = false;
        $this->fakeMeta([
            'graph.facebook.com/*/444/published_posts*' => Http::response(['data' => [
                ['id' => '444_1', 'message' => 'La robe est là', 'full_picture' => 'https://cdn.test/1.jpg', 'created_time' => '2026-12-20T10:00:00+0000', 'is_eligible_for_promotion' => true],
                ['id' => '444_2', 'message' => 'Sans image'],
                ['id' => '444_3', 'full_picture' => 'https://cdn.test/3.jpg', 'is_eligible_for_promotion' => false],
            ]]),
            'graph.facebook.com/*/444_1?*' => Http::response(['id' => '444_1', 'message' => 'La robe est là', 'full_picture' => 'https://cdn.test/1.jpg']),
            'graph.facebook.com/*/act_5/ads' => function (Request $r) use (&$refuse) {
                return $refuse && $r['creative']['creative_id'] === 'original' ? Http::response(['error' => ['message' => 'No link']], 400) : Http::response(['id' => 'ad1']);
            },
            'graph.facebook.com/*/act_5/adcreatives' => fn (Request $r) => Http::response(['id' => isset($r['object_story_id']) ? 'original' : 'copie']),
        ]);
        SocialPost::create(['store_id' => $this->store->id, 'product_id' => $this->robe->id, 'caption' => 'x', 'networks' => ['facebook'], 'results' => ['facebook' => ['id' => '444_1']]]);

        $posts = $this->storeApi($this->store, 'GET', 'marketing/boost/posts?page_id=444')->assertOk()->json('data');
        $this->assertSame(['444_1'], array_column($posts, 'id'));
        $this->assertSame($this->robe->id, $posts[0]['product_id']);
        $this->storeApi($this->store, 'GET', 'marketing/boost/posts?page_id=999')->assertStatus(422);

        // L'originale : bouton vers l'article, commandes reconnues par la marque du lien
        $boost = $this->launch(['kind' => 'post', 'content_id' => '444_1', 'message' => null])->assertCreated()
            ->assertJsonPath('data.content', ['id' => '444_1', 'copied' => false])->assertJsonPath('data.message', 'La robe est là')->json('data');
        $creative = $this->sent('/act_5/adcreatives');
        $this->assertSame('444_1', $creative['object_story_id']);
        $this->assertStringEndsWith('/produits/'.$this->robe->slug, $creative['call_to_action']['value']['link']);
        $this->assertStringContainsString('utm_content=b'.$boost['id'], $creative['url_tags']);
        $this->assertArrayNotHasKey('object_story_spec', $creative->data());
        $this->assertSame('ad1', Boost::find($boost['id'])->ad_id);

        // Refusée par Meta : même image et même texte, vers toute la boutique
        $refuse = true;
        $this->launch(['kind' => 'post', 'content_id' => '444_1', 'product_ids' => []])->assertCreated()->assertJsonPath('data.content.copied', true);
        Http::assertSent(fn (Request $r) => ($r['object_story_spec']['link_data']['picture'] ?? null) === 'https://cdn.test/1.jpg'
            && str_contains($r['object_story_spec']['link_data']['link'], 'utm_campaign=boost-selection'));

        // Publication d'une autre page, ou non choisie
        $this->launch(['kind' => 'post', 'content_id' => '555_1'])->assertStatus(422);
        $this->launch(['kind' => 'post'])->assertStatus(422);
        $this->assertSame(2, Boost::count());
    }

    public function test_a_phone_video_is_sent_in_parts_to_meta_then_boosted(): void
    {
        $status = 'processing';
        $phases = [];
        $this->fakeMeta([
            'graph-video.facebook.com/*/act_5/advideos' => function (Request $r) use (&$phases) {
                $phase = $r->isMultipart() ? 'transfer' : $r['upload_phase'];
                $phases[] = $phase;

                return Http::response(match ($phase) {
                    'start' => ['upload_session_id' => 's1', 'video_id' => '888', 'start_offset' => '0', 'end_offset' => '20000000'],
                    'transfer' => ['start_offset' => '3000', 'end_offset' => '3000'],
                    default => ['success' => true],
                });
            },
            'graph.facebook.com/*/888?*' => function () use (&$status) {
                return Http::response(['status' => ['video_status' => $status], 'thumbnails' => ['data' => [['uri' => 'https://cdn.test/a.jpg'], ['uri' => 'https://cdn.test/b.jpg', 'is_preferred' => true]]]]);
            },
        ]);
        $this->storeApi($this->store, 'POST', 'marketing/boost/video', ['ad_account_id' => 'act_5', 'bytes' => 300 * 1024 * 1024])->assertStatus(422);
        $this->storeApi($this->store, 'POST', 'marketing/boost/video', ['ad_account_id' => 'act_9', 'bytes' => 3000])->assertStatus(422);
        $this->storeApi($this->store, 'POST', 'marketing/boost/video', ['ad_account_id' => 'act_5', 'bytes' => 3000])->assertOk()
            ->assertJsonPath('data', ['session' => 's1', 'video_id' => '888', 'from' => 0, 'to' => 4 * 1024 * 1024]);
        // Le même morceau renvoyé après une coupure ne repart pas chez Meta
        foreach ([1, 2] as $try) {
            $this->storeApi($this->store, 'POST', 'marketing/boost/video/part', ['session' => 's1', 'from' => 0, 'part' => UploadedFile::fake()->create('v.mp4', 3)])
                ->assertOk()->assertJsonPath('data', ['from' => 3000, 'to' => 3000]);
        }
        $this->assertSame(['start', 'transfer', 'finish'], $phases);
        $this->storeApi($this->store, 'POST', 'marketing/boost/video/part', ['session' => 'autre', 'from' => 0, 'part' => UploadedFile::fake()->create('v.mp4', 3)])->assertStatus(422);

        $video = ['kind' => 'video', 'content_id' => '888', 'product_ids' => []];
        $this->launch($video)->assertStatus(422);
        $this->assertSame(0, Boost::count());
        $status = 'ready';
        $this->storeApi($this->store, 'GET', 'marketing/boost/video/888')->assertOk()->assertJsonPath('data', ['id' => '888', 'ready' => true, 'cover' => 'https://cdn.test/b.jpg']);
        $this->launch($video)->assertCreated()->assertJsonPath('data.name', 'Vidéo · toute la boutique');
        $data = $this->sent('/act_5/adcreatives')['object_story_spec']['video_data'];
        $this->assertSame(['888', 'https://cdn.test/b.jpg', 'SHOP_NOW'], [$data['video_id'], $data['image_url'], $data['call_to_action']['type']]);
        $this->assertStringContainsString('utm_content=b', $data['call_to_action']['value']['link']);

        // Vers WhatsApp, avec l'article nommé dans le premier message
        $this->launch(['destination' => 'whatsapp', 'product_ids' => [$this->robe->id]] + $video)->assertCreated();
        Http::assertSent(fn (Request $r) => str_contains($r['object_story_spec']['video_data']['page_welcome_message'] ?? '', 'Robe wax'));
    }
}
