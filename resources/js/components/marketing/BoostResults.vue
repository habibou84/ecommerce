<script setup>
import { computed, onMounted, ref } from 'vue'
import http, { errorMessage } from '../../lib/http'

/**
 * Qui réagit à la pub d'un boost : clics par âge, femmes ou hommes, endroit où elle a été vue (chiffres de Meta), et
 * relance vers le public qui ressort.
 *
 * @prop boost  boost de la liste « Mes boosts »
 */
const props = defineProps({ boost: { type: Object, required: true } })
const emit = defineEmits(['relaunch'])

const data = ref(null)
const error = ref('')
onMounted(async () => {
  try {
    data.value = (await http.get(`/marketing/boosts/${props.boost.id}/insights`)).data.data
  } catch (e) {
    error.value = errorMessage(e)
  }
})

const LABELS = {
  '18-24': '18 à 24 ans', '25-34': '25 à 34 ans', '35-44': '35 à 44 ans', '45+': '45 ans et plus',
  women: 'Femmes', men: 'Hommes', facebook: 'Fil Facebook', instagram: 'Instagram', stories: 'Stories et Reels', other: 'Ailleurs chez Meta',
}
const groups = computed(() => [['Âge', data.value.ages], ['Femmes ou hommes', data.value.genders], ['Où la pub a été vue', data.value.places]]
  .map(([title, rows]) => ({ title, rows, total: rows.reduce((s, r) => s + r.clicks, 0), top: Math.max(...rows.map((r) => r.clicks)) }))
  .filter((g) => g.total > 0))

const best = computed(() => data.value?.best ?? null)
const who = computed(() => {
  if (!best.value) return ''
  const people = { women: 'les femmes', men: 'les hommes', all: 'les personnes' }[best.value.gender]
  const [min, max] = best.value.age ?? []
  return people + (best.value.age ? (max >= 65 ? ` de ${min} ans et plus` : ` de ${min} à ${max} ans`) : '')
})
function relaunch() {
  const [age_min, age_max] = best.value.age ?? [props.boost.age_min, props.boost.age_max]
  emit('relaunch', { ...props.boost, age_min, age_max, gender: best.value.gender })
}
</script>

<template>
  <div class="space-y-3">
    <p v-if="error" class="rounded-xl bg-red-50 p-3 text-sm font-bold text-red-700">{{ error }}</p>
    <p v-else-if="!data" class="p-4 text-center text-sm text-slate-500">Chargement…</p>
    <p v-else-if="!data.available" class="rounded-xl bg-slate-50 p-3 text-sm">Meta n'a pas encore de détails pour cette pub. Revenez après les premiers clics.</p>
    <template v-else>
      <p v-if="best" class="font-display text-2xl font-extrabold">Ce sont surtout {{ who }} qui cliquent</p>
      <p v-else class="rounded-xl bg-slate-50 p-3 text-sm">Aucun public ne ressort pour l'instant.</p>
      <section v-for="g in groups" :key="g.title" class="space-y-2.5 rounded-xl border border-slate-200 p-3">
        <h3 class="text-sm font-bold">{{ g.title }}</h3>
        <div v-for="r in g.rows" :key="r.key">
          <p class="flex justify-between gap-3 text-sm"><span :class="r.clicks === g.top ? 'font-bold' : ''">{{ LABELS[r.key] }}</span><b class="tabular-nums">{{ r.clicks }} clic{{ r.clicks > 1 ? 's' : '' }}</b></p>
          <div class="mt-1 h-3 overflow-hidden rounded bg-slate-100" aria-hidden="true"><i class="block h-full rounded" :class="r.clicks === g.top ? 'bg-emerald-700' : 'bg-field'" :style="{ width: `${(r.clicks / g.total) * 100}%` }" /></div>
        </div>
      </section>
      <button v-if="best && !boost.audience" type="button" class="w-full rounded-xl bg-emerald-700 py-3 text-base font-black text-white" @click="relaunch">Relancer pour ce public</button>
      <p class="explain-detail">Un clic n'est pas encore une vente.</p>
    </template>
  </div>
</template>
