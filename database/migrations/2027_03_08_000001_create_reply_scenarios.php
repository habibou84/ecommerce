<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Bot de réponses (WhatsApp › Assistant des réponses) : les scénarios de chaque boutique. Ceux tout prêts (accueil,
 * prix d'un article, livraison…) sont créés au premier affichage ; le marchand peut en ajouter (« custom »).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('reply_scenarios', function (Blueprint $table) {
            $table->id();
            $table->foreignId('store_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 20);
            $table->string('title', 60);
            $table->boolean('enabled')->default(true);
            $table->json('keywords')->nullable();
            $table->text('body')->nullable();
            $table->boolean('with_photos')->default(true);
            $table->json('buttons')->nullable();
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->unsignedInteger('uses')->default(0);
            $table->timestamp('last_used_at')->nullable();
            $table->timestamps();
            $table->index(['store_id', 'kind']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('reply_scenarios');
    }
};
