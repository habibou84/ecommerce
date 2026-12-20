<?php

namespace App\Console\Commands;

use App\Enums\OrderSource;
use App\Enums\UserStatus;
use App\Models\Conversation;
use App\Models\ConversationMessage;
use App\Models\Place;
use App\Models\Product;
use App\Models\StockLocation;
use App\Models\Store;
use App\Models\User;
use App\Services\Accounts\StoreSignup;
use App\Services\Billing\PlanLimits;
use App\Services\Catalog\CatalogWriter;
use App\Services\Orders\OrderDesk;
use App\Support\Tenancy;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Notification;

/**
 * Boutique de la vidéo « Deux colis, ça compte aussi » (docs/VIDEO-STOCKAGE.md de Jibiat) : Aminata Mode, son
 * catalogue (mêmes références que son stock à l'entrepôt de Baobab Express), l'assistant des réponses allumé, les
 * commandes confiées d'elles-mêmes à la livraison, et une conversation WhatsApp où l'assistant répond au client et
 * prend sa commande. Préproduction seulement ; aucun message ne part (numéros fictifs +225 07 99 00 xx xx).
 */
class DemoStorage extends Command
{
    public const SLUG = 'aminata-mode';

    /** Numéro fictif de la propriétaire (plage des données de démonstration) */
    public const OWNER_PHONE = '+2250799009901';

    private const PASSWORD = 'password';

    private const CUSTOMER = ['Prisca Amon', '+2250799009911'];

    /**
     * Mêmes références et quantités que le stock déposé chez Baobab Express (demo:stockage de Jibiat) : référence,
     * nom, prix, coût, quantité
     */
    private const PRODUCTS = [
        ['AM-ROBE-WAX', 'Robe wax orange et bleu', 15000, 8000, 20],
        ['AM-ENSEMBLE', 'Ensemble pagne deux pièces', 18000, 9000, 12],
        ['AM-SAC-RAPHIA', 'Sac en raphia', 8000, 3500, 15],
        ['AM-BOUCLES', 'Boucles d\'oreilles dorées', 3500, 1200, 30],
    ];

    protected $signature = 'demo:stockage';

    protected $description = 'Crée ou remet en place la boutique de démonstration de la vidéo du stockage (préproduction)';

    public function handle(CatalogWriter $writer, StoreSignup $signup): int
    {
        if (app()->environment('production')) {
            $this->error('Interdit en production : cette commande ne sert qu\'à la préproduction ou en local.');

            return self::FAILURE;
        }
        // Rien ne part vers de vrais numéros : messages WhatsApp, notifications et tâches en file sont interceptés
        Notification::fake();
        Bus::fake();

        $owner = User::where('phone', self::OWNER_PHONE)->first() ?? tap((new User)->forceFill([
            'name' => 'Aminata Touré', 'phone' => self::OWNER_PHONE, 'password' => self::PASSWORD,
            'status' => UserStatus::Active, 'phone_verified_at' => now(),
        ]))->save();

        $store = Store::where('slug', self::SLUG)->first();
        if ($store !== null && $store->owner_id !== $owner->id) {
            $this->error('L\'adresse « '.self::SLUG.' » appartient déjà à une autre boutique : rien n\'est modifié.');

            return self::FAILURE;
        }
        $store ??= $signup->createStore($owner, 'Aminata Mode', self::SLUG);
        app(Tenancy::class)->setStore($store);

        // Assistant des réponses allumé ; commande confirmée : confiée d'elle-même à l'entreprise de livraison
        $store->forceFill([
            'auto_replies' => ['enabled' => true, 'when' => 'always', 'from' => '19:00', 'to' => '08:00', 'per_hour' => 15],
            'assignment_mode' => 'auto',
        ])->save();

        $variants = collect(self::PRODUCTS)->mapWithKeys(function (array $p) use ($store, $writer) {
            [$sku, $title, $price, $cost, $quantity] = $p;
            $product = Product::forStore($store->id)->where('title', $title)->with('variants')->first()
                ?? $writer->save($store, null, ['title' => $title, 'description' => 'Article de démonstration.',
                    'variants' => [['sku' => $sku, 'price' => $price, 'cost_price' => $cost, 'on_hand' => $quantity]]])->load('variants');

            return [$sku => $product->variants->first()];
        });

        // Point de départ dans sa commune (Marcory), une fois le stock créé : les tarifs des entreprises s'affichent sans rien demander
        $marcory = Place::whereNull('store_id')->where('name', 'Marcory')->first();
        if ($marcory !== null) {
            StockLocation::forStore($store->id)->whereNull('carrier_connection_id')->whereNull('place_id')->update(['place_id' => $marcory->id]);
        }

        $this->conversation($store, $owner, $variants['AM-ROBE-WAX']->id);

        $this->info('Boutique « Aminata Mode » prête ('.self::SLUG.').');
        $this->table(['Compte', 'Identifiant', 'Mot de passe'], [['Propriétaire Aminata Mode', self::OWNER_PHONE, self::PASSWORD]]);

        return self::SUCCESS;
    }

    /**
     * Conversation WhatsApp d'un client : questions sur le prix et la livraison, réponses de l'assistant, commande à
     * confirmer. Créée une seule fois.
     */
    private function conversation(Store $store, User $owner, int $variantId): void
    {
        [$name, $phone] = self::CUSTOMER;
        if (Conversation::forStore($store->id)->where('contact', $phone)->exists()) {
            return;
        }

        // Le quota de l'offre ne bloque pas la commande de démonstration
        app()->instance(PlanLimits::class, new class extends PlanLimits
        {
            public function ensureOrderQuota(Store $store): void {}
        });
        app()->forgetInstance(OrderDesk::class);

        $place = Place::whereNull('store_id')->where('name', 'Riviera 3')->first() ?? Place::whereNull('store_id')->where('name', 'Cocody')->first();
        $order = app(OrderDesk::class)->create($store, [
            'source' => OrderSource::Whatsapp->value,
            'customer_name' => $name,
            'customer_phone' => $phone,
            'delivery_method' => 'delivery',
            'shipping_place_id' => $place?->id,
            'shipping_address' => 'Riviera 3, près de la pharmacie',
            'shipping_fee' => 1500,
            'confirmed' => false,
            'items' => [['variant_id' => $variantId, 'quantity' => 1]],
        ], $owner);

        $conversation = Conversation::create([
            'store_id' => $store->id, 'channel' => 'whatsapp', 'contact' => $phone, 'contact_name' => $name,
            'customer_id' => $order->customer_id, 'order_id' => $order->id,
        ]);

        $start = now()->subMinutes(12);
        $messages = [
            ['in', 'text', 'Bonsoir, la robe wax orange et bleu est à combien ?'],
            ['out', 'auto', 'Bonsoir ! La robe wax orange et bleu est à 15 000 F.'],
            ['in', 'text', 'Et la livraison à Cocody Riviera 3 ?'],
            ['out', 'auto', 'La livraison à Cocody Riviera 3 est à 1 500 F. Votre colis part de notre entrepôt dès votre confirmation.'],
            ['in', 'text', 'D\'accord, je prends une robe.'],
            ['out', 'auto', 'Merci ! Votre commande est prête : 1 robe wax orange et bleu, 15 000 F + 1 500 F de livraison, à Cocody Riviera 3. Confirmez-vous ?'],
        ];
        foreach ($messages as $n => [$direction, $type, $body]) {
            ConversationMessage::create([
                'store_id' => $store->id, 'conversation_id' => $conversation->id, 'direction' => $direction, 'type' => $type,
                'body' => $body, 'status' => $direction === 'in' ? 'received' : 'sent', 'sent_at' => $start->copy()->addMinutes(2 * $n),
            ]);
        }
        $last = end($messages);
        $conversation->forceFill([
            'last_preview' => $last[2], 'last_message_at' => $start->copy()->addMinutes(10),
            'last_inbound_at' => $start->copy()->addMinutes(8), 'unread_count' => 0,
        ])->save();

        $this->line("Conversation WhatsApp de {$name} et commande {$order->reference()} à confirmer.");
    }
}
