<script setup>
import { router } from '@inertiajs/vue3';
import { computed, onBeforeUnmount, ref, watch } from 'vue';

const props = defineProps({ siteId: String, wizard: Object, remaining: Number });
const emit = defineEmits(['changed']);

const base = computed(() => `/gestionale/sito/${props.siteId}/percorso`);
const chosen = ref(props.wizard.feedback?.chosen ?? null);
const note = ref(props.wizard.feedback?.note ?? '');
const error = ref('');
const busy = ref(false);
const saved = ref(false);
const showAll = ref(false);
const chosenName = computed(() => props.wizard.proposals[props.wizard.chosen ?? -1]?.name ?? null);
const decided = computed(() => props.wizard.step >= 3);
const running = computed(() => busy.value || props.wizard.status === 'running');
const steps = ['Colori', 'Schema del sito', 'Blocchi', 'Materiali'];

watch(() => props.wizard.round, () => { chosen.value = null; note.value = ''; saved.value = false; });
watch(() => props.wizard.status, (now, before) => { if (before === 'running' && now === 'idle') emit('changed'); });
const refresh = () => router.reload({ only: ['wizard'], preserveScroll: true });
document.addEventListener('visibilitychange', () => { if (!document.hidden && running.value) refresh(); });
onBeforeUnmount(() => clearInterval(timer));
// Mentre le proposte si preparano si ricontrolla ogni qualche secondo.
let timer = null;
watch(running, (on) => {
    clearInterval(timer);
    if (on) timer = setInterval(refresh, 3000);
}, { immediate: true });

const verb = (method, url, data, opts) => (method === 'delete' ? router.delete(url, { data, ...opts }) : router[method](url, data, opts));
const call = (method, url, data = {}, done = null) => verb(method, url, data, {
    preserveScroll: true,
    onStart: () => { error.value = ''; busy.value = true; },
    onError: (e) => { error.value = e.wizard ?? e.ledger ?? 'Non è stato possibile completare l\'operazione.'; },
    onSuccess: () => { emit('changed'); if (done) done(); },
    onFinish: () => { busy.value = false; },
});
const propose = () => call('post', `${base.value}/proposte`);
const sendFeedback = () => call('put', `${base.value}/feedback`, { chosen: chosen.value, note: note.value }, () => { saved.value = true; });
const choose = (i) => call('post', `${base.value}/scelta`, { chosen: i });
const leave = () => call('delete', base.value);
</script>

<template>
    <section class="card mb-4 p-4" aria-labelledby="percorso-titolo">
        <div class="flex flex-wrap items-center justify-between gap-2">
            <h2 id="percorso-titolo" class="font-semibold">Costruiamo il sito a tappe</h2>
            <button type="button" class="btn btn-secondary" :disabled="busy" @click="leave">Preferisco l’editor completo</button>
        </div>
        <ol class="mt-2 flex flex-wrap gap-2 text-sm" aria-label="Tappe">
            <li v-for="(s, i) in steps" :key="s" class="rounded-full border border-line px-3 py-1" :class="{ 'font-semibold bg-surface': wizard.step === i + 1 }" :aria-current="wizard.step === i + 1 ? 'step' : null">{{ i + 1 }}. {{ s }}</li>
        </ol>

        <div class="mt-4">
            <p v-if="decided" class="text-sm">Hai scelto lo schema{{ chosenName ? ` «${chosenName}»` : '' }}. Le tappe 3 e 4 sono qui sotto.</p>
            <p v-else-if="wizard.round === 0" class="text-sm">Dopo i colori (qui sotto), l’AI ti propone <strong>cinque schemi</strong> del sito: quali blocchi mettere nelle pagine Home, Eventi e risorse, Diventa socio e Contatti, senza testi. Ne scegli uno e poi lo ritocchi. Ogni giro conta come <strong>una rigenerazione</strong> (te ne restano {{ remaining }}).</p>
            <p v-else class="text-sm">Giro {{ wizard.round }}: scegli la tua preferita. Se nessuna ti convince, scrivi cosa cambiare e chiedi nuove proposte (conta come una rigenerazione; il tuo commento no).</p>

            <p v-if="running" class="mt-3 text-sm font-semibold" role="status">Sto preparando le proposte… ci vuole qualche minuto, puoi continuare a lavorare. <button type="button" class="btn btn-secondary ml-2" @click="refresh">Controlla ora</button></p>
            <p v-else-if="wizard.status === 'failed'" class="mt-3 text-sm font-semibold text-danger" role="alert">{{ wizard.message }}</p>

            <button v-if="!decided && (wizard.round === 0 || wizard.canPropose)" type="button" class="btn btn-primary mt-3" :disabled="running" @click="propose">{{ wizard.round === 0 ? 'Proponimi cinque schemi' : 'Proponimi altri cinque schemi' }}</button>
            <p v-else-if="!decided && wizard.round > 0 && wizard.proposals.length" class="mt-3 text-sm text-muted">Prima di chiedere altre cinque proposte scegli la tua preferita e salva un breve commento: così le nuove tengono conto di quello che non ti convinceva.</p>
            <button v-if="decided" type="button" class="btn btn-secondary mt-3" @click="showAll = !showAll">{{ showAll ? 'Nascondi le proposte' : 'Rivedi le proposte' }}</button>

            <fieldset v-if="wizard.proposals.length && (!decided || showAll)" class="mt-4">
                <legend class="sr-only">Le cinque proposte</legend>
                <div class="grid gap-3 md:grid-cols-2">
                    <label v-for="(p, i) in wizard.proposals" :key="p.name" class="card block cursor-pointer p-3" :class="{ 'ring-2 ring-primary': chosen === i }">
                        <span class="flex items-center gap-2"><input v-model="chosen" type="radio" name="proposta" :value="i" :disabled="decided" /><strong>{{ p.name }}</strong></span>
                        <span class="mt-1 block text-sm text-muted">{{ p.summary }}</span>
                        <ul class="mt-2 space-y-1 text-sm">
                            <li v-for="page in p.pages" :key="page.title"><strong>{{ page.title }}:</strong> {{ page.sections.join(' · ') }}</li>
                        </ul>
                    </label>
                </div>
                <div v-if="!decided" class="mt-3 space-y-1">
                    <label for="percorso-nota" class="block text-sm font-semibold">Cosa vorresti cambiare? (facoltativo, poche parole)</label>
                    <input id="percorso-nota" v-model="note" class="field w-full" type="text" maxlength="300" placeholder="Per esempio: meno sezioni in home, più spazio ai corsi" />
                </div>
                <div v-if="!decided" class="mt-3 flex flex-wrap gap-2">
                    <button type="button" class="btn btn-primary" :disabled="chosen === null || busy" @click="choose(chosen)">Parto da questa</button>
                    <button type="button" class="btn btn-secondary" :disabled="chosen === null || busy" @click="sendFeedback">Salva il commento (per un nuovo giro)</button>
                </div>
                <p v-if="!decided && (saved || wizard.feedback)" class="mt-2 text-sm font-semibold" role="status">Commento salvato: ora puoi chiedere altre cinque proposte (conta come una rigenerazione).</p>
            </fieldset>
            <p v-if="wizard.step >= 3" class="mt-3 text-sm font-semibold" role="status">Schema scelto: le pagine qui sotto sono quelle dello schema, con testi segnaposto. Ritoccale e, quando sei pronto, fai scrivere il sito all’AI.</p>
            <p v-if="error" class="mt-3 text-sm font-semibold text-danger" role="alert">{{ error }}</p>
        </div>
    </section>
</template>
