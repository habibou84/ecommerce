import { onBeforeUnmount, ref } from 'vue'

/**
 * Paiement Wave signalé payé (« J'ai payé ») : l'écran relit son état tout seul jusqu'à la décision du validateur ou
 * du téléphone des paiements. Toutes les 5 s pendant 2 minutes, puis toutes les 30 s ; tout de suite au retour sur
 * l'onglet ou dans l'application. Arrêt dès que le paiement n'est plus en attente, ou en quittant l'écran.
 *
 * @param {(number: string) => Promise<string>} read  relit le paiement, renvoie son statut (pending, paid, failed…)
 * @param {(status: string) => void} done  appelé une fois, quand le paiement n'est plus en attente
 */
export function usePaymentWatch(read, done) {
  const watching = ref(null) // { number, since }
  let timer = null
  let busy = false

  function delay() {
    return Date.now() - watching.value.since < 120000 ? 5000 : 30000
  }

  async function tick() {
    if (!watching.value || busy) return
    busy = true
    try {
      const status = await read(watching.value.number)
      if (watching.value && status && status !== 'pending') {
        stop()
        done(status)
        return
      }
    } catch {
      // Réseau coupé : on réessaie au prochain tour
    } finally {
      busy = false
    }
    schedule()
  }

  function schedule() {
    clearTimeout(timer)
    if (watching.value) timer = setTimeout(tick, delay())
  }

  function onVisible() {
    if (document.visibilityState === 'visible' && watching.value) {
      clearTimeout(timer)
      tick()
    }
  }

  /** Suivre ce paiement ; $since : heure de « J'ai payé » (ISO), pour le temps écoulé */
  function start(number, since = null) {
    if (watching.value?.number === number) return
    watching.value = { number, since: since ? new Date(since).getTime() : Date.now() }
    document.addEventListener('visibilitychange', onVisible)
    window.addEventListener('focus', onVisible)
    schedule()
  }

  function stop() {
    clearTimeout(timer)
    watching.value = null
    document.removeEventListener('visibilitychange', onVisible)
    window.removeEventListener('focus', onVisible)
  }

  onBeforeUnmount(stop)

  return { watching, start, stop }
}
