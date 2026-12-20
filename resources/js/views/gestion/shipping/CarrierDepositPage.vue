<script setup>
import { computed, onMounted, reactive, ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import Alert from '../../../components/Alert.vue'
import Icon from '../../../components/Icon.vue'
import ProductPicker from '../../../components/ProductPicker.vue'
import http, { errorMessage } from '../../../lib/http'
import { usePageTitle } from '../../../lib/pageTitle'
import { isoDay, plural } from '../../../lib/carrierStock'

/**
 * Annoncer un dépôt à une entreprise de Jibiat (ou modifier un dépôt encore attendu, ?modifier=id), en page entière :
 * quantités proposées d'après les ventes, + et − pour ajuster, le jour, un mot facultatif. Un article jamais déposé
 * est ajouté chez l'entreprise tout seul.
 */
const route = useRoute()
const router = useRouter()
const carrierId = computed(() => Number(route.params.carrier))
const editing = computed(() => (route.query.modifier ? Number(route.query.modifier) : null))

const carrier = ref(null)
const data = ref(null)
const error = ref('')
const saving = ref(false)
const picking = ref(false)
const rows = ref([])
const form = reactive({ day: 'tomorrow', date: '', note: '' })
usePageTitle(() => (editing.value ? 'Modifier le dépôt' : 'Annoncer un dépôt'))

const stockPage = computed(() => `/gestion/livraisons/entreprises/${carrierId.value}/stock`)

onMounted(async () => {
  try {
    const [list, arrivals] = await Promise.all([http.get('/carriers'), http.get(`/carriers/${carrierId.value}/arrivals`)])
    carrier.value = list.data.data.find((c) => c.id === carrierId.value) ?? { id: carrierId.value, name: 'l\'entreprise' }
    data.value = arrivals.data
    const suggestions = data.value.suggestions
    const sub = (s) => [s.declared ? `${s.available} chez eux` : 'Jamais déposé', s.sold ? `${s.sold} vendu${s.sold > 1 ? 's' : ''} en 14 j` : null].filter(Boolean).join(' · ')
    const row = (s, quantity) => ({ variant_id: s.variant_id, label: s.label, image: s.image, sub: sub(s), quantity })

    const arrival = editing.value ? data.value.data.find((a) => a.id === editing.value && a.status === 'announced') : null
    if (editing.value && !arrival) {
      error.value = 'Ce dépôt n\'est plus modifiable (déjà reçu ou annulé).'
      return
    }
    if (arrival) {
      rows.value = arrival.lines.filter((l) => l.variant_id).map((l) => {
        const s = suggestions.find((x) => x.variant_id === l.variant_id)
        return s ? row(s, l.announced) : { variant_id: l.variant_id, label: l.name, image: null, sub: '', quantity: l.announced }
      })
      form.note = arrival.note ?? ''
      form.day = arrival.expected_date === isoDay(0) ? 'today' : arrival.expected_date === isoDay(1) ? 'tomorrow' : 'other'
      form.date = arrival.expected_date
    } else {
      const wanted = Number(route.query.article) || null
      rows.value = suggestions.filter((s) => s.proposed > 0 || s.waiting > 0 || s.variant_id === wanted)
        .map((s) => row(s, s.variant_id === wanted ? Math.max(1, s.proposed) : s.proposed))
    }
  } catch (e) {
    error.value = errorMessage(e)
  }
})

function add(line) {
  picking.value = false
  if (rows.value.some((r) => r.variant_id === line.variant_id)) return
  const s = data.value.suggestions.find((x) => x.variant_id === line.variant_id)
  rows.value.push({
    variant_id: line.variant_id,
    label: [line.title, line.variant_title].filter(Boolean).join(' · '),
    image: line.thumb,
    sub: s ? (s.declared ? `${s.available} chez eux` : 'Jamais déposé') : 'Ajouté',
    quantity: 1,
  })
}
const step = (r, delta) => { r.quantity = Math.max(0, (Number(r.quantity) || 0) + delta) }
const total = computed(() => rows.value.reduce((sum, r) => sum + (Number(r.quantity) || 0), 0))
const expectedDate = computed(() => (form.day === 'today' ? isoDay(0) : form.day === 'tomorrow' ? isoDay(1) : form.date))
const DAYS = [['today', 'Aujourd\'hui'], ['tomorrow', 'Demain'], ['other', 'Autre jour']]

async function send() {
  saving.value = true
  error.value = ''
  const body = {
    expected_date: expectedDate.value,
    note: form.note.trim() || null,
    lines: rows.value.filter((r) => Number(r.quantity) > 0).map((r) => ({ variant_id: r.variant_id, quantity: Number(r.quantity) })),
  }
  try {
    if (editing.value) await http.patch(`/carriers/${carrierId.value}/arrivals/${editing.value}`, body)
    else await http.post(`/carriers/${carrierId.value}/arrivals`, body)
    router.replace({ path: stockPage.value, query: { onglet: 'depots' } })
  } catch (e) {
    error.value = errorMessage(e)
  } finally {
    saving.value = false
  }
}
</script>

<template>
  <div class="mx-auto max-w-xl space-y-4">
    <div class="back-row"><RouterLink :to="stockPage" class="back-link text-sm text-slate-500 hover:text-slate-900">← Stock chez {{ carrier?.name ?? 'l\'entreprise' }}</RouterLink></div>
    <Alert v-if="error">{{ error }}</Alert>
    <p v-if="!data && !error" class="py-10 text-center text-sm text-slate-500">Préparation du dépôt…</p>

    <form v-if="data && !(editing && error)" class="space-y-4" @submit.prevent="send">
      <p v-if="data.waiting_orders.length && !editing" class="rounded-xl bg-emerald-50 px-3.5 py-3 text-sm text-emerald-900">
        ⏳ <b>{{ plural(data.waiting_orders.length, 'commande attend', 'commandes attendent') }}.</b> {{ data.waiting_orders.length > 1 ? 'Elles partiront' : 'Elle partira' }} dès la réception.
      </p>

      <section class="card px-4 pb-1 pt-3">
        <h2 class="font-bold">Ce que vous apportez</h2>
        <p v-if="!rows.length" class="py-3 text-sm text-slate-600">Ajoutez les articles que vous déposez.</p>
        <div v-for="r in rows" :key="r.variant_id" class="flex items-center gap-3 border-t border-slate-100 py-3 first-of-type:mt-2">
          <img v-if="r.image" :src="r.image" alt="" class="h-11 w-11 shrink-0 rounded-xl object-cover">
          <span v-else class="grid h-11 w-11 shrink-0 place-items-center rounded-xl bg-slate-100 text-slate-400"><Icon name="image" :size="18" /></span>
          <span class="min-w-0 flex-1"><b class="block truncate text-sm">{{ r.label }}</b><span class="line-clamp-2 text-xs text-slate-500">{{ r.sub }}</span></span>
          <span class="flex shrink-0 items-center gap-1">
            <button type="button" class="grid h-9 w-9 place-items-center rounded-xl bg-slate-100 text-xl font-bold disabled:opacity-40" :disabled="!r.quantity" :aria-label="`Un de moins : ${r.label}`" @click="step(r, -1)">−</button>
            <input v-model.number="r.quantity" type="number" min="0" inputmode="numeric" class="w-12 border-0 bg-transparent p-0 text-center text-lg font-bold focus:ring-0" :aria-label="`Quantité : ${r.label}`">
            <button type="button" class="grid h-9 w-9 place-items-center rounded-xl bg-slate-100 text-xl font-bold" :aria-label="`Un de plus : ${r.label}`" @click="step(r, 1)">+</button>
          </span>
        </div>
        <div class="border-t border-slate-100 py-3">
          <ProductPicker v-if="picking" @add="add" />
          <button v-else type="button" class="font-bold text-emerald-800" @click="picking = true">+ Ajouter un article</button>
        </div>
      </section>

      <section class="card space-y-3 p-4">
        <h2 class="font-bold">Quand le déposez-vous ?</h2>
        <div class="grid grid-cols-3 gap-2 text-sm font-bold">
          <label v-for="[value, text] in DAYS" :key="value" class="cursor-pointer rounded-xl border-2 py-2.5 text-center" :class="form.day === value ? 'border-emerald-700 bg-emerald-50' : 'border-slate-200'">
            <input v-model="form.day" type="radio" :value="value" class="sr-only">{{ text }}
          </label>
        </div>
        <input v-if="form.day === 'other'" v-model="form.date" type="date" class="input" :min="isoDay(0)" required aria-label="Jour du dépôt">
        <input v-model="form.note" class="input" maxlength="500" :placeholder="`Un mot pour ${carrier.name} (facultatif)`">
      </section>

      <button class="btn-brand w-full py-3.5 text-base" :disabled="saving || !total || !expectedDate">
        {{ saving ? 'Envoi…' : editing ? 'Enregistrer le dépôt' : `Annoncer ${plural(total, 'article', 'articles')}` }}
      </button>
    </form>
  </div>
</template>
