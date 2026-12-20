<script setup>
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import Alert from '../../../components/Alert.vue'
import Icon from '../../../components/Icon.vue'
import http, { errorMessage } from '../../../lib/http'
import { usePageTitle } from '../../../lib/pageTitle'
import { dayLabel, plural } from '../../../lib/carrierStock'

/**
 * Stock chez une entreprise de Jibiat, en page entière : l'entrepôt où la boutique dépose, l'essentiel en haut
 * (trois chiffres, commandes en attente, « Annoncer un dépôt »), puis trois onglets : Articles, Dépôts, Historique.
 * Le chiffre de l'entreprise fait foi ; un écart se règle depuis l'article.
 */
const route = useRoute()
const router = useRouter()
const carrierId = computed(() => Number(route.params.carrier))

const carrier = ref(null)
const stock = ref(null)
const arrivals = ref(null)
const movements = ref(null)
const error = ref('')
const loading = ref(true)
usePageTitle(() => (carrier.value ? `Stock chez ${carrier.value.name}` : ''))

const TABS = [['articles', 'Articles'], ['depots', 'Dépôts'], ['historique', 'Historique']]
const tab = computed(() => (TABS.some(([key]) => key === route.query.onglet) ? route.query.onglet : 'articles'))
function openTab(key) {
  router.replace({ query: { ...route.query, onglet: key === 'articles' ? undefined : key } })
}

async function load() {
  error.value = ''
  try {
    const [list, data] = await Promise.all([http.get('/carriers'), http.get(`/carriers/${carrierId.value}/stock`)])
    carrier.value = list.data.data.find((c) => c.id === carrierId.value) ?? { id: carrierId.value, name: 'l\'entreprise' }
    stock.value = data.data.data
    if (stock.value.hub) loadArrivals()
  } catch (e) {
    error.value = errorMessage(e)
  } finally {
    loading.value = false
  }
}
async function loadArrivals() {
  try {
    arrivals.value = (await http.get(`/carriers/${carrierId.value}/arrivals`)).data
  } catch {
    arrivals.value = { data: [], waiting_orders: [] }
  }
}
async function loadMovements() {
  if (movements.value) return
  try {
    const { data } = await http.get(`/carriers/${carrierId.value}/stock/movements`)
    movements.value = data.supported ? data.data.filter((m) => m.change) : false
  } catch {
    movements.value = false
  }
}
watch(tab, (t) => { if (t === 'historique') loadMovements() }, { immediate: true })
onMounted(load)

// 8A · L'entrepôt où la boutique dépose (première visite, ou « Changer »)
const choosing = ref(false)
const hubChoice = ref('')
const saving = ref(false)
const askHub = computed(() => stock.value && (!stock.value.hub || choosing.value))
watch(askHub, (open) => { if (open) hubChoice.value = stock.value.hub?.remote_id ?? stock.value.hubs[0]?.remote_id ?? '' }, { immediate: true })
async function chooseHub() {
  saving.value = true
  error.value = ''
  try {
    await http.post(`/carriers/${carrierId.value}/hubs`, { remote_hub_id: hubChoice.value })
    choosing.value = false
    movements.value = null
    await load()
  } catch (e) {
    error.value = errorMessage(e)
  } finally {
    saving.value = false
  }
}

// 8B · Articles : un seul chiffre, celui de l'entreprise
const products = computed(() => {
  const rank = (p) => (p.never_deposited ? 3 : p.remote_on_hand <= 0 ? 0 : p.is_low ? 1 : 2)
  return [...(stock.value?.products ?? [])].sort((a, b) => rank(a) - rank(b) || (a.variant_label ?? a.name).localeCompare(b.variant_label ?? b.name))
})
const totals = computed(() => ({
  items: products.value.reduce((sum, p) => sum + Math.max(0, p.remote_on_hand), 0),
  low: products.value.filter((p) => p.is_low && p.remote_on_hand > 0).length,
  out: products.value.filter((p) => p.remote_on_hand <= 0 && !p.never_deposited).length,
}))
const waiting = computed(() => arrivals.value?.waiting_orders ?? [])
const showWaiting = ref(false)
const label = (p) => p.variant_label ?? p.name
const toCheck = (p) => p.difference !== null && p.difference !== 0
const depositLink = (query = {}) => ({ path: `/gestion/livraisons/entreprises/${carrierId.value}/depot`, query })

// 8C · Détail d'un article
const detail = ref(null)
const detailMoves = ref(null)
const aligning = ref(false)
async function openDetail(p) {
  detail.value = p
  detailMoves.value = null
  try {
    const { data } = await http.get(`/carriers/${carrierId.value}/stock/movements`, { params: { product: p.remote_id } })
    detailMoves.value = data.supported ? data.data.filter((m) => m.change).slice(0, 5) : []
  } catch {
    detailMoves.value = []
  }
}
async function align() {
  aligning.value = true
  try {
    await http.post(`/carriers/${carrierId.value}/stock/align`, { variant_id: detail.value.variant_id })
    detail.value.local_on_hand = detail.value.remote_on_hand
    detail.value.difference = 0
  } catch (e) {
    error.value = errorMessage(e)
    detail.value = null
  } finally {
    aligning.value = false
  }
}
function onKey(e) {
  if (e.key === 'Escape' && detail.value) detail.value = null
}
onMounted(() => document.addEventListener('keydown', onKey))
onBeforeUnmount(() => document.removeEventListener('keydown', onKey))

// 8D · Dépôts
function arrivalPill(a) {
  if (a.status === 'cancelled') return ['Annulé', 'bg-slate-100 text-slate-600']
  if (a.status === 'received') return ['Reçu', 'bg-emerald-100 text-emerald-800']
  if (a.is_late) return ['En retard', 'bg-red-100 text-red-800']
  return ['Annoncé', 'bg-sky-100 text-sky-800']
}
const gaps = (a) => (a.lines ?? []).filter((l) => l.received !== null && l.received !== undefined && l.received !== l.announced)
async function cancelArrival(a) {
  if (!window.confirm(`Annuler le dépôt du ${dayLabel(a.expected_date).toLowerCase()} ?`)) return
  try {
    await http.post(`/carriers/${carrierId.value}/arrivals/${a.id}/cancel`)
    await loadArrivals()
  } catch (e) {
    error.value = errorMessage(e)
  }
}

// 8F · Historique, jour par jour
const days = computed(() => {
  const groups = []
  for (const m of movements.value || []) {
    const day = (m.at ?? '').slice(0, 10)
    const last = groups[groups.length - 1]
    if (last?.day === day) last.items.push(m)
    else groups.push({ day, items: [m] })
  }
  return groups
})
const moveTitle = (m) => [m.type_label, m.product].filter(Boolean).join(' · ')
const moveDetail = (m) => [m.tracking_code ? `Course ${m.tracking_code}` : null, m.note].filter(Boolean).join(' · ')
</script>

<template>
  <div class="mx-auto max-w-xl space-y-4">
    <div class="back-row"><RouterLink to="/gestion/livraisons/entreprises" class="back-link text-sm text-slate-500 hover:text-slate-900">← Entreprises de livraison</RouterLink></div>
    <Alert v-if="error">{{ error }}</Alert>
    <p v-if="loading" class="py-10 text-center text-sm text-slate-500">Lecture du stock chez l'entreprise…</p>

    <!-- 8A · Où déposez-vous votre marchandise ? -->
    <section v-else-if="askHub" class="space-y-3">
      <div class="px-2 pt-3 text-center">
        <span class="text-4xl" aria-hidden="true">🏬</span>
        <h2 class="mt-2 text-xl font-extrabold">Où déposez-vous votre marchandise ?</h2>
        <p class="mt-1 text-sm text-slate-600">{{ carrier.name }} la garde et livre vos clients depuis cet entrepôt.</p>
      </div>
      <p v-if="!stock.hubs.length" class="card p-4 text-sm text-slate-600">{{ carrier.name }} n'a pas encore d'entrepôt.</p>
      <label v-for="h in stock.hubs" :key="h.remote_id" class="card flex cursor-pointer items-center gap-3 border-2 p-4" :class="hubChoice === h.remote_id ? '!border-emerald-700' : 'border-transparent'">
        <input v-model="hubChoice" type="radio" name="hub" :value="h.remote_id" class="h-5 w-5 accent-emerald-700">
        <span class="font-semibold">{{ h.name }}</span>
      </label>
      <button class="btn-brand w-full py-3.5 text-base" :disabled="!hubChoice || saving" @click="chooseHub">{{ saving ? 'Enregistrement…' : 'C\'est ici que je dépose' }}</button>
      <button v-if="choosing" class="btn-ghost w-full" @click="choosing = false">Annuler</button>
      <p v-else class="text-center text-sm text-slate-500">Vous pourrez changer plus tard.</p>
    </section>

    <template v-else-if="stock">
      <!-- L'essentiel -->
      <section class="card p-4">
        <div class="flex items-center gap-2 text-sm">
          <span class="flex-1 text-slate-600">📍 {{ stock.hub.name }}</span>
          <button v-if="stock.hubs.length > 1" class="font-semibold text-emerald-800" @click="choosing = true">Changer</button>
        </div>
        <div class="mt-3 grid grid-cols-3 gap-2 text-center">
          <div class="rounded-xl bg-slate-100 px-2 py-2.5"><b class="block text-2xl font-extrabold">{{ totals.items }}</b><span class="text-xs text-slate-600">articles</span></div>
          <div class="rounded-xl bg-amber-50 px-2 py-2.5"><b class="block text-2xl font-extrabold text-amber-700">{{ totals.low }}</b><span class="text-xs text-amber-900">stock bas</span></div>
          <div class="rounded-xl bg-red-50 px-2 py-2.5"><b class="block text-2xl font-extrabold text-red-700">{{ totals.out }}</b><span class="text-xs text-red-900">épuisé{{ totals.out > 1 ? 's' : '' }}</span></div>
        </div>
      </section>
      <div v-if="waiting.length" class="rounded-xl bg-orange-50 text-orange-900">
        <button class="flex w-full items-center gap-2 px-3.5 py-3 text-left text-sm" :aria-expanded="showWaiting" @click="showWaiting = !showWaiting">
          <span aria-hidden="true">⏳</span><b class="flex-1">{{ plural(waiting.length, 'commande attend', 'commandes attendent') }} du stock</b>
          <span class="text-lg transition" :class="{ 'rotate-90': showWaiting }">›</span>
        </button>
        <p v-if="showWaiting" class="flex flex-wrap gap-x-3 gap-y-1 px-3.5 pb-3 text-sm">
          <RouterLink v-for="o in waiting" :key="o.id" :to="`/gestion/commandes/${o.id}`" class="font-semibold underline">{{ o.reference }}</RouterLink>
          <span class="w-full text-orange-800">Elles partiront dès la réception du prochain dépôt.</span>
        </p>
      </div>
      <RouterLink :to="depositLink()" class="btn-brand w-full py-3.5 text-base">📦 Annoncer un dépôt</RouterLink>

      <div class="flex gap-1 rounded-xl bg-slate-100 p-1" role="tablist">
        <button v-for="[key, text] in TABS" :key="key" role="tab" :aria-selected="tab === key" class="flex-1 rounded-lg py-2 text-sm font-bold"
                :class="tab === key ? 'bg-white text-slate-900 shadow-sm' : 'text-slate-600'" @click="openTab(key)">{{ text }}</button>
      </div>

      <!-- 8B · Articles -->
      <section v-if="tab === 'articles'">
        <div v-if="products.length" class="card divide-y divide-slate-100 px-4">
          <button v-for="p in products" :key="p.remote_id" class="flex w-full items-center gap-3 py-3 text-left" @click="openDetail(p)">
            <img v-if="p.image" :src="p.image" alt="" class="h-11 w-11 shrink-0 rounded-xl object-cover">
            <span v-else class="grid h-11 w-11 shrink-0 place-items-center rounded-xl bg-slate-100 text-slate-400"><Icon name="image" :size="18" /></span>
            <span class="min-w-0 flex-1">
              <b class="block truncate">{{ label(p) }}</b>
              <span class="text-sm">
                <span v-if="p.never_deposited" class="text-slate-500">Jamais déposé</span>
                <span v-else-if="p.remote_on_hand <= 0" class="rounded-full bg-red-50 px-2 py-0.5 text-xs font-bold text-red-700">Épuisé</span>
                <span v-else-if="p.is_low" class="rounded-full bg-amber-50 px-2 py-0.5 text-xs font-bold text-amber-700">Bas</span>
                <span v-if="toCheck(p) && !p.never_deposited" class="text-amber-700"> · à vérifier</span>
              </span>
            </span>
            <b class="text-2xl font-extrabold" :class="p.never_deposited ? 'text-slate-300' : p.remote_on_hand <= 0 ? 'text-red-700' : ''">{{ p.never_deposited ? '—' : p.remote_on_hand }}</b>
            <span class="text-xl text-slate-300" aria-hidden="true">›</span>
          </button>
        </div>
        <div v-else class="card p-5 text-center">
          <p class="font-semibold">Rien chez {{ carrier.name }} pour l'instant.</p>
          <p class="mt-1 text-sm text-slate-600">Annoncez votre premier dépôt : vos articles y seront ajoutés tout seuls.</p>
        </div>
      </section>

      <!-- 8D · Dépôts -->
      <section v-else-if="tab === 'depots'" class="space-y-3">
        <p v-if="!arrivals" class="py-6 text-center text-sm text-slate-500">Lecture des dépôts…</p>
        <p v-else-if="!arrivals.data.length" class="card p-5 text-center text-sm text-slate-600">Aucun dépôt pour l'instant.</p>
        <article v-for="a in arrivals?.data ?? []" :key="a.id" class="card p-4" :class="{ 'opacity-70': a.status === 'cancelled' }">
          <div class="flex items-center gap-2">
            <b class="flex-1 text-base">{{ dayLabel(a.expected_date) }}</b>
            <span class="rounded-full px-2.5 py-0.5 text-xs font-bold" :class="arrivalPill(a)[1]">{{ arrivalPill(a)[0] }}</span>
          </div>
          <template v-if="a.status === 'received'">
            <p class="mt-1 text-sm"><b>{{ a.received_total }} reçus</b> sur {{ a.announced_total }}</p>
            <p v-if="gaps(a).length" class="mt-2 rounded-xl bg-orange-50 px-3 py-2 text-sm text-orange-900">
              <span v-for="l in gaps(a)" :key="l.remote_product_id" class="block">{{ l.name }} : {{ l.received }} sur {{ l.announced }}</span>
              <span v-if="a.difference_note" class="block text-orange-800">« {{ a.difference_note }} »</span>
            </p>
          </template>
          <template v-else>
            <p class="mt-1 text-sm text-slate-700">{{ plural(a.announced_total, 'article', 'articles') }} · {{ plural(a.lines.length, 'article différent', 'articles différents') }}</p>
            <div v-if="a.status === 'announced'" class="mt-2 flex gap-4 text-sm font-bold">
              <RouterLink :to="depositLink({ modifier: a.id })" class="text-emerald-800">Modifier</RouterLink>
              <button class="text-slate-600" @click="cancelArrival(a)">Annuler</button>
            </div>
          </template>
        </article>
      </section>

      <!-- 8F · Historique -->
      <section v-else class="space-y-2">
        <p v-if="movements === null" class="py-6 text-center text-sm text-slate-500">Lecture de l'historique…</p>
        <p v-else-if="movements === false" class="card p-5 text-center text-sm text-slate-600">{{ carrier.name }} ne donne pas encore son historique.</p>
        <p v-else-if="!days.length" class="card p-5 text-center text-sm text-slate-600">Aucun mouvement pour l'instant.</p>
        <template v-for="g in days" :key="g.day">
          <h3 class="px-1 pt-2 text-xs font-bold uppercase tracking-wide text-slate-500">{{ dayLabel(g.day) }}</h3>
          <div class="card divide-y divide-slate-100 px-4">
            <div v-for="m in g.items" :key="m.id" class="flex items-center gap-3 py-2.5">
              <span class="min-w-0 flex-1"><b class="block truncate text-sm">{{ moveTitle(m) }}</b><span v-if="moveDetail(m)" class="block truncate text-xs text-slate-500">{{ moveDetail(m) }}</span></span>
              <b class="text-lg" :class="m.change > 0 ? 'text-emerald-700' : ''">{{ m.change > 0 ? '+' : '−' }}{{ Math.abs(m.change) }}</b>
            </div>
          </div>
        </template>
      </section>
    </template>

    <!-- 8C · Détail d'un article -->
    <Teleport to="body">
      <div v-if="detail" class="fixed inset-0 z-50 flex items-end justify-center bg-slate-900/40 sm:items-center sm:p-4" @click.self="detail = null">
        <div class="max-h-[88vh] w-full overflow-y-auto rounded-t-3xl bg-white px-5 pb-[max(1.5rem,env(safe-area-inset-bottom))] pt-3 shadow-xl sm:max-w-md sm:rounded-3xl" role="dialog" aria-modal="true" :aria-label="label(detail)">
          <div class="mx-auto mb-3 h-1.5 w-10 rounded-full bg-slate-200 sm:hidden" />
          <div class="flex items-center gap-3">
            <img v-if="detail.image" :src="detail.image" alt="" class="h-11 w-11 shrink-0 rounded-xl object-cover">
            <span v-else class="grid h-11 w-11 shrink-0 place-items-center rounded-xl bg-slate-100 text-slate-400"><Icon name="image" :size="18" /></span>
            <span class="min-w-0 flex-1"><b class="block truncate text-lg">{{ label(detail) }}</b><span class="text-sm text-slate-500">{{ stock.hub.name }}</span></span>
            <button class="grid h-10 w-10 shrink-0 place-items-center rounded-full bg-slate-900 text-white" aria-label="Fermer" @click="detail = null"><Icon name="close" :size="20" /></button>
          </div>
          <div class="mt-4 grid grid-cols-2 gap-2 text-center">
            <div class="rounded-xl bg-slate-100 p-3"><span class="text-xs text-slate-600">Chez {{ carrier.name }}</span><b class="block text-3xl font-extrabold">{{ detail.remote_on_hand }}</b></div>
            <div class="rounded-xl bg-slate-100 p-3"><span class="text-xs text-slate-600">Dans votre stock</span><b class="block text-3xl font-extrabold" :class="{ 'text-amber-700': toCheck(detail) }">{{ detail.local_on_hand ?? '—' }}</b></div>
          </div>
          <template v-if="toCheck(detail) && detail.variant_id">
            <p class="mt-3 rounded-xl bg-orange-50 px-3 py-2.5 text-sm text-orange-900">{{ carrier.name }} a compté <b>{{ detail.remote_on_hand }}</b>. C'est son chiffre qui compte.</p>
            <button class="btn-brand mt-3 w-full py-3 text-base" :disabled="aligning" @click="align">{{ aligning ? 'Mise à jour…' : `Mettre mon stock à ${detail.remote_on_hand}` }}</button>
          </template>
          <p v-else-if="!detail.variant_id" class="mt-3 text-sm text-slate-600">Cet article de {{ carrier.name }} ne correspond à aucun article de votre boutique (référence {{ detail.sku || 'absente' }}).</p>
          <RouterLink v-if="detail.variant_id" :to="depositLink({ article: detail.variant_id })" class="btn-secondary mt-2 w-full !border-2 !border-emerald-700 py-3 text-base !text-emerald-800">📦 En déposer</RouterLink>
          <h3 class="mt-5 text-sm font-bold">Derniers mouvements</h3>
          <p v-if="detailMoves === null" class="py-3 text-sm text-slate-500">Lecture…</p>
          <p v-else-if="!detailMoves.length" class="py-3 text-sm text-slate-500">Aucun mouvement.</p>
          <div v-for="m in detailMoves ?? []" :key="m.id" class="flex items-center gap-3 border-t border-slate-100 py-2.5 text-sm first-of-type:mt-1">
            <span class="min-w-0 flex-1"><span class="block truncate">{{ [m.type_label, m.tracking_code ?? m.note].filter(Boolean).join(' · ') }}</span><span class="text-xs text-slate-500">{{ dayLabel(m.at) }}</span></span>
            <b :class="m.change > 0 ? 'text-emerald-700' : ''">{{ m.change > 0 ? '+' : '−' }}{{ Math.abs(m.change) }}</b>
          </div>
        </div>
      </div>
    </Teleport>
  </div>
</template>
