<script setup>
import ExplainMore from '../../components/ExplainMore.vue'
import { computed, onMounted, ref } from 'vue'
import Alert from '../../components/Alert.vue'
import http, { errorMessage } from '../../lib/http'

/**
 * Catalogue des fonctions : masquée (invisible pour les marchands), test (boutiques choisies, par exemple pour la
 * vérification de Meta) ou active (tout le monde, dans la limite de l'offre). Masquer ne supprime rien. Une fonction
 * s'offre ou se coupe pour une seule boutique depuis sa fiche.
 */
const data = ref(null)
const error = ref('')
const saved = ref('')
const busy = ref('')
const search = ref('')
const results = ref([])

const STATES = [
  ['hidden', 'Masquée', 'bg-slate-700 text-white'],
  ['test', 'Test', 'bg-amber-700 text-white'],
  ['on', 'Active', 'bg-emerald-700 text-white'],
]

onMounted(async () => {
  try {
    data.value = (await http.get('/console/features')).data.data
  } catch (e) {
    error.value = errorMessage(e)
  }
})

const groups = computed(() => {
  const out = {}
  for (const f of data.value?.features ?? []) (out[f.group] ??= []).push(f)
  return out
})

async function setState(feature, state) {
  if (feature.state === state) return
  if (state === 'hidden' && !window.confirm(`Masquer « ${feature.label} » pour les marchands ? Rien n'est supprimé : les connexions sont mises en pause.`)) return
  busy.value = feature.key
  error.value = ''
  try {
    data.value = (await http.put(`/console/features/${feature.key}`, { state })).data.data
    saved.value = `« ${feature.label} » : ${STATES.find((s) => s[0] === state)[1].toLowerCase()}.`
  } catch (e) {
    error.value = errorMessage(e)
  } finally {
    busy.value = ''
  }
}

let timer
function find() {
  clearTimeout(timer)
  timer = setTimeout(async () => {
    if (search.value.trim().length < 2) {
      results.value = []
      return
    }
    results.value = (await http.get('/console/stores', { params: { search: search.value.trim() } })).data.data.slice(0, 8)
  }, 250)
}

async function saveTests(ids) {
  error.value = ''
  try {
    data.value = (await http.put('/console/features/test-stores', { store_ids: ids })).data.data
    saved.value = 'Boutiques de test enregistrées.'
  } catch (e) {
    error.value = errorMessage(e)
  }
}
const addTest = (store) => {
  search.value = ''
  results.value = []
  saveTests([...new Set([...data.value.test_stores.map((s) => s.id), store.id])])
}
const removeTest = (store) => saveTests(data.value.test_stores.filter((s) => s.id !== store.id).map((s) => s.id))
</script>

<template>
  <div class="space-y-5">
    <div>
      <h1 class="text-2xl font-semibold">Fonctions</h1>
      <div class="mt-1">
        <p class="explain">Trois états pour chaque fonction.</p>
        <p class="explain-detail"><b>Masquée</b> : invisible, le serveur refuse. <b>Test</b> : boutiques de test ci-dessous. <b>Active</b> : pour tous, selon l'offre.</p>
        <ExplainMore>Le mode Test sert par exemple à la vérification de Meta. Masquer ne supprime rien : les connexions sont mises en pause. Chaque changement est noté dans le Journal. Pour offrir ou couper une fonction à une seule boutique : fiche de la boutique, bloc « Fonctions ».</ExplainMore>
      </div>
    </div>
    <Alert v-if="error">{{ error }}</Alert>
    <Alert v-if="saved" tone="success">{{ saved }}</Alert>

    <template v-if="data">
      <section class="card space-y-3 p-4 text-sm">
        <h2 class="font-semibold">Boutiques de test</h2>
        <p class="text-slate-600">Elles voient les fonctions en « Test ».</p>
        <div class="flex flex-wrap gap-2">
          <span v-for="s in data.test_stores" :key="s.id" class="inline-flex items-center gap-2 rounded-full bg-amber-100 px-3 py-1 text-amber-900">
            {{ s.name }} <button type="button" class="font-bold" :aria-label="`Retirer ${s.name}`" @click="removeTest(s)">✕</button>
          </span>
          <span v-if="!data.test_stores.length" class="text-slate-500">Aucune pour l'instant.</span>
        </div>
        <div class="relative max-w-md">
          <input v-model="search" class="input" placeholder="Ajouter une boutique (nom, adresse ou numéro)" @input="find" />
          <ul v-if="results.length" class="absolute inset-x-0 top-full z-10 mt-1 divide-y divide-slate-100 rounded-lg border border-slate-200 bg-white shadow">
            <li v-for="r in results" :key="r.id"><button type="button" class="w-full px-3 py-2 text-left hover:bg-slate-50" @click="addTest(r)">{{ r.name }} <span class="text-slate-500">· {{ r.slug }}</span></button></li>
          </ul>
        </div>
      </section>

      <section v-for="(features, group) in groups" :key="group" class="card p-4">
        <h2 class="mb-2 font-semibold">{{ group }}</h2>
        <ul class="divide-y divide-slate-100">
          <li v-for="f in features" :key="f.key" class="flex flex-col gap-2 py-3 sm:flex-row sm:items-center">
            <div class="min-w-0 flex-1">
              <p class="font-medium">{{ f.label }}</p>
              <p class="text-sm text-slate-500">{{ f.description }}</p>
              <p class="mt-0.5 flex flex-wrap gap-1.5 text-xs">
                <span v-if="f.tier === 'plan'" class="rounded bg-sky-100 px-1.5 py-0.5 text-sky-900">Offres : {{ f.plans.length ? f.plans.join(', ') : 'aucune' }}</span>
                <span v-else class="rounded bg-slate-100 px-1.5 py-0.5 text-slate-700">Ouverte à toutes</span>
                <span v-if="f.offered" class="rounded bg-emerald-100 px-1.5 py-0.5 text-emerald-900">Offerte à {{ f.offered }} boutique{{ f.offered > 1 ? 's' : '' }}</span>
                <span v-if="f.cut" class="rounded bg-red-100 px-1.5 py-0.5 text-red-900">Coupée pour {{ f.cut }} boutique{{ f.cut > 1 ? 's' : '' }}</span>
              </p>
            </div>
            <div class="inline-flex shrink-0 rounded-lg bg-slate-100 p-1 text-sm" role="radiogroup" :aria-label="f.label">
              <button v-for="[value, label, active] in STATES" :key="value" type="button" role="radio" :aria-checked="f.state === value" :disabled="busy === f.key"
                      class="rounded-md px-3 py-1.5 font-medium" :class="f.state === value ? active : 'text-slate-600'" @click="setState(f, value)">{{ label }}</button>
            </div>
          </li>
        </ul>
      </section>
    </template>
    <p v-else-if="!error" class="text-sm text-slate-500">Chargement…</p>
  </div>
</template>
