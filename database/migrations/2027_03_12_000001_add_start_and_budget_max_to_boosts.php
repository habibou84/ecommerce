<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Départ programmé d'un boost (null : dès l'accord de Meta) et total maximum payé à Meta quand le budget par jour a
 * été changé en cours de route (null : budget par jour × durée).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('boosts', function (Blueprint $table) {
            $table->timestamp('starts_at')->nullable()->after('credits_used');
            $table->unsignedInteger('budget_max')->nullable()->after('daily_budget'); // FCFA
        });
    }

    public function down(): void
    {
        Schema::table('boosts', fn (Blueprint $table) => $table->dropColumn(['starts_at', 'budget_max']));
    }
};
