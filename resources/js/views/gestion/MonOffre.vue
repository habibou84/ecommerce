<script setup>
import { computed, onMounted, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import Billing from './Billing.vue'
import Solde from './Solde.vue'
import Materiel from './Materiel.vue'
import ProMeter from '../../components/credits/ProMeter.vue'
import { credits, loadCredits, openRecharge } from '../../lib/credits'
import { offerState } from '../../lib/offre'
import { useAuthStore } from '../../stores/auth'

/**
 * Mon offre Jibiat : tout ce que le marchand paie à Jibiat Marchand au même endroit. En haut, l'offre et son
 * compteur de commandes Pro ; puis trois onglets qui reprennent les écrans existants : Offre (abonnement, clé d'accès,
 * factures), Commandes et IA (compteur, packs), Matériel. Les anciennes adresses (/abonnement, /solde, /materiel)
 * mènent ici, sur le bon onglet, avec leurs paramètres (retour de paiement, clé d'accès).
 */
const auth = useAuthStore()
const route = useRoute()
const router = useRouter()

const TABS = computed(() => [
  ...(auth.can('billing.manage') ? [{ key: 'offre', label: 'Offre' }] : []),
  { key: 'solde', label: 'Commandes et IA' },
  ...(auth.can('billing.manage') && auth.profile?.materiel ? [{ key: 'materiel', label: 'Matériel' }] : []),
])
const valid = (key) => TABS.value.some((t) => t.key === key)
const tab = ref(valid(route.query.onglet) ? route.query.onglet : TABS.value[0].key)
// Un lien vers un autre onglet alors que la page est ouverte (compteur, carte de Plus)
watch(() => route.query.onglet, (key) => {
  if (valid(key)) tab.value = key
})
function pick(key) {
  tab.value = key
  router.replace({ query: { ...route.query, onglet: key } })
}

const state = computed(() => offerState(auth.store))
onMounted(() => credits.data || loadCredits())

function changePlan() {
  pick('offre')
  // Les offres sont plus bas, dans l'onglet
  setTimeout(() => document.getElementById('choisir-offre')?.scrollIntoView({ behavior: 'smooth', block: 'start' }), 50)
}
</script>

<template>
  <div class="mx-auto max-w-3xl space-y-4">
    <!-- L'offre et son compteur, en un coup d'œil -->
    <section class="space-y-3 rounded-[22px] bg-brand-grad p-4 text-white">
      <div>
        <p class="text-xs font-semibold opacity-90">Mon offre</p>
        <p class="font-display text-2xl font-extrabold leading-tight">{{ state.plan }}</p>
        <p class="text-xs opacity-90">{{ state.detail }}</p>
      </div>
      <ProMeter v-if="state.orders !== null" :data="credits.data" light class="border-t border-white/30 pt-3" />
      <p v-else-if="credits.data" class="border-t border-white/30 pt-3 text-sm">Saisie à la main et boutique en ligne. Le live, le chatbot, WhatsApp automatique et l'IA s'ouvrent avec une formule.</p>
      <p v-if="state.soldeLevel === 'red'" class="rounded-xl bg-white p-2.5 text-sm font-bold text-red-700">Commandes Pro terminées : le live, les commandes WhatsApp et le chatbot sont arrêtés.</p>
      <div v-if="auth.can('billing.manage')" class="grid grid-cols-2 gap-2">
        <button type="button" class="rounded-xl bg-white py-2.5 text-sm font-extrabold text-emerald-800" :class="credits.data?.can_buy ? '' : 'col-span-2'" @click="changePlan">{{ credits.data?.can_buy ? 'Changer d\'offre' : 'Choisir une formule' }}</button>
        <button v-if="credits.data?.can_buy" type="button" class="rounded-xl bg-white/20 py-2.5 text-sm font-extrabold text-white" @click="openRecharge()">Acheter un pack</button>
      </div>
    </section>

    <!-- Comment ça marche -->
    <details class="card px-4">
      <summary class="flex cursor-pointer items-center justify-between py-3 text-sm font-extrabold">Comment ça marche ?<span class="text-slate-400" aria-hidden="true">›</span></summary>
      <ul class="space-y-2 pb-4 text-sm text-slate-700">
        <li><b class="text-emerald-800">Jamais comptées :</b> les commandes saisies à la main et celles de la boutique en ligne.</li>
        <li><b class="text-sky-800">Votre formule</b> comprend des commandes Pro (live, WhatsApp, chatbot, boost) et autant d'actions IA, pour chaque période de 30 jours.</li>
        <li><b class="text-ocre-800">À zéro</b>, le live, les commandes WhatsApp et le chatbot s'arrêtent. Un pack ou une formule supérieure les relance tout de suite. Vous êtes prévenu avant.</li>
        <li>Une commande annulée est rendue.</li>
        <li v-if="auth.profile?.materiel"><b class="text-violet-800">Le matériel</b> s'achète une fois : étiquettes, imprimantes, équipement de live.</li>
      </ul>
    </details>

    <div v-if="TABS.length > 1" class="flex gap-2" role="tablist" aria-label="Mon offre Jibiat">
      <button v-for="t in TABS" :key="t.key" type="button" role="tab" :aria-selected="tab === t.key"
              class="flex-1 rounded-full py-2 text-sm font-extrabold transition sm:flex-none sm:px-5"
              :class="tab === t.key ? 'bg-slate-900 text-white' : 'bg-white text-slate-600 shadow-soft'" @click="pick(t.key)">
        {{ t.label }}
        <span v-if="t.key === 'solde' && state.soldeLevel" class="ml-1 inline-block h-2 w-2 rounded-full align-middle" :class="state.soldeLevel === 'red' ? 'bg-red-600' : 'bg-ocre-600'" aria-hidden="true" />
      </button>
    </div>

    <Billing v-if="tab === 'offre'" embedded />
    <Solde v-else-if="tab === 'solde'" />
    <Materiel v-else-if="tab === 'materiel'" />
  </div>
</template>
