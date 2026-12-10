<script setup>
import { onMounted, ref } from 'vue'
import Alert from '../../components/Alert.vue'
import http, { errorMessage } from '../../lib/http'

/**
 * Console › Réglages : l'inscription de nouvelles boutiques (même décision que la ligne « Inscription » du catalogue
 * des fonctions), et où se trouve chaque réglage de la plateforme.
 */
const signup = ref(null) // on | test | hidden
const error = ref('')
const saved = ref('')
const busy = ref(false)

const ELSEWHERE = [
  { to: '/console/offres', label: 'Gratuité pour tous', detail: 'Offre donnée à toutes les boutiques, date de fin, bandeau.' },
  { to: '/console/tarifs', label: 'Tarifs et cadeaux de départ', detail: 'Packs de commandes, illimité 30 jours, solde offert à l\'inscription.' },
  { to: '/console/paiements', label: 'Paiement des abonnements', detail: 'Compte Wave, QR code, alertes et envoi des e-mails.' },
  { to: '/console/whatsapp', label: 'WhatsApp du support', detail: 'Numéro relié, inscription par WhatsApp, messages d\'accueil, SMS de secours.' },
  { to: '/console/parrainage', label: 'Parrainage', detail: 'Part des entreprises de livraison et durée.' },
  { to: '/console/cles', label: 'Clés d\'accès', detail: 'Cartes Membre Premium et lots de clés.' },
  { to: '/console/reglages/jibiat', label: 'Liaison avec Jibiat', detail: 'Secrets partagés (cartes Premium, connexion directe) et adresses de Jibiat.' },
  { to: '/console/fonctions', label: 'Fonctions', detail: 'Chaque fonction masquée, en test ou active.' },
  { to: '/console/equipe', label: 'Équipe de la console', detail: 'Administrateurs, validation en deux étapes, sessions.' },
]

onMounted(async () => {
  try {
    signup.value = (await http.get('/console/features')).data.data.features.find((f) => f.key === 'signup')?.state ?? 'on'
  } catch (e) {
    error.value = errorMessage(e)
  }
})

async function setSignup(open) {
  if (!open && !window.confirm('Fermer l\'inscription ? Plus aucune boutique ne pourra se créer depuis le site. Les boutiques existantes ne changent pas.')) return
  busy.value = true
  error.value = ''
  try {
    await http.put('/console/features/signup', { state: open ? 'on' : 'hidden' })
    signup.value = open ? 'on' : 'hidden'
    saved.value = open ? 'Inscription ouverte.' : 'Inscription fermée.'
  } catch (e) {
    error.value = errorMessage(e)
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <div class="space-y-5">
    <h1 class="text-2xl font-semibold">Réglages</h1>
    <Alert v-if="error">{{ error }}</Alert>
    <Alert v-if="saved" tone="success">{{ saved }}</Alert>

    <section class="card space-y-3 p-4 text-sm">
      <h2 class="text-base font-semibold">Inscription de nouvelles boutiques</h2>
      <div>
        <p class="explain">{{ signup === 'on' ? 'Ouverte : tout le monde peut créer son espace marchand.' : signup === null ? 'Chargement…' : 'Fermée : le site ne crée plus d\'espace marchand.' }}</p>
        <p class="explain-detail">Les boutiques déjà créées ne changent pas. Chaque changement est noté dans le Journal.</p>
      </div>
      <button v-if="signup === 'on'" type="button" class="btn-ghost text-red-600" :disabled="busy" @click="setSignup(false)">Fermer l'inscription</button>
      <button v-else-if="signup" type="button" class="btn-brand" :disabled="busy" @click="setSignup(true)">Ouvrir l'inscription</button>
    </section>

    <section class="card p-4 text-sm">
      <h2 class="text-base font-semibold">Les autres réglages</h2>
      <p class="explain-detail mb-2">Chaque réglage reste sur l'écran qu'il concerne.</p>
      <ul class="divide-y divide-slate-100">
        <li v-for="item in ELSEWHERE" :key="item.to">
          <RouterLink :to="item.to" class="flex items-center gap-3 py-2 hover:text-emerald-800">
            <span class="min-w-0 flex-1"><span class="block font-medium">{{ item.label }}</span><span class="block text-slate-500">{{ item.detail }}</span></span>
            <span class="text-slate-500" aria-hidden="true">›</span>
          </RouterLink>
        </li>
      </ul>
    </section>
  </div>
</template>
