<script setup>
import { computed, onMounted, reactive, ref } from 'vue'
import Alert from '../../components/Alert.vue'
import http, { errorMessage } from '../../lib/http'

/**
 * Console › Réglages › Liaison avec Jibiat : secrets partagés et adresses de Jibiat, sans toucher au fichier .env du
 * serveur. Un secret n'est jamais renvoyé par le serveur, seulement son empreinte (à comparer avec celle de Jibiat).
 */
const SECRETS = [
  { key: 'premium_secret', title: 'Secret des cartes Membre Premium', text: 'Vérifie les cartes Membre Premium offertes par les entreprises de livraison.', missing: 'Sans ce secret, les cartes Premium de Jibiat sont refusées.' },
  { key: 'connect_secret', title: 'Secret de la connexion directe', text: 'Signe les demandes de connexion d\'une boutique à une entreprise, dans les deux sens.', missing: 'Sans ce secret, une boutique ne peut pas se connecter directement à une entreprise.' },
]
const ADDRESSES = [
  { key: 'domains', title: 'Domaines de Jibiat', text: 'Séparés par des virgules, sous-domaines compris. Aucune requête ne part ailleurs.' },
  { key: 'directory_url', title: 'Annuaire des entreprises de livraison', text: 'Adresse où Jibiat publie ses entreprises.' },
]

const link = ref(null)
const error = ref('')
const saved = ref('')
const busy = ref(false)
const inputs = reactive({ premium_secret: '', connect_secret: '' })
const shown = reactive({ premium_secret: false, connect_secret: false })
const addresses = reactive({ domains: '', directory_url: '' })
const changed = computed(() => link.value && ADDRESSES.some((a) => addresses[a.key].trim() !== link.value[a.key].value))

function apply(data) {
  link.value = data
  for (const a of ADDRESSES) addresses[a.key] = data[a.key].value
}

onMounted(async () => {
  try {
    apply((await http.get('/console/jibiat-link')).data.data)
  } catch (e) {
    error.value = errorMessage(e)
  }
})

// Secret de 64 caractères tiré par le navigateur : il ne quitte l'écran qu'à l'enregistrement
function generate(key) {
  inputs[key] = Array.from(crypto.getRandomValues(new Uint8Array(32)), (b) => b.toString(16).padStart(2, '0')).join('')
  shown[key] = true
}

async function copy(key) {
  try {
    await navigator.clipboard.writeText(inputs[key])
    saved.value = 'Secret copié.'
  } catch {
    error.value = 'Copie impossible : sélectionnez le secret et copiez-le à la main.'
  }
}

async function send(call, done) {
  busy.value = true
  error.value = ''
  saved.value = ''
  try {
    apply((await call()).data.data)
    saved.value = done
    return true
  } catch (e) {
    error.value = errorMessage(e)
    return false
  } finally {
    busy.value = false
  }
}

async function saveSecret(key) {
  if (link.value[key].ready && !window.confirm('Remplacer ce secret ? La liaison est coupée tant que Jibiat n\'a pas le même.')) return
  if (await send(() => http.put('/console/jibiat-link', { [key]: inputs[key] }), 'Secret enregistré. Vérifiez que l\'empreinte est la même dans la console de Jibiat.')) {
    inputs[key] = ''
    shown[key] = false
  }
}

function saveAddresses() {
  const body = Object.fromEntries(ADDRESSES.filter((a) => addresses[a.key].trim() !== link.value[a.key].value).map((a) => [a.key, addresses[a.key].trim()]))
  return send(() => http.put('/console/jibiat-link', body), 'Adresses enregistrées.')
}

async function reset(key, title) {
  if (!window.confirm(`${title} : revenir à la valeur du fichier .env du serveur ?`)) return
  await send(() => http.delete(`/console/jibiat-link/${key}`), 'Valeur du serveur reprise.')
}
</script>

<template>
  <div class="max-w-2xl space-y-5">
    <div>
      <RouterLink to="/console/reglages" class="text-sm text-emerald-700 underline">‹ Réglages</RouterLink>
      <h1 class="text-2xl font-semibold">Liaison avec Jibiat</h1>
      <p class="explain">Chaque secret doit être le même ici et dans la console de Jibiat.</p>
      <p class="explain-detail">Ils sont gardés chiffrés et ne sont jamais réaffichés. Chaque changement est noté dans le Journal.</p>
    </div>
    <Alert v-if="error">{{ error }}</Alert>
    <Alert v-if="saved" tone="success">{{ saved }}</Alert>

    <template v-if="link">
      <section v-for="s in SECRETS" :key="s.key" class="card space-y-3 p-4 text-sm">
        <div class="flex flex-wrap items-center justify-between gap-2">
          <h2 class="text-base font-semibold">{{ s.title }}</h2>
          <span class="rounded-full px-2 py-0.5 text-xs font-semibold" :class="link[s.key].ready ? 'bg-emerald-100 text-emerald-800' : 'bg-amber-100 text-amber-800'">
            {{ !link[s.key].ready ? 'Non réglé' : link[s.key].source === 'console' ? 'Réglé dans la console' : 'Réglé dans le fichier .env' }}
          </span>
        </div>
        <p class="explain-detail">{{ s.text }}</p>
        <Alert v-if="link[s.key].unreadable" tone="warning">Le secret enregistré ne se lit plus (la clé du serveur a changé) : saisissez-le de nouveau.</Alert>
        <Alert v-else-if="!link[s.key].ready" tone="warning">{{ s.missing }}</Alert>
        <p v-else>Empreinte : <code class="font-semibold">{{ link[s.key].fingerprint }}</code> <span class="text-slate-600">(la même dans la console de Jibiat)</span></p>

        <form class="space-y-2" @submit.prevent="saveSecret(s.key)">
          <label class="label" :for="`secret-${s.key}`">{{ link[s.key].ready ? 'Nouveau secret (remplace l\'actuel)' : 'Secret' }}</label>
          <input :id="`secret-${s.key}`" v-model="inputs[s.key]" class="input font-mono" :type="shown[s.key] ? 'text' : 'password'" autocomplete="off" spellcheck="false" minlength="32" maxlength="200" placeholder="Collez le secret, ou créez-en un" />
          <div v-if="shown[s.key]" class="rounded-lg bg-sky-50 p-3 ring-1 ring-sky-200">
            <p class="explain">Copiez ce secret maintenant : il ne sera plus affiché.</p>
            <p class="explain-detail">Collez le même dans la console de Jibiat, puis enregistrez ici.</p>
            <button type="button" class="btn-ghost mt-2" @click="copy(s.key)">Copier</button>
          </div>
          <div class="flex flex-wrap gap-2">
            <button type="submit" class="btn-brand" :disabled="busy || inputs[s.key].length < 32">Enregistrer</button>
            <button type="button" class="btn-ghost" :disabled="busy" @click="generate(s.key)">Créer un secret</button>
            <button v-if="link[s.key].source === 'console' || link[s.key].unreadable" type="button" class="btn-ghost text-red-600" :disabled="busy" @click="reset(s.key, s.title)">Retirer de la console</button>
          </div>
        </form>
      </section>

      <form class="card space-y-3 p-4 text-sm" @submit.prevent="saveAddresses">
        <h2 class="text-base font-semibold">Adresses de Jibiat</h2>
        <div>
          <p class="explain">À changer seulement si Jibiat est ailleurs (préproduction).</p>
          <p class="explain-detail">Une adresse fausse coupe la liaison.</p>
        </div>
        <div v-for="a in ADDRESSES" :key="a.key">
          <label class="label" :for="`address-${a.key}`">{{ a.title }}</label>
          <input :id="`address-${a.key}`" v-model="addresses[a.key]" class="input" type="text" autocomplete="off" spellcheck="false" maxlength="500" />
          <p class="explain-detail mt-1">{{ a.text }}</p>
          <p v-if="link[a.key].source === 'console'" class="explain-detail">
            Valeur du serveur : {{ link[a.key].server }}.
            <button type="button" class="text-red-700 underline" :disabled="busy" @click="reset(a.key, a.title)">Y revenir</button>
          </p>
        </div>
        <button type="submit" class="btn-brand" :disabled="busy || !changed">Enregistrer les adresses</button>
      </form>
    </template>
  </div>
</template>
