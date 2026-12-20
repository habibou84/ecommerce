<script setup>
import { computed, onMounted, reactive, ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import Alert from '../../../components/Alert.vue'
import CarrierArrivals from '../../../components/CarrierArrivals.vue'
import CarrierTariffs from '../../../components/CarrierTariffs.vue'
import Icon from '../../../components/Icon.vue'
import Field from '../../../components/Field.vue'
import Modal from '../../../components/Modal.vue'
import DeliveryTabs from '../../../components/DeliveryTabs.vue'
import http, { errorMessage, fieldErrors } from '../../../lib/http'
import { formatDateTime } from '../../../lib/format'

const carriers = ref(null)
const locations = ref([])
const error = ref('')
const notice = ref('')
const modal = ref(null) // 'connect' | 'zones' | 'stock'
const kind = ref('delivery_app')
const form = reactive({ address: '', api_key: '', name: '', phone: '' })
const errors = ref({})
const busy = ref(false)
const current = ref(null)
const zones = ref(null)
const zoneFilter = ref('unmapped')
const stock = ref(null)
// Ouvert depuis l'alerte « stock bas » (?depot=…) : l'annonce du dépôt est déjà ouverte
const announceNow = ref(false)
// Statistiques tenues par l'entreprise pour cette boutique (7, 30 ou 90 derniers jours)
const report = ref(null)
const reportDays = ref(30)
async function openReport(carrier, days = 30) {
  current.value = carrier
  reportDays.value = days
  report.value = null
  error.value = ''
  modal.value = 'report'
  try {
    report.value = (await http.get(`/carriers/${carrier.id}/report`, { params: { days } })).data.data
  } catch (e) {
    error.value = errorMessage(e)
  }
}
// Réglages de la boutique chez l'entreprise : lieu de ramassage par défaut et rythme du point qu'elle envoie
const company = ref(null)
const pickupForm = reactive({ address: '', landmark: '' })
const scheduleForm = reactive({ phone: '', daily: { active: false, send_time: '19:00' }, weekly: { active: false, send_time: '19:00', weekday: 1 } })
const located = ref(null)
const saved = ref('')
const WEEKDAYS = ['Lundi', 'Mardi', 'Mercredi', 'Jeudi', 'Vendredi', 'Samedi', 'Dimanche']
function fillPickup(pickup) {
  company.value.pickup = pickup
  pickupForm.address = pickup.address ?? ''
  pickupForm.landmark = pickup.landmark ?? ''
}
function fillSchedule(schedule) {
  company.value.schedule = schedule
  scheduleForm.phone = schedule.phone ?? ''
  for (const key of ['daily', 'weekly']) {
    const r = schedule.reports?.[key] ?? {}
    Object.assign(scheduleForm[key], { active: !!r.active, send_time: r.send_time ?? '19:00', ...(key === 'weekly' ? { weekday: r.weekday ?? 1 } : {}) })
  }
}
async function openCompany(carrier) {
  current.value = carrier
  company.value = null
  located.value = null
  error.value = ''
  saved.value = ''
  modal.value = 'company'
  try {
    company.value = (await http.get(`/carriers/${carrier.id}/company-settings`)).data.data
    if (company.value.pickup) fillPickup(company.value.pickup)
    if (company.value.schedule) fillSchedule(company.value.schedule)
  } catch (e) {
    error.value = errorMessage(e)
  }
}
async function sendPickup(body, done) {
  busy.value = true
  error.value = ''
  saved.value = ''
  try {
    fillPickup((await http.put(`/carriers/${current.value.id}/pickup-location`, body)).data.data)
    saved.value = done
  } catch (e) {
    error.value = errorMessage(e)
  } finally {
    busy.value = false
  }
}
const savePickup = () => sendPickup({ address: pickupForm.address, landmark: pickupForm.landmark }, 'Adresse de ramassage enregistrée.')
function sendPosition() {
  if (!navigator.geolocation) {
    error.value = 'Cet appareil ne donne pas sa position.'
    return
  }
  busy.value = true
  navigator.geolocation.getCurrentPosition(
    (p) => {
      located.value = { lat: p.coords.latitude, lng: p.coords.longitude, accuracy: Math.round(p.coords.accuracy) }
      sendPickup(located.value, 'Position de ramassage enregistrée.')
    },
    () => {
      busy.value = false
      error.value = 'Position refusée ou introuvable. Autorisez la position puis réessayez.'
    },
    { enableHighAccuracy: true, timeout: 15000 },
  )
}
const confirmZone = () => sendPickup({ ...located.value, zone_id: company.value.pickup.detected_zone.id }, 'Zone de ramassage changée.')
async function saveSchedule() {
  busy.value = true
  error.value = ''
  saved.value = ''
  try {
    const body = { phone: scheduleForm.phone || null, reports: { daily: { ...scheduleForm.daily }, weekly: { ...scheduleForm.weekly } } }
    fillSchedule((await http.put(`/carriers/${current.value.id}/report-schedule`, body)).data.data)
    saved.value = 'Rythme du point enregistré.'
  } catch (e) {
    error.value = errorMessage(e)
  } finally {
    busy.value = false
  }
}
const pct = (v) => (v === null || v === undefined ? '—' : `${Math.round(v)} %`)
const duration = (m) => (m === null || m === undefined ? '—' : m < 60 ? `${m} min` : m < 1440 ? `${Math.round(m / 60)} h` : `${Math.round(m / 1440)} j`)

async function load() {
  try {
    carriers.value = (await http.get('/carriers')).data.data
  } catch (e) {
    error.value = errorMessage(e)
  }
}

// Annuaire de Jibiat : entreprises de livraison avec leurs vrais chiffres, connexion en un clic
const route = useRoute()
const router = useRouter()
const directory = ref(null)
// Entreprise qui a invité la boutique : en premier, les autres seulement à la demande (aucun démarchage)
const partner = computed(() => directory.value?.find((d) => d.partner) ?? null)
const showOthers = ref(false)
const shownDirectory = computed(() => (partner.value && !showOthers.value ? [partner.value] : directory.value ?? []))
const directoryAvailable = ref(true)
const connecting = ref(null)
const percent = (rate) => (rate === null || rate === undefined ? '—' : `${Math.round(rate * 100)} %`)
const hours = (h) => (h === null || h === undefined ? '—' : `${Math.round(h)} h`)
const money = (amount) => (amount === null || amount === undefined ? '—' : `${new Intl.NumberFormat('fr-FR').format(amount)} F`)

// Liste compacte : une seule entreprise ouverte à la fois, dans chaque liste
const openCarrier = ref(null)
const openDirectory = ref(null)
const needsAttention = (c) => c.status !== 'active' || Boolean(c.unmapped_count) || Boolean(c.last_error)
function summary(c) {
  if (c.unmapped_count) return `${c.unmapped_count} lieu(x) sans zone`
  return c.driver === 'delivery_app' ? `${c.zones_count} zones` : 'Par WhatsApp'
}
function technical(c) {
  if (c.driver !== 'delivery_app') return `Sans API${c.contact_phone ? ` · ${c.contact_phone}` : ''} : vous mettez le statut à jour vous-même.`
  return `Compte ${c.merchant_name ?? ''} · clé ${c.api_key_prefix}…${c.webhook_auto ? ' · statuts reçus en direct' : ''}`
}
// Résultats en une ligne courte (le détail complet s'ouvre au toucher)
function shortStats(d) {
  const parts = d.stats.success_rate === null ? ['Nouvelle'] : [percent(d.stats.success_rate), hours(d.stats.average_delivery_hours)]
  if (d.price_from !== null && d.price_from !== undefined) parts.push(`dès ${money(d.price_from)}`)
  // Espaces insécables : « dès 1 500 F » passe à la ligne en entier, jamais coupé
  return parts.map((part) => part.replace(/\s/g, '\u00a0')).join(' · ')
}
// Demande de compte envoyée à l'entreprise, pas encore aboutie
const waiting = (d) => Boolean(d.direct && d.request && ['pending', 'confirmation'].includes(d.request.status))

async function loadDirectory() {
  try {
    const { data } = await http.get('/carriers/directory')
    directory.value = data.data
    directoryAvailable.value = data.available
  } catch {
    directory.value = []
    directoryAvailable.value = false
  }
}

async function connectFromDirectory(company) {
  connecting.value = company.slug
  error.value = ''
  try {
    const { data } = await http.post('/carriers/connect/start', { slug: company.slug })
    window.location.assign(data.data.url)
  } catch (e) {
    error.value = errorMessage(e)
    connecting.value = null
  }
}

// Connexion directe (en un clic, sans quitter Jibiat Marchand) : compte ouvert tout de suite, ou demande envoyée
async function workWith(company) {
  connecting.value = company.slug
  error.value = ''
  notice.value = ''
  try {
    const { data } = await http.post('/carriers/connect/direct', { slug: company.slug })
    applyRequest(company, data.data)
  } catch (e) {
    error.value = errorMessage(e)
  } finally {
    connecting.value = null
  }
}

async function refreshRequest(company) {
  connecting.value = company.slug
  try {
    const { data } = await http.post(`/carriers/requests/${company.request.id}/refresh`)
    applyRequest(company, data.data)
  } catch (e) {
    error.value = errorMessage(e)
  } finally {
    connecting.value = null
  }
}

async function cancelRequest(company) {
  if (!confirm(`Annuler votre demande chez ${company.name} ?`)) return
  try {
    const { data } = await http.delete(`/carriers/requests/${company.request.id}`)
    company.request = { ...company.request, status: data.data.status }
  } catch (e) {
    error.value = errorMessage(e)
  }
}

function applyRequest(company, request) {
  company.request = request
  if (request.status === 'connected') {
    notice.value = `${company.name} a ouvert votre compte : vos commandes peuvent lui être confiées en un clic.`
    company.connected = true
    load()
    if (request.connection?.unmapped_count) openZones(request.connection)
  } else if (request.status === 'pending') {
    notice.value = `Demande envoyée à ${company.name} : vous serez connecté dès qu'elle ouvre votre compte.`
  } else if (request.status === 'confirmation') {
    notice.value = `Vous avez déjà un compte chez ${company.name} : confirmez sur WhatsApp, la connexion se fera aussitôt.`
  }
}

// Retour de la page « Connecter » de l'entreprise : code à échanger, demande envoyée ou refus
async function finishReturn() {
  const { code, state, error: refused } = route.query
  if (!state) return
  const query = { ...route.query }
  delete query.code
  delete query.state
  delete query.error
  router.replace({ query })
  if (refused === 'request_pending') {
    notice.value = 'Demande envoyée : l\'entreprise de livraison vous contacte pour ouvrir votre compte. Une fois ouvert, revenez ici et touchez de nouveau « Connecter ».'
    return
  }
  if (refused || !code) {
    error.value = 'Connexion annulée.'
    return
  }
  busy.value = true
  try {
    const { data } = await http.post('/carriers/connect/finish', { state, code })
    notice.value = `${data.data.name} est connecté : vos commandes peuvent lui être confiées en un clic.`
    await load()
    if (data.data.unmapped_count) openZones(data.data)
  } catch (e) {
    error.value = errorMessage(e)
  } finally {
    busy.value = false
  }
}

onMounted(async () => {
  await finishReturn()
  await load()
  loadDirectory()
  try {
    locations.value = (await http.get('/stock/locations')).data.data
  } catch {
    locations.value = []
  }
  const fromAlert = route.query.depot && (carriers.value ?? []).find((c) => String(c.id) === String(route.query.depot))
  if (fromAlert) openStock(fromAlert, true)
})

function openConnect() {
  Object.assign(form, { address: '', api_key: '', name: '', phone: '' })
  errors.value = {}
  error.value = ''
  modal.value = 'connect'
}

async function connect() {
  busy.value = true
  errors.value = {}
  error.value = ''
  try {
    const { data } = kind.value === 'delivery_app'
      ? await http.post('/carriers/delivery-app', { address: form.address, api_key: form.api_key })
      : await http.post('/carriers/manual', { name: form.name, phone: form.phone || null })
    modal.value = null
    await load()
    notice.value = `${data.data.name} est connecté.`
    if (data.data.unmapped_count) openZones(data.data)
  } catch (e) {
    errors.value = fieldErrors(e)
    if (!Object.keys(errors.value).length) error.value = errorMessage(e)
  } finally {
    busy.value = false
  }
}

async function save(carrier, patch) {
  try {
    const { data } = await http.patch(`/carriers/${carrier.id}`, patch)
    Object.assign(carrier, data.data)
  } catch (e) {
    error.value = errorMessage(e)
  }
}

async function sync(carrier) {
  busy.value = true
  try {
    const { data } = await http.post(`/carriers/${carrier.id}/sync`)
    Object.assign(carrier, data.data)
    notice.value = `${carrier.name} : zones à jour, ${data.updated} livraison(s) mise(s) à jour.`
  } catch (e) {
    error.value = errorMessage(e)
  } finally {
    busy.value = false
  }
}

async function disconnect(carrier) {
  if (!confirm(`Déconnecter ${carrier.name} ? Les livraisons en cours ne seront plus suivies.`)) return
  await http.delete(`/carriers/${carrier.id}`)
  await load()
}

// Tarifs d'une entreprise de Jibiat depuis le point de départ : annuaire (avant la connexion) ou entreprise connectée
const tariffsOf = ref(null)
function openTariffs(target) {
  tariffsOf.value = target
  modal.value = 'tariffs'
}
function connectFromTariffs() {
  const d = tariffsOf.value.directory
  modal.value = null
  d.direct ? workWith(d) : connectFromDirectory(d)
}

async function openZones(carrier) {
  // Entreprise de Jibiat : ses tarifs se lisent chez elle, rien à saisir ici
  if (carrier.driver === 'delivery_app') return openTariffs({ name: carrier.name, carrierId: carrier.id })
  current.value = carrier
  zones.value = null
  modal.value = 'zones'
  zones.value = (await http.get(`/carriers/${carrier.id}/zones`)).data.data
}
// Grille de tarifs : prix payé par le client pour chaque zone (entreprise sans API : zones créées ici)
const newZone = ref({ name: '', fee: '' })
async function addZone() {
  busy.value = true
  error.value = ''
  try {
    await http.post(`/carriers/${current.value.id}/tariff-zones`, { name: newZone.value.name, fee: Number(newZone.value.fee) })
    newZone.value = { name: '', fee: '' }
    zones.value = (await http.get(`/carriers/${current.value.id}/zones`)).data.data
  } catch (e) {
    error.value = errorMessage(e)
  } finally {
    busy.value = false
  }
}
async function saveZone(zone, changes) {
  error.value = ''
  try {
    Object.assign(zone, (await http.patch(`/carrier-zones/${zone.id}`, changes)).data.data)
  } catch (e) {
    error.value = errorMessage(e)
  }
}
async function removeZone(zone) {
  if (!confirm(`Supprimer la zone « ${zone.label} » ? Ses quartiers ne seront plus couverts.`)) return
  await http.delete(`/carrier-zones/${zone.id}`)
  zones.value = (await http.get(`/carriers/${current.value.id}/zones`)).data.data
}
const shownPlaces = computed(() => (zones.value?.places ?? []).filter((p) => zoneFilter.value === 'all' || !p.carrier_zone_id))

async function saveZones() {
  busy.value = true
  try {
    await http.put(`/carriers/${current.value.id}/zones`, {
      mappings: zones.value.places.filter((p) => p.changed).map((p) => ({ place_id: p.place_id, carrier_zone_id: p.carrier_zone_id })),
    })
    modal.value = null
    await load()
  } catch (e) {
    error.value = errorMessage(e)
  } finally {
    busy.value = false
  }
}

// Derniers mouvements chez l'entreprise (null : elle ne les donne pas) et déclaration d'une variante avant dépôt
const movements = ref(null)
const declaring = ref(null)
async function declare(v) {
  declaring.value = v.variant_id
  error.value = ''
  try {
    await http.post(`/carriers/${current.value.id}/stock/products`, { variant_id: v.variant_id })
    await openStock(current.value)
  } catch (e) {
    error.value = errorMessage(e)
  } finally {
    declaring.value = null
  }
}

async function openStock(carrier, announce = false) {
  current.value = carrier
  announceNow.value = announce
  stock.value = null
  movements.value = null
  error.value = ''
  modal.value = 'stock'
  try {
    stock.value = (await http.get(`/carriers/${carrier.id}/stock`)).data.data
    http.get(`/carriers/${carrier.id}/stock/movements`).then(({ data }) => { movements.value = data.supported ? data.data : null }).catch(() => { movements.value = null })
  } catch (e) {
    error.value = errorMessage(e)
  }
}

async function linkHub(hub) {
  await http.post(`/carriers/${current.value.id}/hubs`, { remote_hub_id: hub.remote_id })
  await openStock(current.value)
  locations.value = (await http.get('/stock/locations')).data.data
}

const copy = (text) => navigator.clipboard?.writeText(text)
</script>

<template>
  <div class="space-y-4">
    <DeliveryTabs />
    <Alert v-if="error && !modal">{{ error }}</Alert>
    <Alert v-if="notice" tone="success">{{ notice }}</Alert>

    <!-- Une ligne par entreprise ; les réglages ne s'ouvrent qu'au toucher (écran lisible sur téléphone) -->
    <section class="space-y-3">
      <div class="flex items-center justify-between gap-3">
        <h2 class="text-base font-semibold">Vos entreprises<span v-if="carriers?.length" class="text-slate-500"> · {{ carriers.length }}</span></h2>
        <button class="btn-secondary shrink-0" @click="openConnect">+ Ajouter</button>
      </div>
      <p v-if="carriers && !carriers.length" class="card explain-detail p-4">
        <b class="explain block">Aucune entreprise connectée.</b>Choisissez-en une ci-dessous : « Connecter ».
      </p>
      <div v-else-if="carriers" class="card divide-y divide-slate-200 overflow-hidden text-sm">
        <article v-for="c in carriers" :key="c.id">
          <button type="button" class="flex min-h-16 w-full items-center gap-3 px-3.5 py-2.5 text-left" :aria-expanded="openCarrier === c.id" @click="openCarrier = openCarrier === c.id ? null : c.id">
            <span class="grid h-10 w-10 shrink-0 place-items-center rounded-lg bg-slate-900 font-bold text-white" aria-hidden="true">{{ c.name.slice(0, 1).toUpperCase() }}</span>
            <span class="min-w-0 flex-1">
              <span class="block truncate text-sm font-semibold">{{ c.name }}</span>
              <span class="block truncate text-xs text-slate-500">
                <span class="mr-1.5 inline-block h-2 w-2 rounded-full" :class="needsAttention(c) ? 'bg-amber-600' : 'bg-emerald-600'" aria-hidden="true"></span>
                <span class="font-semibold" :class="needsAttention(c) ? 'text-amber-800' : 'text-emerald-800'">{{ needsAttention(c) ? 'À compléter' : 'Connectée' }}</span>
                · {{ summary(c) }}
              </span>
            </span>
            <Icon name="chevron" :size="18" class="shrink-0 text-slate-500" :class="openCarrier === c.id ? '-rotate-90' : 'rotate-90'" />
          </button>

          <div v-if="openCarrier === c.id" class="space-y-3 px-3.5 pb-3.5 pt-1">
            <span v-if="c.partner" class="inline-block rounded-full bg-sky-100 px-2 py-0.5 text-xs font-semibold text-sky-800">Votre entreprise · vous a invité</span>
            <Alert v-if="c.last_error" tone="warning">{{ c.last_error }}</Alert>
            <button v-if="c.unmapped_count && c.driver !== 'delivery_app'" type="button" class="block min-h-11 w-full rounded-lg bg-amber-50 px-3 py-2.5 text-left text-xs text-amber-900" @click="openZones(c)">
              {{ c.unmapped_count }} lieu(x) sans zone : pas de livraison là-bas. <span class="font-semibold underline">Compléter</span>
            </button>
            <div v-if="c.driver === 'delivery_app' && !c.webhook_auto" class="rounded-lg bg-amber-50 p-2.5 text-xs text-amber-900">
              <b class="block">Recevez les statuts en direct.</b>Déclarez cette adresse dans Delivery App (Profil › Intégrations › Webhooks), puis collez le secret :
              <code class="block break-all py-1">{{ c.webhook_url }}</code>
              <button class="underline" @click="copy(c.webhook_url)">Copier</button>
              <input class="input mt-2" placeholder="Secret whsec_…" @change="save(c, { webhook_secret: $event.target.value })" />
              <span>En attendant, les statuts sont relus toutes les 10 minutes.</span>
            </div>

            <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
              <Field :id="`payer-${c.id}`" label="Livraison payée par">
                <select :id="`payer-${c.id}`" :value="c.settings.fee_payer" class="input min-w-0" @change="save(c, { fee_payer: $event.target.value })">
                  <option value="store">Vous (le client paie le montant de la commande)</option>
                  <option value="customer">Le client (tarif de l'entreprise)</option>
                </select>
              </Field>
              <Field :id="`origin-${c.id}`" label="Ramassage par défaut">
                <select :id="`origin-${c.id}`" :value="c.settings.pickup_location_id" class="input min-w-0" @change="save(c, { pickup_location_id: $event.target.value ? Number($event.target.value) : null })">
                  <option value="">Emplacement de la commande</option>
                  <option v-for="l in locations" :key="l.id" :value="l.id">{{ l.name }}</option>
                </select>
              </Field>
            </div>

            <div class="divide-y divide-slate-200 overflow-hidden rounded-xl border border-slate-200 font-medium">
              <button type="button" class="flex min-h-11 w-full items-center justify-between gap-3 px-3 text-left" @click="openZones(c)">
                {{ c.driver === 'delivery_app' ? 'Tarifs' : 'Zones et tarifs' }} <span class="font-normal text-slate-500"><template v-if="c.zones_count != null && c.driver !== 'delivery_app'">{{ c.zones_count }} zones </template>›</span>
              </button>
              <template v-if="c.driver === 'delivery_app'">
                <button type="button" class="flex min-h-11 w-full items-center justify-between gap-3 px-3 text-left" @click="openStock(c)">
                  Stock chez l'entreprise <span class="font-normal text-slate-500">›</span>
                </button>
                <button type="button" class="flex min-h-11 w-full items-center justify-between gap-3 px-3 text-left" @click="openReport(c)">
                  Statistiques <span class="font-normal text-slate-500">›</span>
                </button>
                <button type="button" class="flex min-h-11 w-full items-center justify-between gap-3 px-3 text-left" @click="openCompany(c)">
                  Ramassage et point <span class="font-normal text-slate-500">›</span>
                </button>
                <button type="button" class="flex min-h-11 w-full items-center justify-between gap-3 px-3 text-left disabled:opacity-50" :disabled="busy" @click="sync(c)">
                  Synchroniser <span v-if="c.last_synced_at" class="truncate text-xs font-normal text-slate-500">{{ formatDateTime(c.last_synced_at) }}</span>
                </button>
              </template>
            </div>

            <div class="flex items-center justify-between gap-3">
              <p class="min-w-0 flex-1 break-words text-xs text-slate-500">{{ technical(c) }}</p>
              <button class="btn-ghost shrink-0 px-2 text-red-700" @click="disconnect(c)">Déconnecter</button>
            </div>
          </div>
        </article>
      </div>
    </section>

    <section class="space-y-3">
      <div>
        <h2 class="text-base font-semibold">Trouver une entreprise</h2>
        <p class="text-sm text-slate-600">Elles livrent avec Jibiat : résultats sur 90 jours.</p>
      </div>
      <p v-if="directory === null" class="text-sm text-slate-500">Chargement de l'annuaire…</p>
      <p v-else-if="!directoryAvailable" class="explain-detail card p-4">Annuaire indisponible. Connectez-vous avec une clé API (« + Ajouter »).</p>
      <p v-else-if="!directory.length" class="explain-detail card p-4">Aucune entreprise dans l'annuaire pour l'instant.</p>
      <template v-else>
      <!-- L'entreprise qui a invité la boutique est connectée dès l'inscription : ce rappel n'est qu'un secours,
           et il se tait tant qu'une demande est en cours chez elle (la ligne dit déjà « Demande envoyée ») -->
      <p v-if="partner && !partner.connected && !waiting(partner)" class="rounded-lg bg-sky-50 p-3 text-sm text-sky-900">
        Connectez <strong>{{ partner.name }}</strong> en un clic.
      </p>
      <div class="card divide-y divide-slate-200 overflow-hidden text-sm">
        <article v-for="d in shownDirectory" :key="d.slug">
          <div class="flex items-center gap-2 pr-3">
            <button type="button" class="flex min-h-[4.75rem] min-w-0 flex-1 items-center gap-3 py-2.5 pl-3.5 text-left" :aria-expanded="openDirectory === d.slug" @click="openDirectory = openDirectory === d.slug ? null : d.slug">
              <img v-if="d.logo_url" :src="d.logo_url" alt="" class="h-10 w-10 shrink-0 rounded-lg object-contain">
              <span v-else class="grid h-10 w-10 shrink-0 place-items-center rounded-lg bg-slate-900 font-bold text-white" aria-hidden="true">{{ d.name.slice(0, 1).toUpperCase() }}</span>
              <span class="min-w-0 flex-1">
                <span class="block truncate text-sm font-semibold">{{ d.name }}</span>
                <span class="block truncate text-xs text-slate-500">{{ d.cities.join(', ') || 'Côte d\'Ivoire' }}<template v-if="d.ships_inland"> · vers l'intérieur</template></span>
                <span class="block text-xs font-medium">{{ shortStats(d) }}</span>
              </span>
            </button>
            <span v-if="d.connected" class="flex shrink-0 items-center gap-1 text-xs font-semibold text-emerald-800"><Icon name="check" :size="16" />Connectée</span>
            <span v-else-if="waiting(d)" class="shrink-0 text-xs font-semibold text-amber-800">En attente</span>
            <button v-else-if="d.direct" class="btn-brand shrink-0 px-3.5" :disabled="connecting === d.slug || busy" @click="workWith(d)">{{ connecting === d.slug ? 'Envoi…' : 'Connecter' }}</button>
            <button v-else class="btn-brand shrink-0 px-3.5" :disabled="connecting === d.slug || busy" @click="connectFromDirectory(d)">{{ connecting === d.slug ? 'Ouverture…' : 'Connecter' }}</button>
          </div>

          <!-- Demande en cours ou refusée : toujours visible, sans avoir à ouvrir la ligne -->
          <div v-if="!d.connected && waiting(d)" class="space-y-2 px-3.5 pb-3">
            <p class="rounded-lg bg-amber-50 p-2 text-xs text-amber-900">
              <template v-if="d.request.status === 'confirmation'">Confirmez sur WhatsApp : vous avez déjà un compte chez {{ d.name }}.</template>
              <template v-else>Demande envoyée : {{ d.name }} doit ouvrir votre compte<template v-if="d.request.decide_before"> (réponse avant le {{ new Date(d.request.decide_before).toLocaleString('fr-FR', { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' }) }})</template>.</template>
            </p>
            <div class="flex gap-2">
              <button class="btn-ghost flex-1" :disabled="connecting === d.slug" @click="refreshRequest(d)">{{ connecting === d.slug ? '…' : 'Actualiser' }}</button>
              <button class="btn-ghost flex-1 text-red-700" @click="cancelRequest(d)">Annuler</button>
            </div>
          </div>
          <p v-else-if="!d.connected && d.direct && d.request && ['declined', 'expired', 'failed'].includes(d.request.status)" class="mx-3.5 mb-3 rounded-lg bg-red-50 p-2 text-xs text-red-800">
            {{ d.request.status === 'expired' ? `${d.name} n'a pas répondu à temps.` : d.request.status === 'failed' ? 'Compte ouvert, mais la connexion a échoué.' : `${d.name} n'a pas ouvert votre compte.` }}<template v-if="d.request.reason">{{ ` ${d.request.reason}` }}</template>
          </p>

          <div v-if="openDirectory === d.slug" class="space-y-2.5 px-3.5 pb-3.5">
            <span v-if="d.partner" class="inline-block rounded-full bg-sky-100 px-2 py-0.5 text-xs font-semibold text-sky-800">Vous a invité</span>
            <span v-else-if="d.near" class="inline-block rounded-full bg-slate-100 px-2 py-0.5 text-xs font-semibold text-slate-900">Près de vous</span>
            <p v-if="d.pitch" class="break-words text-slate-700">{{ d.pitch }}</p>
            <dl class="grid grid-cols-3 gap-2 text-center">
              <div class="rounded-lg bg-slate-50 p-2"><dt class="text-xs text-slate-500">Réussite</dt><dd class="font-semibold">{{ percent(d.stats.success_rate) }}</dd></div>
              <div class="rounded-lg bg-slate-50 p-2"><dt class="text-xs text-slate-500">Délai moyen</dt><dd class="font-semibold">{{ hours(d.stats.average_delivery_hours) }}</dd></div>
              <div class="rounded-lg bg-slate-50 p-2"><dt class="text-xs text-slate-500">Dès</dt><dd class="font-semibold">{{ money(d.price_from) }}</dd></div>
            </dl>
            <p class="explain-detail">{{ d.stats.deliveries_90d }} colis livrés en 90 jours<template v-if="d.stats.success_rate === null"> · chiffres affichés dès 20 courses</template><template v-if="d.accepts === 'request'"> · ouverture de compte sur demande</template></p>
            <p v-if="d.direct && !d.connected" class="explain-detail">Votre compte est ouvert sans quitter Jibiat Marchand<template v-if="d.accepts === 'request'"> (validé par l'entreprise)</template>.</p>
            <button v-if="!d.connected" type="button" class="btn-ghost w-full" @click="openTariffs({ name: d.name, slug: d.slug, directory: d })">Voir ses tarifs depuis mon point de départ</button>
          </div>
        </article>
      </div>
      <p class="text-center text-xs text-slate-500">Touchez une entreprise pour voir le détail et ses tarifs.</p>
      <!-- Boutique invitée par une entreprise : les autres entreprises ne sont montrées que si on les demande -->
      <button v-if="partner && !showOthers && directory.length > 1" type="button" class="btn-ghost w-full" @click="showOthers = true">Voir les autres entreprises de l'annuaire ({{ directory.length - 1 }})</button>
      </template>
    </section>

    <Modal v-if="modal === 'connect'" title="Connecter une entreprise de livraison" @close="modal = null">
      <div class="mb-4 grid grid-cols-2 gap-2 text-sm">
        <button class="rounded-lg border p-3" :class="kind === 'delivery_app' ? 'border-emerald-600 bg-emerald-50' : 'border-slate-200'" @click="kind = 'delivery_app'">Utilise Delivery App</button>
        <button class="rounded-lg border p-3" :class="kind === 'manual' ? 'border-emerald-600 bg-emerald-50' : 'border-slate-200'" @click="kind = 'manual'">Autre (par WhatsApp)</button>
      </div>
      <form class="space-y-4" @submit.prevent="connect">
        <Alert v-if="error">{{ error }}</Alert>
        <template v-if="kind === 'delivery_app'">
          <Field id="c-address" label="Adresse de l'entreprise de livraison" :error="errors.address" hint="Par exemple rapide.jibiat.com">
            <input id="c-address" v-model="form.address" class="input" required placeholder="entreprise.jibiat.com" />
          </Field>
          <Field id="c-key" label="Clé API" :error="errors.api_key"
                 hint="Dans Delivery App : Profil › Intégrations › Nouvelle clé, avec les droits courses (lecture et création), webhooks, reversements et stock.">
            <input id="c-key" v-model="form.api_key" class="input font-mono" required placeholder="lv_…" autocomplete="off" />
          </Field>
        </template>
        <template v-else>
          <Field id="c-name" label="Nom" :error="errors.name">
            <input id="c-name" v-model="form.name" class="input" required maxlength="80" />
          </Field>
          <Field id="c-phone" label="Numéro WhatsApp" :error="errors.phone" hint="Les courses lui sont envoyées par WhatsApp ; vous mettez le statut à jour vous-même.">
            <input id="c-phone" v-model="form.phone" type="tel" class="input" />
          </Field>
        </template>
        <button class="btn-brand w-full" :disabled="busy">{{ busy ? 'Connexion…' : 'Connecter' }}</button>
      </form>
    </Modal>

    <Modal v-if="modal === 'tariffs'" :title="`Tarifs de ${tariffsOf.name}`" @close="modal = null">
      <CarrierTariffs :slug="tariffsOf.slug ?? null" :carrier-id="tariffsOf.carrierId ?? null" />
      <button v-if="tariffsOf.directory && !waiting(tariffsOf.directory)" type="button" class="btn-brand mt-4 w-full" :disabled="busy" @click="connectFromTariffs">Connecter {{ tariffsOf.name }}</button>
    </Modal>

    <Modal v-if="modal === 'zones'" :title="`Zones et tarifs de ${current.name}`" wide @close="modal = null">
      <p v-if="!zones" class="text-sm text-slate-500">Chargement…</p>
      <template v-else>
        <Alert v-if="error" class="mb-3">{{ error }}</Alert>
        <h4 class="mb-1 text-sm font-semibold">Tarifs</h4>
        <p class="mb-2 text-sm text-slate-600">
          {{ current.driver === 'delivery_app'
            ? 'Prix donné par l\'entreprise à chaque commande.'
            : 'Prix payé par le client, par zone.' }}
        </p>
        <ul class="mb-3 max-h-[30vh] divide-y divide-slate-100 overflow-y-auto rounded-lg border border-slate-200 text-sm">
          <li v-for="z in zones.zones" :key="z.id" class="flex items-center gap-2 px-3 py-2">
            <input v-if="current.driver !== 'delivery_app'" :value="z.name" class="input min-w-0 flex-1 py-1.5" :aria-label="`Nom de la zone ${z.label}`" @change="saveZone(z, { name: $event.target.value })" />
            <span v-else class="min-w-0 flex-1">{{ z.label }}</span>
            <input :value="z.fee" type="number" min="0" class="input w-28 py-1.5 text-right" placeholder="—" :aria-label="`Tarif de ${z.label}`" @change="saveZone(z, { fee: $event.target.value === '' ? null : Number($event.target.value) })" />
            <span class="text-slate-500">F</span>
            <button v-if="current.driver !== 'delivery_app'" type="button" class="btn-ghost px-2 text-red-600" :aria-label="`Supprimer ${z.label}`" @click="removeZone(z)"><Icon name="close" :size="16" /></button>
          </li>
          <li v-if="!zones.zones.length" class="explain-detail px-3 py-3">Pas encore de zone : l'entreprise est proposée partout, aux frais de vos propres zones.</li>
        </ul>
        <form v-if="current.driver !== 'delivery_app'" class="mb-5 flex flex-wrap gap-2" @submit.prevent="addZone">
          <input v-model="newZone.name" class="input min-w-0 flex-1" placeholder="Zone (ex. Cocody, Yopougon…)" required maxlength="120" />
          <input v-model="newZone.fee" class="input w-32" type="number" min="0" placeholder="Tarif (F)" required />
          <button class="btn-secondary" :disabled="busy"><Icon name="plus" :size="16" />Ajouter</button>
        </form>
        <h4 class="mb-1 text-sm font-semibold">Quartiers couverts</h4>
        <p class="mb-3 text-sm text-slate-600">La zone de l'entreprise pour chaque quartier. Sans zone : pas de livraison.</p>
        <div class="mb-3 flex gap-2 text-sm">
          <button class="rounded-full px-3 py-1" :class="zoneFilter === 'unmapped' ? 'chip-on' : 'bg-slate-100'" @click="zoneFilter = 'unmapped'">Sans zone</button>
          <button class="rounded-full px-3 py-1" :class="zoneFilter === 'all' ? 'chip-on' : 'bg-slate-100'" @click="zoneFilter = 'all'">Tous</button>
        </div>
        <ul class="max-h-[50vh] divide-y divide-slate-100 overflow-y-auto rounded-lg border border-slate-200 text-sm">
          <li v-for="p in shownPlaces" :key="p.place_id" class="flex items-center gap-3 px-3 py-2">
            <span class="min-w-0 flex-1" :class="{ 'font-medium': p.type !== 'neighborhood' }">{{ p.label }}</span>
            <select v-model="p.carrier_zone_id" class="input w-56" :aria-label="`Zone pour ${p.label}`" @change="p.changed = true">
              <option :value="null">Non couvert</option>
              <option v-for="z in zones.zones" :key="z.id" :value="z.id">{{ z.label }}</option>
            </select>
          </li>
          <li v-if="!shownPlaces.length" class="px-3 py-4 text-slate-500">Tous les lieux ont une zone.</li>
        </ul>
        <button class="btn-brand mt-4 w-full" :disabled="busy" @click="saveZones">Enregistrer</button>
      </template>
    </Modal>

    <Modal v-if="modal === 'company'" :title="`Vos réglages chez ${current.name}`" wide @close="modal = null">
      <Alert v-if="error">{{ error }}</Alert>
      <Alert v-if="saved" tone="success">{{ saved }}</Alert>
      <p v-if="!company && !error" class="text-sm text-slate-500">Lecture de vos réglages chez l'entreprise…</p>
      <p v-else-if="company && !company.supported" class="text-sm text-slate-500">Cette entreprise ne donne pas ces réglages.</p>
      <template v-else-if="company">
        <section v-if="company.pickup" class="space-y-3">
          <h4 class="text-sm font-semibold">Lieu de ramassage par défaut</h4>
          <p class="text-sm text-slate-600">Où le livreur vient chercher vos colis quand la course ne dit pas autre chose.</p>
          <Field id="cp-address" label="Adresse">
            <input id="cp-address" v-model="pickupForm.address" class="input" maxlength="255" />
          </Field>
          <Field id="cp-landmark" label="Repère">
            <input id="cp-landmark" v-model="pickupForm.landmark" class="input" maxlength="255" placeholder="Face à la pharmacie…" />
          </Field>
          <p class="text-sm text-slate-600">
            Zone : <strong>{{ company.pickup.zone?.name ?? 'pas encore choisie' }}</strong> ·
            {{ company.pickup.located_at ? `position envoyée le ${formatDateTime(company.pickup.located_at)}` : 'aucune position envoyée' }}
          </p>
          <div v-if="company.pickup.detected_zone && located" class="rounded bg-amber-50 p-3 text-sm text-amber-900">
            <p>Votre position est dans la zone {{ company.pickup.detected_zone.name }}. Les prix de l'entreprise dépendent de la zone.</p>
            <button class="btn-secondary mt-2 px-3 py-1.5" :disabled="busy" @click="confirmZone">Passer à la zone {{ company.pickup.detected_zone.name }}</button>
          </div>
          <div class="flex flex-wrap gap-2">
            <button class="btn-brand px-3 py-1.5" :disabled="busy" @click="savePickup">Enregistrer l'adresse</button>
            <button class="btn-secondary px-3 py-1.5" :disabled="busy" @click="sendPosition">Envoyer ma position actuelle</button>
          </div>
        </section>
        <section v-if="company.schedule" class="space-y-3" :class="{ 'mt-6 border-t border-slate-200 pt-5': company.pickup }">
          <h4 class="text-sm font-semibold">Point envoyé par l'entreprise</h4>
          <p class="text-sm text-slate-600">Le résumé de vos livraisons et de votre argent, envoyé sur WhatsApp.</p>
          <Field id="cs-phone" label="Numéro WhatsApp qui reçoit le point">
            <input id="cs-phone" v-model="scheduleForm.phone" class="input" inputmode="tel" maxlength="30" />
          </Field>
          <div class="flex flex-wrap items-center gap-3 text-sm">
            <label class="flex items-center gap-2"><input v-model="scheduleForm.daily.active" type="checkbox" class="h-4 w-4 accent-emerald-700" /> Chaque jour à</label>
            <input v-model="scheduleForm.daily.send_time" type="time" class="input w-32" aria-label="Heure du point quotidien" :disabled="!scheduleForm.daily.active" />
          </div>
          <div class="flex flex-wrap items-center gap-3 text-sm">
            <label class="flex items-center gap-2"><input v-model="scheduleForm.weekly.active" type="checkbox" class="h-4 w-4 accent-emerald-700" /> Chaque semaine, le</label>
            <select v-model.number="scheduleForm.weekly.weekday" class="input w-36" aria-label="Jour du point hebdomadaire" :disabled="!scheduleForm.weekly.active">
              <option v-for="(d, i) in WEEKDAYS" :key="d" :value="i + 1">{{ d }}</option>
            </select>
            <input v-model="scheduleForm.weekly.send_time" type="time" class="input w-32" aria-label="Heure du point hebdomadaire" :disabled="!scheduleForm.weekly.active" />
          </div>
          <button class="btn-brand px-3 py-1.5" :disabled="busy" @click="saveSchedule">Enregistrer le rythme</button>
        </section>
        <p v-if="!company.pickup && !company.schedule" class="text-sm text-slate-500">Cette entreprise ne donne pas encore ces réglages.</p>
      </template>
    </Modal>

    <Modal v-if="modal === 'report'" :title="`Vos livraisons chez ${current.name}`" wide @close="modal = null">
      <div class="mb-3 flex gap-2 text-sm">
        <button v-for="d in [7, 30, 90]" :key="d" class="rounded-full border px-3 py-1" :class="reportDays === d ? 'chip-on' : 'border-slate-200'" @click="openReport(current, d)">{{ d }} jours</button>
      </div>
      <Alert v-if="error">{{ error }}</Alert>
      <p v-else-if="!report" class="text-sm text-slate-500">Lecture des statistiques de l'entreprise…</p>
      <p v-else-if="!report.supported" class="text-sm text-slate-500">Cette entreprise ne donne pas de statistiques.</p>
      <template v-else>
        <dl class="grid grid-cols-2 gap-3 text-sm sm:grid-cols-4">
          <div class="rounded-lg bg-slate-50 p-3"><dt class="text-xs text-slate-500">Courses</dt><dd class="text-lg font-semibold">{{ report.summary.counts?.total ?? 0 }}</dd></div>
          <div class="rounded-lg bg-slate-50 p-3"><dt class="text-xs text-slate-500">Livrées</dt><dd class="text-lg font-semibold">{{ report.summary.counts?.delivered ?? 0 }} <span class="text-xs font-normal text-slate-500">{{ pct(report.summary.delivery_rate) }}</span></dd></div>
          <div class="rounded-lg bg-slate-50 p-3"><dt class="text-xs text-slate-500">Encaissé</dt><dd class="text-lg font-semibold">{{ money(report.summary.amounts?.collected ?? 0) }}</dd></div>
          <div class="rounded-lg bg-slate-50 p-3"><dt class="text-xs text-slate-500">Net pour vous</dt><dd class="text-lg font-semibold">{{ money(report.summary.amounts?.net_to_merchant ?? 0) }}</dd></div>
        </dl>
        <template v-if="report.deliveries">
          <h4 class="mb-2 mt-4 text-sm font-semibold">Qualité des livraisons</h4>
          <dl class="grid grid-cols-2 gap-3 text-sm sm:grid-cols-4">
            <div><dt class="text-xs text-slate-500">Au premier passage</dt><dd class="font-semibold">{{ pct(report.deliveries.first_attempt_rate) }}</dd></div>
            <div><dt class="text-xs text-slate-500">Le jour même</dt><dd class="font-semibold">{{ pct(report.deliveries.same_day_rate) }}</dd></div>
            <div><dt class="text-xs text-slate-500">Avant le ramassage</dt><dd class="font-semibold">{{ duration(report.deliveries.delays?.to_pickup) }}</dd></div>
            <div><dt class="text-xs text-slate-500">Du ramassage au client</dt><dd class="font-semibold">{{ duration(report.deliveries.delays?.pickup_to_delivery) }}</dd></div>
          </dl>
          <template v-if="report.deliveries.failure_reasons?.length">
            <h4 class="mb-2 mt-4 text-sm font-semibold">Pourquoi des livraisons échouent ({{ report.deliveries.failed_attempts }})</h4>
            <ul class="space-y-1 text-sm">
              <li v-for="r in report.deliveries.failure_reasons" :key="r.label" class="flex justify-between"><span>{{ r.label }}</span><span class="font-semibold">{{ r.count }}</span></li>
            </ul>
          </template>
          <template v-if="report.deliveries.zones?.length">
            <h4 class="mb-2 mt-4 text-sm font-semibold">Par commune</h4>
            <table class="w-full text-sm">
              <thead class="text-left text-xs text-slate-500"><tr><th class="py-1">Commune</th><th class="text-right">Livrées</th><th class="text-right">Échecs</th><th class="text-right">Réussite</th></tr></thead>
              <tbody class="divide-y divide-slate-100">
                <tr v-for="z in report.deliveries.zones" :key="z.name"><td class="py-1.5">{{ z.name }}</td><td class="text-right">{{ z.delivered }}</td><td class="text-right">{{ z.failed }}</td><td class="text-right">{{ pct(z.success_rate) }}</td></tr>
              </tbody>
            </table>
          </template>
        </template>
        <p class="explain-detail mt-3">Chiffres tenus par l'entreprise pour vos courses, sur la période choisie.</p>
      </template>
    </Modal>

    <Modal v-if="modal === 'stock'" :title="`Stock chez ${current.name}`" wide @close="modal = null">
      <Alert v-if="error">{{ error }}</Alert>
      <p v-else-if="!stock" class="text-sm text-slate-500">Lecture du stock de l'entreprise…</p>
      <template v-else>
        <h4 class="mb-2 text-sm font-semibold">Entrepôts</h4>
        <ul class="mb-4 space-y-2 text-sm">
          <li v-for="h in stock.hubs" :key="h.remote_id" class="flex items-center gap-3">
            <span class="flex-1">{{ h.name }}</span>
            <span v-if="h.location_id" class="text-emerald-700">✓ Votre emplacement de stock</span>
            <button v-else class="btn-secondary px-2 py-1" @click="linkHub(h)">J'y dépose du stock</button>
          </li>
        </ul>
        <h4 class="mb-2 text-sm font-semibold">Produits (rapprochés par référence SKU)</h4>
        <table class="w-full text-sm">
          <thead class="text-left text-xs text-slate-500"><tr><th class="py-1">Chez l'entreprise</th><th>Votre variante</th><th class="text-right">Entreprise</th><th class="text-right">Vous</th></tr></thead>
          <tbody class="divide-y divide-slate-100">
            <tr v-for="p in stock.products" :key="p.remote_id">
              <td class="py-1.5">{{ p.name }} <span class="text-slate-400">{{ p.sku }}</span></td>
              <td>{{ p.variant_label ?? '—' }}</td>
              <td class="text-right">{{ p.remote_on_hand }} <span v-if="p.is_low" class="ml-1 rounded bg-amber-100 px-1 text-xs text-amber-900">bas</span></td>
              <td class="text-right" :class="{ 'font-semibold text-amber-800': p.difference }">{{ p.local_on_hand ?? '—' }}</td>
            </tr>
          </tbody>
        </table>
        <p class="explain-detail mt-3">Le stock de l'entreprise fait foi : corrigez un écart par un ajustement sur l'emplacement de l'entrepôt.</p>
        <CarrierArrivals v-if="stock.hubs.some((h) => h.location_id)" :carrier="current" :start-announce="announceNow" class="mt-5 border-t border-slate-100 pt-4" />
        <template v-if="stock.to_declare?.length">
          <h4 class="mb-1 mt-4 text-sm font-semibold">À déclarer avant un dépôt</h4>
          <p class="explain-detail mb-2">L'entreprise ne connaît pas encore ces références. Déclarez-les, puis déposez la marchandise.</p>
          <ul class="space-y-2 text-sm">
            <li v-for="v in stock.to_declare" :key="v.variant_id" class="flex items-center gap-3">
              <span class="min-w-0 flex-1 truncate">{{ v.label }} <span class="text-slate-400">{{ v.sku }}</span></span>
              <button class="btn-secondary px-2 py-1" :disabled="declaring === v.variant_id" @click="declare(v)">{{ declaring === v.variant_id ? 'Envoi…' : 'Déclarer' }}</button>
            </li>
          </ul>
        </template>
        <template v-if="movements?.length">
          <h4 class="mb-2 mt-4 text-sm font-semibold">Derniers mouvements chez l'entreprise</h4>
          <ul class="divide-y divide-slate-100 text-sm">
            <li v-for="m in movements" :key="m.id" class="flex items-center gap-3 py-1.5">
              <span class="min-w-0 flex-1">
                <span class="block truncate">{{ m.type_label }} · {{ m.product }}</span>
                <span class="block truncate text-xs text-slate-500">{{ [m.location, m.tracking_code, m.note].filter(Boolean).join(' · ') }}</span>
              </span>
              <span v-if="m.change" class="font-semibold" :class="m.change > 0 ? 'text-emerald-700' : 'text-slate-700'">{{ m.change > 0 ? '+' : '' }}{{ m.change }}</span>
            </li>
          </ul>
        </template>
      </template>
    </Modal>
  </div>
</template>
