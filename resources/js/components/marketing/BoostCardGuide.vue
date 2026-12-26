<script setup>
/**
 * Boost : ajouter sa carte bancaire chez Meta, pas à pas (la pub est payée à Meta, l'application ne voit pas la carte).
 *
 * @prop checking  vérification en cours
 * @prop missing   vérifié, mais Meta ne voit toujours pas de carte
 */
defineProps({ checking: { type: Boolean, default: false }, missing: { type: Boolean, default: false } })
const emit = defineEmits(['check', 'close'])

const STEPS = [
  ['Préparez une carte Visa ou Mastercard', 'Elle doit accepter les paiements en ligne à l\'étranger. Un doute ? Demandez à votre banque.'],
  ['Ouvrez les paiements de Meta', 'Connectez-vous avec le même compte Facebook, puis choisissez votre compte publicitaire.'],
  ['Ajoutez un moyen de paiement', 'Entrez les numéros de la carte chez Meta.'],
  ['Revenez ici', 'Touchez « C\'est fait, vérifier ».'],
]
</script>

<template>
  <section class="space-y-3">
    <h3 class="font-display text-lg font-extrabold">Ajouter votre carte chez Meta</h3>
    <p class="text-sm text-slate-500">Meta prélève la pub. Jibiat Marchand ne voit jamais votre carte.</p>
    <ol class="space-y-4 rounded-xl border border-slate-200 p-3">
      <li v-for="([title, text], k) in STEPS" :key="title" class="flex gap-3">
        <span class="grid h-8 w-8 shrink-0 place-items-center rounded-full bg-slate-900 text-sm font-extrabold text-white" aria-hidden="true">{{ k + 1 }}</span>
        <span class="min-w-0 flex-1 pt-1"><b class="block text-sm">{{ title }}</b><span class="text-sm text-slate-500">{{ text }}</span></span>
      </li>
    </ol>
    <p v-if="missing" class="rounded-xl bg-amber-50 p-3 text-sm font-bold text-amber-900" role="status">Meta ne voit pas encore de carte sur ce compte. Réessayez dans quelques minutes.</p>
    <a href="https://business.facebook.com/billing_hub/payment_settings" target="_blank" rel="noopener" class="block rounded-xl bg-facebook py-3 text-center text-base font-black text-white">Ouvrir les paiements de Meta</a>
    <button type="button" class="btn-secondary w-full" :disabled="checking" @click="emit('check')">{{ checking ? 'Vérification…' : 'C\'est fait, vérifier' }}</button>
    <button type="button" class="btn-ghost w-full" @click="emit('close')">Revenir à ma pub</button>
  </section>
</template>
