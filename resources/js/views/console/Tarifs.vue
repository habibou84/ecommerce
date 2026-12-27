<script setup>
import ExplainMore from '../../components/ExplainMore.vue'
import TrialRestart from '../../components/console/TrialRestart.vue'
import { computed, onMounted, reactive, ref } from 'vue'
import Alert from '../../components/Alert.vue'
import http, { errorMessage } from '../../lib/http'
import { money } from '../../lib/format'

// Tarifs : packs de commandes Pro (IA incluse) ajoutés, masqués ou retirés, l'un d'eux conseillé (ou aucun) ;
// commandes de l'essai, seuil d'alerte, délai de grâce ; ventes du mois.
const KEYS = ['welcome_orders', 'alert_at', 'grace_days']
const data = ref(null)
const form = reactive({ ...Object.fromEntries(KEYS.map((k) => [k, 0])), packs: [] })
const error = ref('')
const saved = ref(false)
const busy = ref(false)

const fill = () => Object.assign(form, Object.fromEntries(KEYS.map((k) => [k, data.value[k]])), { packs: data.value.packs.map((p) => ({ ...p })) })
const unit = (p) => (p.orders ? Math.round(p.price / p.orders) : 0)
const shown = computed(() => form.packs.filter((p) => p.active).length)

function addPack() {
  const biggest = form.packs.reduce((a, p) => (p.orders > (a?.orders ?? 0) ? p : a), null)
  const orders = biggest ? biggest.orders * 2 : 100
  form.packs.push({ id: null, orders, price: biggest ? unit(biggest) * orders : 2500, ai: orders, advised: false, active: true })
}
function advise(pack) {
  const on = !pack.advised
  form.packs.forEach((p) => (p.advised = false))
  pack.advised = on && pack.active
}
function toggle(pack) {
  pack.active = !pack.active
  if (!pack.active) pack.advised = false
}
function remove(pack) {
  if (pack.id && !window.confirm(`Retirer le pack de ${pack.orders} commandes ? Les paiements déjà faits restent dans l'historique. Pour le cacher sans le perdre, utilisez « Masquer ».`)) return
  form.packs.splice(form.packs.indexOf(pack), 1)
}
async function load() {
  try {
    data.value = (await http.get('/console/tarifs')).data.data
    fill()
  } catch (e) {
    error.value = errorMessage(e)
  }
}
onMounted(load)

async function save() {
  busy.value = true
  error.value = ''
  try {
    data.value = (await http.put('/console/tarifs', { ...form })).data.data
    fill()
    saved.value = true
    setTimeout(() => (saved.value = false), 2000)
  } catch (e) {
    error.value = errorMessage(e)
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <div class="max-w-2xl space-y-4">
    <Alert v-if="error">{{ error }}</Alert>
    <template v-if="data">
      <p class="explain-detail">Les recharges se paient avec le moyen choisi dans <RouterLink to="/console/paiements" class="text-blue-600 underline">Paiements</RouterLink> : {{ data.provider_label }}.</p>
      <Alert v-if="!data.provider_ready" tone="warning">{{ data.provider === 'wave_link' ? 'Le lien marchand Wave n\'est pas prêt : ajoutez le lien ou le QR code dans Paiements.' : `${data.provider_label} n'est pas prêt : ses clés ne sont pas sur le serveur.` }} Les packs ne peuvent pas encore être payés.</Alert>
      <section class="card space-y-3 p-4">
        <p class="explain-detail">Les commandes Pro comprises dans chaque formule se règlent dans <RouterLink to="/console/offres" class="text-blue-600 underline">Offres</RouterLink>. Boutique en ligne et commandes saisies à la main : jamais comptées.</p>

        <h3 class="pt-1 font-bold">Packs (IA incluse)</h3>
        <div v-for="(p, n) in form.packs" :key="p.id ?? `new-${n}`" class="space-y-2 rounded-xl border p-3" :class="[p.advised ? 'border-emerald-600 bg-emerald-50' : 'border-slate-200', p.active ? '' : 'opacity-60']">
          <div class="grid grid-cols-3 gap-2">
            <label class="text-sm font-semibold">Commandes<input v-model.number="p.orders" type="number" min="1" class="input mt-1" /></label>
            <label class="text-sm font-semibold">Prix (F)<input v-model.number="p.price" type="number" min="100" class="input mt-1" /></label>
            <label class="text-sm font-semibold">Actions IA<input v-model.number="p.ai" type="number" min="0" class="input mt-1" /></label>
          </div>
          <div class="flex flex-wrap items-center gap-2 text-sm">
            <span class="text-slate-500">{{ unit(p) }} F / commande</span>
            <span v-if="!p.active" class="rounded-full bg-slate-200 px-2 py-0.5 text-xs font-bold text-slate-600">Masqué</span>
            <span class="flex-1"></span>
            <button type="button" class="rounded-lg border px-2.5 py-1 font-bold" :class="p.advised ? 'border-emerald-700 bg-emerald-700 text-white' : 'border-slate-300'" :disabled="!p.active" @click="advise(p)">{{ p.advised ? '★ Conseillé' : '☆ Conseiller' }}</button>
            <button type="button" class="rounded-lg border border-slate-300 px-2.5 py-1 font-bold" @click="toggle(p)">{{ p.active ? 'Masquer' : 'Afficher' }}</button>
            <button type="button" class="rounded-lg border border-red-200 px-2.5 py-1 font-bold text-red-700" @click="remove(p)">Retirer</button>
          </div>
        </div>
        <button type="button" class="rounded-xl border-2 border-dashed border-slate-300 px-3 py-2 text-sm font-bold" :disabled="shown >= data.max_packs" @click="addPack">+ Ajouter un pack</button>
        <p class="explain-detail">{{ shown }} sur {{ data.max_packs }} packs affichés au plus. Un seul conseillé, ou aucun.</p>
        <ExplainMore>Les packs sont rangés du plus petit au plus grand. Le pack conseillé est choisi d'avance chez la boutique. Un pack masqué n'est plus proposé.</ExplainMore>

        <h3 class="pt-1 font-bold">Autres réglages</h3>
        <div class="grid gap-3 sm:grid-cols-2">
          <label class="text-sm font-semibold">Commandes Pro de l'essai<input v-model.number="form.welcome_orders" type="number" min="0" class="input mt-1" /></label>
          <label class="text-sm font-semibold">Alerte quand il reste (commandes)<input v-model.number="form.alert_at" type="number" min="0" class="input mt-1" /></label>
          <label class="text-sm font-semibold">Délai de grâce après l'échéance (jours)<input v-model.number="form.grace_days" type="number" min="0" max="60" class="input mt-1" /></label>
        </div>
        <div>
          <p class="explain">À zéro, le live, les commandes WhatsApp et le chatbot s'arrêtent tout de suite.</p>
          <p class="explain-detail">Boutique prévenue à 80 % de sa formule, puis au seuil d'alerte, puis à zéro.</p>
          <ExplainMore>L'essai donne autant d'actions IA que de commandes, et finit à sa date ou quand ses commandes sont utilisées. Une commande annulée est rendue. Les packs s'ajoutent à une formule payée ou offerte. Offrir des commandes ou de l'IA : sur la fiche de la boutique.</ExplainMore>
        </div>
        <button type="button" class="btn-brand" :disabled="busy" @click="save">{{ saved ? '✓ Enregistré' : 'Enregistrer' }}</button>
      </section>
      <section class="card p-4">
        <h3 class="font-bold">Ce mois-ci</h3>
        <div class="mt-2 grid grid-cols-1 gap-2 text-sm sm:grid-cols-2">
          <div class="rounded-xl bg-slate-50 p-3">Packs vendus<b class="block text-lg">{{ data.month.packs.count }}</b>{{ money(data.month.packs.total) }}</div>
          <div class="rounded-xl bg-slate-50 p-3">Commandes Pro prises<b class="block text-lg">{{ data.month.orders_used }}</b>&nbsp;</div>
        </div>
      </section>
      <TrialRestart />
    </template>
  </div>
</template>
