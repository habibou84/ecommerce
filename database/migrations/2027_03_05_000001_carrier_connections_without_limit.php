<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Les entreprises de livraison ne sont plus comptées par l'offre : toute boutique, même gratuite, se connecte à
 * autant d'entreprises qu'elle veut (Jibiat Marchand est l'espace par défaut de leurs e-commerçants).
 */
return new class extends Migration
{
    private const BEFORE = ['free' => 0, 'starter' => 1];

    public function up(): void
    {
        foreach (DB::table('plans')->get(['id', 'limits']) as $plan) {
            $limits = json_decode($plan->limits ?? '[]', true) ?: [];
            $limits['carrier_connections'] = null;
            DB::table('plans')->where('id', $plan->id)->update(['limits' => json_encode($limits)]);
        }
    }

    public function down(): void
    {
        foreach (DB::table('plans')->whereIn('code', array_keys(self::BEFORE))->get(['id', 'code', 'limits']) as $plan) {
            $limits = json_decode($plan->limits ?? '[]', true) ?: [];
            $limits['carrier_connections'] = self::BEFORE[$plan->code];
            DB::table('plans')->where('id', $plan->id)->update(['limits' => json_encode($limits)]);
        }
    }
};
