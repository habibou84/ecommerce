<script setup>
import { computed } from 'vue'
import { formatDate } from '../../lib/format'
import { meter, number } from '../../lib/credits'

/**
 * Le compteur : « 640 / 1 000 commandes » de la formule, packs achetés en plus, actions IA, date de remise à zéro.
 *
 * @prop data   GET /credits
 * @prop light  sur fond coloré (texte blanc)
 */
const props = defineProps({ data: { type: Object, required: true }, light: { type: Boolean, default: false } })
const bar = computed(() => meter(props.data))
const tone = computed(() => (props.data.orders === 0 ? 'bg-red-500' : props.data.low ? 'bg-ocre-600' : props.light ? 'bg-white' : 'bg-emerald-600'))
</script>

<template>
  <div>
    <template v-if="bar">
      <p class="font-display text-2xl font-extrabold leading-tight tabular-nums">{{ number(bar.used) }} / {{ number(bar.total) }} <span class="text-sm font-bold">commandes Pro</span></p>
      <div class="mt-1.5 h-2.5 overflow-hidden rounded-full" :class="light ? 'bg-white/30' : 'bg-slate-100'" role="progressbar" :aria-valuenow="bar.used" :aria-valuemax="bar.total" aria-valuemin="0" aria-label="Commandes Pro utilisées">
        <div class="h-full rounded-full" :class="tone" :style="{ width: `${bar.percent}%` }" />
      </div>
    </template>
    <p v-else-if="data.orders === null" class="font-display text-2xl font-extrabold leading-tight">Commandes illimitées</p>
    <p v-else class="font-display text-2xl font-extrabold leading-tight tabular-nums">{{ number(data.orders) }} <span class="text-sm font-bold">commandes Pro</span></p>
    <p class="mt-1.5 text-sm" :class="light ? 'text-white/90' : 'text-slate-600'">
      <template v-if="bar && data.extra">+ {{ number(data.extra) }} en pack · </template>✨ {{ data.ai === null ? 'IA illimitée' : `${number(data.ai)} actions IA restantes` }}
    </p>
    <p v-if="data.month_until" class="text-sm" :class="light ? 'text-white/90' : 'text-slate-600'">Illimité jusqu'au {{ formatDate(data.month_until) }}</p>
    <p v-else-if="bar" class="text-sm" :class="light ? 'text-white/90' : 'text-slate-600'">{{ data.trial ? 'Essai jusqu\'au' : 'Remis à zéro le' }} {{ formatDate(data.period_end) }}</p>
  </div>
</template>
