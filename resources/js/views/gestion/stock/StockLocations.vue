<script setup>
import { computed, defineAsyncComponent, onMounted, ref } from 'vue'
import Alert from '../../../components/Alert.vue'
import Field from '../../../components/Field.vue'
import Modal from '../../../components/Modal.vue'
import DeparturePlace from '../../../components/DeparturePlace.vue'
import StockTabs from '../../../components/StockTabs.vue'
import http, { errorMessage, fieldErrors } from '../../../lib/http'

const locations = ref([])
const editing = ref(null)
const errors = ref({})
const error = ref('')
const busy = ref(false)

async function load() {
  locations.value = (await http.get('/stock/locations')).data.data
}
onMounted(load)

function open(location) {
  errors.value = {}
  error.value = ''
  editing.value = location
    ? { ...location }
    : { name: '', type: 'warehouse', address: '', place: null, landmark: '', latitude: null, longitude: null, phone: '', is_pickup_point: false, fulfills_online_orders: true, priority: locations.value.length, is_active: true }
}

// Épingle sur la carte : point de départ du livreur
const MapView = defineAsyncComponent(() => import('../../../components/MapView.vue'))
const pin = computed(() => (editing.value?.latitude != null ? [{ lat: editing.value.latitude, lng: editing.value.longitude, kind: 'pin', title: editing.value.name }] : []))
const locating = ref(false)
function setPin({ lat, lng }) {
  editing.value.latitude = lat
  editing.value.longitude = lng
}
function useMyPosition() {
  if (!navigator.geolocation) return (error.value = 'Cet appareil ne donne pas sa position.')
  locating.value = true
  navigator.geolocation.getCurrentPosition(({ coords }) => {
    setPin({ lat: +coords.latitude.toFixed(6), lng: +coords.longitude.toFixed(6) })
    locating.value = false
  }, () => {
    locating.value = false
    error.value = 'Position refusée : autorisez la localisation pour ce site, ou touchez la carte.'
  }, { enableHighAccuracy: true, timeout: 20000 })
}

async function save() {
  busy.value = true
  errors.value = {}
  try {
    const body = { ...editing.value, place_id: editing.value.place?.id ?? null }
    if (editing.value.id) await http.put(`/stock/locations/${editing.value.id}`, body)
    else await http.post('/stock/locations', body)
    editing.value = null
    await load()
  } catch (e) {
    errors.value = fieldErrors(e)
    if (!Object.keys(errors.value).length) error.value = errorMessage(e)
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <div class="space-y-4">
    <StockTabs />
    <div class="flex items-center justify-between gap-3">
      <p class="text-sm text-slate-600">Où se trouve votre marchandise : boutique, entrepôt, domicile… Le stock est suivi pour chacun.</p>
      <button class="btn-brand shrink-0" @click="open(null)">+ Emplacement</button>
    </div>
    <div class="card">
      <ul class="divide-y divide-slate-100">
        <li v-for="l in locations" :key="l.id">
          <button class="flex w-full items-center gap-3 px-4 py-3 text-left text-sm hover:bg-slate-50" :class="{ 'opacity-60': !l.is_active }" @click="open(l)">
            <span class="min-w-0 flex-1">
              <span class="block font-medium">{{ l.name }}</span>
              <span class="block text-slate-500">{{ l.type_label }}{{ l.place ? ` · ${l.place.label}` : '' }}{{ l.address ? ` · ${l.address}` : '' }}{{ l.is_pickup_point ? ' · retrait possible' : '' }}</span>
            </span>
            <span class="text-right">
              <span class="block font-medium">{{ l.units }} article(s)</span>
              <span v-if="!l.is_active" class="block text-xs text-slate-500">Désactivé</span>
            </span>
          </button>
        </li>
      </ul>
    </div>

    <Modal v-if="editing" :title="editing.id ? editing.name : 'Nouvel emplacement'" @close="editing = null">
      <form class="space-y-4" @submit.prevent="save">
        <Alert v-if="error">{{ error }}</Alert>
        <Field id="l-name" label="Nom" :error="errors.name">
          <input id="l-name" v-model="editing.name" class="input" maxlength="80" placeholder="Entrepôt Yopougon" required />
        </Field>
        <Field id="l-type" label="Type">
          <select id="l-type" v-model="editing.type" class="input">
            <option value="shop">Boutique</option>
            <option value="warehouse">Entrepôt</option>
            <option value="home">Domicile</option>
          </select>
        </Field>
        <Field id="l-address" label="Adresse">
          <input id="l-address" v-model="editing.address" class="input" maxlength="500" />
        </Field>
        <Field id="l-place" label="Commune" hint="Point de départ de vos colis : les entreprises de livraison donnent leurs prix depuis cette commune.">
          <DeparturePlace id="l-place" v-model="editing.place" />
        </Field>
        <Field id="l-landmark" label="Point de repère">
          <input id="l-landmark" v-model="editing.landmark" class="input" maxlength="200" />
        </Field>
        <div class="space-y-2">
          <p class="label">Position sur la carte <span class="font-normal text-slate-400">(départ du livreur)</span></p>
          <div class="h-48"><MapView :points="pin" pick @pick="setPin" /></div>
          <div class="flex flex-wrap gap-2">
            <button type="button" class="btn-secondary px-3 py-1.5 text-sm" :disabled="locating" @click="useMyPosition">{{ locating ? 'Position…' : '📍 Utiliser ma position' }}</button>
            <button v-if="editing.latitude != null" type="button" class="btn-ghost px-3 py-1.5 text-sm" @click="editing.latitude = null; editing.longitude = null">Effacer</button>
          </div>
          <p class="explain-detail">Touchez la carte pour placer ou déplacer l'épingle.</p>
          <p v-if="errors.latitude" class="text-sm text-red-600">{{ errors.latitude }}</p>
        </div>
        <label class="flex items-center gap-2 text-sm"><input v-model="editing.is_pickup_point" type="checkbox" class="h-4 w-4 accent-emerald-700" /> Les clients peuvent y retirer leurs commandes</label>
        <label class="flex items-center gap-2 text-sm"><input v-model="editing.fulfills_online_orders" type="checkbox" class="h-4 w-4 accent-emerald-700" /> Prépare les commandes en ligne</label>
        <label v-if="editing.id" class="flex items-center gap-2 text-sm"><input v-model="editing.is_active" type="checkbox" class="h-4 w-4 accent-emerald-700" /> Actif</label>
        <p v-if="errors.is_active" class="text-sm text-red-600">{{ errors.is_active }}</p>
        <button class="btn-brand w-full" :disabled="busy">Enregistrer</button>
      </form>
    </Modal>
  </div>
</template>
