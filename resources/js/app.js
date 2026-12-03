import { createApp } from 'vue'
import { createPinia } from 'pinia'
import App from './App.vue'
import router from './router'
import { listenToInstallPrompt } from './lib/install'
import { listenToNotificationTaps } from './lib/push'
import { watchKeyboard } from './lib/keyboard'
import { noAutofill } from './lib/noAutofill'
import { tabStrip } from './lib/tabStrip'
import { widthDebugWanted } from './lib/widthDebugFlag'

listenToNotificationTaps()
listenToInstallPrompt()
watchKeyboard()

// Diagnostic temporaire de largeur (?debug-largeur) : téléchargé seulement à la demande
// (lu tout de suite : le routeur peut retirer le paramètre de l'adresse avant le chargement du diagnostic)
if (widthDebugWanted()) {
  import('./lib/widthDebug').then(({ startWidthDebug }) => {
    if (document.readyState === 'complete') startWidthDebug()
    else window.addEventListener('load', startWidthDebug, { once: true })
  })
}

createApp(App).use(createPinia()).use(router).directive('tab-strip', tabStrip).directive('no-autofill', noAutofill).mount('#app')
