<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Exceptions de la console par boutique : une fonction offerte ou coupée, avec motif et date de fin. Une ligne terminée
 * (ended_at) reste pour l'historique ; une seule exception en cours par boutique et par fonction.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('feature_overrides', function (Blueprint $table) {
            $table->id();
            $table->foreignId('store_id')->constrained()->cascadeOnDelete();
            $table->string('feature', 60);
            $table->string('state', 3);
            $table->string('reason', 200)->nullable();
            $table->date('until')->nullable();
            $table->foreignId('admin_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reminded_at')->nullable();
            $table->timestamp('ended_at')->nullable();
            $table->timestamps();
            $table->index(['feature', 'ended_at']);
        });
        DB::statement('create unique index feature_overrides_current on feature_overrides (store_id, feature) where ended_at is null');
    }

    public function down(): void
    {
        Schema::dropIfExists('feature_overrides');
    }
};
