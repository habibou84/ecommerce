<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Point de départ des colis : chaque adresse de ramassage est rattachée à un quartier de la liste commune (les prix
 * des entreprises de livraison en dépendent). Et demandes de tarifs faites aux entreprises qui n'en ont pas défini.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stock_locations', function (Blueprint $table) {
            $table->foreignId('place_id')->nullable()->constrained('places')->nullOnDelete();
        });

        Schema::create('carrier_tariff_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('store_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('slug', 100);
            $table->string('name');
            $table->string('pickup_place', 120)->nullable();
            // Tarifs vus définis : le marchand est prévenu, la demande est close
            $table->timestamp('defined_at')->nullable();
            $table->timestamps();
            $table->index(['store_id', 'slug']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('carrier_tariff_requests');
        Schema::table('stock_locations', function (Blueprint $table) {
            $table->dropConstrainedForeignId('place_id');
        });
    }
};
