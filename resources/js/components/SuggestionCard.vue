<script setup>
import { computed, onBeforeUnmount, onMounted, ref } from 'vue'
import { useRouter } from 'vue-router'
import ExplainMore from './ExplainMore.vue'
import Icon from './Icon.vue'
import http from '../lib/http'
import { openRecharge } from '../lib/credits'

/**
 * Carte « Bon à savoir » : un service utile proposé là où il sert, après l'action (commande enregistrée, live
 * préparé). Rien ne s'affiche quand le serveur n'a rien à proposer. « Plus tard » la fait revenir dans 7 jours, la
 * croix la ferme pour de bon ; un message vocal explique les avantages à qui préfère écouter.
 *
 * @prop place  endroit de l'application (order_saved, live_prepare)
 */
const props = defineProps({ place: { type: String, required: true } })
const router = useRouter()
const tip = ref(null)
const attention = computed(() => tip.value?.tone === 'attention')

onMounted(async () => {
  try {
    tip.value = (await http.get('/suggestions', { params: { place: props.place } })).data.data
  } catch {
    // sans réponse : pas de suggestion
  }
})

const tell = (action) => http.post(`/suggestions/${tip.value.key}`, { action }).catch(() => {})

function close(action) {
  tell(action)
  stop()
  tip.value = null
}

function open() {
  tell('open')
  stop()
  if (tip.value.cta.action === 'recharge') openRecharge()
  else router.push(tip.value.cta.to)
}

// Message vocal : lecture et pause, avancement, retiré s'il ne peut pas être lu
let player = null
const playing = ref(false)
const progress = ref(0)
const silent = ref(false)

function listen() {
  if (!player) {
    player = new Audio(tip.value.audio.url)
    player.addEventListener('timeupdate', () => (progress.value = player.duration ? Math.round((player.currentTime / player.duration) * 100) : 0))
    player.addEventListener('ended', () => ((playing.value = false), (progress.value = 0)))
    player.addEventListener('error', () => ((silent.value = true), (playing.value = false)))
    tell('listen')
  }
  if (playing.value) {
    player.pause()
    playing.value = false
  } else {
    player.play().then(() => (playing.value = true)).catch(() => (silent.value = true))
  }
}

function stop() {
  player?.pause()
  playing.value = false
}
onBeforeUnmount(stop)
</script>

<template>
  <section v-if="tip" class="card p-4" :class="attention ? 'border-ocre-200 bg-ocre-50' : ''" :aria-label="tip.kicker">
    <div class="flex items-center gap-2">
      <span class="grid h-8 w-8 shrink-0 place-items-center rounded-full" :class="attention ? 'bg-ocre-100 text-ocre-800' : 'bg-slate-100 text-slate-900'"><Icon name="lightbulb" :size="18" /></span>
      <span class="min-w-0 flex-1 text-xs font-bold tracking-wide uppercase" :class="attention ? 'text-ocre-800' : 'text-slate-600'">{{ tip.kicker }}</span>
      <button type="button" class="-mr-2 grid h-11 w-11 shrink-0 place-items-center rounded-full text-slate-600 hover:bg-slate-100" aria-label="Ne plus me le proposer" title="Ne plus me le proposer" @click="close('never')"><Icon name="close" :size="18" /></button>
    </div>
    <p class="explain mt-1">{{ tip.title }}</p>
    <p class="explain-detail mt-1">{{ tip.detail }}</p>
    <p v-if="tip.cost" class="explain-detail mt-1 font-semibold text-slate-900">{{ tip.cost }}</p>
    <ExplainMore v-if="tip.more?.length" label="Comment ça marche"><p v-for="line in tip.more" :key="line">{{ line }}</p></ExplainMore>
    <div v-if="tip.audio && !silent" class="mt-3 flex items-center gap-3 rounded-xl p-2" :class="attention ? 'bg-white' : 'bg-slate-50'">
      <button type="button" class="grid h-11 w-11 shrink-0 place-items-center rounded-full bg-slate-900 text-white hover:bg-slate-700" :aria-label="playing ? 'Mettre en pause' : 'Écouter l\'explication'" @click="listen"><Icon :name="playing ? 'pause' : 'play'" :size="18" /></button>
      <div class="min-w-0 flex-1">
        <b class="block text-sm text-slate-900">{{ playing ? 'Explication en cours' : 'Écouter l\'explication' }}</b>
        <div v-if="playing || progress" class="mt-1.5 h-1.5 overflow-hidden rounded-full bg-slate-200"><div class="h-full bg-slate-900" :style="{ width: `${progress}%` }"></div></div>
        <span v-else class="text-xs text-slate-600">Message vocal</span>
      </div>
    </div>
    <div class="mt-3 flex flex-wrap items-center gap-2">
      <button type="button" class="btn-primary" @click="open">{{ tip.cta.label }}</button>
      <button type="button" class="btn-ghost" @click="close('later')">Plus tard</button>
    </div>
  </section>
</template>
