import { reactive } from 'vue'
import http from './http'

/**
 * Commandes Pro et actions IA de la boutique, partagées par tous les écrans : compteur de l'en-tête, « Mon offre
 * Jibiat », fenêtre « Recharger » ouverte de n'importe où (fin des actions IA, live qui ne s'ouvre pas, boost).
 */
export const credits = reactive({ data: null, open: false, message: '' })

export async function loadCredits() {
  try {
    credits.data = (await http.get('/credits')).data.data
  } catch {
    // sans solde : le compteur reste caché
  }
  return credits.data
}

export function openRecharge(message = '') {
  credits.message = message
  credits.open = true
  loadCredits()
}

export const number = (n) => (n ?? 0).toLocaleString('fr-FR')
export const EMPTY = 'Toutes vos commandes Pro sont utilisées.'

/** Compteur : « 640 / 1 000 », ou null sans limite */
export const meter = (c) => (c?.included && c.orders !== null ? { used: c.used, total: c.included, percent: Math.min(100, Math.round((c.used / c.included) * 100)) } : null)

/** Commandes Pro (live, WhatsApp, chatbot, boost) ou libres (boutique en ligne, saisie à la main) */
export const COUNTED = [
  ['🔴', 'Commandes prises en live', true],
  ['💬', 'Commandes WhatsApp : récap, catalogue, chatbot', true],
  ['🚀', 'Commandes venues d\'un boost Meta', true],
  ['🛍️', 'Commandes de votre boutique en ligne', false],
  ['✍️', 'Commandes saisies à la main', false],
]
