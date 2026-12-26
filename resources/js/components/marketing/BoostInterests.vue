<script setup>
import { ref } from 'vue'
import http, { errorMessage } from '../../lib/http'

/**
 * Centres d'intérêt d'un boost : cherchés chez Meta (idées à toucher, ou mot écrit), 10 au plus. La pub est montrée aux
 * personnes qui en ont au moins un.
 */
const chosen = defineModel({ type: Array, required: true })

const IDEAS = ['Mode', 'Beauté', 'Chaussures', 'Bijoux', 'Cuisine', 'Maison', 'Bébé', 'Téléphone']
const MAX = 10
const search = ref('')
const found = ref(null)
const error = ref('')
const busy = ref(false)
let timer
let asked = 0

async function find(words) {
  const n = ++asked
  busy.value = true
  error.value = ''
  try {
    const rows = (await http.get('/marketing/boost/interests', { params: { q: words } })).data.data
    if (n === asked) found.value = rows
  } catch (e) {
    if (n === asked) error.value = errorMessage(e)
  } finally {
    if (n === asked) busy.value = false
  }
}
function typed() {
  clearTimeout(timer)
  const words = search.value.trim()
  if (words.length < 2) {
    asked++
    busy.value = false
    found.value = null
    return
  }
  timer = setTimeout(() => find(words), 350)
}
function idea(word) {
  clearTimeout(timer)
  search.value = word
  find(word)
}
const has = (i) => chosen.value.some((c) => c.id === i.id)
function toggle(i) {
  if (has(i)) chosen.value = chosen.value.filter((c) => c.id !== i.id)
  else if (chosen.value.length < MAX) chosen.value = [...chosen.value, i]
}
</script>

<template>
  <div class="space-y-2">
    <label for="boost-interests" class="text-sm font-bold">Centres d'intérêt</label>
    <div v-if="chosen.length" class="flex flex-wrap gap-1.5">
      <button v-for="i in chosen" :key="i.id" type="button" class="chip-on min-h-11 rounded-full border-2 px-3 text-sm font-bold" :aria-label="`Retirer ${i.name}`" @click="toggle(i)">{{ i.name }} ✕</button>
    </div>
    <input id="boost-interests" v-model="search" type="search" class="input" maxlength="60" placeholder="Chercher : mode, beauté…" @input="typed">
    <div v-if="!found && !busy" class="flex flex-wrap gap-1.5">
      <button v-for="w in IDEAS" :key="w" type="button" class="min-h-11 rounded-full border-2 border-slate-200 px-3 text-sm font-bold" @click="idea(w)">{{ w }}</button>
    </div>
    <p v-if="error" class="text-sm font-bold text-red-700">{{ error }}</p>
    <p v-else-if="busy" class="text-sm text-slate-500">Recherche chez Meta…</p>
    <p v-else-if="found && !found.length" class="text-sm">Rien trouvé. Essayez un autre mot.</p>
    <div v-else-if="found" class="flex flex-wrap gap-1.5">
      <button v-for="i in found.filter((x) => !has(x))" :key="i.id" type="button" class="min-h-11 rounded-full border-2 border-slate-200 px-3 text-sm font-bold disabled:opacity-50" :disabled="chosen.length >= MAX" @click="toggle(i)">+ {{ i.name }}</button>
    </div>
    <p v-if="chosen.length" class="text-sm text-slate-600">La pub va à ceux qui aiment au moins un de ces sujets.</p>
  </div>
</template>
