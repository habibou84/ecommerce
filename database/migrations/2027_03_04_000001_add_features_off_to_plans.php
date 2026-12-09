<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Réglage par offre : les fonctions « ouvertes à toutes » du catalogue qu'une offre ne comprend pas (liste de clés).
 * Vide pour toutes les offres au départ : rien ne change pour les boutiques.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('plans', function (Blueprint $table) {
            $table->json('features_off')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('plans', function (Blueprint $table) {
            $table->dropColumn('features_off');
        });
    }
};
