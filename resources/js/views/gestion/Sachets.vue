<script setup>
import { computed, onMounted, reactive, ref } from 'vue'
import Alert from '../../components/Alert.vue'
import BagPreview from '../../components/BagPreview.vue'
import Field from '../../components/Field.vue'
import Modal from '../../components/Modal.vue'
import http, { errorMessage, fieldErrors } from '../../lib/http'
import { formatDateTime, money } from '../../lib/format'
import { useAuthStore } from '../../stores/auth'

// Mes sachets : l'e-commerçant compose son sachet (logo, nom…), choisit formats et quantités, valide le bon à tirer
// et paie l'acompte par Wave ; il suit ensuite la production jusqu'à la livraison.
const auth = useAuthStore()
const data = ref(null)
const error = ref('')
const notice = ref('')
const design = reactive({ company: '', tagline: '', social: '', whatsapp: '', bag_color: 'blanc', logo_color: '#14141A', logo_path: null, logo_url: null })
const quantities = reactive({})
const form = reactive({ payer_phone: '', rights: false, approved: false })
const errors = ref({})
const busy = ref(false)
const uploading = ref(false)
const placed = ref(null)
const view = reactive({ format: 'M', side: 'front' })

async function load(first = false) {
  try {
    data.value = (await http.get('/sachets')).data.data
    if (first) {
      const d = data.value.defaults
      Object.assign(design, { company: d.company ?? '', tagline: d.tagline ?? '', whatsapp: d.whatsapp ?? '', logo_path: d.logo_path, logo_url: d.logo_url })
      form.payer_phone = auth.user?.phone_display ?? ''
      data.value.formats.forEach((f) => { quantities[f.code] ??= 0 })
      if (data.value.formats.length && !data.value.formats.some((f) => f.code === view.format)) view.format = data.value.formats[0].code
    }
  } catch (e) {
    error.value = errorMessage(e)
  }
}
onMounted(() => load(true))

const bagHex = computed(() => data.value?.colors.find((c) => c.code === design.bag_color)?.hex ?? '#FFFFFF')
const preview = computed(() => ({ ...design, bag_hex: bagHex.value }))

async function uploadLogo(event) {
  const file = event.target.files?.[0]
  if (!file) return
  uploading.value = true
  error.value = ''
  try {
    const body = new FormData()
    body.append('image', file)
    const logo = (await http.post('/sachets/logo', body)).data.data
    Object.assign(design, { logo_path: logo.path, logo_url: logo.url })
  } catch (e) {
    error.value = errorMessage(e)
  } finally {
    uploading.value = false
    event.target.value = ''
  }
}
function removeLogo() {
  Object.assign(design, { logo_path: null, logo_url: null })
}

// Devis : prix du palier atteint par la quantité totale (le serveur refait le calcul)
const totalQuantity = computed(() => Object.values(quantities).reduce((sum, q) => sum + (Number(q) || 0), 0))
function unitPrice(f) {
  const reached = f.tiers.filter((t) => t.from <= totalQuantity.value)
  return (reached.length ? reached[reached.length - 1] : f.tiers[0]).price
}
const lines = computed(() => (data.value?.formats ?? []).filter((f) => quantities[f.code] > 0).map((f) => ({ format: f.code, quantity: quantities[f.code], unit: unitPrice(f), total: unitPrice(f) * quantities[f.code] })))
const total = computed(() => lines.value.reduce((sum, l) => sum + l.total, 0))
const deposit = computed(() => Math.min(total.value, Math.ceil((total.value * (data.value?.deposit_rate ?? 50)) / 100 / 100) * 100))
const missing = computed(() => Math.max(0, (data.value?.min_quantity ?? 0) - totalQuantity.value))
function step(f, sign) {
  quantities[f.code] = Math.max(0, (quantities[f.code] || 0) + sign * data.value.step)
  view.format = f.code
}

async function order() {
  busy.value = true
  errors.value = {}
  error.value = ''
  try {
    placed.value = (await http.post('/sachets/orders', {
      ...design, ...form, lines: lines.value.map((l) => ({ format: l.format, quantity: l.quantity })),
    })).data.data
    Object.keys(quantities).forEach((k) => { quantities[k] = 0 })
    form.approved = false
    await load()
  } catch (e) {
    errors.value = fieldErrors(e)
    if (!Object.keys(errors.value).length) error.value = errorMessage(e)
  } finally {
    busy.value = false
  }
}

async function claim(o) {
  try {
    const updated = (await http.post(`/sachets/orders/${o.id}/paid`)).data.data
    if (placed.value?.id === o.id) placed.value = updated
    notice.value = 'Merci ! Nous vérifions votre paiement Wave et lançons la suite.'
    await load()
  } catch (e) {
    error.value = errorMessage(e)
  }
}

async function cancel(o) {
  if (!window.confirm(`Annuler la commande ${o.number} ?`)) return
  try {
    await http.post(`/sachets/orders/${o.id}/cancel`)
    await load()
  } catch (e) {
    error.value = errorMessage(e)
  }
}

const STEPS = [['awaiting_deposit', 'Acompte'], ['in_production', 'Production'], ['shipping', 'Livraison'], ['delivered', 'Livrée']]
const reached = (o, key) => STEPS.findIndex(([k]) => k === key) <= STEPS.findIndex(([k]) => k === o.status)
const TONE = { awaiting_deposit: 'bg-amber-100 text-amber-900', in_production: 'bg-sky-100 text-sky-800', shipping: 'bg-violet-100 text-violet-800', delivered: 'bg-emerald-100 text-emerald-800', cancelled: 'bg-slate-100 text-slate-500' }
</script>

<template>
  <div v-if="data" class="space-y-5">
    <div>
      <h2 class="text-xl font-extrabold">Mes sachets à mon logo</h2>
      <p class="text-sm text-slate-600">Des sachets d'expédition sobres, avec votre logo et votre nom. Chaque sachet porte un petit QR unique pour suivre le colis et ramener vos clients vers votre boutique.</p>
    </div>
    <Alert v-if="error">{{ error }}</Alert>
    <Alert v-if="notice" tone="success">{{ notice }}</Alert>

    <p v-if="!data.open" class="card px-4 py-8 text-center text-sm text-slate-500">Les sachets personnalisés ne sont pas proposés pour le moment. Revenez bientôt !</p>
    <form v-else class="space-y-5" @submit.prevent="order">
      <!-- 1. Le sachet -->
      <section class="card grid gap-5 p-4 lg:grid-cols-[1fr_auto]">
        <div class="space-y-4">
          <h3 class="text-[17px] font-extrabold">1. Votre sachet</h3>
          <div>
            <p class="label">Logo</p>
            <div class="flex flex-wrap items-center gap-3">
              <img v-if="design.logo_url" :src="design.logo_url" alt="Logo" class="h-16 w-16 rounded-lg bg-slate-50 object-contain ring-1 ring-slate-200" />
              <label class="btn-secondary cursor-pointer">
                {{ uploading ? 'Envoi…' : design.logo_url ? 'Changer le logo' : 'Envoyer mon logo' }}
                <input type="file" accept="image/png,image/jpeg,image/webp" class="sr-only" :disabled="uploading" @change="uploadLogo" />
              </label>
              <button v-if="design.logo_url" type="button" class="btn-ghost text-red-600" @click="removeLogo">Sans logo</button>
            </div>
            <p class="mt-1 text-sm text-slate-500">PNG de bonne qualité, fond transparent de préférence. Sans logo, vos initiales sont utilisées.</p>
          </div>
          <Field id="s-company" label="Nom de l'entreprise" :error="errors.company"><input id="s-company" v-model="design.company" class="input" maxlength="60" required /></Field>
          <div class="grid gap-3 sm:grid-cols-2">
            <Field id="s-tagline" label="Slogan (facultatif)" :error="errors.tagline"><input id="s-tagline" v-model="design.tagline" class="input" maxlength="80" placeholder="Mode & accessoires" /></Field>
            <Field id="s-social" label="Réseau social (facultatif)" :error="errors.social"><input id="s-social" v-model="design.social" class="input" maxlength="60" placeholder="@maboutique" /></Field>
            <Field id="s-whatsapp" label="WhatsApp (facultatif)" :error="errors.whatsapp"><input id="s-whatsapp" v-model="design.whatsapp" class="input" maxlength="30" inputmode="tel" /></Field>
            <Field id="s-logo-color" label="Couleur du logo ou des initiales" :error="errors.logo_color"><input id="s-logo-color" v-model="design.logo_color" type="color" class="h-11 w-full cursor-pointer rounded-xl ring-1 ring-slate-200" /></Field>
          </div>
          <fieldset>
            <legend class="label">Couleur du sachet</legend>
            <div class="flex flex-wrap gap-2">
              <label v-for="c in data.colors" :key="c.code" class="flex cursor-pointer items-center gap-2 rounded-xl px-3 py-2 ring-1" :class="design.bag_color === c.code ? 'ring-2 ring-emerald-600' : 'ring-slate-200'">
                <input v-model="design.bag_color" type="radio" :value="c.code" class="sr-only" />
                <span class="h-5 w-5 rounded-full ring-1 ring-slate-300" :style="{ background: c.hex }"></span>{{ c.label }}
              </label>
            </div>
          </fieldset>
        </div>
        <div class="flex flex-col items-center gap-3">
          <div class="flex gap-1 rounded-full bg-slate-100 p-1 text-sm">
            <button v-for="f in data.formats" :key="f.code" type="button" class="rounded-full px-3 py-1 font-semibold" :class="view.format === f.code ? 'bg-white shadow' : 'text-slate-600'" @click="view.format = f.code">{{ f.code }}</button>
            <span class="mx-1 w-px bg-slate-300"></span>
            <button type="button" class="rounded-full px-3 py-1 font-semibold" :class="view.side === 'front' ? 'bg-white shadow' : 'text-slate-600'" @click="view.side = 'front'">Devant</button>
            <button type="button" class="rounded-full px-3 py-1 font-semibold" :class="view.side === 'back' ? 'bg-white shadow' : 'text-slate-600'" @click="view.side = 'back'">Dos</button>
          </div>
          <div class="grid h-[420px] w-[340px] max-w-full place-items-center rounded-2xl bg-slate-100">
            <BagPreview :design="preview" :format="view.format" :side="view.side" :scale="view.format === 'L' ? 7 : 8" />
          </div>
          <p class="text-xs text-slate-500">Aperçu à l'échelle. Le QR et son code sont différents sur chaque sachet.</p>
        </div>
      </section>

      <!-- 2. Formats et quantités -->
      <section class="card space-y-3 p-4">
        <h3 class="text-[17px] font-extrabold">2. Formats et quantités</h3>
        <p class="text-sm text-slate-600">Par {{ data.step }} sachets, au moins {{ data.min_quantity }} au total. Le prix baisse avec la quantité totale.</p>
        <Alert v-if="errors.lines">{{ errors.lines }}</Alert>
        <div v-for="f in data.formats" :key="f.code" class="flex flex-wrap items-center gap-3 rounded-xl p-3 ring-1 ring-slate-200">
          <BagPreview :design="preview" :format="f.code" :scale="1.6" />
          <div class="min-w-0 flex-1">
            <p class="font-bold">{{ f.code }} · {{ f.size }}</p>
            <p class="text-sm text-slate-500">{{ f.usage }}</p>
            <p class="text-sm text-slate-600">{{ money(unitPrice(f)) }} le sachet <span v-if="f.tiers.length > 1" class="text-slate-400">(dès {{ f.tiers[f.tiers.length - 1].from }} : {{ money(f.tiers[f.tiers.length - 1].price) }})</span></p>
          </div>
          <span class="flex items-center gap-2">
            <button type="button" class="grid h-10 w-10 place-items-center rounded-full ring-1 ring-slate-300" :aria-label="`Moins de sachets ${f.code}`" @click="step(f, -1)">−</button>
            <b class="w-14 text-center">{{ quantities[f.code] || 0 }}</b>
            <button type="button" class="grid h-10 w-10 place-items-center rounded-full ring-1 ring-slate-300" :aria-label="`Plus de sachets ${f.code}`" @click="step(f, 1)">+</button>
          </span>
        </div>
        <div v-if="totalQuantity" class="space-y-1 rounded-xl bg-slate-50 px-3 py-2 text-sm">
          <div v-for="l in lines" :key="l.format" class="flex justify-between"><span>{{ l.quantity }} sachets {{ l.format }} × {{ money(l.unit) }}</span><span>{{ money(l.total) }}</span></div>
          <div class="flex justify-between border-t border-slate-200 pt-1 font-semibold"><span>Total ({{ totalQuantity }} sachets)</span><span class="text-lg font-extrabold">{{ money(total) }}</span></div>
          <div class="flex justify-between text-emerald-800"><span>Acompte à la commande ({{ data.deposit_rate }} %)</span><b>{{ money(deposit) }}</b></div>
          <p v-if="missing" class="text-amber-800">Encore {{ missing }} sachets pour atteindre le minimum.</p>
        </div>
      </section>

      <!-- 3. Bon à tirer et acompte -->
      <section class="card space-y-3 p-4 text-sm">
        <h3 class="text-[17px] font-extrabold">3. Bon à tirer et acompte</h3>
        <label class="flex items-start gap-3"><input v-model="form.approved" type="checkbox" class="mt-1 accent-emerald-700" /><span>J'ai vérifié la maquette (logo, nom, textes, couleurs) : elle part <b>telle quelle</b> à l'impression.</span></label>
        <p v-if="errors.approved" class="text-red-600">{{ errors.approved }}</p>
        <label class="flex items-start gap-3"><input v-model="form.rights" type="checkbox" class="mt-1 accent-emerald-700" /><span>J'ai le droit d'utiliser ce logo et ce nom.</span></label>
        <p v-if="errors.rights" class="text-red-600">{{ errors.rights }}</p>
        <Field id="s-payer" label="Numéro Wave qui va payer" :error="errors.payer_phone"><input id="s-payer" v-model="form.payer_phone" class="input" inputmode="tel" required /></Field>
        <button class="btn-brand w-full justify-center" :disabled="busy || !totalQuantity || missing > 0">Valider le bon à tirer · acompte {{ money(deposit) }}</button>
      </section>
    </form>

    <section v-if="data.orders.length" class="space-y-2">
      <h3 class="text-[17px] font-extrabold">Mes commandes de sachets</h3>
      <article v-for="o in data.orders" :key="o.id" class="card flex flex-wrap gap-4 p-4 text-sm">
        <BagPreview :design="o.design" :format="o.lines[0]?.format ?? 'M'" :scale="2.4" />
        <div class="min-w-0 flex-1 space-y-2">
          <div class="flex flex-wrap items-center gap-2">
            <b>{{ o.number }}</b>
            <span class="rounded-full px-2 py-0.5 text-xs font-semibold" :class="TONE[o.status]">{{ o.status_label }}</span>
            <span class="text-slate-500">{{ formatDateTime(o.created_at) }}</span>
            <span class="ml-auto font-extrabold">{{ money(o.total) }}</span>
          </div>
          <p class="text-slate-600">{{ o.design.company }} · {{ o.lines.map((l) => `${l.quantity} ${l.format}`).join(', ') }}</p>
          <ol v-if="o.status !== 'cancelled'" class="flex flex-wrap gap-1 text-xs">
            <li v-for="[key, label] in STEPS" :key="key" class="rounded-full px-2 py-0.5" :class="reached(o, key) ? 'bg-emerald-100 font-semibold text-emerald-800' : 'bg-slate-100 text-slate-500'">{{ label }}</li>
          </ol>
          <p class="text-slate-600">Acompte {{ money(o.deposit) }} : {{ o.deposit_status_label }}<template v-if="o.balance"> · Solde {{ money(o.balance) }} : {{ o.balance_status_label }}</template></p>
          <div v-if="o.due || o.can_cancel" class="flex flex-wrap gap-2 pt-1">
            <a v-if="o.due?.wave_url && !o.due.claimed" :href="o.due.wave_url" target="_blank" rel="noopener" class="btn-brand">Payer {{ o.due.label.toLowerCase() }} · {{ money(o.due.amount) }}</a>
            <button v-if="o.due && !o.due.claimed" type="button" class="btn-secondary" @click="claim(o)">J'ai payé</button>
            <span v-if="o.due?.claimed" class="rounded-full bg-amber-50 px-3 py-1.5 font-semibold text-amber-900">{{ o.due.label }} annoncé, en vérification</span>
            <button v-if="o.can_cancel" type="button" class="btn-ghost text-red-600" @click="cancel(o)">Annuler</button>
          </div>
        </div>
      </article>
    </section>

    <Modal v-if="placed" title="Commande enregistrée" @close="placed = null">
      <div class="space-y-4 text-sm">
        <Alert tone="success">Commande {{ placed.number }} : {{ placed.quantity }} sachets, {{ money(placed.total) }}. Payez l'acompte pour lancer la production.</Alert>
        <template v-if="placed.due">
          <img v-if="placed.due.wave_qr_url" :src="placed.due.wave_qr_url" alt="QR code Wave" class="mx-auto w-48 rounded-xl" />
          <a v-if="placed.due.wave_url" :href="placed.due.wave_url" target="_blank" rel="noopener" class="btn-brand w-full justify-center">Payer l'acompte · {{ money(placed.due.amount) }} avec Wave</a>
          <button type="button" class="btn-secondary w-full justify-center" :disabled="placed.due.claimed" @click="claim(placed)">{{ placed.due.claimed ? 'Paiement annoncé ✓' : 'J\'ai payé' }}</button>
        </template>
        <button type="button" class="btn-ghost w-full justify-center" @click="placed = null">Fermer</button>
      </div>
    </Modal>
  </div>
  <Alert v-else-if="error">{{ error }}</Alert>
</template>
