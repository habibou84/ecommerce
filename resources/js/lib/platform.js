// Hors du routeur : les pages qui s'en servent ne dépendent pas du fichier principal (dont le nom change à chaque
// mise en ligne), et restent donc dans le cache du téléphone.

/** Fonction allumée pour la boutique (« a|b » : l'une ou l'autre). Profil sans liste : tout est visible. */
export function platformOn(auth, keys) {
  const features = auth.profile?.features
  return !features || keys.split('|').some((k) => features[k] !== false)
}
