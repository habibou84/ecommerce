<script setup>
import { RouterLink } from 'vue-router'
import Modal from '../Modal.vue'
import ProMeter from './ProMeter.vue'
import RechargePicker from './RechargePicker.vue'
import { credits } from '../../lib/credits'

/**
 * Fenêtre « Continuer à vendre », ouverte de n'importe quel écran (plus d'IA, live qui ne s'ouvre pas, boost) :
 * la raison en rouge, le compteur, puis les packs (ou le choix d'une formule).
 */
</script>

<template>
  <Modal title="Continuer à vendre" @close="credits.open = false">
    <div class="space-y-3">
      <p v-if="credits.message" class="rounded-xl bg-red-50 p-3 text-sm font-bold text-red-700">{{ credits.message }}</p>
      <p v-if="!credits.data" class="p-4 text-center text-sm text-slate-500">Chargement…</p>
      <template v-else>
        <ProMeter :data="credits.data" class="rounded-xl bg-slate-50 p-3" />
        <RechargePicker v-if="credits.data.can_buy" :data="credits.data" />
        <template v-else>
          <p class="text-sm text-slate-600">Les packs s'ajoutent à une formule. Choisissez d'abord la vôtre : elle comprend des commandes Pro et l'IA.</p>
          <RouterLink to="/gestion/mon-offre?onglet=offre" class="btn-brand w-full justify-center" @click="credits.open = false">Choisir une formule</RouterLink>
        </template>
        <RouterLink to="/gestion/mon-offre?onglet=solde" class="block text-center text-sm font-bold link-ink" @click="credits.open = false">Voir ce qui est compté</RouterLink>
      </template>
    </div>
  </Modal>
</template>
