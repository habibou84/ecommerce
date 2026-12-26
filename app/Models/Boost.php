<?php

namespace App\Models;

use App\Models\Concerns\BelongsToStore;
use Illuminate\Database\Eloquent\Model;

/**
 * Pub Facebook et Instagram créée par l'assistant Boost : un produit, plusieurs (carrousel) ou le catalogue. Les
 * commandes venues de la pub portent utm_content « b{id} ».
 */
class Boost extends Model
{
    use BelongsToStore;

    /** Jours pendant lesquels une commande est rattachée à la pub qui a ouvert la discussion WhatsApp */
    public const CHAT_DAYS = 7;

    /** Statuts où la pub peut encore dépenser (scheduled : acceptée par Meta, départ programmé pas encore atteint) */
    public const LIVE = ['review', 'scheduled', 'active', 'paused'];

    protected $fillable = [
        'store_id', 'kind', 'destination', 'product_ids', 'collection_id', 'name', 'daily_budget', 'budget_max', 'days', 'zones', 'age_min', 'age_max', 'gender',
        'message', 'status', 'ad_account_id', 'currency', 'page_id', 'campaign_id', 'adset_id', 'ad_id', 'product_set_id', 'goal', 'error', 'spend',
        'clicks', 'messages', 'impressions', 'orders', 'sales', 'billed_orders', 'credits_used', 'starts_at', 'ends_at', 'synced_at', 'created_by',
        'audience', 'audience_days', 'exclude_buyers', 'interests', 'content',
    ];

    protected function casts(): array
    {
        return [
            'product_ids' => 'array', 'zones' => 'array', 'daily_budget' => 'integer', 'budget_max' => 'integer', 'days' => 'integer', 'age_min' => 'integer',
            'age_max' => 'integer', 'spend' => 'integer', 'clicks' => 'integer', 'messages' => 'integer', 'impressions' => 'integer', 'orders' => 'integer',
            'sales' => 'integer', 'billed_orders' => 'integer', 'credits_used' => 'integer', 'starts_at' => 'datetime', 'ends_at' => 'datetime', 'synced_at' => 'datetime',
            'audience_days' => 'integer', 'exclude_buyers' => 'boolean', 'interests' => 'array', 'content' => 'array',
        ];
    }

    /** Un boost « pas créé » ou terminé, sans dépense, commande ni crédit retiré, peut être supprimé sans rien perdre */
    public function isDeletable(): bool
    {
        return in_array($this->status, ['failed', 'ended'], true) && ! $this->spend && ! $this->orders && ! $this->credits_used;
    }

    /** Départ programmé encore à venir */
    public function startsLater(): bool
    {
        return $this->starts_at !== null && $this->starts_at->isFuture();
    }

    /** Total maximum payé à Meta, en FCFA */
    public function budgetTotal(): int
    {
        return $this->budget_max ?? $this->daily_budget * $this->days;
    }

    /** La pub ouvre une discussion WhatsApp (sinon, la boutique en ligne) */
    public function opensWhatsApp(): bool
    {
        return $this->destination === 'whatsapp';
    }

    /**
     * Provenance d'une commande prise après une discussion WhatsApp ouverte par une pub (7 jours au plus), comme si le
     * client était passé par le lien de la pub ; null s'il n'est pas venu d'une pub.
     *
     * @return array<string, string>|null
     */
    public static function originOf(int $storeId, string $phone): ?array
    {
        $boost = Conversation::forStore($storeId)->where('channel', 'whatsapp')->where('contact', $phone)
            ->where('boost_at', '>=', now()->subDays(self::CHAT_DAYS))->with('boost')->first()?->boost;

        return $boost === null ? null : ['utm_source' => 'facebook', 'utm_medium' => 'boost', 'utm_content' => $boost->tag(),
            'utm_campaign' => 'boost-'.($boost->kind !== 'products' ? $boost->product_ids[0] ?? 'whatsapp' : 'whatsapp')];
    }

    /** Marque des liens de la pub, reprise dans la commande */
    public function tag(): string
    {
        return 'b'.$this->id;
    }
}
