<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Boost WhatsApp : où mène la pub (« shop » la boutique, « whatsapp » une discussion), discussions ouvertes comptées
 * par Meta, et dernière pub par laquelle un client est arrivé dans la conversation (pour lui rattacher sa commande).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('boosts', function (Blueprint $table) {
            $table->string('destination', 20)->default('shop')->after('kind');
            $table->unsignedInteger('messages')->default(0)->after('clicks');
        });
        Schema::table('conversations', function (Blueprint $table) {
            $table->foreignId('boost_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('boost_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('conversations', function (Blueprint $table) {
            $table->dropConstrainedForeignId('boost_id');
            $table->dropColumn('boost_at');
        });
        Schema::table('boosts', fn (Blueprint $table) => $table->dropColumn(['destination', 'messages']));
    }
};
