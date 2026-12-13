<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Notifications de Wave Business transmises par le téléphone des paiements de la plateforme (application Passerelle) :
 * chacune est gardée une seule fois, avec la facture d'abonnement qu'elle a validée.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('wave_notifications', function (Blueprint $table) {
            $table->id();
            $table->string('fingerprint', 64)->unique();
            $table->string('text', 500);
            $table->string('payer_name')->nullable();
            $table->string('payer_phone', 30)->nullable();
            $table->unsignedBigInteger('amount')->nullable();
            $table->timestamp('posted_at')->nullable();
            $table->timestamp('paid_at')->nullable();
            // matched : facture validée ; unmatched : aucune facture ; ambiguous : plusieurs ; ignored : pas un paiement reçu
            $table->string('outcome', 20);
            $table->foreignId('subscription_invoice_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('wave_notifications');
    }
};
