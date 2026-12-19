<script setup>
import { computed } from 'vue'
import ColorIcon from './ColorIcon.vue'
import Icon from './Icon.vue'

/**
 * Cœur du menu WhatsApp, le même sur ordinateur (accueil WhatsApp) et sur téléphone (onglet WhatsApp de l'accueil) :
 * ce qui attend (messages non lus, récaps et paniers à confirmer, ouverts dans Messages), puis les grandes entrées du menu.
 * `data` : GET /whatsapp/sales (null pour qui ne gère pas WhatsApp : seulement les conversations).
 */
const props = defineProps({
  data: { type: Object, default: null },
  unread: { type: Number, default: 0 },
  canManage: { type: Boolean, default: true },
  canMessages: { type: Boolean, default: true },
})

const pl = (n, one, many) => `${n} ${n > 1 ? many : one}`
const unreadCount = computed(() => props.data?.todo?.unread ?? props.unread)
const todo = computed(() => {
  const t = props.data?.todo ?? {}
  return [
    props.canManage && t.rates && { key: 'rates', icon: 'truck', text: 'Frais de livraison à vérifier', action: 'Vérifier', to: '/gestion/livraisons/tarifs' },
    props.canMessages && unreadCount.value > 0 && { key: 'unread', icon: 'whatsapp', text: pl(unreadCount.value, 'message non lu', 'messages non lus'), action: 'Ouvrir', to: '/gestion/messages' },
    t.recaps > 0 && { key: 'recaps', icon: 'clock', text: pl(t.recaps, 'récap à confirmer', 'récaps à confirmer'), action: 'Voir', to: props.canMessages ? '/gestion/messages?filtre=a-confirmer' : '/gestion/confirmation' },
    t.carts > 0 && { key: 'carts', icon: 'orders', text: pl(t.carts, 'panier du catalogue à confirmer', 'paniers du catalogue à confirmer'), action: 'Confirmer', to: props.canMessages ? '/gestion/messages?filtre=a-confirmer' : '/gestion/confirmation' },
  ].filter(Boolean)
})
const tiles = computed(() => [
  props.canMessages && { to: '/gestion/messages', icon: 'telephone', label: 'Conversations', hint: unreadCount.value ? pl(unreadCount.value, 'non lu', 'non lus') : 'Vos clients sur WhatsApp' },
  props.canManage && { to: '/gestion/whatsapp/ventes', icon: 'panier', label: 'Assistant des ventes', hint: 'Vente auto, récap, catalogue', main: true },
  props.canManage && { to: '/gestion/whatsapp/reponses', icon: 'aide', label: 'Assistant des réponses', hint: 'IA, messages de suivi' },
  props.canManage && { to: '/gestion/marketing/relances', icon: 'partage', label: 'Relances', hint: 'Nouveautés, offres' },
].filter(Boolean))
</script>

<template>
  <div class="space-y-3">
    <div v-if="todo.length" class="rounded-2xl border border-ocre-200 bg-ocre-50 px-3 py-2">
      <p class="text-xs font-black uppercase tracking-wide text-ocre-800">À faire</p>
      <RouterLink v-for="t in todo" :key="t.key" :to="t.to" class="flex items-center gap-2 border-t border-ocre-100 py-2 text-sm font-bold first-of-type:border-0">
        <Icon :name="t.icon" :size="16" class="shrink-0 text-ocre-700" /><span class="min-w-0 flex-1">{{ t.text }}</span><span class="shrink-0 text-xs font-black text-ocre-700">{{ t.action }} ▸</span>
      </RouterLink>
    </div>

    <!-- Vente automatique (le bot) : en marche, et ce qu'il a fait aujourd'hui -->
    <RouterLink v-if="canManage && data?.bot" to="/gestion/whatsapp/ventes?onglet=vente-auto" class="card flex items-center gap-3 px-3.5 py-3">
      <ColorIcon name="whatsapp" :size="36" />
      <span class="min-w-0 flex-1">
        <b class="flex items-center gap-2 text-base">Vente automatique
          <span class="rounded-full px-2 py-0.5 text-xs font-bold" :class="data.bot.enabled ? 'bg-emerald-100 text-emerald-800' : 'bg-slate-100 text-slate-600'">{{ data.bot.enabled ? 'en marche' : 'éteint' }}</span>
        </b>
        <span class="text-sm text-slate-500">{{ data.bot.enabled
          ? `Aujourd'hui : ${pl(data.bot.today.served, 'client servi', 'clients servis')} · ${pl(data.bot.today.orders, 'commande', 'commandes')} · ${data.bot.today.handoffs} pour vous`
          : 'Le bot répond, montre vos articles et prend la commande' }}</span>
      </span>
      <Icon name="chevron" :size="16" class="text-slate-400" />
    </RouterLink>

    <div class="grid grid-cols-2 gap-2.5 lg:grid-cols-4">
      <RouterLink v-for="t in tiles" :key="t.to" :to="t.to" class="flex min-h-[112px] flex-col gap-1.5 rounded-[20px] p-3.5 transition active:scale-[.98]"
                  :class="t.main ? 'bg-brand-grad text-white' : 'card hover:border-slate-400'">
        <ColorIcon :name="t.icon" :size="40" :tile="!t.main" :class="t.main ? 'rounded-xl bg-white/90 p-1' : ''" />
        <b class="font-display text-base font-extrabold leading-tight">{{ t.label }}</b>
        <span class="-mt-1 text-sm" :class="t.main ? 'text-emerald-50' : 'text-slate-500'">{{ t.hint }}</span>
      </RouterLink>
    </div>

    <RouterLink v-if="canManage" to="/gestion/textes-messages" class="card flex items-center gap-3 px-3.5 py-3">
      <ColorIcon name="cloche" :size="36" />
      <span class="min-w-0 flex-1"><b class="block text-base">Textes des messages</b><span class="text-sm text-slate-500">Confirmation, livraison, relance… avec vos mots</span></span>
      <Icon name="chevron" :size="16" class="text-slate-400" />
    </RouterLink>
  </div>
</template>
