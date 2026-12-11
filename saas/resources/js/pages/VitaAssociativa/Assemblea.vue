<script setup>
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import AppLayout from '../../layouts/AppLayout.vue';

const props = defineProps({ assembly: Object, kinds: Array, tally: Object, people: Array, presentIds: Array, proxies: Array, pendingProxies: Array, canEdit: Boolean });

const base = computed(() => `/gestionale/vita-associativa/assemblee/${props.assembly.id}`);
const locked = computed(() => ['held', 'cancelled'].includes(props.assembly.status));
const form = useForm({ ...['kind', 'title', 'first_call_at', 'second_call_at', 'place', 'agenda', 'quorum_first', 'quorum_second'].reduce((o, k) => ({ ...o, [k]: props.assembly[k] ?? '' }), {}) });
const save = () => form.put(base.value, { preserveScroll: true });

const present = ref([...props.presentIds]);
const saveAttendance = () => router.post(`${base.value}/presenze`, { present: present.value }, { preserveScroll: true });

const proxy = useForm({ delegator_id: '', delegate_id: '' });
const addProxy = () => proxy.post(`${base.value}/deleghe`, { preserveScroll: true, onSuccess: () => proxy.reset() });
const removeProxy = (p) => router.post(`${base.value}/deleghe/togli`, { delegator_id: p.delegator_id }, { preserveScroll: true });

const post = (path, data = {}, ask = '') => {
    if (ask && !window.confirm(ask)) return;
    router.post(`${base.value}/${path}`, data, { preserveScroll: true });
};
const remove = () => {
    if (window.confirm(`Togliere dal registro l'assemblea «${props.assembly.title}»?`)) router.post(`${base.value}/togli`, {});
};
</script>

<template>
    <Head :title="assembly.title" />
    <AppLayout>
        <div class="mb-6">
            <Link href="/gestionale/vita-associativa/assemblee" class="text-sm text-accent hover:underline">← Assemblee</Link>
            <h1 class="text-2xl font-bold">{{ assembly.title }}</h1>
            <p class="text-sm text-muted">{{ assembly.kind_label }} · {{ assembly.status_label }}<span v-if="assembly.convened_on"> · convocata il {{ assembly.convened_on.split('-').reverse().join('/') }}</span></p>
        </div>

        <p v-if="form.errors.form || proxy.errors.form" class="mb-4 text-sm text-danger" role="alert">{{ form.errors.form || proxy.errors.form }}</p>

        <section class="card mb-6 p-4">
            <h2 class="mb-2 text-lg font-semibold">Numero legale</h2>
            <p class="text-sm">
                Aventi diritto al voto: <strong>{{ tally.eligible }}</strong> · presenti: <strong>{{ tally.present }}</strong> · per delega: <strong>{{ tally.proxies }}</strong>.
                In {{ tally.call === 2 ? 'seconda' : 'prima' }} convocazione ({{ tally.percent }}%) servono {{ tally.quorum.required }} soci:
                <strong :class="tally.quorum.reached ? 'text-success' : 'text-danger'">{{ tally.quorum.reached ? 'numero legale raggiunto' : 'numero legale non raggiunto' }}</strong>.
            </p>
        </section>

        <form v-if="canEdit && !locked" class="card mb-6 grid gap-3 p-4 sm:grid-cols-2 xl:grid-cols-4" @submit.prevent="save">
            <div>
                <label for="a-kind" class="mb-1 block text-sm font-semibold">Tipo</label>
                <select id="a-kind" v-model="form.kind" class="field w-full"><option v-for="k in kinds" :key="k.value" :value="k.value">{{ k.label }}</option></select>
            </div>
            <div>
                <label for="a-first" class="mb-1 block text-sm font-semibold">Prima convocazione</label>
                <input id="a-first" v-model="form.first_call_at" type="datetime-local" class="field w-full" required />
            </div>
            <div>
                <label for="a-second" class="mb-1 block text-sm font-semibold">Seconda convocazione</label>
                <input id="a-second" v-model="form.second_call_at" type="datetime-local" class="field w-full" />
            </div>
            <div>
                <label for="a-place" class="mb-1 block text-sm font-semibold">Luogo</label>
                <input id="a-place" v-model="form.place" class="field w-full" maxlength="190" />
            </div>
            <div class="sm:col-span-2">
                <label for="a-title" class="mb-1 block text-sm font-semibold">Titolo</label>
                <input id="a-title" v-model="form.title" class="field w-full" maxlength="190" required />
            </div>
            <div>
                <label for="a-q1" class="mb-1 block text-sm font-semibold">Quorum 1ª conv. (%)</label>
                <input id="a-q1" v-model="form.quorum_first" type="number" min="0" max="100" class="field w-full" />
            </div>
            <div>
                <label for="a-q2" class="mb-1 block text-sm font-semibold">Quorum 2ª conv. (%)</label>
                <input id="a-q2" v-model="form.quorum_second" type="number" min="0" max="100" class="field w-full" />
            </div>
            <div class="sm:col-span-2 lg:col-span-4">
                <label for="a-agenda" class="mb-1 block text-sm font-semibold">Ordine del giorno</label>
                <textarea id="a-agenda" v-model="form.agenda" class="field w-full" rows="4" maxlength="5000"></textarea>
            </div>
            <div class="sm:col-span-2 lg:col-span-4">
                <button type="submit" class="btn btn-primary" :disabled="form.processing">Salva</button>
            </div>
        </form>
        <section v-else class="card mb-6 p-4 text-sm">
            <p><strong>Prima convocazione:</strong> {{ assembly.first_call_at.replace('T', ' ') }}<span v-if="assembly.second_call_at"> · <strong>seconda:</strong> {{ assembly.second_call_at.replace('T', ' ') }}</span><span v-if="assembly.place"> · {{ assembly.place }}</span></p>
            <p class="mt-2 whitespace-pre-line">{{ assembly.agenda }}</p>
        </section>

        <section v-if="canEdit" class="card mb-6 flex flex-wrap gap-3 p-4">
            <button v-if="assembly.status === 'draft' || assembly.status === 'convened'" type="button" class="btn btn-primary" @click="post('convoca', { send: true }, 'Convocare l\'assemblea e mandare l\'avviso per email ai soci con diritto di voto?')">{{ assembly.status === 'draft' ? 'Convoca e invia gli avvisi' : 'Invia gli avvisi mancanti' }}</button>
            <button v-if="assembly.status === 'draft'" type="button" class="btn btn-secondary" @click="post('convoca', { send: false })">Segna convocata senza email</button>
            <template v-if="assembly.status === 'convened'">
                <button type="button" class="btn btn-secondary" @click="post('chiudi', { call: 1 }, 'Chiudere l\'assemblea come svolta in prima convocazione? Poi presenze e deleghe non si cambiano più.')">Svolta in 1ª convocazione</button>
                <button v-if="assembly.second_call_at" type="button" class="btn btn-secondary" @click="post('chiudi', { call: 2 }, 'Chiudere l\'assemblea come svolta in seconda convocazione? Poi presenze e deleghe non si cambiano più.')">Svolta in 2ª convocazione</button>
            </template>
            <button v-if="assembly.status === 'draft' || assembly.status === 'convened'" type="button" class="btn btn-secondary" @click="post('stato', { to: 'cancelled' }, 'Annullare l\'assemblea?')">Annulla l'assemblea</button>
            <button v-if="assembly.status === 'cancelled'" type="button" class="btn btn-secondary" @click="post('stato', { to: 'draft' })">Rimetti in bozza</button>
            <button v-if="assembly.status === 'held' && !assembly.minutes_id" type="button" class="btn btn-primary" @click="post('verbale')">Crea il verbale</button>
            <Link v-if="assembly.minutes_id" href="/gestionale/vita-associativa/verbali" class="btn btn-secondary">Vai al verbale</Link>
            <a :href="`${base}/foglio-presenze.csv`" class="btn btn-secondary">Foglio presenze (CSV)</a>
            <button v-if="assembly.status !== 'held'" type="button" class="btn btn-secondary" @click="remove">Togli dal registro</button>
        </section>

        <section class="card mb-6 p-4">
            <h2 class="mb-2 text-lg font-semibold">Presenze</h2>
            <p v-if="!people.length" class="text-sm text-muted">Nessun socio con diritto di voto.</p>
            <ul class="grid gap-1 sm:grid-cols-2 lg:grid-cols-3">
                <li v-for="p in people" :key="p.id">
                    <label class="flex items-center gap-2 text-sm"><input v-model="present" type="checkbox" :value="p.id" :disabled="!canEdit || locked" /> {{ p.name }}</label>
                </li>
            </ul>
            <button v-if="canEdit && !locked" type="button" class="btn btn-primary mt-3" @click="saveAttendance">Registra le presenze</button>
        </section>

        <section class="card mb-6 p-4">
            <h2 class="mb-2 text-lg font-semibold">Deleghe</h2>
            <form v-if="canEdit && !locked" class="mb-3 grid gap-3 sm:grid-cols-3" @submit.prevent="addProxy">
                <div>
                    <label for="p-from" class="mb-1 block text-sm font-semibold">Chi delega</label>
                    <select id="p-from" v-model="proxy.delegator_id" class="field w-full" required><option value="">—</option><option v-for="p in people" :key="p.id" :value="p.id">{{ p.name }}</option></select>
                </div>
                <div>
                    <label for="p-to" class="mb-1 block text-sm font-semibold">Delegato</label>
                    <select id="p-to" v-model="proxy.delegate_id" class="field w-full" required><option value="">—</option><option v-for="p in people" :key="p.id" :value="p.id">{{ p.name }}</option></select>
                </div>
                <div class="flex items-end"><button type="submit" class="btn btn-primary" :disabled="proxy.processing">Registra la delega</button></div>
            </form>
            <p v-if="!proxies.length && !pendingProxies.length" class="text-sm text-muted">Nessuna delega.</p>
            <div v-if="pendingProxies.length" class="mb-3 text-sm">
                <p class="font-semibold">Deleghe scritte dai soci da verificare</p>
                <p class="text-muted">Il nome digitato non corrisponde a un socio con diritto di voto (o non era valido): controlla e, se serve, registra la delega qui sopra e questa sparisce.</p>
                <ul><li v-for="p in pendingProxies" :key="p.delegator_id" class="flex items-center gap-3 border-t border-line py-2"><span>{{ p.delegator }} → «{{ p.delegate }}»</span><button v-if="canEdit && !locked" type="button" class="text-accent hover:underline" @click="removeProxy(p)">Scarta</button></li></ul>
            </div>
            <ul class="text-sm">
                <li v-for="p in proxies" :key="p.delegator_id" class="flex items-center gap-3 border-t border-line py-2">
                    <span>{{ p.delegator }} → <strong>{{ p.delegate }}</strong></span>
                    <button v-if="canEdit && !locked" type="button" class="text-accent hover:underline" @click="removeProxy(p)">Togli</button>
                </li>
            </ul>
        </section>
    </AppLayout>
</template>
