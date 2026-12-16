<script setup>
import { Head, Link, router } from '@inertiajs/vue3';
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import AppLayout from '../../layouts/AppLayout.vue';
import SitoModuli from '../../components/SitoModuli.vue';
import SitoServizi from '../../components/SitoServizi.vue';
import SitoColori from '../../components/SitoColori.vue';
import SitoMateriali from '../../components/SitoMateriali.vue';
import SitoBlocchi from '../../components/SitoBlocchi.vue';
import SitoBloccoStrumenti from '../../components/SitoBloccoStrumenti.vue';
import SitoPercorso from '../../components/SitoPercorso.vue';
import SitoTrasparenza from '../../components/SitoTrasparenza.vue';

const props = defineProps({ site: Object, pages: Array, questions: Array, brief: Object, remaining: Number, ownKey: Boolean, versions: Array, assets: Array, slots: Array, imageAi: Boolean, ownDomain: String, visits: Object, services: Object, modules: Object, transparency: Array, whatsapp: Object, theme: Object, wizard: Object, addable: Array, aiFeature: Boolean });

const current = ref(props.pages?.[0]?.page ?? 'home');
const previewKey = ref(0);
const error = ref('');
const shown = computed(() => props.pages.find((p) => p.page === current.value) ?? props.pages[0]);
const previewUrl = computed(() => `/gestionale/sito/${props.site.id}/anteprima?pagina=${encodeURIComponent(current.value)}&v=${previewKey.value}`);

const saveText = (page, section, field, value) => {
    if (value === field.value) return;
    error.value = '';
    router.put(`/gestionale/sito/${props.site.id}/testo`, { page, section, path: field.path, value }, {
        preserveScroll: true,
        onSuccess: () => { previewKey.value += 1; },
        onError: (e) => { error.value = e.value ?? 'Non è stato possibile salvare.'; },
    });
};
const frameHtml = ref('');
const loadPreview = async () => {
    const res = await fetch(previewUrl.value, { headers: { Accept: 'text/html' }, credentials: 'same-origin' });
    frameHtml.value = res.ok ? await res.text() : '<p>Anteprima non disponibile.</p>';
};
watch(previewUrl, loadPreview, { immediate: true });
const answers = ref({ ...(props.brief ?? {}) });
const instruction = ref('');
const sending = ref(false);
const genError = ref(props.site.regen?.status === 'failed' ? props.site.regen.message : '');
const running = computed(() => sending.value || props.site.regen?.status === 'running');
const busy = running;
let poll = null;
const stopPoll = () => { if (poll) { clearInterval(poll); poll = null; } };
// La riscrittura gira in coda: finché è in corso si rilegge lo stato ogni pochi secondi.
watch(() => props.site.regen?.status, (now, before) => {
    if (now === 'running') {
        if (!poll) poll = setInterval(() => router.reload({ only: ['site', 'pages', 'remaining', 'slots', 'versions'], preserveScroll: true }), 4000);
        return;
    }
    stopPoll();
    if (before === 'running') {
        if (now === 'failed') genError.value = props.site.regen.message ?? 'Non è stato possibile riscrivere il sito.';
        else { previewKey.value += 1; instruction.value = ''; }
    }
}, { immediate: true });
onBeforeUnmount(stopPoll);
const saveBrief = () => router.put(`/gestionale/sito/${props.site.id}/questionario`, { brief: answers.value }, { preserveScroll: true });
const regenerate = () => {
    genError.value = '';
    sending.value = true;
    router.put(`/gestionale/sito/${props.site.id}/questionario`, { brief: answers.value }, {
        preserveScroll: true,
        onSuccess: () => router.post(`/gestionale/sito/${props.site.id}/rigenera`, { instruction: instruction.value }, {
            preserveScroll: true,
            onError: (e) => { genError.value = e.regenerate ?? 'Non è stato possibile riscrivere il sito.'; },
            onFinish: () => { sending.value = false; },
        }),
        onError: () => { sending.value = false; },
    });
};
const sectionHint = ref({});
// Riscrive con l'AI la sola sezione (costa una rigenerazione, come il sito intero).
const regenerateSection = (page, id) => {
    genError.value = '';
    sending.value = true;
    router.post(`/gestionale/sito/${props.site.id}/rigenera`, { instruction: sectionHint.value[id] ?? '', page, section: id }, {
        preserveScroll: true,
        onError: (e) => { genError.value = e.regenerate ?? 'Non è stato possibile riscrivere la sezione.'; },
        onFinish: () => { sending.value = false; },
    });
};
const note = ref('');
const pubError = ref('');
const put = (url, data = {}) => {
    pubError.value = '';
    router.put(url, data, { preserveScroll: true, onError: (e) => { pubError.value = e.publish ?? e.domain ?? 'Operazione non riuscita.'; } });
};
const publish = () => put(`/gestionale/sito/${props.site.id}/pubblica`, { note: note.value });
const unpublish = () => put(`/gestionale/sito/${props.site.id}/ritira`);
const useDomain = (use) => put(`/gestionale/sito/${props.site.id}/dominio`, { use });
const setWhatsapp = (on) => router.put(`/gestionale/sito/${props.site.id}/whatsapp`, { on }, { preserveScroll: true, onSuccess: () => { previewKey.value += 1; } });
const setStats = (on) => put(`/gestionale/sito/${props.site.id}/statistiche`, { on });
const setStatsConsent = (consent) => put(`/gestionale/sito/${props.site.id}/statistiche`, { on: true, consent });
const restore = (id) => put(`/gestionale/sito/${props.site.id}/versioni/${id}/ripristina`);
const imageAlt = ref('');
const imageError = ref('');
const uploadImage = (event) => {
    const file = event.target.files?.[0];
    if (!file) return;
    imageError.value = '';
    router.post(`/gestionale/sito/${props.site.id}/immagini`, { image: file, alt: imageAlt.value }, {
        forceFormData: true,
        preserveScroll: true,
        onSuccess: () => { imageAlt.value = ''; },
        onError: (e) => { imageError.value = e.image ?? 'Non è stato possibile caricare l’immagine.'; },
        onFinish: () => { event.target.value = ''; },
    });
};
const slotError = ref('');
const pageSlots = computed(() => (props.slots ?? []).filter((s) => s.page === current.value));
const chooseImage = (slot, asset) => {
    slotError.value = '';
    router.put(`/gestionale/sito/${props.site.id}/immagine`, { page: slot.page, section: slot.section, path: slot.path, asset: asset || null }, {
        preserveScroll: true,
        onSuccess: () => { previewKey.value += 1; },
        onError: (e) => { slotError.value = e.image_slot ?? 'Non è stato possibile cambiare l’immagine.'; },
    });
};
const imagePrompt = ref('');
const generating = ref(false);
const generateImage = () => {
    imageError.value = '';
    generating.value = true;
    router.post(`/gestionale/sito/${props.site.id}/immagini/genera`, { prompt: imagePrompt.value, alt: imageAlt.value }, {
        preserveScroll: true,
        onSuccess: () => { imagePrompt.value = ''; imageAlt.value = ''; },
        onError: (e) => { imageError.value = e.image ?? 'Non è stato possibile creare l’immagine.'; },
        onFinish: () => { generating.value = false; },
    });
};
const removeImage = (id) => {
    imageError.value = '';
    router.delete(`/gestionale/sito/${props.site.id}/immagini/${id}`, { preserveScroll: true, onError: (e) => { imageError.value = e.image ?? 'Non è stato possibile togliere l’immagine.'; } });
};
const setLock = (page, section, locked) => router.put(`/gestionale/sito/${props.site.id}/blocco`, { page, section, locked }, {
    preserveScroll: true,
});
</script>

<template>
    <Head :title="site.label" />
    <AppLayout>
        <div class="mb-4 flex flex-wrap items-end justify-between gap-3">
            <div>
                <h1 class="text-2xl font-bold">{{ site.label }}</h1>
                <p class="text-sm text-muted">{{ site.subdomain }}.associazionesemplice.it</p>
            </div>
            <Link href="/gestionale/sito" class="btn btn-secondary">Tutti i siti</Link>
        </div>

        <nav class="mb-4 flex flex-wrap gap-2" aria-label="Pagine del sito">
            <button v-for="p in pages" :key="p.page" type="button" class="btn" :class="p.page === current ? 'btn-primary' : 'btn-secondary'" @click="current = p.page">{{ p.title }}</button>
        </nav>

        <section class="card mb-4 space-y-3 p-4">
            <h2 class="font-semibold">Pubblicazione</h2>
            <p class="text-sm text-muted">
                Stato: <strong>{{ { draft: 'solo bozza', published: 'in linea', offline: 'ritirato' }[site.status] }}</strong>.
                Pubblicando salvi una copia numerata della bozza: eventi e corsi si aggiornano da soli.
            </p>
            <div class="flex flex-wrap items-end gap-2">
                <input v-model="note" class="field max-w-sm" type="text" maxlength="255" placeholder="Nota sulla versione (facoltativa)" aria-label="Nota sulla versione" />
                <button type="button" class="btn btn-primary" :disabled="$page.props.demo_uploads_off" @click="publish">Pubblica</button>
                <span v-if="$page.props.demo_uploads_off" class="text-sm font-semibold text-warn-ink">Nella demo non si pubblica.</span>
                <button v-if="site.status === 'published'" type="button" class="btn btn-secondary" @click="unpublish">Ritira dal pubblico</button>
            </div>
            <div v-if="ownDomain || site.customDomain" class="space-y-1 text-sm">
                <p v-if="site.customDomain">Il sito risponde anche su <strong>{{ site.customDomain }}</strong>.
                    <button type="button" class="btn btn-secondary ml-2" @click="useDomain(false)">Togli questo indirizzo</button></p>
                <p v-else>Hai già collegato e verificato <strong>{{ ownDomain }}</strong> per l'area soci: il sito può rispondere anche lì.
                    <button type="button" class="btn btn-secondary ml-2" @click="useDomain(true)">Usa questo indirizzo</button></p>
            </div>
            <div class="space-y-1 text-sm">
                <label class="flex items-center gap-2">
                    <input type="checkbox" :checked="site.stats" @change="setStats($event.target.checked)" />
                    Statistiche senza cookie: contano solo quante volte è aperta ogni pagina (niente indirizzi IP, niente dati dei visitatori).
                </label>
                <label v-if="site.stats" class="flex items-center gap-2">
                    <input type="checkbox" :checked="site.statsConsent" @change="setStatsConsent($event.target.checked)" />
                    Chiedi il consenso anche per queste statistiche: compare il banner e contiamo solo chi accetta.
                </label>
                <template v-if="site.stats">
                    <p>Ultimi {{ visits.days }} giorni: <strong>{{ visits.total }}</strong> visite.</p>
                    <ul v-if="visits.pages.length" class="list-disc pl-5">
                        <li v-for="p in visits.pages" :key="p.path">{{ p.path }} — {{ p.hits }}</li>
                    </ul>
                </template>
            </div>
            <p v-if="pubError" class="text-sm font-semibold text-danger" role="alert">{{ pubError }}</p>
            <ul v-if="versions.length" class="divide-y divide-line text-sm">
                <li v-for="v in versions" :key="v.id" class="flex items-center justify-between gap-3 py-2">
                    <span>Versione {{ v.number }}<span v-if="v.live" class="ml-2 font-semibold">(in linea)</span><span v-if="v.note" class="text-muted"> — {{ v.note }}</span></span>
                    <button type="button" class="btn btn-secondary" @click="restore(v.id)">Riporta in bozza</button>
                </li>
            </ul>
        </section>

        <SitoServizi :site-id="site.id" :services="services" />
        <SitoPercorso v-if="wizard" :site-id="site.id" :wizard="wizard" :remaining="remaining" @changed="previewKey += 1" />
        <SitoMateriali v-if="wizard && wizard.step >= 3" :site-id="site.id" :logo="theme.logo ?? undefined" :ai-ready="ownKey || !!$page.props.demo_uploads_off" :ai-feature="aiFeature" :write-error="genError || undefined" :assets="assets" :slots="slots" :remaining="remaining" :writing="running" @changed="previewKey += 1" />
        <SitoColori :site-id="site.id" :theme="theme" @changed="previewKey += 1" />
        <SitoModuli :site-id="site.id" :modules="modules" />
        <label class="card mb-4 flex items-start gap-2 p-4 text-sm">
            <input type="checkbox" :checked="whatsapp.on" :disabled="!whatsapp.number" @change="setWhatsapp($event.target.checked)" />
            <span>Pulsante WhatsApp fisso su tutte le pagine{{ whatsapp.number ? `, verso il telefono della segreteria (+${whatsapp.number})` : ': manca un telefono valido nei dati dell’ente' }}.</span>
        </label>
        <SitoTrasparenza v-if="transparency" :site-id="site.id" :years="transparency" :present="pages.some((p) => p.sections.some((s) => s.type === 'transparency'))" @changed="previewKey += 1" />

        <details class="card mb-4 p-4">
            <summary class="cursor-pointer font-semibold">Immagini del sito ({{ assets.length }})</summary>
            <p class="mt-2 text-sm text-muted">JPEG, PNG, GIF o WebP fino a 8 MB. Vengono rimpicciolite, convertite in WebP e ripulite dai dati nascosti (come la posizione).</p>
            <div class="mt-3 grid gap-3 md:grid-cols-2">
                <div class="space-y-1">
                    <label for="img-alt" class="block text-sm font-semibold">Descrizione dell’immagine (per chi non la vede)</label>
                    <input id="img-alt" v-model="imageAlt" class="field" type="text" maxlength="200" />
                </div>
                <div class="space-y-1">
                    <label for="img-file" class="block text-sm font-semibold">Aggiungi un’immagine</label>
                    <input id="img-file" class="field" type="file" accept="image/jpeg,image/png,image/gif,image/webp" @change="uploadImage" />
                </div>
            </div>
            <div v-if="imageAi" class="mt-3 space-y-1">
                <label for="img-prompt" class="block text-sm font-semibold">Oppure falla creare all’AI (per esempio un logo semplice)</label>
                <div class="flex flex-wrap gap-2">
                    <input id="img-prompt" v-model="imagePrompt" class="field max-w-xl flex-1" type="text" maxlength="1000" placeholder="Un logo con una quercia stilizzata, colori caldi" />
                    <button type="button" class="btn btn-secondary" :disabled="generating || !imagePrompt.trim()" @click="generateImage">{{ generating ? 'Sto creando…' : 'Crea con l’AI' }}</button>
                </div>
                <p class="text-xs text-muted">Usa la tua chiave (OpenAI o Gemini); al massimo 30 immagini al mese.</p>
            </div>
            <p v-if="imageError" class="mt-3 text-sm font-semibold text-danger" role="alert">{{ imageError }}</p>
            <ul v-if="assets.length" class="mt-3 grid grid-cols-2 gap-3 md:grid-cols-4">
                <li v-for="a in assets" :key="a.id" class="space-y-1 text-sm">
                    <img :src="a.url" :alt="a.alt ?? ''" class="h-24 w-full rounded border border-line object-cover" />
                    <p class="truncate text-muted">{{ a.alt ?? 'Senza descrizione' }}</p>
                    <button type="button" class="btn btn-secondary" @click="removeImage(a.id)">Togli</button>
                </li>
            </ul>
        </details>

        <details class="card mb-4 p-4">
            <summary class="cursor-pointer font-semibold">Fai scrivere il sito all’AI</summary>
            <p class="mt-2 text-sm text-muted">Rispondi alle domande che vuoi: più dici di voi, meglio scrive. Le sezioni che hai bloccato non vengono toccate. Rigenerazioni rimaste questo mese: <strong>{{ ownKey ? 'illimitate con la tua chiave' : remaining }}</strong>.</p>
            <div class="mt-3 grid gap-3 md:grid-cols-2">
                <div v-for="q in questions" :key="q.key" class="space-y-1" :class="q.long ? 'md:col-span-2' : ''">
                    <label :for="`q-${q.key}`" class="block text-sm font-semibold">{{ q.label }}</label>
                    <textarea v-if="q.long" :id="`q-${q.key}`" v-model="answers[q.key]" class="field" rows="3" :maxlength="q.max" @change="saveBrief"></textarea>
                    <input v-else :id="`q-${q.key}`" v-model="answers[q.key]" class="field" type="text" :maxlength="q.max" @change="saveBrief" />
                </div>
                <div class="space-y-1 md:col-span-2">
                    <label for="q-istruzione" class="block text-sm font-semibold">Una richiesta in più (facoltativa)</label>
                    <input id="q-istruzione" v-model="instruction" class="field" type="text" maxlength="1000" placeholder="Per esempio: un tono più giovane, più spazio ai corsi" />
                </div>
            </div>
            <p v-if="genError" class="mt-3 text-sm font-semibold text-danger" role="alert">{{ genError }}</p>
            <button type="button" class="btn btn-primary mt-3" :disabled="busy" @click="regenerate">{{ busy ? 'Sto scrivendo… (ci vuole qualche minuto, puoi continuare a lavorare)' : 'Scrivi o riscrivi il sito' }}</button>
        </details>

        <p v-if="error" class="mb-3 text-sm font-semibold text-danger" role="alert">{{ error }}</p>

        <div class="grid gap-6 xl:grid-cols-2">
            <div class="space-y-4">
                <p class="text-sm text-muted">Modifica i testi: l’anteprima si aggiorna. Un testo che hai scritto tu resta com’è anche quando il sito viene rigenerato.</p>
                <section v-if="pageSlots.length" class="card space-y-3 p-4">
                    <h2 class="font-semibold">Immagini di questa pagina</h2>
                    <p v-if="slotError" class="text-sm font-semibold text-danger" role="alert">{{ slotError }}</p>
                    <div v-for="slot in pageSlots" :key="slot.section + slot.path" class="space-y-1">
                        <label :for="`slot-${slot.section}-${slot.path}`" class="block text-sm font-semibold">{{ slot.label }}</label>
                        <select :id="`slot-${slot.section}-${slot.path}`" class="field" :value="slot.asset ?? ''" @change="chooseImage(slot, $event.target.value)">
                            <option value="">Nessuna immagine</option>
                            <option v-for="a in assets" :key="a.id" :value="a.id">{{ a.alt || 'Senza descrizione' }} ({{ a.width }}×{{ a.height }})</option>
                        </select>
                    </div>
                    <p v-if="!assets.length" class="text-sm text-muted">Carica prima un’immagine nella sezione «Immagini del sito».</p>
                </section>
                <SitoBlocchi v-if="shown" :key="shown.page + shown.title" :site-id="site.id" :page="shown" :addable="addable" @changed="previewKey += 1" />
                <section v-for="(s, i) in shown?.sections ?? []" :key="s.id" class="card space-y-3 p-4">
                    <SitoBloccoStrumenti :site-id="site.id" :page="shown.page" :section="s" :first="i === 0" :last="i === shown.sections.length - 1" :only="shown.sections.length === 1" @changed="previewKey += 1" />
                    <div class="flex items-center justify-between gap-3">
                        <h2 class="font-semibold">{{ s.label }}</h2>
                        <label class="flex items-center gap-2 text-sm text-muted">
                            <input type="checkbox" :checked="s.locked" @change="setLock(shown.page, s.id, $event.target.checked)" />
                            Non riscrivere con l’AI
                        </label>
                    </div>
                    <details v-if="!s.locked" class="text-sm">
                        <summary class="cursor-pointer text-muted">Riscrivi solo questa sezione con l’AI</summary>
                        <div class="mt-2 flex flex-wrap gap-2">
                            <label :for="`ai-${s.id}`" class="sr-only">Cosa cambiare in questa sezione (facoltativo)</label>
                            <input :id="`ai-${s.id}`" v-model="sectionHint[s.id]" class="field max-w-xl flex-1" type="text" maxlength="800" placeholder="Cosa cambiare (facoltativo)" />
                            <button type="button" class="btn btn-secondary" :disabled="busy" @click="regenerateSection(shown.page, s.id)">{{ busy ? 'Sto scrivendo…' : 'Riscrivi' }}</button>
                        </div>
                        <p v-if="genError" class="mt-2 font-semibold text-danger" role="alert">{{ genError }}</p>
                    </details>
                    <div v-for="f in s.fields" :key="f.path" class="space-y-1">
                        <label :for="`${s.id}-${f.path}`" class="block text-sm font-semibold">{{ f.label }}</label>
                        <textarea v-if="f.long" :id="`${s.id}-${f.path}`" class="field" rows="4" :value="f.value" @change="saveText(shown.page, s.id, f, $event.target.value)"></textarea>
                        <input v-else :id="`${s.id}-${f.path}`" class="field" type="text" :value="f.value" @change="saveText(shown.page, s.id, f, $event.target.value)" />
                    </div>
                </section>
            </div>

            <div>
                <iframe :srcdoc="frameHtml" title="Anteprima del sito" class="h-[75vh] w-full rounded border border-line bg-white" sandbox=""></iframe>
            </div>
        </div>
    </AppLayout>
</template>
