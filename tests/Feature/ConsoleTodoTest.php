<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\V1\Console\ConsoleHealthController;
use App\Models\FeatureOverride;
use App\Models\Subscription;
use App\Models\SupportConversation;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Console › À traiter : ce qui attend une action de l'équipe, du plus urgent au moins urgent, et la pastille du menu.
 */
class ConsoleTodoTest extends TestCase
{
    public function test_todo_lists_what_waits_for_the_team(): void
    {
        $admin = User::factory()->create(['phone' => '+2250701020304', 'password' => 'motdepasse']);
        $admin->forceFill(['is_super_admin' => true])->save();
        $store = $this->createStore(['slug' => 'awa', 'name' => 'Awa Mode']);
        $item = fn ($response, string $key) => collect($response->json('data'))->firstWhere('key', $key);

        // Réservé à la console
        $todo = fn () => $this->apiOn('http://admin.localhost', 'GET', 'console/todo');
        $todo()->assertUnauthorized();
        $this->signInConsole('07 01 02 03 04');

        // Planificateur à l'arrêt : urgent ; dès qu'il tourne, la ligne disparaît
        $this->assertSame('urgent', $item($todo()->assertOk(), 'scheduler')['level']);
        Cache::put(ConsoleHealthController::HEARTBEAT, now()->toIso8601String(), now()->addDay());
        $this->assertNull($item($todo(), 'scheduler'));

        // Essai qui se termine, fonction offerte qui se termine, tâche en échec : cette semaine
        Subscription::where('store_id', $store->id)->update(['status' => 'trialing', 'trial_ends_at' => now()->addDays(3)]);
        FeatureOverride::create(['store_id' => $store->id, 'feature' => 'live', 'state' => 'on', 'reason' => 'Essai', 'until' => now()->addDays(2)]);
        DB::table('failed_jobs')->insert(['uuid' => 'a0000000-0000-4000-8000-000000000001', 'connection' => 'database', 'queue' => 'default', 'payload' => '{}', 'exception' => 'Erreur', 'failed_at' => now()]);
        // Quelqu'un attend un humain sur WhatsApp : urgent, en tête
        SupportConversation::create(['contact' => '+2250700000009', 'contact_name' => 'Fatou', 'unread_count' => 2, 'help_requested_at' => now()->subMinutes(10), 'last_message_at' => now()]);

        $response = $todo()->assertOk();
        $this->assertSame('support_help', $response->json('data.0.key'));
        $this->assertSame("/console/boutiques/{$store->id}?onglet=abonnement", $item($response, 'trials')['href']);
        $this->assertStringContainsString('Awa Mode', $item($response, 'trials')['detail']);
        $this->assertSame("/console/boutiques/{$store->id}?onglet=fonctions", $item($response, 'feature_offers')['href']);
        $this->assertStringContainsString('Vente en live (Awa Mode', $item($response, 'feature_offers')['detail']);
        $this->assertSame('week', $item($response, 'failed_jobs')['level']);
        $urgent = collect($response->json('data'))->where('level', 'urgent')->sum('count');
        $week = collect($response->json('data'))->where('level', 'week')->sum('count');
        $response->assertJsonPath('meta.urgent', $urgent)->assertJsonPath('meta.week', $week)->assertJsonPath('meta.badge', $urgent + $week)
            ->assertJsonPath('meta.unread_messages', 1)->assertJsonPath('meta.pending_payments', 0);
        $this->assertGreaterThanOrEqual(3, $week);
    }
}
