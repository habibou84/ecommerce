<script setup>
import { computed, onMounted, reactive, ref } from 'vue'
import Alert from './Alert.vue'
import http, { errorMessage } from '../lib/http'

/**
 * Arrivages chez une entreprise de Jibiat (contrat 1.27) : dépôts annoncés, reçus (avec l'écart), et l'annonce d'un
 * nouveau dépôt. Les quantités sont proposées d'après les ventes ; un article inconnu de l'entreprise y est déclaré
 * tout seul à l'envoi.
 */
const props = defineProps({ carrier: { type: Object, required: true }, startAnnounce: { type: Boolean, default: false } })

const data = ref(null)
const error = ref('')
const announcing = ref(false)
const saving = ref(false)
const form = reactive({ day: 'tomorrow', date: '', note: '', quantities: {}, extra: '' })

const STATUS = { announced: ['Annoncé', 'bg-sky-100 text-sky-800'], received: ['Reçu', 'bg-emerald-100 text-emerald-800'], cancelled: ['Annulé', 'bg-slate-100 text-slate-600'] }
const isoDay = (offset) => {
  const d = new Date()
  d.setDate(d.getDate() + offset)
  return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`
}
const dayLabel = (iso) => new Date(`${iso}T00:00:00`).toLocaleDateString('fr-FR', { weekday: 'long', day: 'numeric', month: 'long' })
const expectedDate = computed(() => form.day === 'today' ? isoDay(0) : form.day === 'tomorrow' ? isoDay(1) : form.date)
const rows = computed(() => (data.value?.suggestions ?? []).filter((s) => s.proposed > 0 || s.declared || form.quantities[s.variant_id] > 0 || String(s.variant_id) === form.extra))
const others = computed(() => (data.value?.suggestions ?? []).filter((s) => !rows.value.includes(s)))
const total = computed(() => Object.values(form.quantities).reduce((sum, n) => sum + (Number(n) || 0), 0))

function badge(a) {
  if (a.status === 'received' && a.received_total < a.announced_total) return ['Reçu avec écart', 'bg-amber-100 text-amber-900']
  if (a.is_late) return ['En retard', 'bg-red-100 text-red-800']
  return STATUS[a.status] ?? [a.status, 'bg-slate-100 text-slate-600']
}

async function load() {
  error.value = ''
  try {
    data.value = (await http.get(`/carriers/${props.carrier.id}/arrivals`)).data
    form.quantities = Object.fromEntries(data.value.suggestions.map((s) => [s.variant_id, s.proposed]))
  } catch (e) {
    error.value = errorMessage(e)
  }
}
onMounted(async () => {
  await load()
  announcing.value = props.startAnnounce
})

async function announce() {
  saving.value = true
  error.value = ''
  try {
    const lines = Object.entries(form.quantities).filter(([, q]) => Number(q) > 0).map(([id, q]) => ({ variant_id: Number(id), quantity: Number(q) }))
    await http.post(`/carriers/${props.carrier.id}/arrivals`, { expected_date: expectedDate.value, note: form.note || null, lines })
    announcing.value = false
    form.note = ''
    await load()
  } catch (e) {
    error.value = errorMessage(e)
  } finally {
    saving.value = false
  }
}

async function cancel(a) {
  error.value = ''
  try {
    await http.post(`/carriers/${props.carrier.id}/arrivals/${a.id}/cancel`)
    await load()
  } catch (e) {
    error.value = errorMessage(e)
  }
}
</script>

<template>
  <section class="space-y-3">
    <div class="flex items-center gap-2">
      <h4 class="flex-1 text-sm font-semibold">Arrivages</h4>
      <button v-if="data && !announcing" class="btn-brand px-3 py-1.5" @click="announcing = true">📦 Annoncer un dépôt</button>
    </div>
    <Alert v-if="error">{{ error }}</Alert>
    <p v-if="!data && !error" class="text-sm text-slate-500">Lecture des arrivages…</p>

    <!-- Annonce d'un dépôt -->
    <form v-if="data && announcing" class="space-y-3 rounded-lg border border-slate-200 p-3" @submit.prevent="announce">
      <p v-if="data.waiting_orders.length" class="rounded-lg bg-orange-50 p-2 text-sm text-orange-900">
        <strong>{{ data.waiting_orders.length }} {{ data.waiting_orders.length > 1 ? 'commandes attendent' : 'commande attend' }} du stock</strong> :
        {{ data.waiting_orders.map((o) => o.reference).join(' · ') }}. Elles repartiront toutes seules à la réception.
      </p>
      <div>
        <p class="mb-1 text-sm font-medium">Ce que vous apportez</p>
        <p class="explain-detail mb-2">Proposé : ventes des 14 derniers jours et commandes en attente, moins ce qui reste à l'entrepôt.</p>
        <ul class="divide-y divide-slate-100 text-sm">
          <li v-for="s in rows" :key="s.variant_id" class="flex items-center gap-3 py-2">
            <span class="min-w-0 flex-1">
              <span class="block truncate font-medium">{{ s.label }}</span>
              <span class="block text-xs text-slate-500">{{ s.available }} à l'entrepôt · {{ s.sold }} vendu(s) en 14 j<template v-if="s.waiting"> · {{ s.waiting }} en attente</template><template v-if="!s.declared"> · nouveau chez {{ carrier.name }}</template></span>
            </span>
            <input v-model.number="form.quantities[s.variant_id]" type="number" min="0" class="input w-20 text-right" :aria-label="`Quantité de ${s.label}`">
          </li>
        </ul>
        <select v-if="others.length" v-model="form.extra" class="input mt-2" aria-label="Ajouter un article">
          <option value="">+ Ajouter un article</option>
          <option v-for="s in others" :key="s.variant_id" :value="String(s.variant_id)">{{ s.label }}</option>
        </select>
      </div>
      <div>
        <p class="mb-1 text-sm font-medium">Quand le déposez-vous ?</p>
        <div class="flex flex-wrap gap-2 text-sm">
          <label v-for="[value, label] in [['today', 'Aujourd\'hui'], ['tomorrow', 'Demain'], ['other', 'Autre jour']]" :key="value"
                 class="cursor-pointer rounded-lg border px-3 py-1.5" :class="form.day === value ? 'border-emerald-600 bg-emerald-50' : 'border-slate-200'">
            <input v-model="form.day" type="radio" :value="value" class="sr-only">{{ label }}
          </label>
          <input v-if="form.day === 'other'" v-model="form.date" type="date" class="input w-auto" :min="isoDay(0)" required aria-label="Jour du dépôt">
        </div>
        <p class="explain-detail mt-1">Vous déposez vous-même à l'entrepôt.</p>
      </div>
      <input v-model="form.note" class="input" maxlength="500" placeholder="Note pour l'entreprise (facultatif) : ex. je passe vers 10 h">
      <div class="flex gap-2">
        <button type="button" class="btn-ghost" @click="announcing = false">Annuler</button>
        <button class="btn-brand ml-auto" :disabled="saving || !total || !expectedDate">{{ saving ? 'Envoi…' : `Annoncer ${total} article${total > 1 ? 's' : ''} à ${carrier.name}` }}</button>
      </div>
    </form>

    <!-- Arrivages annoncés et reçus -->
    <ul v-if="data?.data.length" class="space-y-2 text-sm">
      <li v-for="a in data.data" :key="a.id" class="rounded-lg border border-slate-200 p-3">
        <div class="flex items-center gap-2">
          <span class="flex-1 font-medium first-letter:uppercase">{{ dayLabel(a.expected_date) }} <span class="font-normal text-slate-400">· {{ a.reference }}</span></span>
          <span class="rounded-full px-2 py-0.5 text-xs font-semibold" :class="badge(a)[1]">{{ badge(a)[0] }}</span>
        </div>
        <p v-if="a.status === 'received'" class="mt-1"><strong>{{ a.received_total }} compté(s)</strong> sur {{ a.announced_total }} annoncé(s)</p>
        <p v-else class="mt-1 text-slate-600">{{ a.announced_total }} article(s) · {{ a.lines.length }} ligne(s)</p>
        <p v-for="l in a.lines.filter((l) => l.received !== null && l.received !== l.announced)" :key="l.remote_product_id" class="mt-1 rounded bg-amber-50 px-2 py-1 text-amber-900">
          {{ l.name }} : {{ l.received }} sur {{ l.announced }}
        </p>
        <p v-if="a.difference_note" class="mt-1 text-slate-600">« {{ a.difference_note }} »</p>
        <button v-if="a.status === 'announced'" class="mt-1 text-xs link-ink" @click="cancel(a)">Annuler ce dépôt</button>
      </li>
    </ul>
    <p v-else-if="data && !announcing" class="explain-detail">Aucun arrivage. Annoncez votre prochain dépôt : l'entreprise le compte à la réception et votre stock se met à jour.</p>
  </section>
</template>
