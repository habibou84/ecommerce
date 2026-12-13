<script setup>
// Grande carte en couleur d'une page (chiffres du jour, boutique en ligne) : dégradé doux et forme claire
// en filigrane, comme la carte « Ma journée » de l'application Jibiat.
defineProps({ tone: { type: String, default: 'green' } })
</script>

<template>
  <section class="relative overflow-hidden rounded-[24px] p-4 text-white" :class="tone === 'blue' ? 'bg-blue-grad' : 'bg-brand-grad shadow-brand'">
    <svg class="pointer-events-none absolute -right-6 -top-8 opacity-[.12]" width="170" height="170" viewBox="0 0 48 48" aria-hidden="true"><path d="M24 5.5 40.5 14v20L24 42.5 7.5 34V14z" fill="#fff" /></svg>
    <div class="relative"><slot /></div>
  </section>
</template>
