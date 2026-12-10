<script setup>
import { computed, onMounted, reactive, ref } from 'vue'
import Alert from '../../../components/Alert.vue'
import DeliveryPlacePicker from '../../../components/DeliveryPlacePicker.vue'
import Field from '../../../components/Field.vue'
import http, { download, errorMessage, fieldErrors } from '../../../lib/http'
import { money, phoneDisplay } from '../../../lib/format'

/**
 * Courses sans passer par le catalogue (comme « Course rapide » et « Importer des courses » de Jibiat) : une course
 * en quelques champs, ou un fichier Excel ou CSV contrôlé avant d'être créé. Chaque course devient une commande
 * confirmée, confiée à celui qui livre.
 */
const tab = ref('quick')
const error = ref('')
const busy = ref(false)

// Qui livre : mes livreurs, puis les entreprises connectées
const deliverers = ref([])
const chosen = ref('')
onMounted(async () => {
  try {
    const o = (await http.post('/orders/delivery-options', { place_id: null, items: [] })).data.data
    deliverers.value = [
      ...(o.couriers ?? []).map((c) => ({ key: `courier:${c.id}`, name: c.name })),
      ...(o.carriers ?? []).map((c) => ({ key: `carrier:${c.id}`, name: c.name })),
    ]
  } catch {
    deliverers.value = []
  }
})
const deliverer = computed(() => {
  const [type, id] = chosen.value.split(':')
  return { planned_courier_id: type === 'courier' ? Number(id) : null, planned_carrier_connection_id: type === 'carrier' ? Number(id) : null }
})

// ── Course rapide ──
const blank = () => ({ phone: '', name: '', place: null, address: '', description: '', amount: '' })
const form = reactive(blank())
const errors = ref({})
const made = ref([])
async function createQuick() {
  busy.value = true
  error.value = ''
  errors.value = {}
  try {
    const { data } = await http.post('/orders/quick', {
      phone: form.phone,
      name: form.name || null,
      place_id: form.place?.id ?? null,
      address: form.address || null,
      description: form.description || null,
      amount: Number(form.amount) || 0,
      ...deliverer.value,
    })
    made.value.unshift({ ...data.data, label: form.name || form.phone, amount: Number(form.amount) || 0 })
    Object.assign(form, blank())
  } catch (e) {
    errors.value = fieldErrors(e)
    error.value = errorMessage(e)
  } finally {
    busy.value = false
  }
}

// ── Fichier ──
const file = ref(null)
const preview = ref(null)
const result = ref(null)
function body(extra) {
  const data = new FormData()
  data.append('file', file.value)
  Object.entries({ ...extra, ...deliverer.value }).forEach(([k, v]) => v !== null && data.append(k, v))
  return data
}
async function check(event) {
  file.value = event.target.files[0] ?? null
  preview.value = null
  result.value = null
  error.value = ''
  if (!file.value) return
  busy.value = true
  try {
    preview.value = (await http.post('/orders/import', body({ dry_run: 1 }))).data.data
  } catch (e) {
    error.value = errorMessage(e)
  } finally {
    busy.value = false
  }
}
async function createAll() {
  busy.value = true
  error.value = ''
  try {
    result.value = (await http.post('/orders/import', body({ skip_invalid: 1 }))).data.data
    preview.value = null
  } catch (e) {
    error.value = errorMessage(e)
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <div class="mx-auto max-w-2xl space-y-4 pb-24">
    <RouterLink to="/gestion/commandes" class="back-link text-sm text-slate-500 hover:text-emerald-700">← Commandes</RouterLink>
    <h1 class="text-xl font-extrabold">Courses sans catalogue</h1>
    <p class="explain-detail">Pour un colis à faire livrer sans choisir d'article : le client, le lieu et le montant à encaisser, tout compris.</p>

    <div class="flex gap-2 text-sm font-semibold">
      <button type="button" class="rounded-full border px-4 py-2" :class="tab === 'quick' ? 'border-emerald-600 bg-emerald-50 text-emerald-900' : 'border-slate-200'" @click="tab = 'quick'">Course rapide</button>
      <button type="button" class="rounded-full border px-4 py-2" :class="tab === 'file' ? 'border-emerald-600 bg-emerald-50 text-emerald-900' : 'border-slate-200'" @click="tab = 'file'">Fichier Excel ou CSV</button>
    </div>

    <Field id="qc-deliverer" label="Qui livre" hint="Choisi : la course lui est confiée dès sa création.">
      <select id="qc-deliverer" v-model="chosen" class="input">
        <option value="">À choisir plus tard</option>
        <option v-for="d in deliverers" :key="d.key" :value="d.key">{{ d.name }}</option>
      </select>
    </Field>
    <Alert v-if="error">{{ error }}</Alert>

    <form v-if="tab === 'quick'" class="card space-y-4 p-4" @submit.prevent="createQuick">
      <Field id="qc-phone" label="Téléphone du client" :error="errors.phone?.[0]">
        <input id="qc-phone" v-model="form.phone" class="input" inputmode="tel" required />
      </Field>
      <Field id="qc-name" label="Nom du client" :error="errors.name?.[0]">
        <input id="qc-name" v-model="form.name" class="input" maxlength="120" />
      </Field>
      <Field id="qc-place" label="Quartier ou commune" :error="errors.place_id?.[0]">
        <DeliveryPlacePicker id="qc-place" v-model="form.place" />
      </Field>
      <Field id="qc-address" label="Adresse, repère">
        <input id="qc-address" v-model="form.address" class="input" maxlength="255" />
      </Field>
      <Field id="qc-description" label="Contenu du colis">
        <input id="qc-description" v-model="form.description" class="input" maxlength="255" placeholder="2 robes" />
      </Field>
      <Field id="qc-amount" label="Montant à encaisser (F)" hint="Tout compris. 0 si le colis est déjà payé." :error="errors.amount?.[0]">
        <input id="qc-amount" v-model="form.amount" class="input" inputmode="numeric" required />
      </Field>
      <button class="btn-brand min-h-12 w-full text-base" :disabled="busy || !form.place">{{ busy ? 'Création…' : 'Créer la course' }}</button>
    </form>

    <ul v-if="tab === 'quick' && made.length" class="card divide-y divide-slate-100 text-sm">
      <li v-for="m in made" :key="m.id" class="flex items-center gap-3 px-4 py-3">
        <span class="min-w-0 flex-1 truncate">{{ m.label }} · {{ money(m.amount) }}</span>
        <RouterLink :to="`/gestion/commandes/${m.id}`" class="font-bold text-emerald-700 hover:underline">{{ m.reference }}</RouterLink>
      </li>
    </ul>

    <div v-if="tab === 'file'" class="card space-y-4 p-4">
      <p class="text-sm text-slate-600">Colonnes : Nom, Téléphone, Commune, Quartier, Adresse, Montant, Description, Référence.</p>
      <button type="button" class="btn-secondary" @click="download('/orders/import/template', 'modele-import-courses.csv')">Télécharger le modèle</button>
      <Field id="qc-file" label="Votre fichier (.xlsx ou .csv)">
        <input id="qc-file" type="file" accept=".csv,.txt,.xlsx" class="input" @change="check" />
      </Field>
      <p v-if="busy" class="text-sm text-slate-500">Lecture du fichier…</p>

      <template v-if="preview">
        <p class="text-sm font-semibold">{{ preview.valid }} course(s) prête(s) · {{ money(preview.total) }} à encaisser<span v-if="preview.invalid" class="text-red-700"> · {{ preview.invalid }} ligne(s) à corriger</span></p>
        <ul class="divide-y divide-slate-100 text-sm">
          <li v-for="r in preview.rows" :key="r.line" class="py-2">
            <span class="flex items-center gap-3">
              <span class="w-8 shrink-0 text-xs text-slate-400">{{ r.line }}</span>
              <span class="min-w-0 flex-1 truncate">{{ r.name || phoneDisplay(r.phone) || '—' }} · {{ r.place || 'lieu ?' }}</span>
              <span class="font-semibold">{{ money(r.amount) }}</span>
            </span>
            <span v-for="e in r.errors" :key="e" class="ml-11 block text-xs font-semibold text-red-700">{{ e }}</span>
          </li>
        </ul>
        <button type="button" class="btn-brand min-h-12 w-full text-base" :disabled="busy || !preview.valid" @click="createAll">
          {{ preview.invalid ? `Créer les ${preview.valid} courses prêtes` : `Créer ${preview.valid} course(s)` }}
        </button>
      </template>

      <template v-if="result">
        <Alert tone="success">{{ result.created }} course(s) créée(s).</Alert>
        <ul v-if="result.errors.length" class="space-y-1 text-sm text-red-700">
          <li v-for="(e, i) in result.errors" :key="i">Ligne {{ e.line }} : {{ e.message }}</li>
        </ul>
        <RouterLink to="/gestion/commandes?status=to_ship" class="btn-secondary w-full justify-center">Voir les commandes à faire livrer</RouterLink>
      </template>
    </div>
  </div>
</template>
