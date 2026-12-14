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
import SearchSelect from './SearchSelect.vue'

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
const quarterId = computed(() => (commune.value && commune.value.id !== props.modelValue?.id ? props.modelValue.id : null))
// Communes rangées par ville, puis les villes sans commune
const communeOptions = computed(() => communes.value.map((c) => ({ id: c.id, name: c.name, group: c.city ?? 'Autres villes' })))

function pickCommune(id) {
  const c = communes.value.find((x) => x.id === id)
  emit('update:modelValue', c ? { id: c.id, label: c.name, ancestor_ids: [] } : null)
}
function pickQuarter(id) {
  const c = commune.value
  const q = c.quarters.find((x) => x.id === id)
  emit('update:modelValue', q ? { id: q.id, label: `${q.name}, ${c.name}`, ancestor_ids: [c.id] } : { id: c.id, label: c.name, ancestor_ids: [] })
}
</script>

<template>
  <div class="grid gap-2 sm:grid-cols-2">
    <SearchSelect :id="id" :model-value="commune?.id ?? null" :options="communeOptions" label="Commune" :disabled="disabled || !communes.length"
      :placeholder="failed ? 'Liste indisponible' : communes.length ? 'Choisir la commune…' : 'Chargement…'" @update:model-value="pickCommune" />
    <SearchSelect v-if="commune?.quarters.length" :id="`${id}-quarter`" :model-value="quarterId" :options="commune.quarters" label="Quartier (facultatif)" :disabled="disabled"
      placeholder="Quartier (facultatif)" empty="Aucun quartier précis" @update:model-value="pickQuarter" />
  </div>
</template>
