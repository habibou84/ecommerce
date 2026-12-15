<script setup>
import { computed, onBeforeUnmount, ref } from 'vue'
import { money } from '../lib/format'

/**
 * Paiement Wave signalé payé, en attente de vérification : trois étapes (signalé, vérification en cours, activé) et
 * le temps écoulé. L'écran qui l'affiche relit l'état tout seul (usePaymentWatch) et le remplace par le résultat.
 *
 * @prop amount  montant payé
 * @prop label   ce qui est payé (« Pro (mensuel) », « Pack de 300 commandes »)
 * @prop since   heure de « J'ai payé » (ISO)
 * @prop result  ce qui s'active (« Offre activée », « Solde rechargé »)
 */
const props = defineProps({
  amount: { type: Number, required: true },
  label: { type: String, default: '' },
  since: { type: [Number, String], default: null },
  result: { type: String, default: 'Offre activée' },
})

const now = ref(Date.now())
const clock = setInterval(() => (now.value = Date.now()), 15000)
onBeforeUnmount(() => clearInterval(clock))

const minutes = computed(() => {
  const start = props.since ? new Date(props.since).getTime() : now.value
  return Math.max(0, Math.floor((now.value - start) / 60000))
})
const elapsed = computed(() => (minutes.value < 1 ? 'à l\'instant' : `depuis ${minutes.value} min`))
</script>

<template>
  <div class="space-y-3 rounded-xl bg-sky-50 p-4 text-sm ring-1 ring-sky-200" role="status" aria-live="polite">
    <p class="font-semibold text-sky-950">Paiement de {{ money(amount) }} en cours de vérification<span v-if="label" class="font-normal text-sky-900"> · {{ label }}</span></p>
    <ol class="space-y-2">
      <li class="flex items-center gap-2 text-emerald-800"><span class="flex h-6 w-6 shrink-0 items-center justify-center rounded-full bg-emerald-600 text-xs text-white">✓</span>Paiement signalé</li>
      <li class="flex items-center gap-2 font-semibold text-sky-950">
        <span class="flex h-6 w-6 shrink-0 items-center justify-center"><span class="h-5 w-5 animate-spin rounded-full border-2 border-sky-300 border-t-sky-700" aria-hidden="true" /></span>
        Vérification de la réception Wave <span class="font-normal text-sky-800">({{ elapsed }})</span>
      </li>
      <li class="flex items-center gap-2 text-slate-500"><span class="flex h-6 w-6 shrink-0 items-center justify-center rounded-full border-2 border-slate-300 text-xs">3</span>{{ result }}</li>
    </ol>
    <p class="text-xs text-sky-900">
      {{ minutes >= 10 ? 'La vérification prend plus de temps que d\'habitude : elle se fait à la main. ' : 'Cela prend en général quelques minutes. ' }}Cet écran se met à jour tout seul ; vous pouvez aussi le quitter, vous serez prévenu.
    </p>
  </div>
</template>
