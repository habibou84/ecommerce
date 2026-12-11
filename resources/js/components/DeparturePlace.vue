<script>
import http from '../lib/http'

// Liste officielle (communes et leurs quartiers) : lue une seule fois pour tous les écrans
let official = null
function loadOfficial() {
  official ??= http.get('/places/departure').then((r) => r.data.data).catch((e) => {
    official = null
    throw e
  })
  return official
}
</script>

<script setup>
import { computed, onMounted, ref } from 'vue'

// Commune d'une adresse de ramassage, choisie dans la liste officielle commune à Jibiat ; le quartier, facultatif,
// la précise. La valeur est le lieu retenu : le quartier s'il est choisi, sinon la commune.
const props = defineProps({
  modelValue: { type: Object, default: null },
  id: { type: String, required: true },
  disabled: { type: Boolean, default: false },
})
const emit = defineEmits(['update:modelValue'])

const communes = ref([])
const failed = ref(false)
onMounted(async () => {
  try {
    communes.value = await loadOfficial()
  } catch {
    failed.value = true
  }
})

const commune = computed(() => communes.value.find((c) => c.id === props.modelValue?.id || c.quarters.some((q) => q.id === props.modelValue?.id)) ?? null)
const quarterId = computed(() => (commune.value && commune.value.id !== props.modelValue?.id ? props.modelValue.id : ''))
// Communes rangées par ville, puis les villes sans commune
const groups = computed(() => {
  const byCity = new Map()
  for (const c of communes.value) {
    const key = c.city ?? 'Autres villes'
    byCity.set(key, [...(byCity.get(key) ?? []), c])
  }
  return [...byCity].map(([label, list]) => ({ label, list }))
})

function pickCommune(event) {
  const c = communes.value.find((x) => x.id === Number(event.target.value))
  emit('update:modelValue', c ? { id: c.id, label: c.name, ancestor_ids: [] } : null)
}
function pickQuarter(event) {
  const c = commune.value
  const q = c.quarters.find((x) => x.id === Number(event.target.value))
  emit('update:modelValue', q ? { id: q.id, label: `${q.name}, ${c.name}`, ancestor_ids: [c.id] } : { id: c.id, label: c.name, ancestor_ids: [] })
}
</script>

<template>
  <div class="grid gap-2 sm:grid-cols-2">
    <select :id="id" class="input" :value="commune?.id ?? ''" :disabled="disabled || !communes.length" aria-label="Commune" @change="pickCommune">
      <option value="">{{ failed ? 'Liste indisponible' : communes.length ? 'Choisir la commune…' : 'Chargement…' }}</option>
      <optgroup v-for="g in groups" :key="g.label" :label="g.label">
        <option v-for="c in g.list" :key="c.id" :value="c.id">{{ c.name }}</option>
      </optgroup>
    </select>
    <select v-if="commune?.quarters.length" class="input" :value="quarterId" :disabled="disabled" aria-label="Quartier (facultatif)" @change="pickQuarter">
      <option value="">Quartier (facultatif)</option>
      <option v-for="q in commune.quarters" :key="q.id" :value="q.id">{{ q.name }}</option>
    </select>
  </div>
</template>
