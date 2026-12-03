// Diagnostic TEMPORAIRE de largeur : activé par « ?debug-largeur » dans l'adresse (gardé pour l'onglet ; « ?debug-largeur=0 » l'arrête)
export const KEY = 'jm.debug-largeur'

export function widthDebugWanted() {
  const params = new URLSearchParams(window.location.search)
  try {
    if (params.get('debug-largeur') === '0') sessionStorage.removeItem(KEY)
    else if (params.has('debug-largeur')) sessionStorage.setItem(KEY, '1')
    return sessionStorage.getItem(KEY) === '1'
  } catch {
    return params.has('debug-largeur') && params.get('debug-largeur') !== '0'
  }
}
