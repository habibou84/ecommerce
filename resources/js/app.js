import { createApp, markRaw } from 'vue'
import { createPinia } from 'pinia'
import App from './App.vue'
import router from './router'
import { listenToInstallPrompt } from './lib/install'
import { listenToNotificationTaps } from './lib/push'
import { watchKeyboard } from './lib/keyboard'
import { noAutofill } from './lib/noAutofill'
import { tabStrip } from './lib/tabStrip'

listenToNotificationTaps()
listenToInstallPrompt()
watchKeyboard()

// Les stores atteignent le routeur par « this.router » (changement de boutique)
const pinia = createPinia()
pinia.use(({ store }) => { store.router = markRaw(router) })

createApp(App).use(pinia).use(router).directive('tab-strip', tabStrip).directive('no-autofill', noAutofill).mount('#app')
