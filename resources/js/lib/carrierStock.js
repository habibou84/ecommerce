// Petites aides communes aux pages du stock chez une entreprise de livraison (stock, annonce d'un dépôt)

const DAY = 86400000
const iso = (d) => `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`

export function isoDay(offset = 0) {
  return iso(new Date(Date.now() + offset * DAY))
}

/** « Aujourd'hui », « Demain, lundi 21 », « Vendredi 18 déc. » */
export function dayLabel(day) {
  if (!day) return ''
  const d = new Date(`${String(day).slice(0, 10)}T00:00:00`)
  const long = d.toLocaleDateString('fr-FR', { weekday: 'long', day: 'numeric' })
  if (String(day).slice(0, 10) === isoDay(0)) return 'Aujourd\'hui'
  if (String(day).slice(0, 10) === isoDay(1)) return `Demain, ${long}`
  if (String(day).slice(0, 10) === isoDay(-1)) return 'Hier'
  const text = d.toLocaleDateString('fr-FR', { weekday: 'long', day: 'numeric', month: 'short' })
  return text.charAt(0).toUpperCase() + text.slice(1)
}

export const plural = (n, one, many) => `${n} ${n > 1 ? many : one}`
