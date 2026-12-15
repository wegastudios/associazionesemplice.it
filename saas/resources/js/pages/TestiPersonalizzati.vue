<script setup>
import { computed, reactive, ref } from 'vue';
import { Head, router, useForm } from '@inertiajs/vue3';
import AppLayout from '../layouts/AppLayout.vue';
import PageHeader from '../components/ui/PageHeader.vue';

const props = defineProps({ terms: Object, entityTypes: Array, memberTerms: Array, presets: Object, preview: Array, texts: Array, maxLength: Number, maxAdded: Number });

// Tipo di ente e termini.
const copy = (rows) => rows.map((r) => ({ ...r }));
const termsForm = useForm({ entity: props.terms.entity, member: props.terms.member, entities: copy(props.terms.entities), members: copy(props.terms.members) });
const entityOptions = computed(() => [...props.entityTypes, ...termsForm.entities.filter((e) => e.name.trim())]);
const memberOptions = computed(() => [...props.memberTerms, ...termsForm.members.filter((m) => m.one.trim())]);
const usePreset = ([entity, member]) => Object.assign(termsForm, { entity, member });
// Salvati i termini cambiano anche le versioni in uso: i campi non toccati riprendono quelle nuove.
const saveTerms = () => termsForm.put('/gestionale/testi/termini', { preserveScroll: true });
const termsError = computed(() => Object.values(termsForm.errors)[0]);

// Elenco dei testi: si tengono solo i campi toccati, il resto si legge dalla pagina.
const search = ref('');
const group = ref('');
const onlyCustom = ref(false);
const edits = reactive({});
const groups = computed(() => [...new Set(props.texts.map((t) => t.group))]);
const shown = computed(() => {
    const words = search.value.trim().toLowerCase();

    return props.texts.filter((t) => (!group.value || t.group === group.value) && (!onlyCustom.value || t.custom)
        && (!words || [t.text, t.now, t.custom].some((s) => s.toLowerCase().includes(words))));
});
const sections = computed(() => groups.value.map((name) => ({ name, rows: shown.value.filter((t) => t.group === name) })).filter((s) => s.rows.length));
const value = (t) => edits[t.key] ?? t.custom;
const changed = computed(() => props.texts.filter((t) => t.key in edits && edits[t.key].trim() !== t.custom));
const customCount = computed(() => props.texts.filter((t) => t.custom).length);
const saving = ref(false);
const textsError = ref('');
const send = (rows) => router.put('/gestionale/testi', { texts: rows }, {
    preserveScroll: true,
    onStart: () => { saving.value = true; textsError.value = ''; },
    onFinish: () => { saving.value = false; },
    onSuccess: () => rows.forEach((r) => delete edits[r.key]),
    onError: (e) => { textsError.value = Object.values(e)[0]; },
});
const save = () => changed.value.length && send(changed.value.map((t) => ({ key: t.key, text: edits[t.key] })));
const restore = (t) => (t.custom ? send([{ key: t.key, text: '' }]) : delete edits[t.key]);
const restoreAll = () => window.confirm('Togliere tutti i testi personalizzati? Tornano i testi di partenza, con il tipo di ente e i termini scelti.')
    && router.delete('/gestionale/testi', { preserveScroll: true, onSuccess: () => Object.keys(edits).forEach((k) => delete edits[k]) });

// File.
const fileForm = useForm({ file: null });
const importFile = () => fileForm.post('/gestionale/testi/importa', { preserveScroll: true, onSuccess: () => fileForm.reset() });
</script>

<template>
    <Head title="Testi personalizzati" />
    <AppLayout>
        <PageHeader title="Testi personalizzati" subtitle="Come si chiamano l’ente e chi partecipa, e le parole di area soci, email e tessera." />

        <p class="mb-4 rounded border border-line bg-info-soft p-3 text-sm text-info-ink" role="note">
            Le pagine del gestionale restano com’erano: cambiano solo i testi che vedono i soci. Informative, consensi, regolamento, ricevute, diciture fiscali e verbali non sono in elenco e non cambiano.
        </p>

        <form class="card space-y-4 p-4" @submit.prevent="saveTerms">
            <h2 class="text-lg font-bold">Tipo di ente e termini</h2>
            <p class="text-sm text-muted">Le frasi si adattano da sole, con gli articoli giusti: «l’associazione» diventa «il comitato», «ai soci» diventa «alle socie».</p>
            <div class="flex flex-wrap items-center gap-2 text-sm">
                <span class="font-semibold">Versioni pronte:</span>
                <button type="button" class="btn btn-secondary btn-sm" @click="usePreset(presets.femminile)">Femminile (associazione, socia)</button>
                <button type="button" class="btn btn-secondary btn-sm" @click="usePreset(presets.maschile)">Maschile (comitato, socio)</button>
            </div>
            <div class="flex flex-wrap gap-4">
                <label class="space-y-1 text-sm"><span class="font-semibold">Tipo di ente</span>
                    <select v-model="termsForm.entity" class="field">
                        <option v-for="(e, i) in entityOptions" :key="i" :value="e.name.trim().toLowerCase()">{{ e.name }} ({{ e.gender === 'f' ? 'femminile' : 'maschile' }})</option>
                    </select>
                </label>
                <label class="space-y-1 text-sm"><span class="font-semibold">Chi partecipa si chiama</span>
                    <select v-model="termsForm.member" class="field">
                        <option v-for="(m, i) in memberOptions" :key="i" :value="m.one.trim().toLowerCase()">{{ m.one }} / {{ m.many }} ({{ m.gender === 'f' ? 'femminile' : 'maschile' }})</option>
                    </select>
                </label>
            </div>

            <fieldset class="space-y-2 text-sm">
                <legend class="font-semibold">Altri tipi di ente</legend>
                <div v-for="(e, i) in termsForm.entities" :key="i" class="flex flex-wrap items-center gap-2">
                    <input v-model="e.name" type="text" maxlength="40" required class="field w-56 max-w-full" placeholder="es. fondazione" :aria-label="`Tipo di ente aggiunto ${i + 1}`" />
                    <select v-model="e.gender" class="field" :aria-label="`Genere del tipo di ente aggiunto ${i + 1}`"><option value="f">femminile</option><option value="m">maschile</option></select>
                    <button type="button" class="text-danger hover:underline" :aria-label="`Togli il tipo di ente aggiunto ${i + 1}`" @click="termsForm.entities.splice(i, 1)">Togli</button>
                </div>
                <button type="button" class="btn btn-secondary btn-sm" :disabled="termsForm.entities.length >= maxAdded" @click="termsForm.entities.push({ name: '', gender: 'f' })">Aggiungi un tipo di ente</button>
            </fieldset>
            <fieldset class="space-y-2 text-sm">
                <legend class="font-semibold">Altri termini per chi partecipa</legend>
                <div v-for="(m, i) in termsForm.members" :key="i" class="flex flex-wrap items-center gap-2">
                    <input v-model="m.one" type="text" maxlength="40" required class="field w-48 max-w-full" placeholder="es. tesserato" :aria-label="`Singolare del termine aggiunto ${i + 1}`" />
                    <input v-model="m.many" type="text" maxlength="40" required class="field w-48 max-w-full" placeholder="es. tesserati" :aria-label="`Plurale del termine aggiunto ${i + 1}`" />
                    <select v-model="m.gender" class="field" :aria-label="`Genere del termine aggiunto ${i + 1}`"><option value="f">femminile</option><option value="m">maschile</option></select>
                    <button type="button" class="text-danger hover:underline" :aria-label="`Togli il termine aggiunto ${i + 1}`" @click="termsForm.members.splice(i, 1)">Togli</button>
                </div>
                <button type="button" class="btn btn-secondary btn-sm" :disabled="termsForm.members.length >= maxAdded" @click="termsForm.members.push({ one: '', many: '', gender: 'm' })">Aggiungi un termine</button>
            </fieldset>

            <div class="rounded border border-line p-3 text-sm">
                <p class="font-semibold">Anteprima con le scelte salvate</p>
                <ul class="mt-1 space-y-1 text-muted"><li v-for="(p, i) in preview" :key="i">{{ p }}</li></ul>
            </div>
            <p v-if="termsError" class="text-sm text-danger" role="alert">{{ termsError }}</p>
            <button type="submit" class="btn btn-primary btn-sm" :disabled="termsForm.processing">Salva tipo di ente e termini</button>
        </form>

        <section class="card mt-6 space-y-3 p-4">
            <h2 class="text-lg font-bold">Esporta e importa</h2>
            <p class="text-sm text-muted">Scarica il file, cambia la colonna «Personalizzato» in Excel e ricaricalo. Una cella vuota riporta quel testo alla partenza; i testi che nel file non ci sono restano come sono.</p>
            <div class="flex flex-wrap gap-2">
                <a href="/gestionale/testi/esporta" class="btn btn-secondary btn-sm">Esporta tutti i testi</a>
                <a v-if="customCount" href="/gestionale/testi/esporta?solo=personalizzati" class="btn btn-secondary btn-sm">Esporta solo i personalizzati ({{ customCount }})</a>
            </div>
            <form class="flex flex-wrap items-end gap-2" @submit.prevent="importFile">
                <label class="space-y-1 text-sm"><span class="font-semibold">File da importare (CSV o Excel)</span>
                    <input type="file" accept=".csv,.xlsx" required class="field block" @input="fileForm.file = $event.target.files[0]" />
                </label>
                <button type="submit" class="btn btn-secondary btn-sm" :disabled="fileForm.processing || !fileForm.file">Importa</button>
                <p v-if="fileForm.errors.file" class="w-full text-sm text-danger" role="alert">{{ fileForm.errors.file }}</p>
            </form>
        </section>

        <section class="mt-6 space-y-4">
            <div class="flex flex-wrap items-baseline justify-between gap-2">
                <h2 class="text-lg font-bold">Singoli testi</h2>
                <button v-if="customCount" type="button" class="text-sm text-danger hover:underline" @click="restoreAll">Ripristina tutti ({{ customCount }})</button>
            </div>
            <p class="text-sm text-muted">Solo testo semplice. Le parole tra parentesi graffe, come {attivita}, sono dati che il gestionale mette al loro posto: lasciale nel testo. Un testo scritto qui vale così com’è, anche se poi cambi tipo di ente o termini.</p>
            <div class="flex flex-wrap items-end gap-3 text-sm">
                <label class="space-y-1"><span class="font-semibold">Cerca</span><input v-model="search" type="search" class="field w-64 max-w-full" /></label>
                <label class="space-y-1"><span class="font-semibold">Gruppo</span>
                    <select v-model="group" class="field"><option value="">Tutti</option><option v-for="g in groups" :key="g" :value="g">{{ g }}</option></select>
                </label>
                <label class="flex items-center gap-2 pb-2"><input v-model="onlyCustom" type="checkbox" /> Solo personalizzati</label>
            </div>

            <p v-if="!shown.length" class="text-sm text-muted">Nessun testo trovato.</p>
            <div v-for="s in sections" :key="s.name">
                <h3 class="mb-2 font-bold">{{ s.name }}</h3>
                <ul class="space-y-2">
                    <li v-for="t in s.rows" :key="t.key" class="card space-y-2 p-3 text-sm">
                        <p :id="`testo-${t.key}`">{{ t.now }}</p>
                        <p v-if="t.now !== t.text" class="text-muted">Di partenza: {{ t.text }}</p>
                        <p v-if="t.note" class="text-muted">{{ t.note }}</p>
                        <textarea :value="value(t)" rows="2" :maxlength="maxLength" class="field w-full" placeholder="Scrivi qui il tuo testo, o lascia vuoto" :aria-labelledby="`testo-${t.key}`" @input="edits[t.key] = $event.target.value" />
                        <button v-if="t.custom || t.key in edits" type="button" class="text-danger hover:underline" :disabled="saving" :aria-label="`Ripristina il testo: ${t.text}`" @click="restore(t)">Ripristina</button>
                    </li>
                </ul>
            </div>

            <div v-if="changed.length || textsError" class="sticky bottom-0 flex flex-wrap items-center gap-3 border-t border-line bg-surface py-3">
                <button type="button" class="btn btn-primary btn-sm" :disabled="saving || !changed.length" @click="save">Salva i testi cambiati ({{ changed.length }})</button>
                <p v-if="textsError" class="text-sm text-danger" role="alert">{{ textsError }}</p>
            </div>
        </section>
    </AppLayout>
</template>
