<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Ce que la pub d'un boost cherche : les commandes (purchase) ou, quand la boutique en envoie assez à Meta, les
 * commandes livrées et encaissées (delivered).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('boosts', fn (Blueprint $table) => $table->string('goal', 12)->default('purchase')->after('product_set_id'));
    }

    public function down(): void
    {
        Schema::table('boosts', fn (Blueprint $table) => $table->dropColumn('goal'));
    }
};
