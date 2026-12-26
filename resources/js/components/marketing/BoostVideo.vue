<script setup>
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import http, { errorMessage } from '../../lib/http'

/**
 * Vidéo du téléphone : envoyée par morceaux à Meta (l'envoi continue pendant qu'on remplit la suite, et reprend après
 * une coupure de réseau), puis suivie jusqu'à ce qu'elle soit prête.
 *
 * Valeur : { id, ready, cover, url, percent, error } ou null. url : vidéo du téléphone, pour l'aperçu.
 *
 * @prop account compte publicitaire où la vidéo est envoyée (elle y reste : changer de compte la renvoie)
 */
const props = defineProps({ account: { type: String, required: true } })
const video = defineModel({ type: Object, default: null })

const MAX = 200 * 1024 * 1024
const file = ref(null)
const error = ref('')
let run = 0 // envoi en cours : un nouveau choix arrête le précédent
const wait = (ms) => new Promise((done) => setTimeout(done, ms))
const update = (data) => (video.value = { ...video.value, ...data })

function choose(e) {
  const chosen = e.target.files[0]
  e.target.value = ''
  if (!chosen) return
  if (!chosen.type.startsWith('video/')) return (error.value = 'Choisissez une vidéo.')
  if (chosen.size > MAX) return (error.value = 'Cette vidéo dépasse 200 Mo. Choisissez-en une plus courte.')
  if (video.value?.url) URL.revokeObjectURL(video.value.url)
  file.value = chosen
  send(URL.createObjectURL(chosen))
}

// Réseau coupé : le même morceau repart, jusqu'à 5 fois
async function part(form) {
  for (let tries = 1; ; tries++) {
    try {
      return (await http.post('/marketing/boost/video/part', form)).data.data
    } catch (e) {
      if (tries >= 5 || (e.response && e.response.status < 500 && e.response.status !== 429)) throw e
      await wait(1500 * tries)
    }
  }
}

async function send(url) {
  const mine = ++run
  const source = file.value
  error.value = ''
  video.value = { id: null, ready: false, cover: null, url, percent: 0, error: false }
  try {
    const start = (await http.post('/marketing/boost/video', { ad_account_id: props.account, bytes: source.size })).data.data
    let { from, to } = start
    while (from !== to) {
      if (mine !== run) return
      const form = new FormData()
      form.append('session', start.session)
      form.append('from', from)
      form.append('part', source.slice(from, to), 'video')
      const next = await part(form)
      if (mine !== run) return
      if (next.from <= from) throw new Error('blocked')
      ;({ from, to } = next)
      update({ percent: Math.min(99, Math.round((from / source.size) * 100)) })
    }
    if (mine !== run) return
    update({ id: start.video_id, percent: 100 })
    await follow(mine)
  } catch (e) {
    fail(mine, e)
  }
}
// Meta prépare la vidéo : regardée toutes les 4 secondes (10 minutes au plus)
async function follow(mine) {
  for (let k = 0; k < 150 && mine === run; k++) {
    const state = (await http.get(`/marketing/boost/video/${video.value.id}`)).data.data
    if (mine !== run) return
    if (state.ready) return update({ ready: true, cover: state.cover })
    await wait(4000)
  }
  if (mine === run) throw new Error('slow')
}
function fail(mine, e) {
  if (mine !== run) return
  error.value = e.message === 'slow' ? 'Meta prend plus de temps que prévu. Réessayez.' : errorMessage(e, 'La vidéo n\'est pas partie. Réessayez.')
  update({ error: true })
}
function retry() {
  if (video.value?.id) {
    const mine = ++run
    error.value = ''
    update({ error: false })
    follow(mine).catch((e) => fail(mine, e))
  } else if (file.value) send(video.value.url)
}

// Boost relancé : la vidéo est déjà chez Meta
if (video.value?.id && !video.value.ready) retry()
watch(() => props.account, () => {
  if (file.value) return send(video.value.url)
  run++
  video.value = null
})
onBeforeUnmount(() => {
  run++
  if (video.value?.url) URL.revokeObjectURL(video.value.url)
})
const state = computed(() => {
  const v = video.value
  if (!v || v.error) return ''
  if (v.ready) return 'Vidéo prête.'
  return v.id ? 'Meta prépare votre vidéo…' : `Envoi : ${v.percent} %`
})
</script>

<template>
  <div class="space-y-2">
    <p class="text-sm font-bold">Quelle vidéo ?</p>
    <video v-if="video?.url" :src="video.url" class="max-h-56 w-full rounded-xl bg-slate-900 object-contain" controls muted playsinline preload="metadata" />
    <img v-else-if="video?.cover" :src="video.cover" alt="" class="max-h-56 w-full rounded-xl bg-slate-900 object-contain">
    <label class="btn-secondary w-full cursor-pointer focus-within:outline-2">
      {{ video ? 'Changer de vidéo' : 'Choisir une vidéo' }}
      <input type="file" accept="video/*" class="sr-only" @change="choose">
    </label>
    <div v-if="state" class="space-y-1.5" aria-live="polite">
      <p class="text-sm font-bold">{{ state }}</p>
      <span v-if="!video.ready && !video.id" class="block h-2 overflow-hidden rounded-full bg-slate-200"><i class="block h-full rounded-full bg-emerald-700" :style="{ width: `${video.percent}%` }" /></span>
      <p v-if="!video.ready" class="text-sm">Vous pouvez continuer, sans fermer cet écran.</p>
    </div>
    <p v-if="error" class="text-sm font-bold text-red-700">{{ error }}</p>
    <button v-if="video?.error" type="button" class="btn-secondary w-full" @click="retry">Réessayer</button>
    <p v-if="!video" class="text-sm text-slate-600">15 à 30 secondes suffisent. 200 Mo au plus : préférez le wifi.</p>
  </div>
</template>
