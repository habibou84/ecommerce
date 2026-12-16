// Expéditions : couleurs et libellés communs aux écrans. Mêmes couleurs que les commandes (charte) :
// demandée = bleu, en route = violet, livrée = vert, à décider = ocre, perdue ou refusée = rouge, revenue ou annulée = gris
export const SHIPMENT_TONES = {
  requested: 'bg-sky-100 text-sky-800',
  accepted: 'bg-sky-100 text-sky-800',
  awaiting_pickup: 'bg-sky-100 text-sky-800',
  in_transit: 'bg-violet-100 text-violet-800',
  out_for_delivery: 'bg-violet-100 text-violet-800',
  delivered: 'bg-emerald-100 text-emerald-800',
  failed: 'bg-ocre-50 text-ocre-800',
  rescheduled: 'bg-ocre-50 text-ocre-800',
  returning: 'bg-ocre-50 text-ocre-800',
  returned: 'bg-slate-100 text-slate-600',
  rejected: 'bg-red-700 text-white',
  cancelled: 'bg-slate-100 text-slate-600',
  lost: 'bg-red-700 text-white',
  reassigned: 'bg-sky-100 text-sky-800',
}

// Icône de chaque état de course : l'état se lit aussi sans la couleur
export const SHIPMENT_ICONS = {
  requested: 'clock',
  accepted: 'check',
  awaiting_pickup: 'box',
  in_transit: 'truck',
  out_for_delivery: 'pin',
  delivered: 'check',
  failed: 'alert',
  rescheduled: 'calendar',
  returning: 'up',
  returned: 'box',
  rejected: 'close',
  cancelled: 'close',
  lost: 'alert',
  reassigned: 'truck',
}

// Statuts qu'on saisit à la main pour un transporteur sans API
export const MANUAL_STATUSES = [
  { value: 'accepted', label: 'Acceptée' },
  { value: 'in_transit', label: 'Colis récupéré (en route)' },
  { value: 'delivered', label: 'Livrée' },
  { value: 'failed', label: 'Échec de livraison' },
  { value: 'returning', label: 'En retour' },
  { value: 'returned', label: 'Retournée à la boutique' },
  { value: 'cancelled', label: 'Annulée' },
  { value: 'lost', label: 'Perdue' },
]

export const SOURCE_LABELS = { carrier_webhook: 'entreprise de livraison', carrier_sync: 'synchronisation', user: 'saisie', system: 'automatique' }

// Disponibilité en direct des livreurs d'une entreprise Jibiat (contrat 1.26) : pastille et couleur par niveau
export const AVAILABILITY_TONES = {
  available: { dot: 'bg-emerald-500', text: 'text-emerald-800', chip: 'bg-emerald-100 text-emerald-800', icon: '🟢' },
  return_trip: { dot: 'bg-emerald-500', text: 'text-emerald-800', chip: 'bg-emerald-100 text-emerald-800', icon: '🔁' },
  soon: { dot: 'bg-amber-400', text: 'text-amber-800', chip: 'bg-amber-100 text-amber-800', icon: '🟠' },
  busy: { dot: 'bg-orange-500', text: 'text-orange-800', chip: 'bg-orange-100 text-orange-800', icon: '🟠' },
  closed: { dot: 'bg-slate-400', text: 'text-slate-600', chip: 'bg-slate-100 text-slate-600', icon: '⚪' },
}
export const availabilityTone = (a) => AVAILABILITY_TONES[a?.level] ?? AVAILABILITY_TONES.closed
