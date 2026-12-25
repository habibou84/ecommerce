<script setup>
import { computed, onMounted, ref, watch } from 'vue'
import http, { errorMessage } from '../../lib/http'
import { money } from '../../lib/format'
import { connectFacebookAds } from '../../lib/metaConnect'
import ExplainMore from '../ExplainMore.vue'
import BoostInterests from './BoostInterests.vue'
import BoostPosts from './BoostPosts.vue'
import BoostVideo from './BoostVideo.vue'
import BoostAmount from './BoostAmount.vue'
import BoostCardGuide from './BoostCardGuide.vue'

/**
 * Assistant Boost : la pub Facebook et Instagram créée depuis l'application en 5 écrans. 1. But (vendre sur la
 * boutique, recevoir des messages WhatsApp, faire revenir les visiteurs) ; 2. que booster (un produit, plusieurs en carrousel, le catalogue, une publication de la page, une vidéo du téléphone) ; 3. budget par jour (conseillé ou libre), durée, départ tout de suite ou programmé ; 4. public (lieux livrés, âge, femmes ou
 * hommes, acheteurs récents exclus, centres d'intérêt ; ou visiteurs à faire revenir) ; 5. aperçu, texte, récapitulatif et lancement. La pub est payée à Meta par la carte du marchand.
 *
 * @prop products  meilleures ventes (id, title, image, price, sold)
 * @prop from      boost à relancer (mêmes réglages), ou null
 * @prop productId produit conseillé à booster tout de suite, ou null
 */
const props = defineProps({
  products: { type: Array, default: () => [] },
  from: { type: Object, default: null },
  productId: { type: Number, default: null },
})
const emit = defineEmits(['close', 'launched'])

const setup = ref(null)
const error = ref('')
const busy = ref(false)
const step = ref(0)
const STEPS = ['But', 'Produit', 'Budget', 'Public', 'Lancer']

// But : la pub ouvre la boutique, ou une discussion WhatsApp (un ou plusieurs produits, pas le catalogue), ou fait
// revenir sur la boutique ceux qui l'ont déjà visitée
const goal = ref(props.from?.audience ? 'back' : props.from?.destination ?? 'shop')
const whatsapp = computed(() => goal.value === 'whatsapp')
const back = computed(() => goal.value === 'back')
const destination = computed(() => (whatsapp.value ? 'whatsapp' : 'shop'))
// Visiteurs à faire revenir (reconnus par le pixel), acheteurs récents exclus, centres d'intérêt
const source = ref(props.from?.audience ?? 'viewed')
const since = ref(props.from?.audience_days ?? 30)
const exclude = ref(props.from?.exclude_buyers ?? false)
const interests = ref([...(props.from?.interests ?? [])])
const more = ref(exclude.value || interests.value.length > 0)
const returning = ref(null) // taille du public à faire revenir
const measuring = ref(false)
const GOALS = [
  ['shop', 'Vendre sur ma boutique', 'La pub ouvre votre boutique en ligne.', 'M6 8h12l1 12H5L6 8Zm3 0V6a3 3 0 0 1 6 0v2'],
  ['whatsapp', 'Recevoir des messages WhatsApp', 'La pub ouvre une discussion avec vous.', 'M4 20l1.3-4A8 8 0 1 1 8.4 18.9L4 20Z'],
  ['back', 'Faire revenir les intéressés', 'Ceux qui ont regardé sans acheter.', 'M9 14l-5-5 5-5M4 9h10a6 6 0 0 1 0 12h-3'],
]
const KINDS = [['product', '🎯', 'Un produit', '1 photo'], ['products', '🎠', 'Plusieurs', '2 à 10'], ['catalog', '🗂️', 'Catalogue', 'tout ou partie']]
// Contenus déjà prêts : l'article montré est facultatif (sinon, la pub ouvre toute la boutique)
const READY = [
  ['post', 'Une publication', 'de ma page', 'M4 5h16v14H4zM8 9h8M8 13h5'],
  ['video', 'Une vidéo', 'de mon téléphone', 'M4 6h11v12H4zM15 10l5-3v10l-5-3'],
]
const kind = ref(props.from?.kind ?? 'product')
const ready = computed(() => kind.value === 'post' || kind.value === 'video')
const post = ref(null)
const video = ref(props.from?.kind === 'video' ? { id: props.from.content.id, ready: false, cover: null, url: null, percent: 100, error: false } : null)
const shown = ref(props.from?.content ? props.from.product_ids[0] ?? null : null)
// Publication d'un article faite depuis l'application : l'article est déjà connu
watch(post, (p, old) => p && (old || !props.from) && (shown.value = p.product_id))
watch(whatsapp, (on) => on && kind.value === 'catalog' && (kind.value = 'product'))
const one = ref(props.from?.kind === 'product' ? props.from.product_ids[0] : props.productId ?? props.products[0]?.id ?? null)
const many = ref(props.from?.kind === 'products' ? [...props.from.product_ids] : props.products.slice(0, 3).map((p) => p.id))
const collection = ref(props.from?.collection_id ?? null)
const budget = ref(props.from?.daily_budget ?? 2500)
const days = ref(props.from?.days ?? 7)
const zones = ref(props.from?.zones ?? [])
const age = ref(props.from ? [props.from.age_min, props.from.age_max] : [18, 45])
const ages = [[18, 24], [18, 45], [25, 45], [18, 65]]
// Relance vers un autre public (par exemple 25 – 34 ans, conseillé par les résultats) : proposé aussi
if (!ages.some((a) => a.join() === age.value.join())) ages.push([...age.value])
ages.sort((a, b) => a[0] - b[0] || a[1] - b[1])

// Départ programmé : date et heure de la boutique (demain à 8 h au départ)
const later = ref(false)
const pad = (n) => String(n).padStart(2, '0')
const dayKey = (d) => `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`
const inDays = (n) => new Date(Date.now() + n * 86400000)
const startDay = ref(dayKey(inDays(1)))
const startTime = ref('08:00')
const startsAt = computed(() => (later.value && startDay.value && startTime.value ? `${startDay.value}T${startTime.value}` : null))
const startOk = computed(() => !later.value || (startsAt.value !== null && new Date(startsAt.value) > new Date()))
const dayName = (d) => d.toLocaleDateString('fr-FR', { weekday: 'long', day: 'numeric', month: 'long' })
const startLabel = computed(() => (startsAt.value ? `${dayName(new Date(startsAt.value))} à ${startTime.value.replace(':', ' h ').replace(/ 00$/, '')}` : 'Tout de suite'))
const endLabel = computed(() => (startsAt.value ? dayName(new Date(new Date(startsAt.value).getTime() + days.value * 86400000)) : ''))
const gender = ref(props.from?.gender ?? 'all')
const adAccount = ref(props.from?.ad_account_id ?? '')
const page = ref(props.from?.page_id ?? '')
const message = ref(props.from?.message ?? '')
const audience = ref(null)
// Connexion Facebook directement d'ici (retour sur le menu Boost)
async function connectFacebook() {
  error.value = ''
  try {
    await connectFacebookAds('boost')
  } catch (e) {
    error.value = errorMessage(e)
  }
}

// Produits proposés : meilleures ventes, plus ceux trouvés par la recherche
const extra = ref([])
const search = ref('')
let timer
function find() {
  clearTimeout(timer)
  timer = setTimeout(async () => {
    if (!search.value.trim()) return (extra.value = [])
    const rows = (await http.get('/products', { params: { search: search.value, status: 'active', per_page: 8 } })).data.data
    extra.value = rows.map((p) => ({ id: p.id, title: p.title, image: p.thumb ?? null, price: p.price_min ?? null, sold: 0 }))
  }, 250)
}
const known = ref([...props.products, ...(props.from?.products ?? []).filter((p) => !props.products.some((k) => k.id === p.id))])
const list = computed(() => [...known.value, ...extra.value.filter((p) => !known.value.some((k) => k.id === p.id))])
function remember(p) {
  if (!known.value.some((k) => k.id === p.id)) known.value = [...known.value, p]
}
function pickOne(p) {
  remember(p)
  if (ready.value) shown.value = p.id
  else one.value = p.id
}
const picked = (p) => (kind.value === 'products' ? many.value.includes(p.id) : (ready.value ? shown.value : one.value) === p.id)
function toggle(p) {
  remember(p)
  const at = many.value.indexOf(p.id)
  if (at >= 0) many.value = many.value.filter((id) => id !== p.id)
  else if (many.value.length < 10) many.value = [...many.value, p.id]
}
const chosen = computed(() => (kind.value !== 'products' ? known.value.filter((p) => p.id === (ready.value ? shown.value : one.value)) : many.value.map((id) => known.value.find((p) => p.id === id)).filter(Boolean)))

// Carte bancaire : guide pas à pas, puis nouvelle lecture chez Meta
const guide = ref(false)
const checking = ref(false)
const cardMissing = ref(false)
async function checkCard() {
  checking.value = true
  try {
    setup.value = (await http.get('/marketing/boost/setup')).data.data
    cardMissing.value = !account.value?.card
    if (!cardMissing.value) guide.value = false
  } catch (e) {
    guide.value = false
    error.value = errorMessage(e)
  } finally {
    checking.value = false
  }
}

onMounted(async () => {
  try {
    setup.value = (await http.get('/marketing/boost/setup')).data.data
    const s = setup.value
    if (!adAccount.value) adAccount.value = s.ad_accounts.find((a) => a.usable)?.id ?? ''
    if (!page.value) page.value = s.pages[0]?.id ?? ''
    if (!props.from && !zones.value.length && s.zones.length) zones.value = [s.zones[0].key]
  } catch (e) {
    error.value = errorMessage(e)
  }
})

const account = computed(() => setup.value?.ad_accounts.find((a) => a.id === adAccount.value) ?? null)
// Conditions des publics chez Meta, à accepter une fois sur le compte publicitaire
const termsUrl = computed(() => `https://business.facebook.com/ads/manage/customaudiences/tos/?act=${adAccount.value.replace('act_', '')}`)
const termsAsked = computed(() => error.value.includes('conditions des publics'))
const catalogReady = computed(() => !!setup.value?.catalog_id && !!setup.value?.pixel_id)
// Ce qui empêche de lancer : dit simplement, avec où le régler
const blocker = computed(() => {
  const s = setup.value
  if (!s) return null
  if (!s.connected) return { text: 'Connectez d\'abord votre compte Facebook.', connect: true, label: '🔗 Connecter mon Facebook' }
  if (!s.ad_accounts.some((a) => a.usable)) return { text: 'Aucun compte publicitaire actif en FCFA, euros ou dollars.', href: 'https://business.facebook.com/settings/ad-accounts', label: 'Créer un compte publicitaire ↗' }
  if (account.value && !account.value.card) return { text: 'Il manque votre carte bancaire. Vous pouvez préparer la pub, puis l\'ajouter.', guide: true, label: 'Me guider pas à pas' }
  if (!s.pages.length) return { text: 'Il faut une page Facebook pour publier la pub.', href: 'https://www.facebook.com/pages/create', label: 'Créer une page ↗' }
  return null
})

const total = computed(() => budget.value * days.value)
const collectionName = computed(() => setup.value?.collections.find((c) => c.id === collection.value)?.name ?? 'Tout le catalogue')
const catalogCount = computed(() => (collection.value ? setup.value?.collections.find((c) => c.id === collection.value)?.products : setup.value?.catalog_products) ?? 0)

// Texte proposé selon ce qu'on booste (modifiable)
function proposeText() {
  if (back.value) return chosen.value[0] && kind.value !== 'products' ? `Tu hésites encore ? ${chosen.value[0].title} t'attend. Livraison rapide chez toi 👇` : 'Tu hésites encore ? Tes articles préférés t\'attendent. Livraison rapide chez toi 👇'
  const end = whatsapp.value ? 'Écris-nous sur WhatsApp 👇' : null
  if (kind.value !== 'products' && kind.value !== 'catalog' && chosen.value[0]) {
    const p = chosen.value[0]
    return `✨ ${p.title} est disponible !${p.price ? ` ${money(p.price)}.` : ''} Livraison rapide chez toi. ${end ?? 'Commande ici 👇'}`
  }
  if (kind.value === 'products') return '🛍️ Notre sélection du moment : fais défiler et choisis ! Livraison rapide chez toi' + (end ? `. ${end}` : ' 👇')
  return '🛍️ Découvre nos nouveautés et nos meilleures ventes. Livraison rapide chez toi' + (end ? `. ${end}` : ' 👇')
}
const edited = ref(!!props.from)
// Textes écrits par l'IA : 3 versions pour 1 action (le solde d'actions IA)
const versions = ref([])
const writing = ref(false)
async function writeWithAi() {
  writing.value = true
  error.value = ''
  try {
    const body = kind.value === 'video' ? (shown.value ? { kind: 'product', product_ids: [shown.value] } : { kind: 'catalog' }) : kind.value === 'catalog' ? { kind: 'catalog', collection_id: collection.value } : { kind: kind.value, product_ids: kind.value === 'product' ? [one.value] : many.value }
    versions.value = (await http.post('/marketing/boost/texts', { ...body, destination: destination.value })).data.data
    if (versions.value[0]) {
      message.value = versions.value[0]
      edited.value = true
    }
  } catch (e) {
    error.value = errorMessage(e)
  } finally {
    writing.value = false
  }
}
watch([kind, one, shown, goal], () => !edited.value && (message.value = proposeText()), { immediate: !props.from })

// Taille du public estimée par Meta
watch([zones, age, gender, interests, adAccount, step], async () => {
  if (step.value !== 3 || !adAccount.value || back.value) return
  try {
    audience.value = (await http.post('/marketing/boost/audience', { ad_account_id: adAccount.value, zones: zones.value, age_min: age.value[0], age_max: age.value[1], gender: gender.value, interests: interests.value })).data.data
  } catch {
    audience.value = null
  }
}, { deep: true })
// Personnes à faire revenir : public préparé chez Meta dès cet écran (la dernière demande compte)
let asked = 0
watch([source, since, adAccount, step], async () => {
  if (step.value !== 3 || !adAccount.value || !back.value) return
  const n = ++asked
  returning.value = null
  error.value = ''
  measuring.value = true
  try {
    const size = (await http.post('/marketing/boost/returning', { ad_account_id: adAccount.value, audience: source.value, audience_days: since.value })).data.data
    if (n === asked) returning.value = size
  } catch (e) {
    if (n === asked) error.value = errorMessage(e)
  } finally {
    if (n === asked) measuring.value = false
  }
})
const people = (n) => (n >= 1e6 ? `${(n / 1e6).toLocaleString('fr-FR', { maximumFractionDigits: 1 })} million${n >= 2e6 ? 's' : ''}` : n.toLocaleString('fr-FR'))

const canNext = computed(() => {
  if (step.value === 0) return !back.value || !!setup.value?.pixel_id
  if (step.value === 2) return startOk.value
  if (step.value === 1 && ready.value) return kind.value === 'post' ? !!post.value : !!video.value && !video.value.error
  if (step.value === 1) return kind.value === 'product' ? !!one.value : kind.value === 'products' ? many.value.length >= 2 : catalogReady.value
  return true
})
function toggleZone(key) {
  zones.value = zones.value.includes(key) ? zones.value.filter((k) => k !== key) : [...zones.value, key]
}

async function launch() {
  busy.value = true
  error.value = ''
  try {
    const body = {
      kind: kind.value, destination: destination.value, daily_budget: budget.value, days: days.value, starts_at: startsAt.value, ...(back.value
        ? { audience: source.value, audience_days: since.value, zones: [], age_min: 18, age_max: 65, gender: 'all' }
        : { exclude_buyers: exclude.value && !!setup.value.pixel_id, interests: interests.value, zones: zones.value, age_min: age.value[0], age_max: age.value[1], gender: gender.value }),
      message: message.value, ad_account_id: adAccount.value, page_id: page.value,
      ...(ready.value ? { content_id: kind.value === 'post' ? post.value.id : video.value.id, product_ids: shown.value ? [shown.value] : [] } : kind.value === 'catalog' ? { collection_id: collection.value } : { product_ids: kind.value === 'product' ? [one.value] : many.value }),
    }
    emit('launched', (await http.post('/marketing/boosts', body)).data.data)
  } catch (e) {
    error.value = errorMessage(e)
  } finally {
    busy.value = false
  }
}
const SOURCES = [['viewed', 'Ont vu un produit'], ['cart', 'Panier sans commande']]
const publicLabel = computed(() => {
  if (back.value) return `${SOURCES.find(([k]) => k === source.value)[1]}, ${since.value} jours`
  const places = zones.value.length ? setup.value.zones.filter((z) => zones.value.includes(z.key)).map((z) => z.name.replace(' (toutes communes)', '')).join(', ') : 'Côte d\'Ivoire'
  return [`${places} · ${age.value[0]} – ${age.value[1]} ans`, interests.value.map((i) => i.name).join(', '), exclude.value ? 'sans les acheteurs récents' : ''].filter(Boolean).join(' · ')
})
// Lancement : la publication choisie, ou la vidéo prête chez Meta ; le texte d'une publication reste le sien
const contentReady = computed(() => (kind.value === 'post' ? !!post.value : kind.value === 'video' ? !!video.value?.ready : !!message.value.trim()) && (kind.value !== 'video' || !!message.value.trim()))
const preview = computed(() => chosen.value[0]?.image ?? null)
</script>

<template>
  <BoostCardGuide v-if="guide" :checking="checking" :missing="cardMissing" @check="checkCard" @close="guide = false" />
  <div v-else class="space-y-3">
    <!-- Étapes -->
    <div class="grid grid-cols-5 gap-1" role="list">
      <button v-for="(label, k) in STEPS" :key="label" type="button" role="listitem" class="grid gap-1 text-left text-xs font-bold" :class="k === step ? 'text-slate-900' : 'text-slate-500'" :disabled="k > step" @click="step = k">
        <i class="block h-1.5 rounded-full" :class="k <= step ? 'bg-emerald-700' : 'bg-slate-200'" />{{ label }}
      </button>
    </div>

    <p v-if="error" class="rounded-xl bg-red-50 p-3 text-sm font-bold text-red-700">{{ error }}</p>
    <a v-if="termsAsked" :href="termsUrl" target="_blank" rel="noopener" class="btn-secondary w-full">Voir les conditions chez Meta</a>
    <p v-if="!setup && !error" class="p-4 text-center text-sm text-slate-500">Chargement…</p>

    <template v-if="setup">
      <div v-if="blocker" class="rounded-xl bg-amber-50 p-3 text-sm text-amber-900">
        <p class="font-bold">{{ blocker.text }}</p>
        <button v-if="blocker.connect" type="button" class="mt-2 block w-full rounded-xl bg-facebook py-2.5 text-center text-sm font-black text-white" @click="connectFacebook">{{ blocker.label }}</button>
        <button v-else-if="blocker.guide" type="button" class="btn-secondary mt-2 w-full" @click="cardMissing = false; guide = true">{{ blocker.label }}</button>
        <a v-else :href="blocker.href" target="_blank" rel="noopener" class="mt-2 block rounded-xl bg-facebook py-2.5 text-center text-sm font-black text-white">{{ blocker.label }}</a>
      </div>

      <!-- 1. But -->
      <section v-if="step === 0" class="space-y-3">
        <h3 class="font-display text-base font-extrabold">Quel est votre but ?</h3>
        <button v-for="[k, label, sub, icon] in GOALS" :key="k" type="button" class="flex w-full items-center gap-3 rounded-xl border-2 p-3 text-left" :class="goal === k ? 'border-emerald-700 bg-emerald-50' : 'border-slate-200'" :aria-pressed="goal === k" @click="goal = k">
          <span class="grid h-11 w-11 shrink-0 place-items-center rounded-xl" :class="goal === k ? 'bg-emerald-700 text-white' : 'bg-slate-100 text-slate-700'"><svg viewBox="0 0 24 24" class="h-6 w-6" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path :d="icon" /></svg></span>
          <span class="min-w-0"><b class="block text-sm">{{ label }}</b><span class="text-sm text-slate-600">{{ sub }}</span></span>
        </button>
        <p v-if="back && setup.pixel_id" class="rounded-xl bg-slate-50 p-3 text-sm"><b class="block">Meta reconnaît les visiteurs de votre boutique en ligne.</b>Il faut environ 1 000 visiteurs pour que la pub tourne bien.</p>
        <p v-else-if="back && setup.connected" class="rounded-xl bg-amber-50 p-3 text-sm text-amber-900">Il faut d'abord le pixel, pour reconnaître vos visiteurs. <button type="button" class="font-bold underline" @click="connectFacebook">Connecter mon Facebook</button></p>
        <div v-if="whatsapp" class="space-y-2 rounded-xl bg-slate-50 p-3">
          <p class="text-sm"><b class="block">Les clients écrivent au numéro WhatsApp relié à votre page Facebook.</b>{{ setup.whatsapp ? `Vérifiez que c'est bien le ${setup.whatsapp}.` : 'Reliez aussi ce WhatsApp à Jibiat Marchand pour compter vos commandes.' }}</p>
          <ExplainMore label="Comment relier mon numéro ?">Sur Facebook, passez sur votre page, puis ouvrez Paramètres › Comptes liés › WhatsApp. Entrez votre numéro et le code reçu. Les menus de Facebook peuvent changer un peu.</ExplainMore>
        </div>
      </section>

      <!-- 2. Que booster ? -->
      <section v-if="step === 1" class="space-y-3">
        <h3 class="font-display text-base font-extrabold">Que voulez-vous booster ?</h3>
        <div class="grid gap-2" :class="whatsapp ? 'grid-cols-2' : 'grid-cols-3'">
          <button v-for="[k, icon, label, sub] in KINDS.filter(([k]) => !whatsapp || k !== 'catalog')" :key="k" type="button"
            class="grid justify-items-center gap-0.5 rounded-xl border-2 px-1 py-2.5 text-sm font-extrabold" :class="kind === k ? 'border-emerald-700 bg-emerald-50 text-emerald-800' : 'border-slate-200'" @click="kind = k">
            <span class="text-xl" aria-hidden="true">{{ icon }}</span>{{ label }}<span class="text-xs font-semibold text-slate-500">{{ sub }}</span>
          </button>
        </div>
        <p class="text-sm font-bold">Ou un contenu que vous avez déjà</p>
        <div class="grid grid-cols-2 gap-2">
          <button v-for="[k, label, sub, icon] in READY" :key="k" type="button" class="grid justify-items-center gap-0.5 rounded-xl border-2 px-1 py-2.5 text-sm font-extrabold" :class="kind === k ? 'border-emerald-700 bg-emerald-50 text-emerald-800' : 'border-slate-200'" :aria-pressed="kind === k" @click="kind = k">
            <svg viewBox="0 0 24 24" class="h-7 w-7" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path :d="icon" /></svg>{{ label }}<span class="text-xs font-semibold text-slate-500">{{ sub }}</span>
          </button>
        </div>
        <template v-if="kind === 'post'">
          <label v-if="setup.pages.length > 1" class="block text-sm font-bold">Page Facebook
            <select v-model="page" class="input mt-1"><option v-for="p in setup.pages" :key="p.id" :value="p.id">{{ p.name }}</option></select>
          </label>
          <BoostPosts v-model="post" :page="page" :first="from?.kind === 'post' ? from.content.id : null" />
        </template>
      </section>
      <!-- Gardée ouverte d'un écran à l'autre : l'envoi de la vidéo continue -->
      <BoostVideo v-if="kind === 'video' && adAccount" v-show="step === 1" v-model="video" :account="adAccount" />
      <section v-if="step === 1" class="space-y-3">

        <template v-if="kind !== 'catalog'">
          <div class="flex items-center justify-between">
            <p class="text-sm font-bold">{{ ready ? 'Que montre-t-elle ?' : kind === 'product' ? 'Quel produit ?' : 'Quels produits ?' }}</p>
            <span v-if="kind === 'products'" class="text-xs text-slate-500">{{ many.length }} sur 10 max</span>
          </div>
          <button v-if="ready" type="button" class="w-full rounded-xl border-2 p-3 text-left text-sm" :class="shown === null ? 'border-emerald-700 bg-emerald-50' : 'border-slate-200'" :aria-pressed="shown === null" @click="shown = null"><b class="block">Toute la boutique</b>{{ whatsapp ? 'Aucun article précis.' : 'La pub ouvre la page d\'accueil.' }}</button>
          <input v-model="search" type="search" class="input" placeholder="Chercher un produit" @input="find" />
          <div class="space-y-1.5">
            <button v-for="p in list" :key="p.id" type="button" class="flex w-full items-center gap-2.5 rounded-xl border-2 p-2 text-left"
              :class="picked(p) ? 'border-emerald-700 bg-emerald-50' : 'border-slate-200'"
              @click="kind === 'products' ? toggle(p) : pickOne(p)">
              <img v-if="p.image" :src="p.image" alt="" class="h-12 w-12 shrink-0 rounded-lg object-cover" loading="lazy">
              <span v-else class="grid h-12 w-12 shrink-0 place-items-center rounded-lg bg-slate-100" aria-hidden="true">📷</span>
              <span class="min-w-0 flex-1"><b class="block truncate text-sm">{{ p.title }}</b><span class="text-xs text-slate-500">{{ [p.price ? money(p.price) : null, p.sold ? `${p.sold} vendu${p.sold > 1 ? 's' : ''}` : null].filter(Boolean).join(' · ') }}</span></span>
              <span v-if="kind === 'products'" class="grid h-6 w-6 shrink-0 place-items-center rounded-md border-2 text-xs font-black text-white" :class="many.includes(p.id) ? 'border-emerald-700 bg-emerald-700' : 'border-field'">✓</span>
            </button>
          </div>
          <p v-if="kind === 'products' && many.length < 2" class="text-xs text-amber-700">Choisissez au moins 2 produits.</p>
        </template>

        <template v-else>
          <p class="text-sm font-bold">Quelle partie du catalogue ?</p>
          <div class="flex flex-wrap gap-1.5">
            <button type="button" class="rounded-full border-2 px-3 py-1.5 text-sm font-bold" :class="collection === null ? 'chip-on' : 'border-slate-200'" @click="collection = null">Tout · {{ setup.catalog_products }}</button>
            <button v-for="c in setup.collections" :key="c.id" type="button" class="rounded-full border-2 px-3 py-1.5 text-sm font-bold" :class="collection === c.id ? 'chip-on' : 'border-slate-200'" @click="collection = c.id">{{ c.name }} · {{ c.products }}</button>
          </div>
          <p v-if="catalogReady" class="text-xs text-emerald-700">✓ Catalogue et pixel reliés. Meta montre à chacun les produits en stock qui lui plaisent.</p>
          <p v-else class="rounded-xl bg-amber-50 p-2.5 text-sm text-amber-900">Branche d'abord le pixel et le catalogue. <button type="button" class="font-bold underline" @click="connectFacebook">Connecter mon Facebook</button></p>
        </template>
      </section>

      <!-- 3. Budget -->
      <section v-if="step === 2" class="space-y-3">
        <h3 class="font-display text-base font-extrabold">Combien par jour ?</h3>
        <div class="grid grid-cols-3 gap-2">
          <button v-for="(b, k) in setup.budgets" :key="b" type="button" class="rounded-xl border-2 py-2.5 text-sm font-extrabold tabular-nums" :class="budget === b ? 'border-emerald-700 bg-emerald-50 text-emerald-800' : 'border-slate-200'" @click="budget = b">
            {{ money(b) }}<span class="block text-xs font-semibold text-slate-500">{{ ['tester', 'conseillé', 'plus'][k] }}</span>
          </button>
        </div>
        <BoostAmount id="boost-budget" v-model="budget" class="rounded-xl bg-slate-50 p-3" label="Autre montant" />
        <h3 class="font-display text-base font-extrabold">Pendant combien de jours ?</h3>
        <div class="grid grid-cols-3 gap-2">
          <button v-for="d in setup.days" :key="d" type="button" class="rounded-xl border-2 py-2.5 text-sm font-extrabold" :class="days === d ? 'border-emerald-700 bg-emerald-50 text-emerald-800' : 'border-slate-200'" @click="days = d">{{ d }} jours</button>
        </div>
        <h3 class="font-display text-base font-extrabold">Quand commencer ?</h3>
        <div class="grid grid-cols-2 gap-2">
          <button v-for="[on, label, sub] in [[false, 'Tout de suite', 'après l\'accord de Meta'], [true, 'Programmer', 'date et heure']]" :key="label" type="button" class="rounded-xl border-2 px-1 py-2.5 text-sm font-extrabold" :class="later === on ? 'border-emerald-700 bg-emerald-50 text-emerald-800' : 'border-slate-200'" :aria-pressed="later === on" @click="later = on">
            {{ label }}<span class="block text-xs font-semibold text-slate-500">{{ sub }}</span>
          </button>
        </div>
        <div v-if="later" class="grid grid-cols-2 gap-2">
          <label class="min-w-0 text-sm font-bold">Date<input v-model="startDay" type="date" :min="dayKey(new Date())" :max="dayKey(inDays(59))" class="input mt-1"></label>
          <label class="min-w-0 text-sm font-bold">Heure<input v-model="startTime" type="time" class="input mt-1"></label>
        </div>
        <p v-if="!startOk" class="text-sm font-bold text-amber-800">Choisissez une date et une heure à venir.</p>
        <div class="rounded-xl bg-slate-50 p-3">
          <p class="text-xs text-slate-500">Total maximum payé à Meta</p>
          <p class="font-display text-2xl font-extrabold tabular-nums">{{ money(total) }}</p>
          <p v-if="startsAt && startOk" class="text-xs text-slate-500">Du {{ startLabel }} au {{ endLabel }}.</p>
          <p v-else class="text-xs text-slate-500">Pause ou arrêt à tout moment.</p>
        </div>
      </section>

      <!-- 4. Public : visiteurs à faire revenir -->
      <section v-if="step === 3 && back" class="space-y-3">
        <h3 class="font-display text-base font-extrabold">Qui voulez-vous faire revenir ?</h3>
        <div class="flex flex-wrap gap-1.5">
          <button v-for="[k, label] in SOURCES" :key="k" type="button" class="min-h-11 rounded-full border-2 px-3 text-sm font-bold" :class="source === k ? 'chip-on' : 'border-slate-200'" :aria-pressed="source === k" @click="source = k">{{ label }}</button>
        </div>
        <p class="text-sm font-bold">Venus depuis</p>
        <div class="flex flex-wrap gap-1.5">
          <button v-for="d in [7, 14, 30]" :key="d" type="button" class="min-h-11 rounded-full border-2 px-3 text-sm font-bold" :class="since === d ? 'chip-on' : 'border-slate-200'" :aria-pressed="since === d" @click="since = d">{{ d }} jours</button>
        </div>
        <p class="text-sm">Ceux qui ont acheté en ligne depuis 30 jours ne voient pas la pub.</p>
        <p v-if="measuring" class="rounded-xl bg-slate-50 p-3 text-sm">Meta compte vos visiteurs…</p>
        <p v-else-if="returning?.small" class="rounded-xl bg-amber-50 p-3 text-sm text-amber-900"><b class="block">Moins de 1 000 personnes, ou comptage en cours.</b>La pub risque de peu tourner. Essayez 30 jours et « Ont vu un produit ».</p>
        <p v-else-if="returning" class="rounded-xl bg-slate-50 p-3 text-sm">Personnes à faire revenir : <b>{{ people(returning.lower) }} à {{ people(returning.upper) }}</b></p>
      </section>

      <!-- 4. Public -->
      <section v-if="step === 3 && !back" class="space-y-3">
        <h3 class="font-display text-base font-extrabold">Qui voit la pub ?</h3>
        <p class="explain-detail">Là où vous livrez. Rien de coché : toute la Côte d'Ivoire.</p>
        <div class="flex flex-wrap gap-1.5">
          <button v-for="z in setup.zones" :key="z.key" type="button" class="rounded-full border-2 px-3 py-1.5 text-sm font-bold" :class="zones.includes(z.key) ? 'chip-on' : 'border-slate-200'" @click="toggleZone(z.key)">{{ z.name }}</button>
        </div>
        <p class="text-sm font-bold">Âge</p>
        <div class="flex flex-wrap gap-1.5">
          <button v-for="a in ages" :key="a.join()" type="button" class="rounded-full border-2 px-3 py-1.5 text-sm font-bold" :class="age[0] === a[0] && age[1] === a[1] ? 'chip-on' : 'border-slate-200'" @click="age = a">{{ a[0] }} – {{ a[1] }} ans</button>
        </div>
        <p class="text-sm font-bold">Qui</p>
        <div class="flex flex-wrap gap-1.5">
          <button v-for="[g, label] in [['all', 'Tout le monde'], ['women', 'Femmes'], ['men', 'Hommes']]" :key="g" type="button" class="rounded-full border-2 px-3 py-1.5 text-sm font-bold" :class="gender === g ? 'chip-on' : 'border-slate-200'" @click="gender = g">{{ label }}</button>
        </div>
        <button type="button" class="flex min-h-11 w-full items-center justify-between rounded-xl border border-field px-3 text-sm font-bold" :aria-expanded="more" @click="more = !more">Plus de choix<span aria-hidden="true">{{ more ? '−' : '+' }}</span></button>
        <div v-if="more" class="space-y-3">
          <label v-if="setup.pixel_id" class="flex items-start gap-3 rounded-xl border border-slate-200 p-3">
            <input v-model="exclude" type="checkbox" class="mt-0.5 h-5 w-5 shrink-0 accent-emerald-700">
            <span class="text-sm"><b class="block">Ne pas montrer à mes acheteurs récents</b>Ceux qui ont acheté sur votre boutique en ligne depuis 30 jours.</span>
          </label>
          <BoostInterests v-model="interests" />
        </div>
        <p v-if="audience" class="rounded-xl bg-slate-50 p-2.5 text-sm">👥 Public estimé par Meta : <b>{{ people(audience.lower) }} à {{ people(audience.upper) }}</b> personnes</p>
      </section>

      <!-- 5. Aperçu et lancement -->
      <section v-if="step === 4" class="space-y-3">
        <div class="overflow-hidden rounded-xl border border-slate-200">
          <div class="flex items-center gap-2 p-2.5"><span class="grid h-8 w-8 place-items-center rounded-full bg-slate-900 text-xs font-black text-white">{{ (setup.pages.find((p) => p.id === page)?.name ?? '?').slice(0, 2).toUpperCase() }}</span><span><b class="block text-sm">{{ setup.pages.find((p) => p.id === page)?.name }}</b><span class="text-xs text-slate-500">Sponsorisé</span></span></div>
          <p class="whitespace-pre-line px-2.5 pb-2.5 text-sm">{{ kind === 'post' ? post?.message : message }}</p>
          <img v-if="kind === 'product' && preview" :src="preview" alt="" class="aspect-square w-full object-cover">
          <img v-else-if="kind === 'post' && post" :src="post.picture" alt="" class="max-h-80 w-full object-cover">
          <video v-else-if="kind === 'video' && video?.url" :src="video.url" class="max-h-80 w-full bg-slate-900 object-contain" controls muted playsinline preload="metadata" />
          <img v-else-if="kind === 'video' && video?.cover" :src="video.cover" alt="" class="max-h-80 w-full bg-slate-900 object-contain">
          <div v-else-if="kind === 'products'" class="flex gap-2 overflow-x-auto px-2.5 pb-2.5">
            <div v-for="p in chosen" :key="p.id" class="w-[60%] shrink-0 overflow-hidden rounded-lg border border-slate-200">
              <img v-if="p.image" :src="p.image" alt="" class="aspect-square w-full object-cover"><span v-else class="grid aspect-square place-items-center bg-slate-100">📷</span>
              <p class="truncate p-1.5 text-xs font-bold">{{ p.title }}</p>
            </div>
          </div>
          <p v-else-if="kind === 'catalog'" class="explain-detail bg-slate-50 p-3">Chacun voit des produits différents de votre catalogue.</p>
        </div>
        <p v-if="kind === 'post'" class="rounded-xl bg-slate-50 p-3 text-sm"><b class="block">Vos « j'aime » et commentaires restent.</b>Si Meta ne le permet pas, la pub reprend la même photo et le même texte.</p>
        <p v-if="kind === 'video' && !video?.ready" class="rounded-xl bg-amber-50 p-3 text-sm font-bold text-amber-900" aria-live="polite">{{ video?.error ? 'La vidéo n\'est pas partie : revenez à « Produit ».' : video?.id ? 'Meta prépare votre vidéo…' : `Envoi de la vidéo : ${video?.percent ?? 0} %` }}</p>
        <template v-if="kind !== 'post'">
        <div class="flex items-center justify-between gap-2">
          <label class="text-sm font-bold" for="boost-text">Texte de la pub</label>
          <button type="button" class="rounded-lg bg-slate-100 px-2.5 py-1.5 text-xs font-extrabold text-slate-900" :disabled="writing" @click="writeWithAi">{{ writing ? 'L\'IA écrit…' : '✨ Écrire avec l\'IA' }}</button>
        </div>
        <div v-if="versions.length" class="flex gap-1.5">
          <button v-for="(v, k) in versions" :key="k" type="button" class="flex-1 rounded-lg border-2 py-1.5 text-xs font-bold" :class="message === v ? 'chip-on' : 'border-slate-200'" @click="message = v; edited = true">Version {{ k + 1 }}</button>
        </div>
        <textarea id="boost-text" v-model="message" rows="3" maxlength="600" class="input" @input="edited = true" />
        <p v-if="versions.length" class="explain-detail">3 versions pour 1 action IA. Touchez une version, puis corrigez si besoin.</p>
        </template>

        <div v-if="setup.ad_accounts.filter((a) => a.usable).length > 1 || setup.pages.length > 1" class="grid gap-2 sm:grid-cols-2">
          <label class="text-sm font-bold">Compte publicitaire
            <select v-model="adAccount" class="input mt-1"><option v-for="a in setup.ad_accounts.filter((x) => x.usable)" :key="a.id" :value="a.id">{{ a.name }} ({{ a.currency }})</option></select>
          </label>
          <label v-if="kind !== 'post'" class="text-sm font-bold">Page Facebook
            <select v-model="page" class="input mt-1"><option v-for="p in setup.pages" :key="p.id" :value="p.id">{{ p.name }}</option></select>
          </label>
        </div>

        <dl class="space-y-1.5 rounded-xl bg-slate-50 p-3 text-sm">
          <div class="flex justify-between gap-3"><dt class="text-slate-500">But</dt><dd class="text-right font-bold">{{ whatsapp ? 'Messages WhatsApp' : back ? 'Faire revenir' : 'Ventes sur la boutique' }}</dd></div>
          <div class="flex justify-between gap-3"><dt class="text-slate-500">Boost</dt><dd class="text-right font-bold">{{ kind === 'product' ? chosen[0]?.title : ready ? `${kind === 'post' ? 'Publication' : 'Vidéo'} · ${chosen[0]?.title ?? 'toute la boutique'}` : kind === 'products' ? `${many.length} produits (carrousel)` : `${collectionName} (${catalogCount} produits)` }}</dd></div>
          <div class="flex justify-between gap-3"><dt class="text-slate-500">Budget</dt><dd class="text-right font-bold">{{ money(budget) }} / jour · {{ days }} jours</dd></div>
          <div class="flex justify-between gap-3"><dt class="text-slate-500">Départ</dt><dd class="text-right font-bold">{{ startLabel }}</dd></div>
          <div class="flex justify-between gap-3"><dt class="text-slate-500">Public</dt><dd class="text-right font-bold">{{ publicLabel }}</dd></div>
          <div class="flex justify-between gap-3 border-t border-slate-200 pt-1.5"><dt class="text-slate-500">Payé à Meta (votre carte)</dt><dd class="font-display text-base font-extrabold">{{ money(total) }} max</dd></div>
          <div class="flex justify-between gap-3"><dt class="text-slate-500">Mon solde</dt><dd class="text-right font-bold">{{ setup.fee.counted ? `${setup.fee.weight} commande${setup.fee.weight > 1 ? 's' : ''} retirée${setup.fee.weight > 1 ? 's' : ''} par commande venue du boost` : 'rien de retiré' }}</dd></div>
        </dl>
      </section>

      <div class="flex gap-2">
        <button v-if="step > 0" type="button" class="btn-secondary px-4" @click="step--">◀</button>
        <button v-if="step < 4" type="button" class="flex-1 rounded-xl bg-emerald-700 py-3 text-base font-black text-white disabled:opacity-50" :disabled="!canNext" @click="step++">Continuer ▶</button>
        <button v-else type="button" class="flex-1 rounded-xl bg-emerald-700 py-3 text-base font-black text-white disabled:opacity-50" :disabled="busy || !!blocker || !startOk || !contentReady" @click="launch">{{ busy ? 'Envoi à Meta…' : '🚀 Lancer le boost' }}</button>
      </div>
    </template>
  </div>
</template>
