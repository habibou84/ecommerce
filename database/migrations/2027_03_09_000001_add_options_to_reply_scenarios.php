<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('reply_scenarios', function (Blueprint $table) {
            // Réglages propres à un scénario : catégories cachées de « Nos modèles » (hidden_collections)
            $table->json('options')->nullable()->after('buttons');
        });
    }

    public function down(): void
    {
        Schema::table('reply_scenarios', function (Blueprint $table) {
            $table->dropColumn('options');
        });
    }
};
