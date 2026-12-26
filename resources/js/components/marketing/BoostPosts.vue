<script setup>
import { ref, watch } from 'vue'
import http, { errorMessage } from '../../lib/http'

/**
 * Choix d'une publication de la page Facebook à booster (celles qui ont une image et que Meta accepte).
 *
 * @prop page  page Facebook choisie
 * @prop first publication à reprendre (boost relancé), ou null
 */
const props = defineProps({ page: { type: String, required: true }, first: { type: String, default: null } })
const post = defineModel({ type: Object, default: null })

const posts = ref(null)
const error = ref('')
async function load() {
  const page = props.page
  posts.value = null
  error.value = ''
  if (!page) return
  try {
    const rows = (await http.get('/marketing/boost/posts', { params: { page_id: page } })).data.data
    if (page !== props.page) return
    posts.value = rows
    const wanted = post.value?.id ?? props.first
    post.value = rows.find((p) => p.id === wanted) ?? null
  } catch (e) {
    if (page === props.page) error.value = errorMessage(e)
  }
}
watch(() => props.page, load, { immediate: true })
const day = (at) => (at ? new Date(at).toLocaleDateString('fr-FR', { day: 'numeric', month: 'long' }) : '')
</script>

<template>
  <div class="space-y-1.5">
    <p class="text-sm font-bold">Quelle publication ?</p>
    <div v-if="error" class="space-y-2">
      <p class="text-sm font-bold text-red-700">{{ error }}</p>
      <button type="button" class="btn-secondary w-full" @click="load">Réessayer</button>
    </div>
    <p v-else-if="!posts" class="text-sm text-slate-500">Chargement…</p>
    <p v-else-if="!posts.length" class="rounded-xl bg-slate-50 p-3 text-sm">Aucune publication avec une photo ou une vidéo sur cette page.</p>
    <div v-else class="max-h-72 space-y-1.5 overflow-y-auto">
      <button v-for="p in posts" :key="p.id" type="button" class="flex w-full items-center gap-2.5 rounded-xl border-2 p-2 text-left" :class="post?.id === p.id ? 'border-emerald-700 bg-emerald-50' : 'border-slate-200'" :aria-pressed="post?.id === p.id" @click="post = p">
        <img :src="p.picture" alt="" class="h-12 w-12 shrink-0 rounded-lg object-cover" loading="lazy">
        <span class="min-w-0 flex-1"><b class="block truncate text-sm">{{ p.message || 'Sans texte' }}</b><span class="text-xs text-slate-500">{{ day(p.at) }}</span></span>
      </button>
    </div>
  </div>
</template>
