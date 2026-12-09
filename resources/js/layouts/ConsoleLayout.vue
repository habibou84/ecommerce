<script setup>
import { onMounted, onUnmounted, ref, watch } from 'vue'
import { install, isIos, promptInstall } from '../lib/install'
import { useRoute, useRouter } from 'vue-router'
import { useConsoleStore } from '../stores/console'

// Logo servi tel quel depuis public/ (pas importé par Vite)
const LOGO = '/brand/logo-256.png'

const console_ = useConsoleStore()
const router = useRouter()
const route = useRoute()
const menuOpen = ref(false)

// Menu par espace de travail ; « badge » : pastille lue dans le magasin de la console
const GROUPS = [
  { label: 'Pilotage', items: [
    { to: '/console', label: 'Tableau de bord', exact: true },
    { to: '/console/a-traiter', label: 'À traiter', badge: 'todo', urgent: true },
  ] },
  { label: 'Clients', items: [
    { to: '/console/boutiques', label: 'Espaces marchands' },
    { to: '/console/utilisateurs', label: 'Utilisateurs' },
    { to: '/console/whatsapp', label: 'WhatsApp', badge: 'unreadMessages' },
    { to: '/console/whatsapp-boutiques', label: 'WhatsApp des boutiques' },
  ] },
  { label: 'Offre', items: [
    { to: '/console/offres', label: 'Offres' },
    { to: '/console/tarifs', label: 'Tarifs' },
    { to: '/console/fonctions', label: 'Fonctions' },
    { to: '/console/cles', label: 'Clés d\'accès' },
    { to: '/console/materiel', label: 'Matériel' },
    { to: '/console/sachets', label: 'Sachets' },
    { to: '/console/parrainage', label: 'Parrainage' },
  ] },
  { label: 'Finance', items: [
    { to: '/console/paiements', label: 'Paiements', badge: 'pendingPayments' },
    { to: '/console/factures', label: 'Factures' },
    { to: '/console/ia', label: 'Assistant IA' },
  ] },
  { label: 'Plateforme', items: [
    { to: '/console/aide', label: 'Centre d\'aide' },
    { to: '/console/sante', label: 'Santé' },
    { to: '/console/journal', label: 'Journal' },
    { to: '/console/equipe', label: 'Équipe' },
    { to: '/console/reglages', label: 'Réglages' },
  ] },
]
// Une fiche (boutique) garde son écran de liste allumé dans le menu
const isActive = (item) => route.path === item.to || (!item.exact && route.path.startsWith(`${item.to}/`))

// Pastilles relues chaque minute et à chaque changement d'écran
let timer
// Console installable : le service worker (notifications, démarrage hors ligne) et le bouton « Installer »
const iosHelp = ref(false)
const showInstall = () => !install.installed && (install.prompt || isIos())
async function installApp() {
  if (install.prompt) await promptInstall()
  else iosHelp.value = !iosHelp.value
}
onMounted(() => {
  if ('serviceWorker' in navigator) navigator.serviceWorker.register('/sw.js').catch(() => {})
  console_.refreshPending()
  timer = setInterval(() => console_.refreshPending(), 60000)
})
onUnmounted(() => clearInterval(timer))
watch(() => route.path, () => console_.refreshPending())

async function logout() {
  await console_.logout()
  router.push('/console/connexion')
}
</script>

<template>
  <div class="min-h-screen bg-slate-50">
    <header class="border-b border-slate-800 bg-slate-900 text-white print:hidden">
      <div class="flex flex-wrap items-center gap-x-4 gap-y-2 px-4 py-3">
        <button type="button" class="rounded bg-white/10 px-3 py-1.5 text-sm hover:bg-white/20 lg:hidden" :aria-expanded="menuOpen" aria-controls="console-menu" @click="menuOpen = !menuOpen">
          ☰ Menu<span v-if="console_.todo" class="ml-1.5 rounded-full bg-red-600 px-1.5 text-xs font-semibold text-white">{{ console_.todo }}</span>
        </button>
        <RouterLink to="/console" class="flex items-center gap-2 font-semibold"><img :src="LOGO" alt="" class="h-7 w-7" width="28" height="28">Jibiat Marchand <span class="rounded bg-amber-400 px-1.5 py-0.5 text-xs text-slate-900">Console</span></RouterLink>
        <RouterLink to="/console/compte" class="ml-auto min-w-0 truncate text-sm text-slate-300 hover:text-white">{{ console_.admin?.name }}<span v-if="console_.admin && !console_.admin.email" class="ml-1.5 rounded-full bg-amber-400 px-1.5 text-xs font-semibold text-slate-900" title="Ajoutez votre e-mail pour recevoir le code de connexion">!</span></RouterLink>
        <button v-if="showInstall()" class="rounded bg-white/10 px-2.5 py-1 text-sm text-white hover:bg-white/20" @click="installApp">Installer</button>
        <button class="text-sm text-slate-300 hover:text-white" @click="logout">Déconnexion</button>
      </div>
      <p v-if="iosHelp" class="px-4 pb-3 text-sm text-slate-300">Sur iPhone : touchez le bouton Partager de Safari, puis « Sur l'écran d'accueil ».</p>
    </header>
    <div class="lg:flex">
      <!-- Menu par espace de travail : toujours visible sur grand écran, replié derrière « Menu » sur téléphone -->
      <nav id="console-menu" class="border-b border-slate-200 bg-white px-3 py-3 text-sm print:hidden lg:block lg:min-h-[calc(100vh-3.25rem)] lg:w-60 lg:shrink-0 lg:border-b-0 lg:border-r" :class="menuOpen ? 'block' : 'hidden'" aria-label="Menu de la console">
        <div v-for="group in GROUPS" :key="group.label" class="mb-4 last:mb-0">
          <p class="px-3 pb-1 text-xs font-semibold uppercase tracking-wide text-slate-500">{{ group.label }}</p>
          <RouterLink v-for="item in group.items" :key="item.to" :to="item.to" :aria-current="isActive(item) ? 'page' : undefined"
                      class="flex items-center justify-between gap-2 rounded-lg px-3 py-1.5" :class="isActive(item) ? 'bg-slate-900 font-medium text-white' : 'text-slate-700 hover:bg-slate-100'" @click="menuOpen = false">
            <span>{{ item.label }}</span>
            <span v-if="item.badge && console_[item.badge]" class="rounded-full px-2 text-xs font-semibold" :class="item.urgent ? 'bg-red-600 text-white' : 'bg-amber-400 text-slate-900'">{{ console_[item.badge] }}</span>
          </RouterLink>
        </div>
      </nav>
      <main class="min-w-0 flex-1 px-4 py-6 md:px-6">
        <div class="mx-auto max-w-6xl">
          <RouterView />
        </div>
      </main>
    </div>
  </div>
</template>
