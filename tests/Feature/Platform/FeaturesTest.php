<?php

namespace Tests\Feature\Platform;

use App\Models\AdminAction;
use App\Models\Conversation;
use App\Models\FeatureOverride;
use App\Models\Plan;
use App\Models\PlatformSetting;
use App\Models\User;
use App\Notifications\FeatureOfferEnding;
use App\Services\Platform\Features;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/**
 * Console › Fonctions : masquée (invisible, le serveur refuse), test (boutiques à qui elle est offerte) ou active.
 */
class FeaturesTest extends TestCase
{
    private const CONSOLE = 'http://admin.localhost';

    public function test_meta_features_are_hidden_by_default_and_live_is_on(): void
    {
        PlatformSetting::where('key', 'like', 'feature.%')->delete();
        $features = app(Features::class);
        $this->assertSame('hidden', $features->state('social_meta'));
        $this->assertSame('hidden', $features->state('whatsapp_catalog'));
        $this->assertSame('on', $features->state('live'));
    }

    public function test_hidden_test_and_on_from_the_console(): void
    {
        $store = $this->createStore(['slug' => 'awa']);
        $other = $this->createStore(['slug' => 'kids']);
        $admin = User::factory()->create(['phone' => '+2250701020304', 'password' => 'motdepasse']);
        $admin->forceFill(['is_super_admin' => true])->save();
        $features = app(Features::class);

        // Console : changement noté dans le journal, fonction inconnue refusée
        $console = fn (string $method, string $path, array $data = []) => $this->apiOn(self::CONSOLE, $method, 'console/'.$path, $data);
        $this->signInConsole('07 01 02 03 04');
        $console('PUT', 'features/meta_messages', ['state' => 'hidden'])->assertOk()->assertJsonFragment(['key' => 'meta_messages', 'state' => 'hidden']);
        $this->assertSame(['from' => 'on', 'to' => 'hidden'], AdminAction::where('action', 'feature.meta_messages')->sole()->data);
        // En test : le catalogue nomme les boutiques à qui la fonction est offerte
        $features->decide($store, 'meta_messages', 'on', 'Vérification de Meta');
        $tested = collect($console('PUT', 'features/meta_messages', ['state' => 'test'])->assertOk()->json('data.features'))->firstWhere('key', 'meta_messages');
        $this->assertSame([['id' => $store->id, 'name' => $store->name]], $tested['stores']);
        $console('PUT', 'features/inconnue', ['state' => 'on'])->assertNotFound();
        $console('PUT', 'features/live', ['state' => 'bientot'])->assertStatus(422);
    }

    public function test_what_a_store_sees(): void
    {
        $store = $this->createStore(['slug' => 'awa']);
        $other = $this->createStore(['slug' => 'kids']);
        $features = app(Features::class);
        $features->decide($store, 'meta_messages', 'on', 'Vérification de Meta');

        // Masquée : rien dans le profil, appels refusés, conversations Messenger cachées
        $features->set('social_meta', 'hidden');
        $features->set('meta_messages', 'hidden');
        Conversation::create(['store_id' => $store->id, 'channel' => 'messenger', 'contact' => 'psid-1', 'contact_name' => 'Fatou', 'last_inbound_at' => now(), 'last_message_at' => now()]);
        Conversation::create(['store_id' => $store->id, 'channel' => 'whatsapp', 'contact' => '+2250700000009', 'contact_name' => 'Awa', 'last_inbound_at' => now(), 'last_message_at' => now()]);

        $this->actingAs($store->owner);
        $this->storeApi($store, 'GET', 'auth/me')->assertJsonPath('data.features.social_meta', false)->assertJsonPath('data.features.live', true);
        $this->storeApi($store, 'GET', 'social')->assertOk()->assertJsonPath('accounts.0.network', 'tiktok');
        $this->storeApi($store, 'POST', 'social/connect/meta')->assertStatus(422);
        $this->storeApi($store, 'GET', 'conversations')->assertJsonCount(1, 'data')->assertJsonPath('data.0.channel', 'whatsapp');

        // Tous les réseaux éteints : la page refuse
        $features->set('social_tiktok', 'hidden');
        $this->storeApi($store, 'GET', 'social')->assertForbidden()->assertJsonPath('code', 'feature_off');

        // Test : seulement pour la boutique à qui la fonction est offerte
        $features->set('meta_messages', 'test');
        $this->storeApi($store, 'GET', 'conversations')->assertJsonCount(2, 'data');
        $this->storeApi($store, 'GET', 'auth/me')->assertJsonPath('data.features.meta_messages', true);
        $this->actingAs($other->owner);
        $this->storeApi($other, 'GET', 'auth/me')->assertJsonPath('data.features.meta_messages', false);

        // Inscription fermée : la création est refusée
        $features->set('signup', 'hidden');
        $this->apiOn($this->platformUrl(), 'POST', 'signup', [])->assertForbidden();
    }

    public function test_swipe_navigation_is_on_in_preproduction_and_hidden_in_production(): void
    {
        PlatformSetting::where('key', 'feature.swipe_nav')->delete();
        $this->assertTrue(app(Features::class)->enabled('swipe_nav'));

        $this->app['env'] = 'production';
        $this->assertFalse((new Features)->enabled('swipe_nav'));

        // La console garde la main
        PlatformSetting::put('feature.swipe_nav', 'on');
        $this->assertTrue((new Features)->enabled('swipe_nav'));
    }

    public function test_the_registry_says_why_a_store_has_a_feature(): void
    {
        $pro = $this->createStore(['slug' => 'awa']);
        $free = $this->createStore(['slug' => 'kids'], plan: null);
        $features = app(Features::class);

        // Sans exception : la fonction de base est ouverte à toutes, la fonction d'offre suit l'offre
        $this->assertSame(['on' => true, 'source' => 'base', 'until' => null, 'reason' => null], $features->stateFor($pro, 'live'));
        // Formule gratuite : pas de live, sauf s'il reste des commandes achetées
        $this->assertSame('plan', $features->stateFor($free, 'live')['source']);
        $this->assertFalse($features->enabled('live', $free));
        $free->forceFill(['order_credits' => 3])->save();
        $this->assertTrue($features->enabled('live', $free));
        $this->assertSame('plan', $features->stateFor($pro, 'advanced_stats')['source']);
        $this->assertTrue($features->allows($pro, 'advanced_stats'));
        $this->assertFalse($features->allows($free, 'advanced_stats'));
        $this->assertTrue($features->enabled('advanced_stats', $free));

        // Offerte à une boutique : acquise sans l'offre, jusqu'à sa date de fin
        $offer = FeatureOverride::create(['store_id' => $free->id, 'feature' => 'advanced_stats', 'state' => 'on', 'reason' => 'Essai', 'until' => now()->addDays(5)]);
        $features->forget();
        $this->assertSame(['on' => true, 'source' => 'offered', 'until' => now()->addDays(5)->toDateString(), 'reason' => 'Essai'], $features->stateFor($free, 'advanced_stats'));
        $this->actingAs($free->owner);
        $this->storeApi($free, 'GET', 'stats')->assertOk();
        $offer->update(['until' => now()->subDay()]);
        $features->forget();
        $this->assertFalse($features->allows($free, 'advanced_stats'));
        $this->storeApi($free, 'GET', 'stats')->assertForbidden();

        // Coupée pour une boutique : ni visible ni acquise, malgré l'offre ; les autres boutiques ne changent pas
        FeatureOverride::create(['store_id' => $pro->id, 'feature' => 'advanced_stats', 'state' => 'off']);
        FeatureOverride::create(['store_id' => $pro->id, 'feature' => 'live', 'state' => 'off']);
        $features->forget();
        $this->assertSame('cut', $features->stateFor($pro, 'advanced_stats')['source']);
        $this->assertFalse($features->allows($pro, 'advanced_stats'));
        $this->assertFalse($features->enabled('live', $pro));
        $this->assertTrue($features->enabled('live', $free));

        // L'interrupteur général passe avant l'exception ; une fonction en test s'ouvre à la boutique à qui elle est offerte
        FeatureOverride::create(['store_id' => $free->id, 'feature' => 'meta_messages', 'state' => 'on']);
        $features->forget();
        $features->set('meta_messages', 'hidden');
        $this->assertSame('switch', $features->stateFor($free, 'meta_messages')['source']);
        $features->set('meta_messages', 'test');
        $this->assertTrue($features->enabled('meta_messages', $free));
        $this->assertSame('test', $features->stateFor($pro, 'meta_messages')['source']);
        $this->assertFalse($features->allows($pro, 'meta_messages'));

        // Une exception terminée ne compte plus
        FeatureOverride::where('store_id', $pro->id)->update(['ended_at' => now()]);
        $features->forget();
        $this->assertTrue($features->allows($pro, 'advanced_stats'));
    }

    public function test_console_offers_or_cuts_a_feature_for_one_store(): void
    {
        $store = $this->createStore(['slug' => 'kids'], plan: null);
        $admin = User::factory()->create(['phone' => '+2250701020304', 'password' => 'motdepasse', 'email' => 'equipe@jibiat.test']);
        $admin->forceFill(['is_super_admin' => true])->save();
        $console = fn (string $method, string $path, array $data = []) => $this->apiOn(self::CONSOLE, $method, 'console/'.$path, $data);
        $this->signInConsole('07 01 02 03 04');
        $row = fn ($response, string $key) => collect($response->json('data'))->firstWhere('key', $key);

        // Fiche boutique : chaque fonction, ouverte ou non, et pourquoi
        $list = $console('GET', "stores/{$store->id}/features")->assertOk();
        $this->assertSame(['on' => false, 'source' => 'plan'], array_intersect_key($row($list, 'advanced_stats'), ['on' => 1, 'source' => 1]));
        $this->assertSame('plan', $row($list, 'live')['source']);
        $this->assertSame('base', $row($list, 'whatsapp_campaigns')['source']);

        // Offrir : motif obligatoire, date de fin au choix, noté dans le journal de la boutique
        $console('PUT', "stores/{$store->id}/features/advanced_stats", ['state' => 'on'])->assertStatus(422);
        $console('PUT', "stores/{$store->id}/features/advanced_stats", ['state' => 'on', 'reason' => 'Essai', 'until' => now()->subDay()->toDateString()])->assertStatus(422);
        $until = now()->addDays(2)->toDateString();
        $offered = $console('PUT', "stores/{$store->id}/features/advanced_stats", ['state' => 'on', 'reason' => 'Essai avant achat', 'until' => $until])->assertOk();
        $this->assertSame(['on' => true, 'source' => 'offered', 'until' => $until, 'reason' => 'Essai avant achat'], array_intersect_key($row($offered, 'advanced_stats'), ['on' => 1, 'source' => 1, 'until' => 1, 'reason' => 1]));
        $action = AdminAction::where('action', 'feature_offered')->sole();
        $this->assertSame($store->id, $action->store_id);
        $this->assertSame('Statistiques avancées', $action->data['label']);
        $console('PUT', "stores/{$store->id}/features/inconnue", ['state' => 'on', 'reason' => 'Essai'])->assertNotFound();
        // Un réglage de toute la plateforme ne s'offre pas boutique par boutique
        $console('PUT', "stores/{$store->id}/features/signup", ['state' => 'off', 'reason' => 'Essai'])->assertNotFound();
        $this->assertNull($row($list, 'signup'));

        // Catalogue : offres qui comprennent la fonction, boutiques à qui elle est offerte ou coupée
        $console('PUT', "stores/{$store->id}/features/live", ['state' => 'off', 'reason' => 'Abus signalé'])->assertOk();
        $catalogue = collect($console('GET', 'features')->json('data.features'))->keyBy('key');
        $this->assertSame(['tier' => 'plan', 'offered' => 1, 'cut' => 0], array_intersect_key($catalogue['advanced_stats'], ['tier' => 1, 'offered' => 1, 'cut' => 1]));
        $this->assertContains('Pro', $catalogue['advanced_stats']['plans']);
        $this->assertSame(['tier' => 'base', 'plans' => null, 'offered' => 0, 'cut' => 1], array_intersect_key($catalogue['live'], ['tier' => 1, 'plans' => 1, 'offered' => 1, 'cut' => 1]));

        // Le marchand voit ce qui lui est offert, et la fonction coupée disparaît
        $this->logout();
        $this->actingAs($store->owner);
        $this->storeApi($store, 'GET', 'billing')->assertOk()->assertJsonPath('data.offered', [['label' => 'Statistiques avancées', 'until' => $until]]);
        $this->storeApi($store, 'GET', 'auth/me')->assertJsonPath('data.features.live', false)->assertJsonPath('data.features.advanced_stats', true);

        // Trois jours avant la fin : l'équipe est prévenue une seule fois ; à la date, la boutique revient à son offre
        Notification::fake();
        $this->artisan('features:expire')->assertSuccessful();
        $this->artisan('features:expire')->assertSuccessful();
        Notification::assertSentToTimes($admin, FeatureOfferEnding::class, 1);
        $this->assertTrue(app(Features::class)->allows($store, 'advanced_stats'));
        $this->travelTo(now()->addDays(3));
        $this->artisan('features:expire')->assertSuccessful();
        $this->assertFalse(app(Features::class)->allows($store, 'advanced_stats'));
        $this->assertNotNull(FeatureOverride::where('feature', 'advanced_stats')->sole()->ended_at);

        // Revenir à la règle générale : la fonction coupée revient
        $this->logout();
        $this->signInConsole('07 01 02 03 04');
        $back = $console('PUT', "stores/{$store->id}/features/live", ['state' => null])->assertOk();
        $this->assertSame('plan', $row($back, 'live')['source']);
        $this->assertSame(1, AdminAction::where('action', 'feature_reset')->count());
    }

    public function test_scattered_switches_join_the_catalogue_without_changing_anything(): void
    {
        $qr = $this->createStore(['slug' => 'awa']);
        $tester = $this->createStore(['slug' => 'kids']);
        $other = $this->createStore(['slug' => 'mode']);
        FeatureOverride::query()->delete();
        DB::table('stores')->where('id', $qr->id)->update(['whatsapp_qr_enabled' => true]);
        PlatformSetting::put('features.test_stores', json_encode([$tester->id, 999999]));
        PlatformSetting::put('feature.meta_messages', 'test');
        PlatformSetting::put('feature.social_meta', 'hidden');
        $migration = require database_path('migrations/2027_03_03_000001_scattered_switches_join_the_feature_catalogue.php');
        $migration->up();
        $migration->up();
        $features = new Features;

        // WhatsApp par QR code : sur autorisation, repris pour les boutiques déjà autorisées
        $this->assertSame('offered', $features->stateFor($qr, 'whatsapp_qr')['source']);
        $this->assertSame(['on' => false, 'source' => 'grant'], array_slice($features->stateFor($other, 'whatsapp_qr'), 0, 2));
        $this->assertTrue($features->enabled('whatsapp_qr', $other));

        // Boutiques de test : chaque fonction en test offerte à chacune, et à elles seules
        $this->assertTrue($features->enabled('meta_messages', $tester));
        $this->assertFalse($features->enabled('meta_messages', $other));
        $this->assertFalse($features->enabled('social_meta', $tester));
        $this->assertSame(2, FeatureOverride::count());
        $this->assertNull(PlatformSetting::find('features.test_stores'));

        // Retour arrière : case et liste retrouvées
        $migration->down();
        $this->assertTrue((bool) DB::table('stores')->where('id', $qr->id)->value('whatsapp_qr_enabled'));
        $this->assertSame([$tester->id], json_decode(PlatformSetting::find('features.test_stores')->value, true));
        $this->assertSame(0, FeatureOverride::count());
    }

    public function test_an_offer_can_leave_out_a_feature_open_to_all(): void
    {
        $free = $this->createStore(['slug' => 'kids'], plan: null);
        $pro = $this->createStore(['slug' => 'awa']);
        $admin = User::factory()->create(['phone' => '+2250701020304', 'password' => 'motdepasse']);
        $admin->forceFill(['is_super_admin' => true])->save();
        $console = fn (string $method, string $path, array $data = []) => $this->apiOn(self::CONSOLE, $method, 'console/'.$path, $data);
        $this->signInConsole('07 01 02 03 04');

        // Offres : le catalogue des fonctions ouvertes à toutes ; seules ces fonctions se retirent d'une offre
        $plans = $console('GET', 'plans')->assertOk();
        $keys = collect($plans->json('catalogue'))->pluck('key');
        $this->assertTrue($keys->contains('loyalty'));
        $this->assertFalse($keys->contains('advanced_stats') || $keys->contains('whatsapp_qr') || $keys->contains('signup'));
        $plan = Plan::where('code', 'free')->firstOrFail();
        $console('PUT', "plans/{$plan->id}", ['features_off' => ['loyalty', 'advanced_stats', 'signup', 'inconnue']])->assertOk()->assertJsonPath('data.features_off', ['loyalty']);
        $catalogue = collect($console('GET', 'features')->json('data.features'))->keyBy('key');
        $this->assertSame([$plan->name], $catalogue['loyalty']['removed_from']);
        $this->assertSame([], $catalogue['reviews']['removed_from']);

        // La boutique de cette offre ne l'a plus, les autres offres la gardent
        $features = new Features;
        $this->assertSame(['on' => false, 'source' => 'plan'], array_slice($features->stateFor($free, 'loyalty'), 0, 2));
        $this->assertFalse($features->enabled('loyalty', $free));
        $this->assertTrue($features->enabled('loyalty', $pro));
        $this->assertTrue($features->enabled('reviews', $free));
        $this->logout();
        $this->actingAs($free->owner);
        $this->storeApi($free, 'GET', 'auth/me')->assertJsonPath('data.features.loyalty', false);
        $this->storeApi($free, 'GET', 'loyalty')->assertForbidden()->assertJsonPath('code', 'feature_off')
            ->assertJsonPath('message', 'Cette fonction n\'est pas comprise dans votre offre. Changez d\'offre dans Réglages › Abonnement.');

        // Offerte à la boutique : elle l'a malgré son offre
        $features->decide($free, 'loyalty', 'on', 'Geste commercial');
        $this->assertSame('offered', $features->stateFor($free, 'loyalty')['source']);
        $this->assertTrue($features->enabled('loyalty', $free));
    }

    public function test_one_decision_for_several_stores_and_the_list_filters_by_feature(): void
    {
        $awa = $this->createStore(['slug' => 'awa']);
        $kids = $this->createStore(['slug' => 'kids']);
        $mode = $this->createStore(['slug' => 'mode'], plan: null);
        $admin = User::factory()->create(['phone' => '+2250701020304', 'password' => 'motdepasse']);
        $admin->forceFill(['is_super_admin' => true])->save();
        $console = fn (string $method, string $path, array $data = []) => $this->apiOn(self::CONSOLE, $method, 'console/'.$path, $data);
        $this->signInConsole('07 01 02 03 04');
        $features = app(Features::class);

        // Même décision pour les boutiques cochées : motif obligatoire, une ligne au journal de chaque boutique
        $console('POST', 'features/meta_messages/stores', ['store_ids' => [$awa->id, $kids->id], 'state' => 'on'])->assertStatus(422);
        $console('POST', 'features/signup/stores', ['store_ids' => [$awa->id], 'state' => 'on', 'reason' => 'Essai'])->assertNotFound();
        $until = now()->addDays(30)->toDateString();
        $console('POST', 'features/meta_messages/stores', ['store_ids' => [$awa->id, $kids->id, 999999], 'state' => 'on', 'reason' => 'Bêta Messenger', 'until' => $until])
            ->assertOk()->assertJsonPath('data.done', 2);
        $features->forget();
        $this->assertSame(['on' => true, 'source' => 'offered', 'until' => $until, 'reason' => 'Bêta Messenger'], $features->stateFor($kids, 'meta_messages') ?: null);
        $this->assertSame([$awa->id, $kids->id], AdminAction::where('action', 'feature_offered')->orderBy('store_id')->pluck('store_id')->all());

        // Liste des boutiques : celles à qui la fonction est offerte, celles pour qui elle est coupée
        $console('POST', 'features/live/stores', ['store_ids' => [$mode->id], 'state' => 'off', 'reason' => 'Abus'])->assertOk();
        $slugs = fn (array $query) => collect($console('GET', 'stores?'.http_build_query($query))->assertOk()->json('data'))->pluck('slug')->sort()->values()->all();
        $this->assertSame(['awa', 'kids'], $slugs(['feature' => 'meta_messages']));
        $this->assertSame([], $slugs(['feature' => 'meta_messages', 'access' => 'cut']));
        $this->assertSame(['mode'], $slugs(['feature' => 'live', 'access' => 'cut']));
        $this->assertSame(['awa', 'kids', 'mode'], $slugs([]));
        $console('GET', 'stores?feature=inconnue')->assertStatus(422);

        // Catalogue : adoption par abonnement des fonctions d'offre
        $catalogue = collect($console('GET', 'features')->json('data.features'))->keyBy('key');
        $this->assertSame(2, $catalogue['advanced_stats']['plan_stores']);
        $this->assertNull($catalogue['live']['plan_stores']);
        $this->assertFalse($catalogue['signup']['per_store']);

        // Retour à la règle générale pour toutes
        $console('POST', 'features/meta_messages/stores', ['store_ids' => [$awa->id, $kids->id], 'state' => null])->assertOk()->assertJsonPath('data.done', 2);
        $this->assertSame([], $slugs(['feature' => 'meta_messages']));
    }
}
