<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Modification de la course envoyée à l'entreprise de livraison mais pas encore appliquée (elle attend la
     * validation de l'agence) : valeurs demandées, libellés et heure de la demande, jusqu'à l'acceptation ou au refus.
     */
    public function up(): void
    {
        Schema::table('shipments', function (Blueprint $table) {
            $table->json('carrier_pending_change')->nullable()->after('carrier_reschedule');
        });
    }

    public function down(): void
    {
        Schema::table('shipments', function (Blueprint $table) {
            $table->dropColumn('carrier_pending_change');
        });
    }
};
