<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Les interrupteurs dispersés rejoignent le catalogue des fonctions, sans rien changer pour les boutiques :
 * - WhatsApp par QR code autorisé sur la fiche boutique (stores.whatsapp_qr_enabled) : fonction « sur autorisation »
 *   offerte à ces boutiques ;
 * - liste unique des boutiques de test (features.test_stores) : chaque fonction aujourd'hui en test est offerte à
 *   chacune de ces boutiques, qui voient donc exactement ce qu'elles voyaient.
 * La colonne stores.whatsapp_qr_enabled n'est plus lue ; elle reste en base le temps du déploiement.
 */
return new class extends Migration
{
    private const QR_REASON = 'Autorisation reprise de la fiche boutique';

    private const TEST_REASON = 'Boutique de test';

    public function up(): void
    {
        $offer = function (int $store, string $feature, string $reason): void {
            if (! DB::table('feature_overrides')->where('store_id', $store)->where('feature', $feature)->whereNull('ended_at')->exists()) {
                DB::table('feature_overrides')->insert(['store_id' => $store, 'feature' => $feature, 'state' => 'on', 'reason' => $reason, 'created_at' => now(), 'updated_at' => now()]);
            }
        };

        foreach (DB::table('stores')->where('whatsapp_qr_enabled', true)->pluck('id') as $store) {
            $offer((int) $store, 'whatsapp_qr', self::QR_REASON);
        }

        $ids = json_decode((string) DB::table('platform_settings')->where('key', 'features.test_stores')->value('value'), true) ?: [];
        $stores = DB::table('stores')->whereIn('id', array_map('intval', $ids))->pluck('id');
        $inTest = DB::table('platform_settings')->where('key', 'like', 'feature.%')->where('value', 'test')->pluck('key');
        foreach ($inTest as $key) {
            foreach ($stores as $store) {
                $offer((int) $store, substr($key, strlen('feature.')), self::TEST_REASON);
            }
        }
        DB::table('platform_settings')->where('key', 'features.test_stores')->delete();
    }

    public function down(): void
    {
        $current = fn (string $reason) => DB::table('feature_overrides')->whereNull('ended_at')->where('state', 'on')->where('reason', $reason);

        DB::table('stores')->whereIn('id', DB::table('feature_overrides')->whereNull('ended_at')->where('state', 'on')->where('feature', 'whatsapp_qr')->select('store_id'))
            ->update(['whatsapp_qr_enabled' => true]);
        $tests = $current(self::TEST_REASON)->distinct()->pluck('store_id')->map(fn ($id) => (int) $id)->values()->all();
        if ($tests !== []) {
            DB::table('platform_settings')->updateOrInsert(['key' => 'features.test_stores'], ['value' => json_encode($tests), 'updated_at' => now()]);
        }
        $current(self::TEST_REASON)->delete();
        $current(self::QR_REASON)->delete();
    }
};
