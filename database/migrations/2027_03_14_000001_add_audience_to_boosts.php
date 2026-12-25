<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Public plus précis d'un boost : personnes à faire revenir (« viewed » ont vu un produit, « cart » panier sans
 * commande) depuis un nombre de jours, acheteurs récents exclus, centres d'intérêt de Meta.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('boosts', function (Blueprint $table) {
            $table->string('audience', 20)->nullable();
            $table->unsignedSmallInteger('audience_days')->nullable();
            $table->boolean('exclude_buyers')->default(false);
            $table->json('interests')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('boosts', fn (Blueprint $table) => $table->dropColumn(['audience', 'audience_days', 'exclude_buyers', 'interests']));
    }
};
