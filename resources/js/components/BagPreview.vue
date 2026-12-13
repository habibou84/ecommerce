<script setup>
import { computed } from 'vue'

// Aperçu d'un sachet personnalisé, à l'échelle de son format (face avant : la marque ; face arrière : le QR unique
// et la zone à remplir). Même mise en page pour tous les formats : les tailles suivent la largeur du sachet.
const props = defineProps({
  design: { type: Object, required: true },
  format: { type: String, default: 'M' },
  side: { type: String, default: 'front' },
  // Points par centimètre
  scale: { type: Number, default: 8 },
})

const SIZES = { S: [20, 30], M: [30, 40], L: [40, 50] }
const box = computed(() => {
  const [w, h] = SIZES[props.format] ?? SIZES.M
  return { w: w * props.scale, h: h * props.scale }
})
// Unité de mise en page : 1 % de la largeur du sachet
const u = computed(() => box.value.w / 100)
const px = (n) => `${Math.round(n * u.value * 10) / 10}px`
const initials = computed(() => (props.design.company || '?').split(/\s+/).filter(Boolean).slice(0, 2).map((w) => w[0]).join('').toUpperCase())
const color = computed(() => props.design.logo_color || '#14141A')
const footer = computed(() => [props.design.social, props.design.whatsapp ? `WhatsApp ${props.design.whatsapp}` : ''].filter(Boolean).join(' · '))
</script>

<template>
  <div class="relative flex shrink-0 flex-col overflow-hidden rounded-md text-[#14141A] shadow-md ring-1 ring-black/10" :style="{ width: `${box.w}px`, height: `${box.h}px`, background: design.bag_hex || '#FFFFFF' }" role="img" :aria-label="`Sachet ${format}, face ${side === 'front' ? 'avant' : 'arrière'}`">
    <div class="shrink-0 border-b border-dashed border-black/20 bg-black/[0.04]" :style="{ height: px(9) }"></div>

    <div v-if="side === 'front'" class="flex flex-1 flex-col items-center justify-center text-center" :style="{ gap: px(3), padding: px(6) }">
      <img v-if="design.logo_url" :src="design.logo_url" alt="" class="object-contain" :style="{ maxWidth: px(42), maxHeight: px(30) }" />
      <div v-else class="flex items-center justify-center rounded-full font-bold" :style="{ width: px(24), height: px(24), border: `${px(0.8)} solid ${color}`, color, fontSize: px(9) }">{{ initials }}</div>
      <div class="font-bold uppercase leading-none" :style="{ fontSize: px(design.company && design.company.length > 14 ? 7 : 9), letterSpacing: '0.1em' }">{{ design.company || 'Votre entreprise' }}</div>
      <div v-if="design.tagline" class="uppercase text-slate-600" :style="{ fontSize: px(2.8), letterSpacing: '0.2em' }">{{ design.tagline }}</div>
      <div v-if="footer" class="absolute inset-x-0 text-slate-600" :style="{ bottom: px(5), fontSize: px(2.6) }">{{ footer }}</div>
    </div>

    <div v-else class="flex flex-1 flex-col" :style="{ gap: px(3), padding: px(5) }">
      <div class="flex items-center justify-between">
        <span class="font-bold uppercase" :style="{ fontSize: px(3.6), letterSpacing: '0.1em' }">{{ design.company || 'Votre entreprise' }}</span>
        <span class="flex items-center rounded bg-white ring-1 ring-black/10" :style="{ gap: px(1.5), padding: px(1.2) }">
          <span class="grid place-items-center bg-slate-800 font-bold text-white" :style="{ width: px(12), height: px(12), fontSize: px(2.2) }">QR</span>
          <span class="font-mono font-semibold" :style="{ fontSize: px(2.2) }">JM-XXXX-XXXX</span>
        </span>
      </div>
      <div class="flex flex-col rounded bg-[#FBFAF7] ring-1 ring-black/10" :style="{ padding: px(3) }">
        <span v-for="field in ['Client', 'Commune / quartier', 'Repère', 'Date']" :key="field" class="border-b border-slate-400 font-semibold" :style="{ fontSize: px(2.8), paddingTop: px(3.5) }">{{ field }}</span>
      </div>
      <div class="flex flex-col rounded bg-[#FBFAF7] ring-1 ring-black/10" :style="{ padding: px(3) }">
        <span class="border-b border-dashed border-slate-500 uppercase text-slate-600" :style="{ fontSize: px(2.2), paddingBottom: px(1) }">Volet à rabattre</span>
        <span class="border-b border-slate-400 font-semibold" :style="{ fontSize: px(2.8), paddingTop: px(3.5) }">Téléphone</span>
        <span :style="{ fontSize: px(2.6), paddingTop: px(2) }">☐ Déjà payé &nbsp; ☐ À encaisser ______ F</span>
      </div>
    </div>
  </div>
</template>
