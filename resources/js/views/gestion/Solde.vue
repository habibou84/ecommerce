<script setup>
import { computed, onMounted, ref } from 'vue'
import { RouterLink, useRoute, useRouter } from 'vue-router'
import http, { errorMessage } from '../../lib/http'
import { money } from '../../lib/format'
import { credits, loadCredits, number } from '../../lib/credits'
import { useAuthStore } from '../../stores/auth'
import CountedList from '../../components/credits/CountedList.vue'
import RechargePicker from '../../components/credits/RechargePicker.vue'

/**
 * Commandes Pro et actions IA : acheter un pack, ce qui a été utilisé sur la période, ce qui est compté, paiements. Retour de PayDunya : ?paiement=numéro, vérifié chez le prestataire.
 */
const auth = useAuthStore()
const route = useRoute()
const router = useRouter()
const notice = ref(null)

onMounted(async () => {
  const invoice = route.query.paiement
  if (invoice) {
    try {
      const { data } = await http.post(`/credits/${invoice}/confirm`)
      credits.data = data.data
      notice.value = data.data.status === 'paid' ? { ok: true, text: 'Paiement reçu : votre pack est ajouté. Merci !' } : { ok: false, text: 'Paiement pas encore confirmé. Réessayez dans quelques minutes.' }
    } catch (e) {
      notice.value = { ok: false, text: errorMessage(e) }
    }
    router.replace({ query: { ...route.query, paiement: undefined } })
  } else {
    await loadCredits()
  }
})

const date = (iso) => (iso ? new Date(iso).toLocaleDateString('fr-FR', { day: 'numeric', month: 'short' }) : '')
const STATUS = { paid: 'payé', offered: 'offert', pending: 'en attente' }
// Commandes Pro de la période par façon de vendre, et actions IA
const CHANNELS = [['live', '🔴', 'Live et codes WhatsApp'], ['recap', '🧾', 'Récap WhatsApp'], ['catalog', '🛍️', 'Catalogue WhatsApp'], ['models', '🤖', 'Chatbot'], ['boost', '🚀', 'Boost']]
const usage = computed(() => [
  ...CHANNELS.map(([key, icon, label]) => [icon, label, credits.data.usage[key] ?? 0]),
  ['✨', 'Actions IA', credits.data.ai_used],
].filter(([, , n]) => n > 0))
// Paiement Wave en attente : rouvrir le panneau Wave dans « Recharger »
const picker = ref(null)
function resume(p) {
  picker.value?.resume(p)
  window.scrollTo({ top: 0, behavior: 'smooth' })
}
</script>

<template>
  <div class="mx-auto max-w-xl space-y-3">
    <p v-if="notice" class="rounded-xl p-3 text-sm font-bold" :class="notice.ok ? 'bg-emerald-50 text-emerald-800' : 'bg-amber-50 text-amber-900'">{{ notice.text }}</p>
    <p v-if="!credits.data" class="p-4 text-center text-sm text-slate-500">Chargement…</p>

    <template v-else>
      <!-- Dans « Mon offre Jibiat », le compteur est juste au-dessus -->
      <p v-if="credits.data.low" class="rounded-xl bg-ocre-50 p-3 text-sm font-bold text-ocre-800">⚠️ {{ credits.data.orders ? `Plus que ${credits.data.orders} commande${credits.data.orders > 1 ? 's' : ''} Pro` : 'Plus de commandes Pro' }}. À zéro, le live, les commandes WhatsApp et le chatbot s'arrêtent.</p>

      <section class="card space-y-2 p-4">
        <h3 class="font-display text-base font-extrabold">Acheter un pack</h3>
        <RechargePicker v-if="credits.data.can_buy" ref="picker" :data="credits.data" />
        <template v-else>
          <p class="text-sm text-slate-600">Les packs s'ajoutent à une formule. Choisissez d'abord la vôtre.</p>
          <RouterLink v-if="auth.can('billing.manage')" to="/gestion/mon-offre?onglet=offre" class="btn-brand w-full justify-center">Choisir une formule</RouterLink>
        </template>
      </section>

      <section class="card p-4">
        <h3 class="font-display text-base font-extrabold">Sur cette période</h3>
        <ul class="mt-1 divide-y divide-slate-100 text-sm">
          <li v-for="[icon, label, n] in usage" :key="label" class="flex items-center gap-2 py-2"><span aria-hidden="true">{{ icon }}</span><span class="min-w-0 flex-1">{{ label }}</span><b class="tabular-nums">{{ number(n) }}</b></li>
          <li v-if="!usage.length" class="py-2 text-slate-500">Rien d'utilisé pour l'instant.</li>
        </ul>
      </section>

      <section class="card p-4">
        <h3 class="font-display text-base font-extrabold">Ce qui est compté</h3>
        <CountedList class="mt-1" />
      </section>

      <section v-if="credits.data.payments.length" class="card p-4">
        <h3 class="font-display text-base font-extrabold">Packs achetés</h3>
        <ul class="mt-1 divide-y divide-slate-100 text-sm">
          <li v-for="p in credits.data.payments" :key="p.number" class="flex items-center gap-2 py-2">
            <span class="min-w-0 flex-1"><span class="block truncate">{{ p.label }}</span><span class="text-xs text-slate-500">{{ date(p.paid_at || p.created_at) }} · {{ STATUS[p.status] ?? p.status }}</span></span>
            <span v-if="p.status === 'pending' && p.manual && p.claimed_at" class="text-xs text-slate-500">Vérification en cours</span>
            <button v-else-if="p.status === 'pending' && p.manual && credits.data.can_buy" type="button" class="btn-ghost px-2 text-xs" @click="resume(p)">Payer</button>
            <b class="tabular-nums">{{ p.amount ? money(p.amount) : 'offert' }}</b>
          </li>
        </ul>
      </section>
    </template>
  </div>
</template>
