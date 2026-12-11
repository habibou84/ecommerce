<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Commande livrée et encaissée envoyée à Meta (API Conversions), en plus de l'achat envoyé à la commande : la visite
 * du client (cookies du pixel, navigateur) est gardée jusque-là pour que Meta relie l'événement à la publicité.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->json('conversion_context')->nullable()->after('conversion_sent_at');
            $table->timestamp('delivered_conversion_sent_at')->nullable()->after('conversion_context');
        });
    }

    public function down(): void
    {
        Schema::table('orders', fn (Blueprint $table) => $table->dropColumn(['conversion_context', 'delivered_conversion_sent_at']));
    }
};
