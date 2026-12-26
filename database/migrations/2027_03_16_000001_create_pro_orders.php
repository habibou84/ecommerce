<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Un seul compteur : chaque formule comprend un nombre de commandes Pro (live, WhatsApp, chatbot, boost) et autant
 * d'actions IA. Une ligne par commande comptée, au moment où elle est créée ; rendue si la commande est annulée.
 *
 * Formules : Gratuit (sans outils de vente Pro), Standard (ex-Starter), Pro, Premium (ex-Business). Les noms changés
 * dans la console et les prix sont gardés. Les soldes achetés et l'illimité en cours restent utilisables.
 */
return new class extends Migration
{
    private const PLANS = [
        'free' => [0, null, null],
        'starter' => [300, 'Starter', 'Standard'],
        'pro' => [1000, null, null],
        'business' => [3000, 'Business', 'Premium'],
    ];

    /** Fonctions retirées de la formule gratuite */
    private const PRO_TOOLS = ['live', 'live_screens', 'whatsapp_codes', 'reply_bot', 'whatsapp_catalog', 'boost', 'boost_ads', 'ai'];

    public function up(): void
    {
        Schema::create('pro_orders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('store_id')->constrained()->cascadeOnDelete();
            // Boutique dont l'abonnement paie (la même, ou la boutique principale d'un abonnement commun)
            $table->foreignId('account_id')->constrained('stores')->cascadeOnDelete();
            $table->foreignId('order_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('channel', 10);
            // plan (comprise dans la formule), balance (pack acheté), unlimited (ancien illimité 30 jours)
            $table->string('source', 10);
            $table->timestamp('released_at')->nullable();
            $table->timestamps();
            $table->index(['account_id', 'source', 'created_at']);
            $table->index(['store_id', 'created_at']);
        });

        // Un solde ne passe plus sous zéro : les anciens soldes négatifs repartent de zéro
        DB::table('stores')->where('order_credits', '<', 0)->update(['order_credits' => 0]);

        foreach (self::PLANS as $code => [$orders, $old, $new]) {
            $plan = DB::table('plans')->where('code', $code)->first();
            if ($plan === null) {
                continue;
            }
            $values = ['limits' => json_encode(['pro_orders' => $orders, 'ai_actions_per_month' => $orders] + (json_decode((string) $plan->limits, true) ?: []))];
            if ($plan->name === $old) {
                $values['name'] = $new;
            }
            if ($code === 'free') {
                $values['features_off'] = json_encode(array_values(array_unique([...(json_decode((string) $plan->features_off, true) ?: []), ...self::PRO_TOOLS])));
            }
            if ($code === 'starter') {
                $values['features'] = json_encode(['whatsapp_api' => true] + (json_decode((string) $plan->features, true) ?: []));
            }
            DB::table('plans')->where('id', $plan->id)->update($values);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('pro_orders');
    }
};
