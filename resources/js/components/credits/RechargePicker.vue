<script setup>
import { computed, ref } from 'vue'
import http, { errorMessage } from '../../lib/http'
import { money } from '../../lib/format'
import { credits } from '../../lib/credits'
import WavePay from '../WavePay.vue'

/**
 * Recharger le solde : un pack (commandes + IA incluse) ou l'illimité 30 jours (IA incluse), payé par le moyen choisi
 * dans la console : page du prestataire (au retour, « Mon solde » vérifie le paiement), ou lien marchand Wave
 * (numéro qui paie, bouton ou QR code Wave, « J'ai payé » ; le solde est rechargé quand le paiement est vérifié).
 *
 * @prop data  solde (GET /credits) : packs, illimité
 */
const props = defineProps({ data: { type: Object, required: true } })
const mode = ref('pack')
const pack = ref(props.data.packs.find((p) => p.advised)?.index ?? props.data.packs[0]?.index)
const busy = ref(false)
const error = ref('')
const price = computed(() => (mode.value === 'month' ? props.data.month.price : props.data.packs.find((p) => p.index === pack.value)?.price ?? 0))
const nb = (n) => n.toLocaleString('fr-FR')
const payerPhone = ref('')
// Lien marchand Wave : facture créée, panneau Wave (payer, puis « J'ai payé »)
const wave = ref(null)
const claiming = ref(false)
const thanks = ref('')

async function pay() {
  if (props.data.manual_payment && !payerPhone.value.trim()) {
    error.value = 'Indiquez le numéro Wave qui va payer.'
    return
  }
  busy.value = true
  error.value = ''
  try {
    const choice = mode.value === 'month' ? { kind: 'month' } : { kind: 'pack', pack: pack.value }
    const { data } = await http.post('/credits/checkout', { ...choice, payer_phone: props.data.manual_payment ? payerPhone.value : null })
    if (!data.data.manual) {
      window.location.href = data.data.checkout_url
      return
    }
    wave.value = { invoice: data.data.invoice, link: data.data.checkout_url, phone: payerPhone.value }
  } catch (e) {
    error.value = errorMessage(e)
  }
  busy.value = false
}

async function claimPaid() {
  claiming.value = true
  error.value = ''
  try {
    const { data } = await http.post(`/credits/${wave.value.invoice.number}/paid`)
    credits.data = data.data
    thanks.value = `Merci ! Nous vérifions votre paiement de ${money(wave.value.invoice.amount)}. Dès qu'il est confirmé, votre solde est rechargé et vous êtes prévenu.`
    wave.value = null
  } catch (e) {
    error.value = errorMessage(e)
  } finally {
    claiming.value = false
  }
}

/** Reprendre un paiement Wave en attente (liste des paiements de « Mon solde ») */
function resume(payment) {
  wave.value = { invoice: { number: payment.number, amount: payment.amount, plan: payment.label, cycle_label: 'recharge' }, link: payment.checkout_url, phone: '' }
}
defineExpose({ resume })
</script>

<template>
  <div v-if="wave" class="space-y-2.5">
    <WavePay :invoice="wave.invoice" :link="wave.link" :phone="wave.phone" :qr-url="data.wave_qr_url" :claiming="claiming" activates="votre solde est rechargé" @claim="claimPaid" />
    <p v-if="error" class="rounded-xl bg-red-50 p-2.5 text-sm font-bold text-red-700">{{ error }}</p>
    <button type="button" class="w-full text-center text-sm font-bold text-slate-500 underline" @click="wave = null">Retour aux packs</button>
  </div>
  <p v-else-if="thanks" class="rounded-xl bg-emerald-50 p-3 text-sm font-bold text-emerald-800">{{ thanks }}</p>
  <div v-else class="space-y-2.5">
    <div class="grid grid-cols-2 gap-2">
      <button type="button" class="rounded-xl border-2 py-2.5 text-sm font-extrabold" :class="mode === 'pack' ? 'chip-on' : 'border-slate-200'" @click="mode = 'pack'">🧾 Pack</button>
      <button type="button" class="rounded-xl border-2 py-2.5 text-sm font-extrabold" :class="mode === 'month' ? 'chip-on' : 'border-slate-200'" @click="mode = 'month'">♾️ Illimité 30 j</button>
    </div>
    <template v-if="mode === 'pack'">
      <button v-for="p in data.packs" :key="p.index" type="button" class="flex w-full items-center gap-3 rounded-xl border-2 px-3 py-2.5 text-left"
        :class="pack === p.index ? 'border-emerald-600 bg-emerald-50' : 'border-slate-200'" @click="pack = p.index">
        <span class="min-w-0 flex-1">
          <b class="font-display text-base">{{ nb(p.orders) }} commandes</b>
          <span v-if="p.advised" class="ml-1 rounded-full bg-slate-900 px-2 py-0.5 text-xs font-extrabold text-white">Conseillé</span>
          <span class="block text-xs text-slate-500">+ {{ nb(p.ai) }} actions IA</span>
        </span>
        <span class="text-right"><b class="block font-display text-base tabular-nums">{{ money(p.price) }}</b><span class="text-xs text-slate-500">{{ p.unit }} F / commande</span></span>
      </button>
    </template>
    <div v-else class="rounded-xl border-2 border-emerald-600 bg-emerald-50 px-3 py-2.5">
      <div class="flex items-center gap-3">
        <span class="min-w-0 flex-1"><b class="font-display text-base">Illimité 30 jours</b><span class="block text-xs text-slate-500">Commandes illimitées · {{ nb(data.month.ai) }} actions IA</span></span>
        <b class="font-display text-base tabular-nums">{{ money(data.month.price) }}</b>
      </div>
    </div>
    <label v-if="data.manual_payment" class="block text-sm font-bold">Numéro Wave qui va payer
      <input v-model="payerPhone" type="tel" class="input mt-1" placeholder="07 00 00 00 00" />
    </label>
    <p v-if="error" class="rounded-xl bg-red-50 p-2.5 text-sm font-bold text-red-700">{{ error }}</p>
    <button type="button" class="btn-brand w-full justify-center py-3 text-base font-black" :disabled="busy" @click="pay">{{ busy ? 'Ouverture du paiement…' : `Payer ${money(price)}` }}</button>
    <p class="text-center text-xs text-slate-500">{{ data.manual_payment ? 'Par Wave, depuis ce numéro.' : 'Orange Money, MTN, Moov, Wave ou carte.' }}</p>
  </div>
</template>
