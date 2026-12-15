// Libellés et couleurs partagés par les écrans de commandes

// Statuts (charte) : attention = ocre, en cours = bleu, en route = violet, réussite = vert, danger = rouge, neutre = gris
export const STATUS_TONES = {
  pending_confirmation: 'bg-ocre-50 text-ocre-800',
  confirmed: 'bg-sky-100 text-sky-800',
  processing: 'bg-sky-100 text-sky-800',
  shipped: 'bg-violet-100 text-violet-800',
  completed: 'bg-emerald-100 text-emerald-800',
  cancelled: 'bg-slate-100 text-slate-600',
  returned: 'bg-red-700 text-white',
}

// Onglets d'état de la liste des commandes : les mêmes partout (liste, page Commandes de la navigation par glissement)
export const ORDER_TABS = [
  { value: '', label: 'Toutes' },
  { value: 'pending_confirmation', label: 'À confirmer' },
  { value: 'to_ship', label: 'À faire livrer' },
  { value: 'at_courier', label: 'À ramasser' },
  { value: 'shipped', label: 'En route' },
  { value: 'late', label: 'En retard', alert: true },
  { value: 'completed', label: 'Livrées' },
  { value: 'cancelled', label: 'Annulées' },
  { value: 'returned', label: 'Retournées' },
]
// Chiffre d'un onglet, à partir des « counts » renvoyés par GET /orders (Toutes : la somme des statuts)
export function tabCount(counts, tab) {
  if (tab) return counts?.[tab] ?? 0
  return Object.entries(counts ?? {}).filter(([k]) => !['to_ship', 'at_courier', 'late', 'in_progress', 'failed'].includes(k)).reduce((s, [, n]) => s + n, 0)
}
// Lien vers la liste ouverte sur un onglet
export const tabLink = (tab) => (tab ? `/gestion/commandes?status=${tab}` : '/gestion/commandes')

// Statut = couleur + icône + mot (jamais la couleur seule)
export const STATUS_ICONS = {
  pending_confirmation: 'clock',
  confirmed: 'check',
  processing: 'box',
  shipped: 'truck',
  completed: 'check',
  cancelled: 'close',
  returned: 'alert',
}

// Pastille du client : initiales sur une couleur douce, toujours la même pour un même nom
const AVATAR_TONES = ['bg-ocre-100 text-ocre-800', 'bg-sky-100 text-sky-800', 'bg-pink-100 text-pink-800', 'bg-violet-100 text-violet-800', 'bg-emerald-100 text-emerald-800', 'bg-amber-100 text-amber-900']
export function avatar(name) {
  const words = (name ?? '').trim().split(/\s+/).filter((w) => /\p{L}/u.test(w))
  const initials = words.slice(0, 2).map((w) => w.match(/\p{L}/u)[0]).join('').toUpperCase() || '?'
  const hash = [...(name ?? '')].reduce((h, c) => (h * 31 + c.charCodeAt(0)) % 997, 0)
  return { initials, tone: AVATAR_TONES[hash % AVATAR_TONES.length] }
}

export const PAYMENT_TONES = {
  unpaid: 'text-ocre-700',
  partially_paid: 'text-ocre-700',
  paid: 'text-emerald-700',
}

export const SOURCES = [
  { value: 'whatsapp', label: 'WhatsApp' },
  { value: 'facebook', label: 'Facebook' },
  { value: 'instagram', label: 'Instagram' },
  { value: 'tiktok', label: 'TikTok' },
  { value: 'phone', label: 'Téléphone' },
  { value: 'in_store', label: 'En boutique' },
  { value: 'manual', label: 'Autre' },
]

export const SOURCE_ICONS = { whatsapp: 'whatsapp', facebook: 'messages', instagram: 'image', tiktok: 'live', phone: 'phone', in_store: 'home', manual: 'more' }

export const PAYMENT_METHODS = [
  { value: 'cash', label: 'Espèces' },
  { value: 'wave', label: 'Wave' },
  { value: 'orange_money', label: 'Orange Money' },
  { value: 'mtn_momo', label: 'MTN MoMo' },
  { value: 'moov_money', label: 'Moov Money' },
  { value: 'bank', label: 'Virement' },
  { value: 'other', label: 'Autre' },
]

export const CANCEL_REASONS = [
  { value: 'customer_refused', label: 'Refus du client' },
  { value: 'unreachable', label: 'Client injoignable' },
  { value: 'wrong_number', label: 'Faux numéro' },
  { value: 'out_of_stock', label: 'Rupture de stock' },
  { value: 'duplicate', label: 'Doublon' },
  { value: 'fraud', label: 'Commande suspecte' },
  { value: 'customer_request', label: 'À la demande du client' },
  { value: 'other', label: 'Autre' },
]

export function riskLabel(score) {
  if (score === null || score === undefined) return null
  if (score >= 70) return { label: 'Risque élevé', tone: 'bg-red-100 text-red-700' }
  if (score >= 30) return { label: 'Risque moyen', tone: 'bg-amber-100 text-amber-900' }
  return null
}

/**
 * Libellé lisible d'un événement du journal.
 */
export function eventLabel(event) {
  const d = event.data ?? {}
  switch (event.type) {
    case 'created': return 'Commande créée'
    case 'parcel_label': return `Étiquette ${d.code} reliée au colis`
    case 'parcel_label_removed': return `Étiquette ${d.code} détachée`
    case 'edited': return 'Commande modifiée'
    case 'items_added': return `Articles ajoutés par le client${d.note ? ` (${d.note})` : ''}`
    case 'status_changed': return `Statut : ${STATUS_LABELS[d.to] ?? d.to}${d.note ? ` (${d.note})` : ''}`
    case 'payment_recorded': return `Paiement de ${new Intl.NumberFormat('fr-FR').format(d.amount)} F${d.online ? ' en ligne' : ''}`
    case 'wave_door_declared': return `Wave à la livraison : ${d.courier} signale ${new Intl.NumberFormat('fr-FR').format(d.amount)} F payés, à vérifier`
    case 'wave_door_refused': return `Wave à la livraison : paiement de ${new Intl.NumberFormat('fr-FR').format(d.amount)} F introuvable, refusé`
    case 'wave_door_withdrawn': return 'Wave à la livraison : demande retirée par le livreur'
    case 'confirmation_attempt': return `Confirmation : ${OUTCOME_LABELS[d.outcome] ?? d.outcome}${d.note ? ` (${d.note})` : ''}`
    case 'note': return `Note : ${d.note}`
    case 'refund': return `Remboursement de ${new Intl.NumberFormat('fr-FR').format(d.amount)} F${d.method === 'manual' ? ' (à la main)' : ''}${d.reason ? ` : ${d.reason}` : ''}`
    case 'auto_assigned': return `Confiée automatiquement à ${d.to} (${d.reason})`
    case 'auto_assignment_failed': return d.to === 'personne' ? `Confiée à personne automatiquement : ${d.error}` : `Impossible de confier automatiquement à ${d.to} : ${d.error}`
    case 'upfront_requested': return `Le client a touché « Confirmer » : ${new Intl.NumberFormat('fr-FR').format(d.amount)} F à payer d'abord, redemandés sur WhatsApp`
    case 'customer_eta_reply': return d.response === 'available' ? 'Le client attend le livreur' : 'Le client n\'est pas disponible pour la livraison'
    case 'return_created': return `${d.exchange ? 'Échange' : 'Retour'} ${d.return} : ${new Intl.NumberFormat('fr-FR').format(d.value)} F d'articles rendus`
    case 'return_received': return `${d.return} : articles reçus${d.restocked ? ' et remis en stock' : ''}${d.refunded ? `, ${new Intl.NumberFormat('fr-FR').format(d.refunded)} F remboursés` : ''}`
    case 'return_cancelled': return `${d.return} annulé`
    case 'shipment_created': return `Livraison demandée à ${d.carrier}${d.tracking_code ? ` (n° ${d.tracking_code})` : ''}`
    case 'planned_delivery': return `Livraison prévue par ${d.to}`
    default: return event.type
  }
}

export const STATUS_LABELS = {
  pending_confirmation: 'À confirmer', confirmed: 'Confirmée', processing: 'En préparation', shipped: 'En route',
  completed: 'Livrée', cancelled: 'Annulée', returned: 'Retournée',
}

export const OUTCOME_LABELS = {
  confirmed: 'Confirmée', no_answer: 'Injoignable', callback: 'À rappeler', changed: 'Modification demandée',
  wrong_number: 'Faux numéro', refused: 'Refusée par le client',
}

// Un seul état par commande dans les listes : celui de la course tant qu'elle est en cours (il dit plus que
// « En préparation » ou « En route »), sinon celui de la commande.
export function orderState(o) {
  return o.shipment_status_label && !['completed', 'cancelled', 'returned'].includes(o.status)
    ? { kind: 'shipment', status: o.shipment_status, label: o.shipment_status_label }
    : { kind: 'order', status: o.status, label: o.status_label }
}

// Paiement à côté du total, seulement s'il apprend quelque chose : tout reste à encaisser → rien (le total le dit
// déjà) ; acompte versé → le reste ; sinon « Payée », « Remboursée »…
export function paymentNote(o, money) {
  if (['cancelled', 'returned'].includes(o.status)) return o.payment_status === 'unpaid' ? '' : o.payment_status_label
  if (o.amount_due <= 0) return o.payment_status_label
  return o.amount_due < o.total ? `Reste ${money(o.amount_due)}` : ''
}
