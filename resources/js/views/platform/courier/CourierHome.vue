<script setup>
// jibiat-marchand.com/livreur : lien commun des livreurs. Sans compte : s'inscrire ou se connecter. Connecté :
// son espace (demandes des boutiques, profil) et, s'il livre déjà pour une boutique, son application.
import { onMounted, ref } from 'vue'
import AuthShell from '../../../components/AuthShell.vue'
import CourierSpace from '../../../components/CourierSpace.vue'
import http, { errorMessage } from '../../../lib/http'

const state = ref('loading') // loading | guest | join | space
const space = ref(null)
const error = ref('')
const opening = ref(false)

onMounted(async () => {
  try {
    space.value = (await http.get('/courier-space')).data.data
    // Compte d'un marchand ou d'un membre d'équipe : il ne devient livreur que s'il le demande
    state.value = space.value.is_courier === false ? 'join' : 'space'
  } catch (e) {
    if (e.response?.status === 401 || e.response?.status === 419) state.value = 'guest'
    else error.value = errorMessage(e)
  }
})

const vehicle = ref('moto')
const joining = ref(false)
async function join() {
  joining.value = true
  error.value = ''
  try {
    space.value = (await http.post('/courier-space/join', { vehicle_type: vehicle.value })).data.data
    state.value = 'space'
  } catch (e) {
    error.value = errorMessage(e)
  } finally {
    joining.value = false
  }
}

async function openApp() {
  opening.value = true
  try {
    window.location.assign((await http.post('/courier-space/open')).data.data.redirect)
  } catch (e) {
    error.value = errorMessage(e)
    opening.value = false
  }
}
async function logout() {
  await http.post('/courier-space/logout').catch(() => {})
  window.location.assign('/livreur')
}
</script>

<template>
  <AuthShell v-if="state === 'join'" title="Vous n'êtes pas encore livreur" :subtitle="`${space.name}, ce compte sert à gérer une boutique.`">
    <div class="space-y-4">
      <p class="text-sm text-slate-700">Pour livrer aussi pour des boutiques, devenez livreur : elles pourront vous trouver dans l'annuaire des livreurs (votre numéro reste caché) et vous demander de livrer pour elles.</p>
      <div>
        <p class="label">Votre véhicule</p>
        <div class="flex flex-wrap gap-2">
          <button v-for="(label, key) in space.vehicles" :key="key" type="button" class="rounded-full border px-3 py-1.5 text-sm"
                  :class="vehicle === key ? 'chip-on font-medium' : 'border-field'" @click="vehicle = key">{{ label }}</button>
        </div>
        <p class="explain-detail mt-1">Vos communes et l'annuaire se règlent ensuite dans votre profil.</p>
      </div>
      <p v-if="error" class="text-sm text-red-700">{{ error }}</p>
      <button class="btn-brand w-full" :disabled="joining" @click="join">{{ joining ? 'Un instant…' : 'Devenir livreur' }}</button>
      <a href="/connexion" class="btn-secondary block w-full text-center">Aller à ma boutique</a>
      <button class="block w-full text-center text-sm text-slate-500 underline" @click="logout">Se déconnecter</button>
    </div>
  </AuthShell>

  <AuthShell v-else-if="state !== 'space'" title="Livreurs Jibiat Marchand" subtitle="Un seul compte pour livrer pour plusieurs boutiques.">
    <p v-if="error" class="text-sm text-red-700">{{ error }}</p>
    <div v-else-if="state === 'guest'" class="space-y-4">
      <ul class="space-y-2 text-sm text-slate-700">
        <li>📦 Les boutiques vous ajoutent avec votre numéro, ou vous trouvent dans l'annuaire.</li>
        <li>✅ Vous acceptez ou refusez chaque boutique.</li>
        <li>💰 Vos courses de toutes vos boutiques au même endroit ; l'argent reste séparé par boutique.</li>
      </ul>
      <RouterLink to="/livreur/inscription" class="btn-brand block w-full text-center">Devenir livreur</RouterLink>
      <RouterLink to="/livreur/connexion" class="btn-secondary block w-full text-center">J'ai déjà un compte</RouterLink>
    </div>
    <p v-else class="text-center text-sm text-slate-500">Chargement…</p>
  </AuthShell>

  <div v-else class="mx-auto min-h-screen max-w-lg space-y-4 bg-slate-50 px-4 pb-10 pt-6">
    <header class="flex items-center gap-2">
      <h1 class="flex-1 font-display text-xl font-bold">Mon espace livreur</h1>
      <button class="text-sm text-slate-500 underline" @click="logout">Se déconnecter</button>
    </header>
    <button v-if="space.stores.length" class="btn-brand w-full py-3 text-base" :disabled="opening" @click="openApp">📦 Ouvrir ma tournée</button>
    <p v-if="error" class="text-sm text-red-700">{{ error }}</p>
    <CourierSpace show-number @changed="(s) => (space = s)" />
  </div>
</template>
