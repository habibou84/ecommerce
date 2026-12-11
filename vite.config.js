import { defineConfig } from 'vite';
import laravel from 'laravel-vite-plugin';
import vue from '@vitejs/plugin-vue';
import tailwindcss from '@tailwindcss/vite';

// Socle commun (Vue, routeur, requêtes, session) hors du fichier principal. Le fichier principal contient la liste des
// pages : son nom change à chaque mise en ligne. Si les pages en dépendaient, elles changeraient toutes de nom avec
// lui et les téléphones retéléchargeraient toute l'interface après chaque mise en ligne.
const VENDOR = /node_modules\/(vue|@vue|vue-router|pinia|axios)\//;
const BASE = /(plugin-vue:export-helper|vite\/preload-helper|resources\/js\/(stores\/|lib\/(boot|http|credits|boutique|courierOffline|install|push|keyboard|noAutofill|tabStrip|platform)\.js))/;

function sharedChunks(id) {
    if (VENDOR.test(id)) return 'vendor';
    if (BASE.test(id)) return 'base';
}

// Garde-fou : un fichier qui importe le fichier principal ou le routeur change de nom à chaque mise en ligne et sort
// du cache des téléphones
function stableChunks() {
    return {
        name: 'stable-chunks',
        generateBundle(_, bundle) {
            const chunks = Object.values(bundle).filter((c) => c.type === 'chunk');
            // Fichiers dont le nom change à chaque mise en ligne : le fichier principal et le routeur (liste des pages)
            const volatile = chunks.filter((c) => Object.keys(c.modules).some((m) => /resources\/js\/(app|router\/index)\.js$/.test(m)));
            const names = volatile.map((c) => c.fileName);
            const bound = chunks.filter((c) => !volatile.includes(c) && [...c.imports, ...c.dynamicImports].some((f) => names.includes(f))).map((c) => c.name);
            if (bound.length) {
                this.warn(`${bound.length} fichier(s) dépendent du fichier principal ou du routeur (${bound.slice(0, 8).join(', ')}) : déplacer le code partagé ailleurs (voir sharedChunks dans vite.config.js).`);
            }
        },
    };
}

export default defineConfig({
    plugins: [
        laravel({
            input: ['resources/css/app.css', 'resources/js/app.js', 'resources/css/storefront.css', 'resources/js/storefront.js'],
            refresh: true,
        }),
        vue(),
        tailwindcss(),
        stableChunks(),
    ],
    build: {
        rollupOptions: {
            output: {
                manualChunks: sharedChunks,
                // Worker de MapLibre (.mjs) publié en .js : servi comme JavaScript quel que soit le serveur web
                assetFileNames: (asset) => (asset.names?.[0] ?? asset.name ?? '').endsWith('.mjs') ? 'assets/[name]-[hash].js' : 'assets/[name]-[hash][extname]',
            },
        },
    },
    server: {
        watch: {
            ignored: ['**/storage/framework/views/**'],
        },
    },
});
