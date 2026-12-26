<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Envoi automatique : qui livre par défaut (mes livreurs, l'entreprise qui a mon stock, le moins cher) et messages au
 * client (jour de livraison donné par l'entreprise, retard quand le stock manque).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stores', function (Blueprint $table) {
            $table->string('dispatch_default', 20)->default('own_courier');
            $table->boolean('announce_delivery_day')->default(true);
            $table->boolean('stock_delay_notice')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('stores', function (Blueprint $table) {
            $table->dropColumn(['dispatch_default', 'announce_delivery_day', 'stock_delay_notice']);
        });
    }
};
