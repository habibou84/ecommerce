<script setup>
import { computed, onMounted, reactive, ref } from 'vue'
import Alert from './Alert.vue'
import ChipsInput from './ChipsInput.vue'
import ColorIcon from './ColorIcon.vue'
import Icon from './Icon.vue'
import Modal from './Modal.vue'
import ToggleSwitch from './ToggleSwitch.vue'
import http, { errorMessage, fieldErrors } from '../lib/http'

/**
 * Vente automatique (le bot, sans IA), onglet de l'Assistant des ventes : un interrupteur, les scénarios dans l'ordre
 * du parcours du client (accueil, pub, nos modèles, prix, livraison, suivi, horaires, message
 * pas compris, et ceux du marchand), et pour chacun les mots du client, le texte, la photo de l'article et les
 * boutons. Le prix et les tailles viennent de la fiche produit.
 */
const bot = ref(null)
const error = ref('')
const busy = ref(false)

onMounted(async () => {
  try {
    bot.value = (await http.get('/whatsapp/bot')).data.data
  } catch (e) {
    error.value = errorMessage(e)
  }
})

async function call(method, url, body) {
  busy.value = true
  error.value = ''
  try {
    bot.value = (await http[method](url, body)).data.data
    return true
  } catch (e) {
    const fields = fieldErrors(e)
    if (Object.keys(fields).length) throw fields
    error.value = errorMessage(e)
    return false
  } finally {
    busy.value = false
  }
}

async function toggleBot(on) {
  if (on && bot.value.channel === 'linked'
    && !window.confirm('Le bot répondra depuis votre WhatsApp relié par QR code, une connexion non officielle : les boutons y deviennent des choix numérotés, et WhatsApp peut bloquer un numéro qui ressemble à un robot. Allumer quand même ?')) return
  await call('put', '/whatsapp/bot', { enabled: on })
}

// Scénarios dont le texte n'est pas écrit ici : la livraison envoie vos tarifs
const NO_BODY = ['delivery']
// Scénarios déclenchés autrement que par des mots
const NO_WORDS = ['welcome', 'ad', 'fallback']
const HELP = {
  ad: 'Le client a touché « Envoyer un message » sur une pub de votre boost : il reçoit l\'article de la pub.',
  price: 'L\'article nommé par le client (ou le dernier montré), avec son vrai prix et les tailles en stock.',
  delivery: 'Les communes et leurs prix, lus dans vos tarifs de livraison.',
  order_status: 'Le statut de la dernière commande passée avec son numéro.',
  fallback: 'Le menu une première fois ; la deuxième, vous êtes prévenu et le bot se tait 6 h.',
  models: 'Vos catégories, puis une photo par modèle avec le prix, les tailles en stock et « 🛍️ Je prends », qui ouvre la commande.',
}

const scenarios = computed(() => bot.value?.scenarios ?? [])
const actionLabel = (action) => bot.value.actions.find((a) => a.action === action)?.label
  ?? (action.startsWith('scenario:') ? `Scénario « ${scenarios.value.find((s) => `scenario:${s.id}` === action)?.title ?? '?'} »` : action)
const actionChoices = computed(() => [
  ...bot.value.actions.map((a) => ({ value: a.action, label: a.label })),
  ...scenarios.value.filter((s) => s.kind === 'custom' && s.id !== form.id).map((s) => ({ value: `scenario:${s.id}`, label: `Scénario « ${s.title} »` })),
])

async function toggleScenario(s, on) {
  await call('put', `/whatsapp/bot/scenarios/${s.id}`, { ...s, enabled: on })
}

// Fiche d'un scénario
const open = ref(false)
const form = reactive({ id: null, kind: 'custom', title: '', enabled: true, keywords: [], body: '', with_photos: true, buttons: [], hidden_collections: [] })
const errors = ref({})
const bodyInput = ref(null)

function edit(s) {
  Object.assign(form, s ? JSON.parse(JSON.stringify(s)) : { id: null, kind: 'custom', title: '', enabled: true, keywords: [], body: '', with_photos: false, buttons: [], hidden_collections: [] })
  errors.value = {}
  open.value = true
}

function addVariable(name) {
  const el = bodyInput.value
  const at = el ? el.selectionStart : form.body.length
  form.body = `${(form.body ?? '').slice(0, at)}{${name}}${(form.body ?? '').slice(at)}`
}

const braced = (v) => `{${v}}`

// « Nos modèles » : catégories montrées au client (les autres sont cachées)
const shown = (key) => !form.hidden_collections.includes(key)
function showCategory(key, on) {
  form.hidden_collections = on ? form.hidden_collections.filter((k) => k !== key) : [...form.hidden_collections, key]
}

function addButton() {
  if (form.buttons.length < bot.value.limits.buttons) form.buttons.push({ label: '', action: 'seller' })
}

async function save() {
  errors.value = {}
  try {
    const ok = form.id
      ? await call('put', `/whatsapp/bot/scenarios/${form.id}`, form)
      : await call('post', '/whatsapp/bot/scenarios', form)
    if (ok) open.value = false
  } catch (fields) {
    errors.value = fields
  }
}

async function remove() {
  if (!window.confirm(`Effacer le scénario « ${form.title} » ?`)) return
  if (await call('delete', `/whatsapp/bot/scenarios/${form.id}`)) open.value = false
}

const preview = computed(() => (form.body ?? '')
  .replaceAll('{boutique}', 'Votre boutique').replaceAll('{article}', 'Robe wax').replaceAll('{prix}', '15 000 F')
  .replaceAll('{tailles}', 'Tailles disponibles : S, M').replaceAll('{commande}', '#1042').replaceAll('{statut}', 'En livraison'))
</script>

<template>
  <section v-if="bot" id="bot" class="card space-y-4 p-4 sm:p-5">
    <div class="flex items-start gap-3">
      <ColorIcon name="whatsapp" :size="44" />
      <div class="min-w-0 flex-1">
        <h3 class="text-lg font-extrabold">Vente automatique</h3>
        <p class="explain">Le bot répond tout de suite, montre vos articles et prend la commande.</p>
        <p class="explain-detail">Le prix et les tailles viennent de vos articles. Sans IA : rien n'est compté sur vos points.</p>
      </div>
      <ToggleSwitch :model-value="bot.enabled" :disabled="busy" label="Vente automatique en marche" class="mt-1" @update:model-value="toggleBot" />
    </div>

    <p v-if="bot.channel === null" class="rounded-xl bg-ocre-50 p-3 text-sm font-semibold text-ocre-800">Connectez d'abord votre numéro WhatsApp : le bot répondra par lui.</p>
    <p v-else-if="bot.channel === 'linked'" class="rounded-xl bg-slate-100 p-3 text-sm text-slate-700">WhatsApp relié par QR code : les boutons deviennent des choix numérotés (« Écrivez 1, 2 ou 3 »).</p>

    <div v-if="bot.enabled" class="grid grid-cols-3 gap-2 text-center">
      <div class="rounded-xl bg-emerald-50 p-2"><b class="block text-2xl">{{ bot.today.served }}</b><span class="text-xs text-slate-600">clients servis</span></div>
      <div class="rounded-xl bg-sky-50 p-2"><b class="block text-2xl">{{ bot.today.orders }}</b><span class="text-xs text-slate-600">commandes</span></div>
      <div class="rounded-xl bg-ocre-50 p-2"><b class="block text-2xl">{{ bot.today.handoffs }}</b><span class="text-xs text-slate-600">pour vous</span></div>
    </div>

    <p class="text-xs font-black uppercase tracking-wide text-slate-500">Le parcours du client</p>
    <ul class="-mt-2 divide-y divide-slate-100 rounded-xl border border-slate-200" :class="bot.enabled ? '' : 'opacity-60'">
      <template v-for="s in scenarios" :key="s.id">
      <li class="flex items-center gap-3 px-3 py-3">
        <button type="button" class="min-w-0 flex-1 text-left" @click="edit(s)">
          <b class="block text-base">{{ s.title }}</b>
          <span class="block truncate text-sm text-slate-500">{{ s.kind === 'custom' ? s.keywords.map((k) => `« ${k} »`).join(', ') : s.hint }}</span>
          <span v-if="s.uses" class="text-xs text-slate-400">{{ s.uses }} fois</span>
        </button>
        <ToggleSwitch :model-value="s.enabled" :disabled="busy" :label="`Scénario ${s.title}`" @update:model-value="toggleScenario(s, $event)" />
      </li>
      <!-- « Commander » : toujours là après le prix (bouton des fiches articles et « Je prends ») -->
      <li v-if="s.kind === 'price'" class="flex items-center gap-3 px-3 py-3">
        <span class="min-w-0 flex-1"><b class="block text-base">Commander</b><span class="block text-sm text-slate-500">Taille, quartier, récap « Je confirme »</span></span>
        <span class="text-xs font-black text-emerald-800">toujours</span>
      </li>
      </template>
    </ul>
    <button type="button" class="btn-secondary w-full" @click="edit(null)"><Icon name="plus" :size="18" /> Nouveau scénario</button>
    <p class="explain-detail">Dès que vous répondez à un client, le bot se tait pour lui pendant {{ bot.limits.pause_minutes }} min.<template v-if="bot.ai_enabled"> Ce qu'il ne comprend pas va à l'assistant IA.</template></p>
    <Alert v-if="error">{{ error }}</Alert>

    <Modal v-if="open" :title="form.id ? form.title : 'Nouveau scénario'" @close="open = false">
      <form class="space-y-4" @submit.prevent="save">
        <p v-if="HELP[form.kind]" class="rounded-xl bg-slate-100 p-3 text-sm text-slate-700">{{ HELP[form.kind] }}</p>
        <label class="block">
          <span class="label">Nom</span>
          <input v-model="form.title" class="input" maxlength="60" required />
          <span v-if="errors.title" class="text-sm text-red-700">{{ errors.title[0] }}</span>
        </label>

        <div v-if="!NO_WORDS.includes(form.kind)">
          <span class="label">Le client écrit…</span>
          <ChipsInput v-model="form.keywords" placeholder="Un mot, puis Entrée" />
          <span class="explain-detail">Sans accents ni majuscules : « prix » trouve aussi « Prix ? ».</span>
          <span v-if="errors.keywords" class="block text-sm text-red-700">{{ errors.keywords[0] }}</span>
        </div>

        <div v-if="!NO_BODY.includes(form.kind)">
          <span class="label">Le bot répond</span>
          <textarea ref="bodyInput" v-model="form.body" class="input min-h-28" maxlength="1000" />
          <div class="mt-1 flex flex-wrap gap-1.5">
            <button v-for="v in bot.variables" :key="v" type="button" class="rounded-full bg-slate-100 px-2.5 py-1 text-xs font-medium text-slate-700" @click="addVariable(v)" v-text="braced(v)" />
          </div>
          <span v-if="errors.body" class="block text-sm text-red-700">{{ errors.body[0] }}</span>
          <p v-if="preview" class="mt-2 whitespace-pre-line rounded-xl bg-emerald-50 p-3 text-sm text-slate-800">{{ preview }}</p>
        </div>

        <div v-if="form.kind === 'models'">
          <span class="label">Catégories montrées</span>
          <span class="explain-detail">Ce sont vos collections. Éteignez celles à cacher.</span>
          <ul class="mt-1 divide-y divide-slate-100">
            <li v-for="c in bot.collections" :key="c.key" class="flex items-center gap-3 py-2.5">
              <span class="min-w-0 flex-1 text-base font-bold">{{ c.title }}<span v-if="c.count !== null" class="text-sm font-normal text-slate-500"> · {{ c.count }} modèle{{ c.count > 1 ? 's' : '' }}</span></span>
              <ToggleSwitch :model-value="shown(c.key)" :label="`Montrer ${c.title}`" @update:model-value="showCategory(c.key, $event)" />
            </li>
          </ul>
        </div>

        <label v-if="['ad', 'price'].includes(form.kind)" class="flex items-center justify-between gap-3">
          <span><b class="block text-sm">Photo de l'article</b><span class="text-xs text-slate-500">En tête du message</span></span>
          <ToggleSwitch v-model="form.with_photos" label="Photo de l'article" />
        </label>

        <div v-if="!NO_BODY.includes(form.kind) && form.kind !== 'models'">
          <span class="label">Boutons ({{ form.buttons.length }}/{{ bot.limits.buttons }})</span>
          <div v-for="(b, i) in form.buttons" :key="i" class="mt-2 flex gap-2">
            <input v-model="b.label" class="input min-w-0 flex-1" maxlength="20" placeholder="Texte du bouton" :aria-label="`Texte du bouton ${i + 1}`" />
            <select v-model="b.action" class="input w-40" :aria-label="`Action du bouton ${i + 1}`">
              <option v-for="c in actionChoices" :key="c.value" :value="c.value">{{ c.label }}</option>
              <option v-if="!actionChoices.some((c) => c.value === b.action)" :value="b.action">{{ actionLabel(b.action) }}</option>
            </select>
            <button type="button" class="btn-ghost px-2" :aria-label="`Retirer le bouton ${i + 1}`" @click="form.buttons.splice(i, 1)"><Icon name="close" :size="18" /></button>
          </div>
          <button v-if="form.buttons.length < bot.limits.buttons" type="button" class="btn-ghost mt-2 text-sm" @click="addButton"><Icon name="plus" :size="16" /> Ajouter un bouton</button>
          <span v-if="errors.buttons" class="block text-sm text-red-700">{{ errors.buttons[0] }}</span>
        </div>

        <div class="flex gap-2">
          <button v-if="form.id && form.kind === 'custom'" type="button" class="btn-ghost text-red-700" @click="remove">Effacer</button>
          <button type="submit" class="btn-primary flex-1" :disabled="busy">Enregistrer</button>
        </div>
      </form>
    </Modal>
  </section>
</template>
