<script setup>
import { Head, Link, router } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import AppLayout from '../../layouts/AppLayout.vue';

const props = defineProps({ site: Object, pages: Array, questions: Array, brief: Object, remaining: Number, ownKey: Boolean });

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
const busy = ref(false);
const genError = ref('');
const saveBrief = () => router.put(`/gestionale/sito/${props.site.id}/questionario`, { brief: answers.value }, { preserveScroll: true });
const regenerate = () => {
    genError.value = '';
    busy.value = true;
    router.put(`/gestionale/sito/${props.site.id}/questionario`, { brief: answers.value }, {
        preserveScroll: true,
        onSuccess: () => router.post(`/gestionale/sito/${props.site.id}/rigenera`, { instruction: instruction.value }, {
            preserveScroll: true,
            onSuccess: () => { previewKey.value += 1; instruction.value = ''; },
            onError: (e) => { genError.value = e.regenerate ?? 'Non è stato possibile riscrivere il sito.'; },
            onFinish: () => { busy.value = false; },
        }),
        onError: () => { busy.value = false; },
    });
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
            <button type="button" class="btn btn-primary mt-3" :disabled="busy" @click="regenerate">{{ busy ? 'Sto scrivendo…' : 'Scrivi o riscrivi il sito' }}</button>
        </details>

        <p v-if="error" class="mb-3 text-sm font-semibold text-danger" role="alert">{{ error }}</p>

        <div class="grid gap-6 lg:grid-cols-2">
            <div class="space-y-4">
                <p class="text-sm text-muted">Modifica i testi: l’anteprima si aggiorna. Un testo che hai scritto tu resta com’è anche quando il sito viene rigenerato.</p>
                <section v-for="s in shown?.sections ?? []" :key="s.id" class="card space-y-3 p-4">
                    <div class="flex items-center justify-between gap-3">
                        <h2 class="font-semibold">{{ s.label }}</h2>
                        <label class="flex items-center gap-2 text-sm text-muted">
                            <input type="checkbox" :checked="s.locked" @change="setLock(shown.page, s.id, $event.target.checked)" />
                            Non riscrivere con l’AI
                        </label>
                    </div>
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
