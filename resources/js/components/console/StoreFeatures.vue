<script setup>
import { computed, onMounted, reactive, ref } from 'vue'
import Alert from '../Alert.vue'
import Field from '../Field.vue'
import Modal from '../Modal.vue'
import http, { errorMessage } from '../../lib/http'
import { formatDate } from '../../lib/format'

/**
 * Fiche boutique › Fonctions : chaque fonction du catalogue, ouverte ou non pour cette boutique, et pourquoi. La
 * console peut offrir ou couper une fonction pour cette boutique, avec un motif et une date de fin.
 */
const props = defineProps({ storeId: { type: [String, Number], required: true } })
const emit = defineEmits(['changed'])

const rows = ref(null)
const error = ref('')
const busy = ref(false)
const modal = ref(null) // { feature, state }
const form = reactive({ reason: '', until: '' })

const SOURCES = {
  switch: 'Masquée pour toute la plateforme',
  test: 'En test (boutiques choisies)',
  grant: 'Sur autorisation',
  offered: 'Offerte à cette boutique',
  cut: 'Coupée pour cette boutique',
  plan: 'Selon son offre',
  base: 'Ouverte à toutes',
}

const groups = computed(() => {
  const out = {}
  for (const f of rows.value ?? []) (out[f.group] ??= []).push(f)
  return out
})
const today = new Date().toISOString().slice(0, 10)

async function load() {
  try {
    rows.value = (await http.get(`/console/stores/${props.storeId}/features`)).data.data
  } catch (e) {
    error.value = errorMessage(e)
  }
}
onMounted(load)

function open(feature, state) {
  Object.assign(form, { reason: '', until: '' })
  error.value = ''
  modal.value = { feature, state }
}

async function decide(feature, payload) {
  busy.value = true
  error.value = ''
  try {
    rows.value = (await http.put(`/console/stores/${props.storeId}/features/${feature.key}`, payload)).data.data
    modal.value = null
    emit('changed')
  } catch (e) {
    error.value = errorMessage(e)
  } finally {
    busy.value = false
  }
}
function reset(feature) {
  // WhatsApp par QR code retiré : la liaison en cours de la boutique est déconnectée
  if (feature.key === 'whatsapp_qr' && !window.confirm('Retirer le WhatsApp par QR code ? Le téléphone relié de cette boutique sera déconnecté.')) return
  decide(feature, { state: null })
}
</script>

<template>
  <section class="card p-4 text-sm">
    <h3 class="font-semibold">Fonctions</h3>
    <p class="explain-detail mb-2">Offrir ou couper une fonction pour cette boutique seulement. À la date de fin, la boutique revient à la règle générale.</p>
    <Alert v-if="error && !modal">{{ error }}</Alert>
    <p v-if="!rows && !error" class="text-slate-500">Chargement…</p>
    <div v-for="(features, group) in groups" :key="group" class="mt-3">
      <h4 class="text-xs font-semibold uppercase tracking-wide text-slate-500">{{ group }}</h4>
      <ul class="divide-y divide-slate-100">
        <li v-for="f in features" :key="f.key" class="flex flex-wrap items-center gap-x-3 gap-y-1 py-2">
          <span class="h-2.5 w-2.5 shrink-0 rounded-full" :class="f.on ? 'bg-emerald-600' : 'bg-slate-300'" :title="f.on ? 'Ouverte' : 'Fermée'"></span>
          <div class="min-w-0 flex-1">
            <p class="font-medium">{{ f.label }}</p>
            <p class="text-slate-500">
              {{ f.on ? 'Ouverte' : 'Fermée' }} · {{ SOURCES[f.source] ?? f.source }}<template v-if="f.until"> jusqu'au {{ formatDate(f.until) }}</template><template v-if="f.reason"> — {{ f.reason }}</template>
            </p>
          </div>
          <template v-if="f.source !== 'switch'">
            <button v-if="f.source === 'offered' || f.source === 'cut'" type="button" class="btn-ghost" :disabled="busy" @click="reset(f)">{{ f.tier === 'grant' ? 'Retirer l\'autorisation' : 'Revenir à la règle générale' }}</button>
            <button v-if="f.source !== 'offered'" type="button" class="btn-ghost text-emerald-700" :disabled="busy" @click="open(f, 'on')">{{ f.tier === 'grant' ? 'Autoriser' : 'Offrir' }}</button>
            <button v-if="f.source !== 'cut' && f.tier !== 'grant'" type="button" class="btn-ghost text-red-600" :disabled="busy" @click="open(f, 'off')">Couper</button>
          </template>
        </li>
      </ul>
    </div>

    <Modal v-if="modal" :title="`${modal.state === 'on' ? 'Offrir' : 'Couper'} « ${modal.feature.label} »`" @close="modal = null">
      <form class="space-y-4" @submit.prevent="decide(modal.feature, { state: modal.state, reason: form.reason, until: form.until || null })">
        <Alert v-if="error">{{ error }}</Alert>
        <p class="explain-detail">
          {{ modal.state === 'on' ? 'La boutique a la fonction, quelle que soit son offre.' : 'La boutique ne voit plus la fonction, même si son offre la comprend. Rien n\'est supprimé.' }}
          L'interrupteur général de la plateforme garde le dernier mot.
        </p>
        <Field id="feat-reason" label="Motif (noté dans le journal)"><input id="feat-reason" v-model="form.reason" class="input" minlength="3" maxlength="200" required placeholder="ex. Geste commercial, essai avant achat" /></Field>
        <Field id="feat-until" label="Jusqu'au (vide : sans date de fin)"><input id="feat-until" v-model="form.until" type="date" :min="today" class="input w-48" /></Field>
        <button :class="modal.state === 'on' ? 'btn-brand w-full' : 'btn-danger w-full'" :disabled="busy">{{ modal.state === 'on' ? 'Offrir' : 'Couper' }}</button>
      </form>
    </Modal>
  </section>
</template>
