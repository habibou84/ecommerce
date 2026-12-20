<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Arrivages (contrat 1.27) : dépôts de stock annoncés à l'entrepôt d'une entreprise de Jibiat, copie locale de ce que
 * l'entreprise renvoie (réponses et webhook stock.arrival_received).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('carrier_arrivals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('store_id')->constrained()->cascadeOnDelete();
            $table->foreignId('carrier_connection_id')->constrained()->cascadeOnDelete();
            $table->foreignId('location_id')->nullable()->constrained('stock_locations')->nullOnDelete();
            $table->string('remote_id', 40);
            $table->string('reference', 40);
            $table->string('status', 20);
            $table->date('expected_date');
            $table->string('note', 500)->nullable();
            $table->json('lines');
            $table->unsignedInteger('announced_total')->default(0);
            $table->unsignedInteger('received_total')->nullable();
            $table->string('difference_note', 500)->nullable();
            $table->timestamp('received_at')->nullable();
            $table->timestamp('late_notified_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['carrier_connection_id', 'remote_id']);
            $table->index(['store_id', 'status', 'expected_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('carrier_arrivals');
    }
};
