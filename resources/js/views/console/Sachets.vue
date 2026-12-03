<script setup>
import { onMounted, ref } from 'vue'
import Alert from '../../components/Alert.vue'
import BagPreview from '../../components/BagPreview.vue'
import Field from '../../components/Field.vue'
import http, { errorMessage } from '../../lib/http'
import { formatDateTime, money } from '../../lib/format'

// Sachets personnalisés : commandes (paiements à confirmer, production, livraison) et réglages (prix, acompte)
const data = ref(null)
const error = ref('')
const notice = ref('')
const tab = ref('orders')
const filter = ref('open')
const settings = ref(null)
const NEXT = { in_production: ['shipping', 'Imprimés, en livraison'], shipping: ['delivered', 'Livrée'] }
const TONE = { awaiting_deposit: 'bg-amber-100 text-amber-900', in_production: 'bg-sky-100 text-sky-800', shipping: 'bg-violet-100 text-violet-800', delivered: 'bg-emerald-100 text-emerald-800', cancelled: 'bg-slate-100 text-slate-500' }

async function load() {
  try {
    data.value = (await http.get('/console/sachets', { params: { status: filter.value || undefined } })).data.data
    settings.value ??= JSON.parse(JSON.stringify(data.value.settings))
  } catch (e) {
    error.value = errorMessage(e)
  }
}
onMounted(load)

async function call(method, url, payload) {
  error.value = ''
  notice.value = ''
  try {
    data.value = (await http[method](url, payload)).data.data
    return true
  } catch (e) {
    error.value = errorMessage(e)
    return false
  }
}

function step(o, status) {
  if (status === 'cancelled' && !window.confirm(`Annuler la commande ${o.number} ? L'e-commerçant est prévenu.`)) return
  call('post', `/console/sachets/orders/${o.id}/status`, { status })
}
function paid(o, kind, value) {
  call('post', `/console/sachets/orders/${o.id}/paid`, { kind, paid: value })
}

function addTier(code) {
  const tiers = settings.value.prices[code]
  tiers.push({ from: tiers.length ? tiers[tiers.length - 1].from * 2 : data.value.settings.min_quantity, price: tiers.length ? tiers[tiers.length - 1].price : '' })
}
async function save() {
  const payload = { ...settings.value, prices: Object.fromEntries(Object.entries(settings.value.prices).map(([code, tiers]) => [code, tiers.map((t) => ({ from: Number(t.from), price: Number(t.price) }))])) }
  if (await call('put', '/console/sachets/settings', payload)) {
    settings.value = JSON.parse(JSON.stringify(data.value.settings))
    notice.value = 'Réglages enregistrés.'
  }
}
</script>

<template>
  <div v-if="data" class="space-y-5">
    <div>
      <h2 class="text-xl font-extrabold">Sachets personnalisés</h2>
      <p class="text-sm text-slate-600">Sachets au logo des e-commerçants : acomptes à confirmer, production chez l'imprimeur, livraison.</p>
    </div>
    <Alert v-if="error">{{ error }}</Alert>
    <Alert v-if="notice" tone="success">{{ notice }}</Alert>
    <Alert v-if="!data.wave" tone="warning">Le lien ou le QR code Wave de la plateforme n'est pas réglé (Console › Paiements) : les sachets ne peuvent pas être proposés.</Alert>

    <div class="grid gap-3 sm:grid-cols-4">
      <div class="card p-3"><p class="text-xs text-slate-500">En cours</p><p class="text-xl font-extrabold">{{ data.totals.open }}</p></div>
      <div class="card p-3"><p class="text-xs text-slate-500">Paiements à vérifier</p><p class="text-xl font-extrabold">{{ data.totals.to_check }}</p></div>
      <div class="card p-3"><p class="text-xs text-slate-500">En production</p><p class="text-xl font-extrabold">{{ data.totals.in_production }}</p></div>
      <div class="card p-3"><p class="text-xs text-slate-500">Ventes livrées</p><p class="text-xl font-extrabold">{{ money(data.totals.sales) }}</p></div>
    </div>

    <div class="flex gap-2 text-sm">
      <button type="button" class="rounded-full px-3 py-1.5 font-semibold" :class="tab === 'orders' ? 'bg-emerald-700 text-white' : 'bg-white ring-1 ring-slate-200'" @click="tab = 'orders'">Commandes</button>
      <button type="button" class="rounded-full px-3 py-1.5 font-semibold" :class="tab === 'settings' ? 'bg-emerald-700 text-white' : 'bg-white ring-1 ring-slate-200'" @click="tab = 'settings'">Réglages {{ data.open ? '' : '(fermé)' }}</button>
    </div>

    <template v-if="tab === 'orders'">
      <select v-model="filter" class="input max-w-xs" aria-label="Filtrer les commandes" @change="load">
        <option value="open">En cours</option>
        <option value="">Toutes</option>
        <option v-for="(label, key) in data.statuses" :key="key" :value="key">{{ label }}</option>
      </select>
      <p v-if="!data.orders.length" class="card px-4 py-8 text-center text-sm text-slate-500">Aucune commande.</p>
      <article v-for="o in data.orders" :key="o.id" class="card flex flex-wrap gap-4 p-4 text-sm">
        <div class="flex gap-2">
          <BagPreview :design="o.design" :format="o.lines[0]?.format ?? 'M'" :scale="3" />
          <BagPreview :design="o.design" :format="o.lines[0]?.format ?? 'M'" side="back" :scale="3" />
        </div>
        <div class="min-w-0 flex-1 space-y-2">
          <div class="flex flex-wrap items-center gap-2">
            <b>{{ o.number }}</b>
            <span class="rounded-full px-2 py-0.5 text-xs font-semibold" :class="TONE[o.status]">{{ o.status_label }}</span>
            <router-link v-if="o.store" :to="`/console/boutiques/${o.store.id}`" class="font-semibold text-emerald-700">{{ o.store.name }}</router-link>
            <span class="text-slate-500">{{ formatDateTime(o.created_at) }}</span>
            <span class="ml-auto font-extrabold">{{ money(o.total) }}</span>
          </div>
          <p><b>{{ o.design.company }}</b><span v-if="o.design.tagline"> · {{ o.design.tagline }}</span><span v-if="o.design.social"> · {{ o.design.social }}</span><span v-if="o.design.whatsapp"> · WhatsApp {{ o.design.whatsapp }}</span></p>
          <p class="text-slate-600">{{ o.lines.map((l) => `${l.quantity} × ${l.format} (${l.size}) à ${money(l.unit_price)}`).join(' · ') }}</p>
          <p class="text-slate-600">Sachet {{ o.design.bag_color }} · logo {{ o.design.logo_color }}<template v-if="o.logo_file_url"> · <a :href="o.logo_file_url" target="_blank" rel="noopener" class="font-semibold text-emerald-700">Fichier du logo</a></template></p>
          <p>
            Acompte {{ money(o.deposit) }} : <b :class="o.deposit_status === 'claimed' ? 'text-amber-800' : ''">{{ o.deposit_status_label }}</b>
            <template v-if="o.balance"> · Solde {{ money(o.balance) }} : <b :class="o.balance_status === 'claimed' ? 'text-amber-800' : ''">{{ o.balance_status_label }}</b></template>
            <template v-if="o.payer_phone"> · Wave {{ o.payer_phone }}</template>
          </p>
          <div v-if="o.status !== 'cancelled'" class="flex flex-wrap gap-2 pt-1">
            <button v-if="o.deposit_status !== 'paid'" type="button" class="btn-brand" @click="paid(o, 'deposit', true)">Acompte reçu · lancer la production</button>
            <button v-else-if="o.status === 'in_production'" type="button" class="btn-ghost" @click="paid(o, 'deposit', false)">Annuler « acompte reçu »</button>
            <button v-if="o.deposit_status === 'paid' && o.balance && o.balance_status !== 'paid'" type="button" class="btn-secondary" @click="paid(o, 'balance', true)">Solde reçu</button>
            <button v-if="NEXT[o.status]" type="button" class="btn-secondary" @click="step(o, NEXT[o.status][0])">{{ NEXT[o.status][1] }}</button>
            <a v-if="o.contact_whatsapp" :href="`https://wa.me/${o.contact_whatsapp}`" target="_blank" rel="noopener" class="btn-ghost">WhatsApp</a>
            <button v-if="o.status !== 'delivered'" type="button" class="btn-ghost text-red-600" @click="step(o, 'cancelled')">Annuler</button>
          </div>
        </div>
      </article>
    </template>

    <form v-else-if="settings" class="card space-y-4 p-4 text-sm" @submit.prevent="save">
      <label class="flex items-center gap-3"><input v-model="settings.enabled" type="checkbox" class="accent-emerald-700" /><b>Proposer les sachets personnalisés aux e-commerçants</b></label>
      <div class="grid gap-3 sm:grid-cols-2">
        <Field id="b-deposit" label="Acompte à la commande (%)"><input id="b-deposit" v-model.number="settings.deposit_rate" type="number" min="10" max="100" class="input" required /></Field>
        <Field id="b-min" label="Quantité minimale par commande" hint="Les quantités se commandent par 50."><input id="b-min" v-model.number="settings.min_quantity" type="number" min="50" step="50" class="input" required /></Field>
      </div>
      <div v-for="f in data.formats" :key="f.code" class="space-y-2 rounded-xl p-3 ring-1 ring-slate-200">
        <p class="font-bold">{{ f.code }} · {{ f.size }} <span class="font-normal text-slate-500">— {{ f.usage }}</span></p>
        <p v-if="!settings.prices[f.code].length" class="text-slate-500">Aucun prix : format non proposé.</p>
        <div v-for="(t, i) in settings.prices[f.code]" :key="i" class="flex flex-wrap items-end gap-2">
          <Field :id="`b-${f.code}-from-${i}`" label="À partir de (sachets au total)"><input :id="`b-${f.code}-from-${i}`" v-model.number="t.from" type="number" min="1" class="input w-40" required /></Field>
          <Field :id="`b-${f.code}-price-${i}`" label="Prix du sachet (F)"><input :id="`b-${f.code}-price-${i}`" v-model.number="t.price" type="number" min="1" class="input w-40" required /></Field>
          <button type="button" class="btn-ghost text-red-600" @click="settings.prices[f.code].splice(i, 1)">Retirer</button>
        </div>
        <button type="button" class="btn-secondary" @click="addTier(f.code)">Ajouter un palier</button>
      </div>
      <button class="btn-brand">Enregistrer</button>
    </form>
  </div>
  <Alert v-else-if="error">{{ error }}</Alert>
</template>
