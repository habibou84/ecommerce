<script setup>
import { onBeforeUnmount, onMounted, ref } from 'vue'
import http from '../lib/http'
import { availabilityTone } from '../lib/shipping'

// « Livreurs disponibles maintenant » : entreprises Jibiat connectées qui partagent la disponibilité de leurs livreurs
// près du lieu de ramassage de la boutique (formule Pro chez elles). Rafraîchi chaque minute ; rien sans elles.
const carriers = ref([])
let timer = null

async function load() {
  try {
    carriers.value = (await http.get('/orders/carrier-availability')).data.data
  } catch {
    // Bandeau d'information : une erreur ne gêne pas la liste des commandes
  }
}

onMounted(() => {
  load()
  timer = setInterval(load, 60_000)
})
onBeforeUnmount(() => clearInterval(timer))
</script>

<template>
  <section v-if="carriers.length" class="rounded-2xl border border-slate-200 bg-white p-3" aria-label="Livreurs disponibles maintenant">
    <p class="mb-2 text-xs font-bold uppercase tracking-wide text-slate-500">Livreurs disponibles maintenant</p>
    <ul class="flex gap-2 overflow-x-auto">
      <li v-for="c in carriers" :key="c.connection_id" class="min-w-64 max-w-sm shrink-0 rounded-xl px-3 py-2" :class="availabilityTone(c.availability).chip">
        <p class="flex items-center gap-2 text-sm font-semibold">
          <span class="h-2.5 w-2.5 shrink-0 rounded-full" :class="availabilityTone(c.availability).dot" />{{ c.name }}
          <span class="font-normal opacity-80">· {{ c.availability.label }}</span>
        </p>
        <p class="mt-0.5 text-sm">{{ c.availability.message }}</p>
        <p v-for="(t, i) in c.availability.return_trips.slice(0, 2)" :key="i" class="mt-0.5 text-xs opacity-90">
          🔁 {{ t.in_progress ? 'Rentre maintenant' : 'Rentrera plus tard' }} de {{ t.ends_in }} vers {{ t.heads_to.join(', ') }}
        </p>
      </li>
    </ul>
  </section>
</template>
