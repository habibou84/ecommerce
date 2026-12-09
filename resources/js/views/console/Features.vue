<script setup>
import ExplainMore from '../../components/ExplainMore.vue'
import { computed, onMounted, ref } from 'vue'
import Alert from '../../components/Alert.vue'
import http, { errorMessage } from '../../lib/http'

/**
 * Catalogue des fonctions : masquée (invisible pour les marchands), test (seulement les boutiques à qui elle est
 * offerte, par exemple pour la vérification de Meta) ou active (tout le monde, dans la limite de l'offre). Masquer ne supprime rien. Une fonction
 * s'offre ou se coupe pour une seule boutique depuis sa fiche.
 */
const data = ref(null)
const error = ref('')
const saved = ref('')
const busy = ref('')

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

</script>

<template>
  <div class="space-y-5">
    <div>
      <h1 class="text-2xl font-semibold">Fonctions</h1>
      <div class="mt-1">
        <p class="explain">Trois états pour chaque fonction.</p>
        <p class="explain-detail"><b>Masquée</b> : invisible, le serveur refuse. <b>Test</b> : seulement les boutiques à qui elle est offerte. <b>Active</b> : pour tous, selon l'offre.</p>
        <ExplainMore>Le mode Test sert par exemple à la vérification de Meta : passez la fonction en Test, puis offrez-la à la boutique du vérificateur. Masquer ne supprime rien : les connexions sont mises en pause. Chaque changement est noté dans le Journal. Pour offrir ou couper une fonction à une seule boutique : fiche de la boutique, onglet « Fonctions » ; à plusieurs : cochez-les dans Espaces marchands.</ExplainMore>
      </div>
    </div>
    <Alert v-if="error">{{ error }}</Alert>
    <Alert v-if="saved" tone="success">{{ saved }}</Alert>

    <template v-if="data">
      <section v-for="(features, group) in groups" :key="group" class="card p-4">
        <h2 class="mb-2 font-semibold">{{ group }}</h2>
        <ul class="divide-y divide-slate-100">
          <li v-for="f in features" :key="f.key" class="flex flex-col gap-2 py-3 sm:flex-row sm:items-center">
            <div class="min-w-0 flex-1">
              <p class="font-medium">{{ f.label }}</p>
              <p class="text-sm text-slate-500">{{ f.description }}</p>
              <p class="mt-0.5 flex flex-wrap gap-1.5 text-xs">
                <span v-if="f.tier === 'plan'" class="rounded bg-sky-100 px-1.5 py-0.5 text-sky-900">Offres : {{ f.plans.length ? f.plans.join(', ') : 'aucune' }} · {{ f.plan_stores }} boutique{{ f.plan_stores > 1 ? 's' : '' }} abonnée{{ f.plan_stores > 1 ? 's' : '' }}</span>
                <span v-else-if="f.tier === 'grant'" class="rounded bg-violet-100 px-1.5 py-0.5 text-violet-900">Sur autorisation</span>
                <span v-else class="rounded bg-slate-100 px-1.5 py-0.5 text-slate-700">Ouverte à toutes</span>
                <span v-if="f.removed_from?.length" class="rounded bg-sky-100 px-1.5 py-0.5 text-sky-900">Sauf offre{{ f.removed_from.length > 1 ? 's' : '' }} : {{ f.removed_from.join(', ') }}</span>
                <RouterLink v-if="f.offered" :to="`/console/boutiques?fonction=${f.key}&acces=offered`" class="rounded bg-emerald-100 px-1.5 py-0.5 text-emerald-900 hover:underline">Offerte à {{ f.offered }} boutique{{ f.offered > 1 ? 's' : '' }}</RouterLink>
                <RouterLink v-if="f.cut" :to="`/console/boutiques?fonction=${f.key}&acces=cut`" class="rounded bg-red-100 px-1.5 py-0.5 text-red-900 hover:underline">Coupée pour {{ f.cut }} boutique{{ f.cut > 1 ? 's' : '' }}</RouterLink>
              </p>
              <p v-if="f.stores && (f.state === 'test' || f.stores.length)" class="mt-1 text-xs text-slate-600">
                {{ f.state === 'test' ? 'En test pour' : 'Autorisée pour' }} :
                <template v-for="(st, i) in f.stores" :key="st.id">{{ i ? ', ' : ' ' }}<RouterLink :to="`/console/boutiques/${st.id}?onglet=fonctions`" class="text-emerald-800 hover:underline">{{ st.name }}</RouterLink></template>
                <template v-if="!f.stores.length"> aucune boutique pour l'instant (fiche de la boutique › Fonctions › Offrir).</template>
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
