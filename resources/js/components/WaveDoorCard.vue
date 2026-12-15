<script setup>
import { ref } from 'vue'
import http, { errorMessage } from '../lib/http'
import { money } from '../lib/format'

/**
 * Wave à la livraison : le livreur est chez le client et signale que le client a payé sur le Wave de la boutique.
 * La boutique vérifie dans son Wave, puis « Paiement reçu » ou « Je ne le vois pas » ; le livreur attend la réponse.
 */
const props = defineProps({
  order: { type: Object, required: true },
  canManage: { type: Boolean, default: false },
})
const emit = defineEmits(['changed'])

const busy = ref(false)
const error = ref('')

async function decide(decision) {
  if (decision === 'reject' && !window.confirm('Le paiement n\'est pas dans votre Wave ? Le livreur sera prévenu et ne remettra pas le colis sans être payé.')) return
  busy.value = true
  error.value = ''
  try {
    await http.post(`/orders/${props.order.id}/wave-door/${decision}`)
    emit('changed')
  } catch (e) {
    error.value = errorMessage(e)
    emit('changed')
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <section class="space-y-3 rounded-2xl bg-sky-50 p-4 ring-[3px] ring-sky-400">
    <p class="text-lg font-black text-sky-950">💳 {{ order.wave_door.courier || 'Le livreur' }} attend chez le client</p>
    <p class="text-sm text-slate-700">Le client dit avoir payé par Wave. Vérifiez dans votre Wave avant de valider : le livreur remet le colis dès votre réponse.</p>
    <div class="grid grid-cols-2 gap-2 text-xs text-slate-600">
      <div class="rounded-xl bg-white p-2.5">Attendu<b class="block text-2xl text-slate-900">{{ money(order.wave_door.amount) }}</b></div>
      <div class="rounded-xl bg-white p-2.5">À vérifier dans<b class="block text-2xl text-slate-900">votre Wave</b></div>
    </div>
    <p v-if="error" class="text-sm font-bold text-red-700">{{ error }}</p>
    <template v-if="canManage">
      <button type="button" class="block w-full rounded-2xl bg-emerald-700 py-3.5 text-lg font-black text-white disabled:opacity-60" :disabled="busy" @click="decide('accept')">✓ Paiement reçu</button>
      <button type="button" class="block w-full rounded-2xl border-2 border-red-200 bg-white py-3 text-base font-black text-red-700 disabled:opacity-60" :disabled="busy" @click="decide('reject')">✗ Je ne le vois pas</button>
    </template>
  </section>
</template>
