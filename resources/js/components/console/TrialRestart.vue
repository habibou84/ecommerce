<script setup>
import { computed, ref, watch } from 'vue'
import Alert from '../Alert.vue'
import http, { errorMessage } from '../../lib/http'

// Nouvel essai pour toutes les boutiques, bonus à zéro : l'aperçu chiffré d'abord, puis le lancement confirmé
const plan = ref(null)
const done = ref(null)
const forever = ref(false)
const error = ref('')
const busy = ref(false)

const WHY = { paid: 'abonnement payé', covered: 'couverte par un abonnement payé', key: 'carte ou clé d\'accès', forever: 'gratuit à vie' }
const shown = computed(() => done.value ?? plan.value)
const n = (x) => Number(x ?? 0).toLocaleString('fr-FR')

async function preview() {
  busy.value = true
  error.value = ''
  done.value = null
  try {
    plan.value = (await http.get('/console/trial-restart', { params: { forever: forever.value ? 1 : 0 } })).data.data
  } catch (e) {
    error.value = errorMessage(e)
  } finally {
    busy.value = false
  }
}
watch(forever, () => preview())

async function run() {
  if (!window.confirm(`${n(plan.value.trial)} boutique(s) commencent un nouvel essai aujourd'hui, et ${n(plan.value.bonus_orders)} commandes offertes sont retirées. Chaque boutique est prévenue. Continuer ?`)) return
  busy.value = true
  error.value = ''
  try {
    done.value = (await http.post('/console/trial-restart', { confirm: true, forever: forever.value }, { timeout: 300000 })).data.data
    plan.value = null
  } catch (e) {
    error.value = errorMessage(e)
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <section class="card space-y-3 p-4 text-sm">
    <h3 class="text-base font-bold">Nouvel essai pour toutes les boutiques</h3>
    <p class="explain-detail">Tout le monde recommence l'essai aujourd'hui et les bonus offerts reviennent à zéro. Ce qui a été payé est gardé.</p>
    <Alert v-if="error">{{ error }}</Alert>
    <Alert v-if="done" tone="success">C'est fait : {{ n(done.trial) }} boutique(s) commencent leur essai aujourd'hui.</Alert>

    <button v-if="!shown" type="button" class="btn-secondary" :disabled="busy" @click="preview">{{ busy ? 'Calcul…' : 'Voir ce qui va changer' }}</button>
    <template v-else>
      <dl class="divide-y divide-slate-100 rounded-xl bg-slate-50 px-3">
        <div class="flex justify-between gap-3 py-2"><dt>Nouvel essai {{ shown.plan }} : {{ shown.days }} jours ou {{ n(shown.orders) }} commandes</dt><dd class="shrink-0 font-bold">{{ n(shown.trial) }} boutique(s)</dd></div>
        <div class="flex justify-between gap-3 py-2"><dt>Bonus offerts retirés</dt><dd class="shrink-0 text-right font-bold">{{ n(shown.bonus_orders) }} commandes<br />{{ n(shown.bonus_ai) }} actions IA</dd></div>
        <div class="flex justify-between gap-3 py-2"><dt>Achats gardés</dt><dd class="shrink-0 text-right font-bold">{{ n(shown.kept_orders) }} commandes<br />{{ n(shown.kept_ai) }} actions IA</dd></div>
        <div v-if="shown.closed" class="flex justify-between gap-3 py-2"><dt>Suspendues ou fermées : inchangées</dt><dd class="shrink-0 font-bold">{{ n(shown.closed) }}</dd></div>
        <div v-if="shown.done" class="flex justify-between gap-3 py-2"><dt>Déjà remises à l'essai depuis moins de 24 h</dt><dd class="shrink-0 font-bold">{{ n(shown.done) }}</dd></div>
      </dl>
      <div v-if="shown.kept.length">
        <p class="font-bold">Gardent leur offre ({{ shown.kept.length }})</p>
        <ul class="mt-1 max-h-48 space-y-1 overflow-auto">
          <li v-for="s in shown.kept" :key="s.id"><RouterLink :to="`/console/boutiques/${s.id}`" class="text-blue-600 underline">{{ s.name }}</RouterLink> : {{ WHY[s.why] }}</li>
        </ul>
      </div>
      <template v-if="plan">
        <Alert v-if="plan.free_for_all" tone="warning">« Gratuit pour tous » est en cours : il sera arrêté.</Alert>
        <label class="flex items-center gap-2"><input v-model="forever" type="checkbox" class="accent-emerald-700" :disabled="busy" /> Retirer aussi le « gratuit à vie »</label>
        <button type="button" class="btn-brand" :disabled="busy || !plan.trial" @click="run">{{ busy ? 'En cours…' : 'Lancer le nouvel essai' }}</button>
      </template>
    </template>
  </section>
</template>
