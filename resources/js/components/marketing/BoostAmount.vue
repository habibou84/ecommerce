<script setup>
import { ref, watch } from 'vue'

/**
 * Budget par jour libre, en FCFA : boutons − et + de 500 F, ou montant écrit. Ramené entre 500 F et 1 000 000 F
 * (limites du serveur) quand on quitte le champ.
 */
const model = defineModel({ type: Number, required: true })
defineProps({ id: { type: String, required: true }, label: { type: String, required: true } })

const MIN = 500
const MAX = 1000000
const clamp = (n) => Math.min(MAX, Math.max(MIN, Math.round(n)))
const text = ref('')
watch(model, (n) => (text.value = new Intl.NumberFormat('fr-FR').format(n)), { immediate: true })

function typed() {
  const n = Number(text.value.replace(/\D/g, ''))
  if (n >= MIN && n <= MAX) model.value = n
}
function leave() {
  model.value = clamp(Number(text.value.replace(/\D/g, '')) || model.value)
  text.value = new Intl.NumberFormat('fr-FR').format(model.value)
}
</script>

<template>
  <div>
    <label :for="id" class="text-sm font-bold">{{ label }}</label>
    <div class="mt-1.5 flex items-center gap-2">
      <button type="button" class="h-12 w-12 shrink-0 rounded-xl border border-field bg-white text-2xl font-bold" aria-label="Diminuer de 500 F" @click="model = clamp(model - 500)">−</button>
      <span class="relative min-w-0 flex-1">
        <input :id="id" v-model="text" inputmode="numeric" autocomplete="off" class="input h-12 pr-8 text-center font-bold tabular-nums" @input="typed" @blur="leave" @keydown.enter="leave">
        <span class="pointer-events-none absolute inset-y-0 right-3 grid place-items-center font-bold text-slate-500" aria-hidden="true">F</span>
      </span>
      <button type="button" class="h-12 w-12 shrink-0 rounded-xl border border-field bg-white text-2xl font-bold" aria-label="Augmenter de 500 F" @click="model = clamp(model + 500)">+</button>
    </div>
  </div>
</template>
