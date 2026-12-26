<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Contenu déjà prêt d'un boost (kind « post » ou « video ») : {id, copied}. id : publication de la page ou vidéo chez
 * Meta ; copied : Meta a refusé la publication d'origine, la pub reprend sa photo et son texte.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('boosts', fn (Blueprint $table) => $table->json('content')->nullable());
    }

    public function down(): void
    {
        Schema::table('boosts', fn (Blueprint $table) => $table->dropColumn('content'));
    }
};
