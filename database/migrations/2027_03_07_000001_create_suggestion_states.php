<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Suggestions « Bon à savoir » : ce que chaque personne a vu, remis à plus tard, fermé pour de bon, ouvert ou écouté
 * (pour ne pas insister, et pour savoir quelles suggestions servent).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('suggestion_states', function (Blueprint $table) {
            $table->id();
            $table->foreignId('store_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('key', 40);
            $table->unsignedInteger('shown_count')->default(0);
            $table->timestamp('first_shown_at')->nullable();
            $table->timestamp('last_shown_at')->nullable();
            $table->timestamp('snoozed_until')->nullable();
            $table->timestamp('dismissed_at')->nullable();
            $table->timestamp('opened_at')->nullable();
            $table->timestamp('listened_at')->nullable();
            $table->timestamps();
            $table->unique(['store_id', 'user_id', 'key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('suggestion_states');
    }
};
