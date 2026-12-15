<script setup>
// Ultima tappa: si caricano tutti i materiali (le foto troppo grandi si riducono qui, prima di partire), poi l'AI scrive le
// pagine e le foto si mettono nei posti vuoti.
import { router, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';

const page = usePage();
const demoOff = computed(() => !!page.props.demo_uploads_off);
const props = defineProps({ siteId: String, assets: Array, slots: Array, remaining: Number, writing: Boolean, logo: String, aiReady: Boolean, aiFeature: Boolean, writeError: String });
const emit = defineEmits(['changed']);

const MAX_SIDE = 2000;
const MAX_BYTES = 7 * 1024 * 1024;
const queue = ref([]);
const error = ref('');
const busy = ref(false);
const base = `/gestionale/sito/${props.siteId}`;
const photos = computed(() => (props.assets ?? []).filter((a) => a.id !== props.logo).length);
const emptySlots = computed(() => (props.slots ?? []).filter((s) => !s.asset).length);
const kb = (n) => (n >= 1048576 ? `${(n / 1048576).toFixed(1)} MB` : `${Math.max(1, Math.round(n / 1024))} KB`);

// Riduce una foto grande (lato massimo 2000 px, WebP): se non ci riesce o non conviene, resta l'originale.
const shrink = async (file) => {
    if (!/^image\/(jpeg|png|webp)$/.test(file.type)) return file;
    try {
        const bmp = await createImageBitmap(file);
        const scale = Math.min(1, MAX_SIDE / Math.max(bmp.width, bmp.height));
        if (scale === 1 && file.size <= MAX_BYTES) { bmp.close(); return file; }
        const canvas = document.createElement('canvas');
        canvas.width = Math.max(1, Math.round(bmp.width * scale));
        canvas.height = Math.max(1, Math.round(bmp.height * scale));
        canvas.getContext('2d').drawImage(bmp, 0, 0, canvas.width, canvas.height);
        bmp.close();
        const blob = await new Promise((resolve) => canvas.toBlob(resolve, 'image/webp', 0.85));
        return blob && blob.size < file.size ? new File([blob], file.name.replace(/\.\w+$/, '') + '.webp', { type: 'image/webp' }) : file;
    } catch {
        return file;
    }
};

const pick = async (event) => {
    error.value = '';
    for (const file of Array.from(event.target.files ?? [])) {
        const small = await shrink(file);
        queue.value.push({ file: small, name: file.name, before: file.size, after: small.size, alt: '', state: small.size > 8 * 1024 * 1024 ? 'troppo grande' : 'pronta' });
    }
    event.target.value = '';
};
const sendOne = (item) => new Promise((resolve) => {
    router.post(`${base}/immagini`, { image: item.file, alt: item.alt }, {
        forceFormData: true,
        preserveScroll: true,
        onSuccess: () => { item.state = 'caricata'; },
        onError: (e) => { item.state = e.image ?? 'non caricata'; },
        onFinish: resolve,
    });
});
const upload = async () => {
    busy.value = true;
    for (const item of queue.value.filter((i) => i.state === 'pronta')) await sendOne(item);
    queue.value = queue.value.filter((i) => i.state !== 'caricata');
    busy.value = false;
    emit('changed');
};
const write = () => {
    error.value = '';
    router.post(`${base}/rigenera`, {}, { preserveScroll: true, onError: (e) => { error.value = e.regenerate ?? 'Non è stato possibile avviare la scrittura.'; } });
};
const fill = () => router.post(`${base}/immagini/abbina`, {}, { preserveScroll: true, onSuccess: () => emit('changed'), onError: (e) => { error.value = e.image ?? 'Non è stato possibile abbinare le foto.'; } });
</script>

<template>
    <section class="card mb-4 space-y-3 p-4" aria-labelledby="materiali-titolo">
        <h2 id="materiali-titolo" class="font-semibold">Ultima tappa: i tuoi materiali e le pagine vere</h2>
        <p class="text-sm text-muted">Carica tutte le foto che ti interessano (le più grandi le riduciamo noi, prima di inviarle). Quando hai finito, l’AI scrive i testi delle pagine e le foto vanno nei posti vuoti. Hai già {{ photos }} {{ photos === 1 ? 'immagine' : 'immagini' }} (il logo non si conta) e {{ emptySlots }} {{ emptySlots === 1 ? 'posto vuoto' : 'posti vuoti' }}.</p>
        <div class="space-y-1">
            <label for="materiali-file" class="block text-sm font-semibold">Scegli le foto (anche più di una)</label>
            <input id="materiali-file" class="field" type="file" multiple accept="image/jpeg,image/png,image/gif,image/webp" :disabled="demoOff" @change="pick" />
            <p v-if="demoOff" class="text-sm font-semibold text-warn-ink">Nella demo il caricamento dei file è spento: le foto si provano nel gestionale vero. Qui i testi delle pagine sono d’esempio.</p>
        </div>
        <ul v-if="queue.length" class="space-y-2">
            <li v-for="(item, i) in queue" :key="i" class="flex flex-wrap items-center gap-2 text-sm">
                <span class="w-48 truncate" :title="item.name">{{ item.name }}</span>
                <span class="text-muted">{{ item.before === item.after ? kb(item.before) : `${kb(item.before)} → ${kb(item.after)}` }}</span>
                <label :for="`mat-alt-${i}`" class="sr-only">Descrizione di {{ item.name }} (per chi non la vede)</label>
                <input :id="`mat-alt-${i}`" v-model="item.alt" class="field max-w-md flex-1" type="text" maxlength="200" placeholder="Descrivi la foto (per chi non la vede)" />
                <span :class="item.state === 'pronta' || item.state === 'caricata' ? 'text-muted' : 'font-semibold text-danger'">{{ item.state }}</span>
            </li>
        </ul>
        <div class="flex flex-wrap gap-2">
            <button type="button" class="btn btn-secondary" :disabled="busy || !queue.some((i) => i.state === 'pronta')" @click="upload">{{ busy ? 'Carico…' : 'Carica queste foto' }}</button>
            <button type="button" class="btn btn-primary" :disabled="writing || busy || !aiReady" @click="write">{{ writing ? 'Sto scrivendo…' : 'Scrivi le pagine con l’AI' }}</button>
            <button type="button" class="btn btn-secondary" :disabled="busy || !emptySlots || !photos" @click="fill">Metti le foto nei posti vuoti</button>
        </div>
        <p v-if="!aiReady" class="text-sm font-semibold text-warn-ink">{{ aiFeature ? 'Per far scrivere le pagine all’AI serve la tua chiave AI: aggiungila in Gestione → AI con la tua chiave.' : 'La scrittura delle pagine con l’AI non è ancora disponibile.' }} Non si consuma nessuna rigenerazione e i testi restano quelli dello schema, che puoi scrivere tu.</p>
        <p class="text-xs text-muted">Scrivere le pagine conta come una rigenerazione (te ne restano {{ remaining }}). I testi che hai scritto tu non si toccano.</p>
        <p v-if="error || (writeError && !writing)" class="text-sm font-semibold text-danger" role="alert">{{ error || writeError }}</p>
    </section>
</template>
