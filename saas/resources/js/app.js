import { createApp, h } from 'vue';
import { createInertiaApp, router, usePage } from '@inertiajs/vue3';
import ConfermaPassword from './components/ConfermaPassword.vue';

// I font passano da Vite e finiscono nel manifest: app.blade.php precarica quello del testo con Vite::asset().
import.meta.glob('../fonts/*.woff2');

// Ogni pagina è un pacchetto a parte, scaricato quando serve: il primo caricamento porta solo ciò che si vede.
const pages = import.meta.glob('./pages/**/*.vue');

// Le voci del menu precaricano la pagina al passaggio del mouse. La copia vale solo fino al prossimo cambio di pagina
// (compresi invii di moduli e salvataggi): così non si mostra mai una pagina presa prima di una modifica.
router.on('navigate', () => router.flushAll());

createInertiaApp({
    title: (title) => (title ? `${title} · Associazione Semplice` : 'Associazione Semplice'),
    resolve: (name) => {
        const page = pages[`./pages/${name}.vue`];
        if (!page) {
            throw new Error(`Pagina inesistente: ${name}`);
        }
        return page();
    },
    setup({ el, App, props, plugin }) {
        const app = createApp({ render: () => h(App, props) }).use(plugin);
        // Testi personalizzati dell'associazione (resources/js/testi/trasforma.js): senza, il testo resta quello scritto nella pagina.
        const page = usePage();
        app.config.globalProperties.$testo = (testo) => page.props?.testi?.[testo] ?? testo;
        app.mount(el);
        // La finestra della password vale per ogni pagina, qualunque sia il suo layout.
        createApp(ConfermaPassword).mount(document.body.appendChild(document.createElement('div')));
    },
    progress: { color: '#EFCA5C' },
});
