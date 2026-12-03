<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Commandes de sachets personnalisés (logo et nom de l'entreprise) : maquette figée au bon à tirer, quantités par
     * format, acompte puis solde payés par Wave (annoncés par l'e-commerçant, confirmés dans la console), suivi de la
     * production jusqu'à la livraison.
     */
    public function up(): void
    {
        Schema::create('bag_orders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('store_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('number', 20)->nullable()->unique();
            $table->string('status', 20)->default('awaiting_deposit');
            $table->json('design');
            $table->json('lines');
            $table->unsignedInteger('quantity');
            $table->unsignedBigInteger('total');
            $table->unsignedBigInteger('deposit');
            $table->string('deposit_status', 10)->default('unpaid');
            $table->string('balance_status', 10)->default('unpaid');
            $table->string('payer_phone', 20)->nullable();
            $table->timestamp('approved_at');
            $table->timestamp('deposit_claimed_at')->nullable();
            $table->timestamp('deposit_paid_at')->nullable();
            $table->timestamp('balance_claimed_at')->nullable();
            $table->timestamp('balance_paid_at')->nullable();
            $table->timestamp('shipped_at')->nullable();
            $table->timestamp('delivered_at')->nullable();
            $table->timestamps();
            $table->index(['store_id', 'id']);
            $table->index('status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bag_orders');
    }
};
