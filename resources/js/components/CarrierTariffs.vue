<script setup>
import { computed, ref, watch } from 'vue'
import Alert from './Alert.vue'
import DeparturePlace from './DeparturePlace.vue'
import http, { errorMessage } from '../lib/http'
import { money } from '../lib/format'

// Tarifs d'une entreprise de Jibiat depuis le point de départ de la boutique : même liste, en lecture seule, avant
// la connexion (slug de l'annuaire) et après (carrierId). Sans tarifs définis : « Demander les tarifs ».
const props = defineProps({
  slug: { type: String, default: null },
  carrierId: { type: Number, default: null },
  locationId: { type: Number, default: null },
  canRequest: { type: Boolean, default: true },
})
const emit = defineEmits(['update:locationId'])

const data = ref(null)
const error = ref('')
const busy = ref(false)
const location = ref(props.locationId)

async function load() {
  error.value = ''
  data.value = null
  try {
    const params = { ...(props.carrierId ? { carrier: props.carrierId } : { slug: props.slug }), ...(location.value ? { location_id: location.value } : {}) }
    data.value = (await http.get('/carrier-tariffs', { params })).data.data
    location.value = data.value.location_id
  } catch (e) {
    error.value = errorMessage(e)
  }
}
watch(() => [props.slug, props.carrierId], load, { immediate: true })

function changeDeparture(event) {
  location.value = Number(event.target.value)
  emit('update:locationId', location.value)
  load()
}

// Adresse sans commune : choisie ici dans la liste officielle, enregistrée tout de suite sur l'adresse
const fixing = ref(null)
const fixed = ref(null)
const saving = ref(false)
async function setPlace(chosen) {
  if (!chosen) return
  saving.value = true
  error.value = ''
  const id = data.value.location_id
  try {
    await http.put('/orders/delivery-options/departure', { location_id: id, place_id: chosen.id })
    fixing.value = id
    fixed.value = chosen
    await load()
  } catch (e) {
    error.value = errorMessage(e)
  } finally {
    saving.value = false
  }
}

const departure = computed(() => data.value?.departures.find((d) => d.id === data.value.location_id) ?? null)
const requestedOn = computed(() => (data.value?.requested_at ? new Date(data.value.requested_at).toLocaleDateString('fr-FR', { day: 'numeric', month: 'long' }) : null))

async function ask() {
  busy.value = true
  error.value = ''
  try {
    const { data: sent } = await http.post('/carrier-tariffs/requests', { slug: props.slug, location_id: location.value })
    data.value.requested_at = sent.data.requested_at
  } catch (e) {
    error.value = errorMessage(e)
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <div class="space-y-3 text-sm">
    <Alert v-if="error">{{ error }}</Alert>
    <p v-if="!data && !error" class="text-slate-500">Lecture des tarifs…</p>
    <template v-else-if="data">
      <div>
        <label for="tariffs-departure" class="label">Point de départ</label>
        <select v-if="data.departures.length > 1" id="tariffs-departure" class="input" :value="data.location_id" @change="changeDeparture">
          <option v-for="d in data.departures" :key="d.id" :value="d.id">{{ d.name }}{{ d.place ? ` · ${d.place}` : '' }}</option>
        </select>
        <p v-else id="tariffs-departure" class="rounded-lg bg-slate-50 px-3 py-2.5 font-medium">{{ departure?.name }}{{ departure?.place ? ` · ${departure.place}` : '' }}</p>
      </div>
      <div v-if="data.needs_place || fixing === data.location_id" class="space-y-1.5 rounded-lg bg-amber-50 p-2.5">
        <label for="tariffs-commune" class="block text-xs font-semibold text-amber-900">Commune du point de départ</label>
        <DeparturePlace id="tariffs-commune" :model-value="fixed" :disabled="saving" @update:model-value="setPlace" />
        <p class="text-xs text-amber-900">{{ fixed ? 'Enregistrée pour cette adresse.' : 'Sans elle, les prix peuvent être faux.' }}</p>
      </div>

      <p v-if="!data.available" class="explain-detail card p-3">{{ data.name }} ne donne pas encore sa liste de tarifs ici.</p>
      <div v-else-if="data.defined === false" class="space-y-2 rounded-lg border border-slate-200 p-3">
        <p class="font-semibold">Tarifs non définis</p>
        <p class="explain-detail">{{ data.name }} n'a pas encore enregistré ses prix.</p>
        <template v-if="!data.connected && canRequest">
          <p v-if="requestedOn" class="rounded-lg bg-emerald-50 p-2.5 text-xs text-emerald-900">Demande envoyée le {{ requestedOn }}. Vous serez prévenu dès que les tarifs sont définis.</p>
          <button v-else type="button" class="btn-brand w-full" :disabled="busy" @click="ask">{{ busy ? 'Envoi…' : 'Demander les tarifs' }}</button>
        </template>
      </div>
      <p v-else-if="data.pickup && !data.pickup.covered" class="rounded-lg bg-red-50 p-3 font-medium text-red-800">
        {{ data.pickup.message || `${data.name} ne ramasse pas à ce point de départ.` }}
      </p>
      <p v-else-if="!data.pickup" class="explain-detail card p-3">Choisissez la commune de votre point de départ pour voir les prix.</p>
      <template v-else>
        <p class="flex items-center gap-1.5 rounded-lg bg-emerald-50 px-3 py-2 text-xs font-semibold text-emerald-900">✓ Ramasse à {{ data.pickup.zone }}</p>
        <ul class="max-h-[50vh] divide-y divide-slate-100 overflow-y-auto rounded-lg border border-slate-200">
          <li v-for="l in data.lines" :key="l.zone" class="flex items-center justify-between gap-3 px-3 py-2.5">
            <span class="min-w-0 flex-1" :class="{ 'pl-3 text-slate-600': l.zone.includes('›') }">{{ l.zone }}<span v-if="l.is_shipping" class="ml-1.5 text-xs text-slate-500">expédition</span></span>
            <span v-if="l.price !== null" class="shrink-0 font-semibold tabular-nums">{{ money(l.price) }}</span>
            <span v-else class="shrink-0 text-xs text-slate-500">non défini</span>
          </li>
          <li v-if="!data.lines.length" class="px-3 py-3 text-slate-500">Aucune destination pour l'instant.</li>
        </ul>
        <p class="explain-detail">{{ data.connected ? 'Vos prix chez cette entreprise, donnés par elle.' : 'Prix d\'un nouveau marchand, appliqués après la connexion.' }}</p>
      </template>
    </template>
  </div>
</template>
