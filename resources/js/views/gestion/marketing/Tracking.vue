<script setup>
import PasswordInput from '../../../components/PasswordInput.vue'
import { onMounted, reactive, ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import Alert from '../../../components/Alert.vue'
import Field from '../../../components/Field.vue'
import MarketingTabs from '../../../components/MarketingTabs.vue'
import MetaSetupSheet from '../../../components/marketing/MetaSetupSheet.vue'
import ExplainMore from '../../../components/ExplainMore.vue'
import http, { errorMessage, fieldErrors } from '../../../lib/http'
import { connectFacebookAds } from '../../../lib/metaConnect'

const data = ref(null)
const form = reactive({ meta_pixel_id: '', tiktok_pixel_id: '', ga4_id: '', meta_capi_token: '' })
const errors = ref({})
const error = ref('')
const saved = ref(false)

function fill(d) {
  data.value = d
  Object.assign(form, { meta_pixel_id: d.meta_pixel_id ?? '', tiktok_pixel_id: d.tiktok_pixel_id ?? '', ga4_id: d.ga4_id ?? '', meta_capi_token: '' })
}

const route = useRoute()
const router = useRouter()

onMounted(async () => {
  const { meta: key, erreur } = route.query
  if (erreur) error.value = String(erreur)
  if (key || erreur) router.replace({ query: {} })
  try {
    fill((await http.get('/marketing/tracking')).data.data)
  } catch (e) {
    error.value = errorMessage(e)
  }
  // Retour de Facebook : choix du compte Business, du pixel et du catalogue
  if (key) metaKey.value = String(key)
})

// Pixel et catalogue Meta branchés en un clic
const metaKey = ref('')
const busy = ref(false)
const warnings = ref([])
const connected = ref(false)

async function connectMeta() {
  busy.value = true
  error.value = ''
  try {
    await connectFacebookAds('suivi')
  } catch (e) {
    error.value = errorMessage(e)
  } finally {
    busy.value = false
  }
}

// Branché : pixel et catalogue enregistrés, avertissements éventuels
function metaDone(res) {
  fill(res.data)
  warnings.value = res.warnings
  connected.value = true
  metaKey.value = ''
}

async function disconnectMeta() {
  if (!confirm('Déconnecter Facebook ? Le pixel reste sur la boutique ; le catalogue continue d\'être relu par Meta, mais les achats ne seront plus envoyés par le serveur (sauf jeton collé à la main).')) return
  fill((await http.delete('/marketing/tracking/meta')).data.data)
}

const copied = ref(false)
async function copyFeed() {
  await navigator.clipboard?.writeText(data.value.catalog_feed_url).catch(() => {})
  copied.value = true
}

async function renewFeed() {
  if (!confirm('Créer un nouveau lien ? L\'ancien ne marchera plus : remplacez-le dans le gestionnaire de catalogue de Meta.')) return
  fill((await http.post('/marketing/catalog-feed/renew')).data.data)
}

async function save(extra = {}) {
  errors.value = {}
  error.value = ''
  saved.value = false
  try {
    fill((await http.put('/marketing/tracking', {
      meta_pixel_id: form.meta_pixel_id.trim() || null,
      tiktok_pixel_id: form.tiktok_pixel_id.trim() || null,
      ga4_id: form.ga4_id.trim() || null,
      meta_capi_token: form.meta_capi_token.trim() || null,
      ...extra,
    })).data.data)
    saved.value = true
  } catch (e) {
    errors.value = fieldErrors(e)
    error.value = errorMessage(e)
  }
}
</script>

<template>
  <div class="space-y-5">
    <MarketingTabs />
    <div>
      <p class="explain">Mesurez ce que rapportent vos publicités.</p>
      <p class="explain-detail">Vos pubs Facebook, Instagram et TikTok visent alors les vrais acheteurs.</p>
      <ExplainMore>
        La boutique envoie les visites de produits, ajouts au panier, débuts de commande et achats
        à Facebook / Instagram, TikTok et Google Analytics.
      </ExplainMore>
    </div>
    <Alert v-if="error">{{ error }}</Alert>
    <Alert v-if="saved" tone="success">Réglages enregistrés.</Alert>
    <Alert v-if="connected" tone="success">Pixel et catalogue branchés ✓ Meta relira votre catalogue toutes les heures.</Alert>
    <Alert v-for="w in warnings" :key="w" tone="warning">{{ w }}</Alert>

    <section v-if="data?.meta_available" class="card space-y-3 p-4 text-sm">
      <h3 class="font-semibold">Brancher Facebook et Instagram en un clic</h3>
      <template v-if="data.meta_connection">
        <p class="text-slate-700">
          Connecté au compte Business <strong>{{ data.meta_connection.business }}</strong> : pixel <span class="font-mono">{{ data.meta_pixel_id }}</span>,
          catalogue <span class="font-mono">{{ data.meta_connection.catalog_id }}</span> (relu toutes les heures).
        </p>
        <p :class="data.conversions_ready ? 'text-emerald-700' : 'text-red-700'">
          {{ data.conversions_ready ? 'Achats envoyés aussi par le serveur ✓' : 'Accès expiré : les achats ne sont plus envoyés par le serveur. Reconnectez Facebook.' }}
          <span v-if="data.meta_connection.expires_at && !data.meta_connection.expired" class="text-slate-500">
            (accès valable jusqu'au {{ new Date(data.meta_connection.expires_at).toLocaleDateString('fr-FR') }})
          </span>
        </p>
        <div class="flex flex-wrap gap-2">
          <button type="button" class="btn-secondary" :disabled="busy" @click="connectMeta">Reconnecter Facebook</button>
          <button type="button" class="text-red-600 underline" @click="disconnectMeta">Déconnecter</button>
        </div>
      </template>
      <template v-else>
        <p class="explain">Sachez quelles pubs vous font vendre.</p>
        <p class="explain-detail">Connectez Facebook une fois : tout se règle seul, rien à copier-coller.</p>
        <button type="button" class="btn-brand" :disabled="busy" @click="connectMeta">Se connecter avec Facebook</button>
        <ExplainMore>
          Nous créons ou choisissons votre pixel et votre catalogue, ajoutons vos produits au catalogue
          (mis à jour toutes les heures) et envoyons les achats par le serveur.
        </ExplainMore>
      </template>
    </section>

    <MetaSetupSheet v-if="metaKey" :meta-key="metaKey" :current-pixel="data?.meta_pixel_id ?? null" @done="metaDone" @close="metaKey = ''" />

    <form v-if="data" class="space-y-5" @submit.prevent="save()">
      <section class="card space-y-4 p-4">
        <h3 class="font-semibold">Meta (Facebook et Instagram)</h3>
        <Field id="meta-pixel" label="Identifiant du pixel (Gestionnaire d'événements › Sources de données)" :error="errors.meta_pixel_id">
          <input id="meta-pixel" v-model="form.meta_pixel_id" name="meta-pixel-id" class="input font-mono" inputmode="numeric" autocomplete="off" data-1p-ignore data-lpignore="true" placeholder="123456789012345" />
        </Field>
        <Field id="meta-capi" label="Jeton d'accès de l'API Conversions (facultatif, recommandé)" :error="errors.meta_capi_token"
               :hint="data.has_capi_token ? 'Jeton enregistré. Laissez vide pour le garder.' : 'Les achats sont aussi envoyés par notre serveur : comptés même quand le navigateur bloque le pixel.'">
          <!-- « new-password » : le navigateur n'y met pas le mot de passe enregistré du compte (ni le numéro dans le pixel) -->
          <PasswordInput id="meta-capi" v-model="form.meta_capi_token" name="meta-capi-token" class="input font-mono" autocomplete="new-password" data-1p-ignore data-lpignore="true" />
        </Field>
        <p v-if="data.has_capi_token" class="flex items-center gap-3 text-sm text-slate-600">
          <span>{{ data.conversions_sent }} achat(s) envoyé(s) par le serveur ces 30 derniers jours.</span>
          <button type="button" class="text-red-600 underline" @click="save({ remove_capi_token: true })">Retirer le jeton</button>
        </p>
        <div v-if="data.conversions_ready">
          <p class="explain-detail">{{ data.delivered_sent }} commande(s) livrée(s) et payée(s) envoyée(s) à Meta ces 30 derniers jours.</p>
          <ExplainMore>
            <p>Dans le Gestionnaire d'événements de Meta, créez une conversion personnalisée sur l'événement
              <span class="font-mono">{{ data.delivered_event }}</span> : vos publicités viseront les ventes réellement payées.</p>
          </ExplainMore>
        </div>
      </section>
      <section class="card space-y-4 p-4">
        <h3 class="font-semibold">TikTok</h3>
        <Field id="tiktok-pixel" label="Identifiant du pixel TikTok (TikTok Ads Manager › Événements)" :error="errors.tiktok_pixel_id">
          <input id="tiktok-pixel" v-model="form.tiktok_pixel_id" class="input font-mono uppercase" placeholder="C4ABCDEF123456789" />
        </Field>
      </section>
      <section class="card space-y-4 p-4">
        <h3 class="font-semibold">Google Analytics 4</h3>
        <Field id="ga4" label="Identifiant de mesure" :error="errors.ga4_id">
          <input id="ga4" v-model="form.ga4_id" class="input font-mono uppercase" placeholder="G-XXXXXXXXXX" />
        </Field>
      </section>
      <button class="btn-brand">Enregistrer</button>
    </form>

    <section v-if="data?.catalog_feed_url" class="card space-y-3 p-4 text-sm">
      <h3 class="font-semibold">Catalogue Facebook, Instagram et WhatsApp</h3>
      <p class="explain">Ce lien envoie vos produits en vente à Meta et Google.</p>
      <p class="explain-detail">{{ data.catalog_items }} article(s) avec photo, avec leurs prix, promotions et disponibilité.</p>
      <ExplainMore label="Où coller ce lien">
        <p>Meta (Commerce Manager) : Catalogue › Sources de données › Ajouter des articles › Flux de données › « Utiliser une URL ». Choisissez une mise à jour toutes les heures.</p>
        <p>Le même lien marche pour Google Merchant Center.</p>
      </ExplainMore>
      <div class="flex items-center gap-2">
        <code class="min-w-0 flex-1 truncate rounded bg-slate-100 px-2 py-1">{{ data.catalog_feed_url }}</code>
        <button type="button" class="btn-secondary px-3 py-1" @click="copyFeed">{{ copied ? 'Copié ✓' : 'Copier' }}</button>
      </div>
      <p class="text-xs text-slate-500">Le lien est secret. <button type="button" class="text-red-600 underline" @click="renewFeed">Créer un nouveau lien</button></p>
    </section>
  </div>
</template>
