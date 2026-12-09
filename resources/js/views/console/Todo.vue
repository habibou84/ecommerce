<script setup>
import { onMounted, ref } from 'vue'
import Alert from '../../components/Alert.vue'
import ConsolePlaceReports from '../../components/ConsolePlaceReports.vue'
import http, { errorMessage } from '../../lib/http'

/** Console › À traiter : file des actions en attente (paiements, demandes d'aide, commandes, fins d'essai, lieux signalés) */
const TONE = {
  urgent: { label: 'Urgent', bar: 'bg-red-600', pill: 'bg-red-100 text-red-800' },
  week: { label: 'Cette semaine', bar: 'bg-amber-500', pill: 'bg-amber-100 text-amber-900' },
  info: { label: 'À voir', bar: 'bg-sky-500', pill: 'bg-sky-100 text-sky-900' },
}

const items = ref(null)
const meta = ref({})
const error = ref('')

onMounted(async () => {
  try {
    const { data } = await http.get('/console/todo')
    items.value = data.data
    meta.value = data.meta
  } catch (e) {
    error.value = errorMessage(e)
  }
})
</script>

<template>
  <div class="space-y-5">
    <div>
      <h1 class="text-2xl font-semibold">À traiter</h1>
      <p class="explain-detail mt-1">Tout ce qui attend une action, du plus urgent au moins urgent.</p>
    </div>
    <Alert v-if="error">{{ error }}</Alert>
    <p v-else-if="!items" class="text-sm text-slate-500">Chargement…</p>

    <template v-else>
      <div class="grid grid-cols-3 gap-3">
        <div class="card p-4"><p class="text-sm text-slate-500">Urgent</p><p class="text-2xl font-semibold" :class="meta.urgent ? 'text-red-700' : ''">{{ meta.urgent }}</p></div>
        <div class="card p-4"><p class="text-sm text-slate-500">Cette semaine</p><p class="text-2xl font-semibold" :class="meta.week ? 'text-amber-700' : ''">{{ meta.week }}</p></div>
        <div class="card p-4"><p class="text-sm text-slate-500">À voir</p><p class="text-2xl font-semibold">{{ meta.info }}</p></div>
      </div>

      <p v-if="!items.length" class="card p-4 text-emerald-700">✓ Rien n'attend. Tout est à jour.</p>
      <div v-else class="card divide-y divide-slate-100">
        <RouterLink v-for="item in items" :key="item.key" :to="item.href" class="flex items-center gap-3 p-3 hover:bg-slate-50">
          <span class="h-10 w-1.5 shrink-0 rounded-full" :class="TONE[item.level].bar" aria-hidden="true"></span>
          <span class="min-w-0 flex-1">
            <span class="block font-medium">{{ item.title }}</span>
            <span v-if="item.detail" class="block truncate text-sm text-slate-600">{{ item.detail }}</span>
          </span>
          <span class="shrink-0 rounded-full px-2 py-0.5 text-xs font-medium" :class="TONE[item.level].pill">{{ TONE[item.level].label }}</span>
          <span class="shrink-0 text-slate-500" aria-hidden="true">›</span>
        </RouterLink>
      </div>
    </template>

    <ConsolePlaceReports />
  </div>
</template>
