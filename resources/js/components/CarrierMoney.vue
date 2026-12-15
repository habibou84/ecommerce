<script setup>
import { onMounted, reactive, ref } from 'vue'
import Alert from './Alert.vue'
import Field from './Field.vue'
import http, { errorMessage } from '../lib/http'
import { formatDate, money } from '../lib/format'

// Argent chez une entreprise de livraison Jibiat : ce qu'elle doit d'après son propre relevé, et comment
// le marchand veut être payé. Ce qu'il ajoute ou change reste « à vérifier » par l'entreprise.
const props = defineProps({ connectionId: { type: Number, required: true }, carrier: { type: String, required: true } })

const data = ref(null)
const error = ref('')
const saving = ref(false)
const form = reactive({ open: false, id: null, type: 'wave', number: '', holder_name: '', bank_name: '' })

const STATUS = {
  pending: { label: 'À vérifier par l\'entreprise', tone: 'bg-amber-100 text-amber-900' },
  verified: { label: 'Vérifié', tone: 'bg-emerald-100 text-emerald-800' },
  rejected: { label: 'Refusé', tone: 'bg-red-100 text-red-800' },
}

async function load() {
  error.value = ''
  try {
    data.value = (await http.get(`/carriers/${props.connectionId}/money`)).data.data
  } catch (e) {
    error.value = errorMessage(e)
  }
}
onMounted(load)

function edit(method = null) {
  Object.assign(form, { open: true, id: method?.id ?? null, type: method?.type ?? 'wave', number: method?.display_number ?? '', holder_name: method?.holder_name ?? '', bank_name: method?.bank_name ?? '' })
}

async function run(action) {
  error.value = ''
  saving.value = true
  try {
    await action()
    form.open = false
    await load()
  } catch (e) {
    error.value = errorMessage(e)
  } finally {
    saving.value = false
  }
}

const save = () => run(() => {
  const body = { type: form.type, number: form.number, holder_name: form.holder_name || null, bank_name: form.type === 'bank' ? form.bank_name : null }
  return form.id ? http.patch(`/carriers/${props.connectionId}/payment-methods/${form.id}`, body) : http.post(`/carriers/${props.connectionId}/payment-methods`, body)
})
const prefer = (m) => run(() => http.post(`/carriers/${props.connectionId}/payment-methods/${m.id}/preferred`))
const remove = (m) => window.confirm(`Retirer ${m.summary} ?`) && run(() => http.delete(`/carriers/${props.connectionId}/payment-methods/${m.id}`))
</script>

<template>
  <div class="space-y-4 text-sm">
    <Alert v-if="error">{{ error }}</Alert>
    <p v-if="!data && !error" class="text-slate-500">Chargement…</p>
    <p v-else-if="data && !data.supported" class="explain-detail">
      {{ carrier }} n'envoie pas encore son relevé ici. Le montant affiché dans la liste est calculé à partir de vos livraisons.
    </p>
    <template v-else-if="data">
      <section class="rounded-lg border border-slate-200 p-3">
        <p class="text-slate-600">{{ carrier }} vous doit, d'après son relevé</p>
        <p class="text-2xl font-semibold">{{ money(data.balance.unpaid_total) }}</p>
        <ul class="mt-2 space-y-1 text-slate-700">
          <li class="flex justify-between"><span>Prêt à vous être reversé</span><strong>{{ money(data.balance.available) }}</strong></li>
          <li class="flex justify-between"><span>Encaissé, pas encore remis par ses livreurs</span><strong>{{ money(data.balance.pending_cash) }}</strong></li>
        </ul>
        <p v-if="data.balance.last_payout" class="mt-2 text-xs text-slate-500">
          Dernier reversement : {{ money(data.balance.last_payout.net_amount) }} le {{ formatDate(data.balance.last_payout.paid_at) }} ({{ data.balance.last_payout.reference }})
        </p>
      </section>

      <section class="space-y-2">
        <h3 class="font-semibold">Comment {{ carrier }} me paie</h3>
        <p v-if="!data.methods.length" class="explain-detail">Aucun moyen de paiement. Ajoutez votre numéro Wave, Orange Money ou votre compte bancaire.</p>
        <ul class="divide-y divide-slate-100 rounded-lg border border-slate-200">
          <li v-for="m in data.methods" :key="m.id" class="space-y-1 px-3 py-2">
            <div class="flex flex-wrap items-center gap-2">
              <span class="font-medium">{{ m.summary }}</span>
              <span v-if="m.is_preferred" class="rounded-full bg-slate-900 px-2 py-0.5 text-xs text-white">Préféré</span>
              <span class="rounded-full px-2 py-0.5 text-xs" :class="STATUS[m.status]?.tone">{{ STATUS[m.status]?.label ?? m.status }}</span>
            </div>
            <p v-if="m.holder_name" class="text-xs text-slate-500">Au nom de {{ m.holder_name }}</p>
            <p v-if="m.rejected_reason" class="text-xs text-red-700">{{ m.rejected_reason }}</p>
            <div class="flex flex-wrap gap-3 text-xs">
              <button v-if="!m.is_preferred" class="underline" :disabled="saving" @click="prefer(m)">Mettre en premier</button>
              <button class="underline" :disabled="saving" @click="edit(m)">Modifier</button>
              <button class="text-red-700 underline" :disabled="saving" @click="remove(m)">Retirer</button>
            </div>
          </li>
        </ul>
        <button v-if="!form.open && data.methods.length < data.max" class="btn-secondary" @click="edit()">Ajouter un moyen de paiement</button>
        <form v-if="form.open" class="space-y-3 rounded-lg border border-slate-200 p-3" @submit.prevent="save">
          <Field id="cm-type" label="Moyen">
            <select id="cm-type" v-model="form.type" class="input"><option v-for="t in data.types" :key="t.value" :value="t.value">{{ t.label }}</option></select>
          </Field>
          <Field v-if="form.type === 'bank'" id="cm-bank" label="Banque"><input id="cm-bank" v-model="form.bank_name" class="input" maxlength="80" required /></Field>
          <Field id="cm-number" :label="form.type === 'bank' ? 'Numéro de compte (RIB)' : 'Numéro de téléphone'">
            <input id="cm-number" v-model="form.number" class="input" maxlength="60" required :inputmode="form.type === 'bank' ? 'text' : 'tel'" />
          </Field>
          <Field id="cm-holder" label="Nom du titulaire (facultatif)"><input id="cm-holder" v-model="form.holder_name" class="input" maxlength="120" /></Field>
          <p class="explain-detail">{{ carrier }} vérifie ce moyen avant de l'utiliser pour vous payer.</p>
          <div class="flex gap-2">
            <button class="btn-brand flex-1" :disabled="saving">Enregistrer</button>
            <button type="button" class="btn-secondary" @click="form.open = false">Annuler</button>
          </div>
        </form>
      </section>

      <section v-if="data.entries.length" class="space-y-2">
        <h3 class="font-semibold">Mouvements pas encore reversés</h3>
        <ul class="max-h-64 divide-y divide-slate-100 overflow-y-auto rounded-lg border border-slate-200">
          <li v-for="e in data.entries" :key="e.id" class="flex items-baseline justify-between gap-3 px-3 py-1.5">
            <span class="min-w-0">
              <span class="block truncate">{{ e.type_label }}<template v-if="e.order"> · {{ e.order.merchant_reference || e.order.tracking_code }}</template></span>
              <span class="text-xs text-slate-500">{{ formatDate(e.created_at) }}</span>
            </span>
            <strong :class="e.amount < 0 ? 'text-red-700' : ''">{{ money(e.amount) }}</strong>
          </li>
        </ul>
      </section>
    </template>
  </div>
</template>
