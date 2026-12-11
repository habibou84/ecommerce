<script setup>
import { computed, nextTick, ref } from 'vue'

// Liste déroulante avec barre de recherche : on ouvre, on tape quelques lettres (accents et majuscules ignorés),
// on touche le choix. `options` : [{ id, name, group }] ; `empty` : libellé du choix vide, s'il est permis.
const props = defineProps({
  modelValue: { type: [Number, String], default: null },
  options: { type: Array, required: true },
  id: { type: String, required: true },
  placeholder: { type: String, default: 'Choisir…' },
  empty: { type: String, default: '' },
  label: { type: String, default: '' },
  disabled: { type: Boolean, default: false },
})
const emit = defineEmits(['update:modelValue'])

const open = ref(false)
const search = ref('')
const input = ref(null)
const root = ref(null)
const fold = (text) => String(text ?? '').normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase().replace(/[^a-z0-9]+/g, ' ').trim()

const current = computed(() => props.options.find((o) => o.id === props.modelValue) ?? null)
const found = computed(() => {
  const q = fold(search.value)
  return q ? props.options.filter((o) => fold(o.name).includes(q)) : props.options
})
// Rangés par groupe (ville), dans l'ordre de la liste
const groups = computed(() => {
  const by = new Map()
  for (const o of found.value) by.set(o.group ?? '', [...(by.get(o.group ?? '') ?? []), o])
  return [...by].map(([name, list]) => ({ name, list }))
})

async function toggle() {
  if (props.disabled) return
  open.value = !open.value
  search.value = ''
  if (open.value) {
    await nextTick()
    input.value?.focus()
  }
}
function choose(id) {
  emit('update:modelValue', id)
  open.value = false
}
function leave(event) {
  if (!root.value?.contains(event.relatedTarget)) open.value = false
}
</script>

<template>
  <div ref="root" class="relative" @focusout="leave" @keydown.esc.stop="open = false">
    <button :id="id" type="button" class="input flex w-full items-center justify-between gap-2 text-left" :class="{ 'opacity-60': disabled }" :disabled="disabled" :aria-label="label || placeholder" aria-haspopup="listbox" :aria-expanded="open" @click="toggle">
      <span class="min-w-0 flex-1 truncate" :class="{ 'text-slate-500': !current }">{{ current?.name ?? placeholder }}</span>
      <span class="shrink-0 text-xs text-slate-500" aria-hidden="true">▾</span>
    </button>
    <div v-if="open" class="absolute z-30 mt-1 w-full rounded-lg border border-slate-200 bg-white shadow-lg">
      <div class="border-b border-slate-100 p-2">
        <input ref="input" v-model="search" type="search" class="input" :placeholder="`Rechercher…`" :aria-label="`Rechercher : ${label || placeholder}`" autocomplete="off" @keydown.enter.prevent="found.length && choose(found[0].id)" />
      </div>
      <ul class="max-h-60 overflow-y-auto py-1" role="listbox">
        <li v-if="empty && !search">
          <button type="button" class="w-full px-3 py-2 text-left text-sm text-slate-600 hover:bg-emerald-50" @mousedown.prevent @click="choose(null)">{{ empty }}</button>
        </li>
        <template v-for="g in groups" :key="g.name">
          <li v-if="g.name" class="px-3 pb-1 pt-2 text-xs font-bold uppercase tracking-wide text-slate-500">{{ g.name }}</li>
          <li v-for="o in g.list" :key="o.id">
            <button type="button" role="option" :aria-selected="o.id === modelValue" class="w-full px-3 py-2 text-left text-sm hover:bg-emerald-50" :class="{ 'bg-emerald-50 font-semibold': o.id === modelValue }" @mousedown.prevent @click="choose(o.id)">{{ o.name }}</button>
          </li>
        </template>
        <li v-if="!found.length" class="px-3 py-2 text-sm text-slate-500">Aucun résultat pour « {{ search }} ».</li>
      </ul>
    </div>
  </div>
</template>
