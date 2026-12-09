<script setup>
import { computed, onMounted, reactive, ref } from 'vue'
import { useRoute } from 'vue-router'
import Alert from '../../components/Alert.vue'
import Field from '../../components/Field.vue'
import Modal from '../../components/Modal.vue'
import http, { errorMessage } from '../../lib/http'
import { formatDateTime } from '../../lib/format'

// « À traiter » et le catalogue ouvrent la liste déjà filtrée (?statut=trial, ?fonction=live&acces=offered)
const route = useRoute()
const filters = reactive({
  search: '',
  status: ['trial', 'active', 'past_due', 'suspended', 'closed'].includes(route.query.statut) ? route.query.statut : '',
  plan: '',
  feature: typeof route.query.fonction === 'string' ? route.query.fonction : '',
  access: route.query.acces === 'cut' ? 'cut' : 'offered',
  page: 1,
})
const result = ref(null)
const error = ref('')
const TONES = { trial: 'bg-sky-100 text-sky-800', active: 'bg-emerald-100 text-emerald-800', past_due: 'bg-amber-100 text-amber-900', suspended: 'bg-red-100 text-red-800', closed: 'bg-slate-100 text-slate-600' }
let timer

// Fonctions du catalogue qui s'offrent ou se coupent boutique par boutique
const features = ref([])
// Boutiques cochées (gardées d'une page à l'autre) : la même décision pour toutes
const checked = ref(new Map())
const modal = ref(false)
const form = reactive({ feature: '', state: 'on', reason: '', until: '' })
const busy = ref(false)
const done = ref('')
const today = new Date().toISOString().slice(0, 10)
const chosen = computed(() => features.value.find((f) => f.key === form.feature))
const pageChecked = computed(() => !!result.value?.data.length && result.value.data.every((s) => checked.value.has(s.id)))

async function load() {
  try {
    result.value = (await http.get('/console/stores', { params: {
      search: filters.search || undefined, status: filters.status || undefined, plan: filters.plan || undefined,
      feature: filters.feature || undefined, access: filters.feature ? filters.access : undefined, page: filters.page,
    } })).data
  } catch (e) {
    error.value = errorMessage(e)
  }
}
onMounted(async () => {
  load()
  try {
    features.value = (await http.get('/console/features')).data.data.features.filter((f) => f.per_store)
  } catch {
    // Sans le catalogue, la liste reste utilisable (filtre et décision groupée en moins)
  }
})
const debounced = () => { clearTimeout(timer); filters.page = 1; timer = setTimeout(load, 300) }

function toggle(store) {
  const next = new Map(checked.value)
  if (next.has(store.id)) next.delete(store.id)
  else next.set(store.id, store.name)
  checked.value = next
}
function togglePage() {
  const next = new Map(checked.value)
  const all = pageChecked.value
  for (const s of result.value.data) all ? next.delete(s.id) : next.set(s.id, s.name)
  checked.value = next
}

function open() {
  Object.assign(form, { feature: filters.feature || features.value[0]?.key || '', state: 'on', reason: '', until: '' })
  error.value = ''
  modal.value = true
}

async function apply() {
  busy.value = true
  error.value = ''
  try {
    const state = form.state === 'reset' ? null : form.state
    const { data } = await http.post(`/console/features/${form.feature}/stores`, { store_ids: [...checked.value.keys()], state, reason: state ? form.reason : null, until: state && form.until ? form.until : null })
    const verb = { on: 'offerte à', off: 'coupée pour', reset: 'revenue à la règle générale pour' }[form.state]
    done.value = `« ${chosen.value.label} » ${verb} ${data.data.done} boutique${data.data.done > 1 ? 's' : ''}.`
    checked.value = new Map()
    modal.value = false
    await load()
  } catch (e) {
    error.value = errorMessage(e)
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <div class="space-y-4">
    <div class="flex flex-wrap gap-2">
      <input v-model="filters.search" class="input max-w-xs" placeholder="Nom, adresse ou téléphone du propriétaire" @input="debounced" />
      <select v-model="filters.status" class="input w-auto" aria-label="Statut" @change="debounced">
        <option value="">Tous les statuts</option><option value="trial">Essai</option><option value="active">Active</option><option value="past_due">En retard</option><option value="suspended">Suspendue</option><option value="closed">Fermée</option>
      </select>
      <select v-model="filters.plan" class="input w-auto" aria-label="Offre" @change="debounced">
        <option value="">Toutes les offres</option><option value="free">Gratuit</option><option value="starter">Starter</option><option value="pro">Pro</option><option value="business">Business</option>
      </select>
      <select v-if="features.length" v-model="filters.feature" class="input w-auto max-w-56" aria-label="Fonction" @change="debounced">
        <option value="">Toutes les fonctions</option>
        <option v-for="f in features" :key="f.key" :value="f.key">{{ f.label }}</option>
      </select>
      <select v-if="filters.feature" v-model="filters.access" class="input w-auto" aria-label="Exception" @change="debounced">
        <option value="offered">offerte à la boutique</option><option value="cut">coupée pour la boutique</option>
      </select>
    </div>
    <Alert v-if="error && !modal">{{ error }}</Alert>
    <Alert v-if="done" tone="success">{{ done }}</Alert>

    <div v-if="checked.size" class="card flex flex-wrap items-center gap-3 border-emerald-600 p-3 text-sm">
      <span class="min-w-0 flex-1"><b>{{ checked.size }} boutique{{ checked.size > 1 ? 's' : '' }} cochée{{ checked.size > 1 ? 's' : '' }}</b><span class="block truncate text-slate-500">{{ [...checked.values()].join(', ') }}</span></span>
      <button type="button" class="btn-brand" :disabled="!features.length" @click="open">Offrir ou couper une fonction</button>
      <button type="button" class="btn-ghost" @click="checked = new Map()">Tout décocher</button>
    </div>

    <div v-if="result" class="card overflow-x-auto">
      <table class="w-full text-sm">
        <thead class="border-b border-slate-200 text-left text-xs text-slate-500"><tr>
          <th class="w-8 py-2 pl-4"><input type="checkbox" class="accent-emerald-700" :checked="pageChecked" aria-label="Cocher toute la page" @change="togglePage" /></th>
          <th class="px-2 py-2">Espace marchand</th><th>Propriétaire</th><th>Offre</th><th>Statut</th><th class="text-right">Commandes 30 j</th><th class="px-4 text-right">Créé le</th>
        </tr></thead>
        <tbody class="divide-y divide-slate-100">
          <tr v-for="s in result.data" :key="s.id" class="hover:bg-slate-50">
            <td class="pl-4"><input type="checkbox" class="accent-emerald-700" :checked="checked.has(s.id)" :aria-label="`Cocher ${s.name}`" @change="toggle(s)" /></td>
            <td class="px-2 py-2"><RouterLink :to="`/console/boutiques/${s.id}`" class="font-medium text-emerald-800 hover:underline">{{ s.name }}</RouterLink><span class="block text-xs text-slate-500">{{ s.slug }}</span></td>
            <td>{{ s.owner_name }}<span class="block text-xs text-slate-500">{{ s.owner_phone }}</span></td>
            <td>{{ s.plan }}<span v-if="s.subscription_status === 'trialing'" class="text-xs text-slate-500"> (essai)</span></td>
            <td><span class="rounded px-2 py-0.5 text-xs" :class="TONES[s.status]">{{ s.status_label }}</span></td>
            <td class="text-right">{{ s.orders_30d }}</td>
            <td class="px-4 text-right text-slate-500">{{ formatDateTime(s.created_at) }}</td>
          </tr>
          <tr v-if="!result.data.length"><td colspan="7" class="px-4 py-6 text-slate-500">Aucun espace marchand.</td></tr>
        </tbody>
      </table>
      <div v-if="result.meta.last_page > 1" class="flex items-center gap-2 border-t border-slate-100 px-4 py-2 text-sm">
        <button class="btn-ghost px-2" :disabled="filters.page <= 1" @click="filters.page--; load()">←</button>
        <span>Page {{ result.meta.current_page }} / {{ result.meta.last_page }} · {{ result.meta.total }} espaces marchands</span>
        <button class="btn-ghost px-2" :disabled="filters.page >= result.meta.last_page" @click="filters.page++; load()">→</button>
      </div>
    </div>

    <Modal v-if="modal" :title="`Une fonction pour ${checked.size} boutique${checked.size > 1 ? 's' : ''}`" @close="modal = false">
      <form class="space-y-4" @submit.prevent="apply">
        <Alert v-if="error">{{ error }}</Alert>
        <Field id="bulk-feature" label="Fonction">
          <select id="bulk-feature" v-model="form.feature" class="input" required>
            <option v-for="f in features" :key="f.key" :value="f.key">{{ f.group }} · {{ f.label }}</option>
          </select>
        </Field>
        <fieldset class="space-y-1 text-sm">
          <legend class="mb-1 font-semibold">Décision</legend>
          <label class="flex items-center gap-2"><input v-model="form.state" type="radio" value="on" class="accent-emerald-700" /> {{ chosen?.tier === 'grant' ? 'Autoriser' : 'Offrir' }} : ces boutiques ont la fonction, quelle que soit leur offre</label>
          <label v-if="chosen?.tier !== 'grant'" class="flex items-center gap-2"><input v-model="form.state" type="radio" value="off" class="accent-emerald-700" /> Couper : elles ne la voient plus</label>
          <label class="flex items-center gap-2"><input v-model="form.state" type="radio" value="reset" class="accent-emerald-700" /> Revenir à la règle générale</label>
        </fieldset>
        <template v-if="form.state !== 'reset'">
          <Field id="bulk-reason" label="Motif (noté dans le journal de chaque boutique)"><input id="bulk-reason" v-model="form.reason" class="input" minlength="3" maxlength="200" required /></Field>
          <Field id="bulk-until" label="Jusqu'au (vide : sans date de fin)"><input id="bulk-until" v-model="form.until" type="date" :min="today" class="input w-48" /></Field>
        </template>
        <p class="explain-detail">L'interrupteur général de la plateforme garde le dernier mot.</p>
        <button :class="form.state === 'off' ? 'btn-danger w-full' : 'btn-brand w-full'" :disabled="busy || !form.feature">Appliquer à {{ checked.size }} boutique{{ checked.size > 1 ? 's' : '' }}</button>
      </form>
    </Modal>
  </div>
</template>
