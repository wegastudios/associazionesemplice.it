<script setup>
import { Head, router, usePage } from '@inertiajs/vue3';
import { computed, reactive } from 'vue';
import MemberLayout from '../../layouts/MemberLayout.vue';

const props = defineProps({ member: Object, assemblies: Array, polls: Array, conventions: Array, documents: Array });
const page = usePage();
const error = computed(() => page.props.errors?.life ?? null);

const date = (d) => (d ? d.split('-').reverse().join('/') : '');
const when = (l) => (l ? l.replace('T', ' alle ') : '');

// Delega scritta libera: il socio digita il nome, mai un elenco di soci.
const chosen = reactive({});
const delegate = (a) => chosen[a.id] && router.post(`/area/vita/assemblee/${a.id}/delega`, { delegate: chosen[a.id] }, { preserveScroll: true });
const revoke = (a) => window.confirm('Revocare la delega?') && router.post(`/area/vita/assemblee/${a.id}/delega/revoca`, {}, { preserveScroll: true });

// Voto: una scelta (o più, se la votazione lo permette).
const picks = reactive({});
const toggle = (p, id) => {
    if (!p.multiple) { picks[p.id] = [id]; return; }
    const cur = picks[p.id] ?? [];
    picks[p.id] = cur.includes(id) ? cur.filter((x) => x !== id) : (cur.length < p.max_choices ? [...cur, id] : cur);
};
const vote = (p) => {
    if (!(picks[p.id] ?? []).length) return;
    if (window.confirm(p.secret ? 'Confermi il voto? È segreto e non si può cambiare.' : 'Confermi il voto? Non si può cambiare.')) router.post(`/area/vita/votazioni/${p.id}/voto`, { choices: picks[p.id] }, { preserveScroll: true });
};
const empty = computed(() => !props.assemblies.length && !props.polls.length && !props.conventions.length && !props.documents.length);
</script>

<template>
    <Head title="Vita associativa" />
    <MemberLayout>
        <h1 class="mb-4 text-2xl font-bold">Vita associativa</h1>
        <p v-if="error" class="mb-4 rounded-lg border border-danger/40 bg-danger/10 px-3 py-2 text-sm font-semibold text-danger" role="alert">{{ error }}</p>
        <p v-if="empty" class="card p-5 text-center text-muted sm:p-6">Per ora non c'è niente da mostrare.</p>

        <section v-if="assemblies.length" class="mb-8">
            <h2 class="mb-2 text-lg font-semibold">Assemblee</h2>
            <ul class="space-y-3">
                <li v-for="a in assemblies" :key="a.id" class="card p-4 text-sm">
                    <p class="font-semibold">{{ a.title }} <span class="text-muted">({{ a.kind_label }}, {{ a.status_label.toLowerCase() }})</span></p>
                    <p>Prima convocazione: {{ when(a.first_call_at) }}<span v-if="a.second_call_at"> · seconda: {{ when(a.second_call_at) }}</span></p>
                    <p v-if="a.place">Luogo: {{ a.place }}</p>
                    <p v-if="a.agenda" class="mt-2 whitespace-pre-line"><span class="font-semibold">Ordine del giorno</span><br />{{ a.agenda }}</p>
                    <p v-if="a.received_from.length" class="mt-2">Hai ricevuto la delega da: {{ a.received_from.join(', ') }}.</p>
                    <div v-if="a.delegated_to" class="mt-2 flex flex-wrap items-center gap-3">
                        <span>Hai delegato <strong>{{ a.delegated_to_name }}</strong>.</span>
                        <button v-if="a.status === 'convened'" type="button" class="text-accent hover:underline" @click="revoke(a)">Revoca la delega</button>
                    </div>
                    <div v-else-if="a.pending_delegate" class="mt-2 flex flex-wrap items-center gap-3">
                        <span>Delega scritta a <strong>{{ a.pending_delegate }}</strong>: la segreteria la controlla.</span>
                        <button v-if="a.status === 'convened'" type="button" class="text-accent hover:underline" @click="revoke(a)">Revoca la delega</button>
                    </div>
                    <form v-else-if="a.can_delegate" class="mt-3 flex flex-wrap items-end gap-2" @submit.prevent="delegate(a)">
                        <div>
                            <label :for="`d-${a.id}`" class="mb-1 block font-semibold">Non puoi esserci? Scrivi il nome di chi vuoi delegare</label>
                            <input :id="`d-${a.id}`" v-model="chosen[a.id]" type="text" maxlength="120" autocomplete="off" placeholder="Nome e cognome" class="field" required />
                        </div>
                        <button type="submit" class="btn btn-secondary">Delega</button>
                    </form>
                    <p v-else-if="!a.eligible" class="mt-2 text-muted">Non hai il diritto di intervenire a questa assemblea.</p>
                </li>
            </ul>
        </section>

        <section v-if="polls.length" class="mb-8">
            <h2 class="mb-2 text-lg font-semibold">Votazioni e sondaggi</h2>
            <ul class="space-y-3">
                <li v-for="p in polls" :key="p.id" class="card p-4 text-sm">
                    <p class="font-semibold">{{ p.title }} <span class="text-muted">({{ p.kind_label }}, chiude il {{ when(p.closes_at) }})</span></p>
                    <p v-if="p.question" class="mt-1 whitespace-pre-line">{{ p.question }}</p>
                    <p v-if="p.secret" class="text-muted">Voto segreto: si registra che hai votato, non cosa.</p>
                    <form v-if="p.can_vote" class="mt-3 space-y-2" @submit.prevent="vote(p)">
                        <label v-for="o in p.options" :key="o.id" class="flex items-center gap-2">
                            <input :type="p.multiple ? 'checkbox' : 'radio'" :name="`p-${p.id}`" :checked="(picks[p.id] ?? []).includes(o.id)" @change="toggle(p, o.id)" /> {{ o.label }}
                        </label>
                        <p v-if="p.multiple" class="text-muted">Al massimo {{ p.max_choices }} risposte.</p>
                        <button type="submit" class="btn btn-primary" :disabled="!(picks[p.id] ?? []).length">Vota</button>
                    </form>
                    <p v-else-if="p.voted" class="mt-2 font-semibold">Hai già votato.</p>
                    <ul v-if="p.results" class="mt-3 space-y-1">
                        <li v-for="o in p.options" :key="o.id">{{ o.label }}: <span class="tabular-nums font-semibold">{{ o.count }}</span> ({{ o.percent }}%)</li>
                        <li class="text-muted">Hanno votato in {{ p.voters }}.</li>
                    </ul>
                </li>
            </ul>
        </section>

        <section v-if="conventions.length" class="mb-8">
            <h2 class="mb-2 text-lg font-semibold">Convenzioni</h2>
            <ul class="space-y-3">
                <li v-for="c in conventions" :key="c.id" class="card flex gap-3 p-4 text-sm">
                    <img v-if="c.has_image" :src="`/area/vita/convenzioni/${c.id}/logo`" alt="" class="size-14 shrink-0 rounded object-cover" />
                    <div class="min-w-0">
                        <p class="font-semibold">{{ c.name }} <span v-if="c.category" class="font-normal text-muted">· {{ c.category }}</span></p>
                        <p>{{ c.benefit }}</p>
                        <p v-if="c.code">Codice: <strong>{{ c.code }}</strong></p>
                        <p v-if="c.terms" class="whitespace-pre-line text-muted">{{ c.terms }}</p>
                        <p v-if="c.valid_to" class="text-muted">Valida fino al {{ date(c.valid_to) }}</p>
                        <p v-if="c.address || c.phone" class="text-muted">{{ [c.address, c.phone].filter(Boolean).join(' · ') }}</p>
                        <p><a v-if="c.website" :href="c.website" target="_blank" rel="noopener noreferrer" class="text-accent hover:underline">Sito</a><a v-if="c.email" :href="`mailto:${c.email}`" class="ml-3 text-accent hover:underline">{{ c.email }}</a></p>
                    </div>
                </li>
            </ul>
        </section>

        <section v-if="documents.length">
            <h2 class="mb-2 text-lg font-semibold">Documenti</h2>
            <ul class="card divide-y divide-line px-4 text-sm">
                <li v-for="d in documents" :key="d.id" class="flex flex-wrap items-center gap-3 py-3">
                    <div class="min-w-0 flex-1">
                        <p class="font-semibold">{{ d.title }}</p>
                        <p class="text-muted">{{ [d.category, date(d.doc_date), d.description].filter(Boolean).join(' · ') }}</p>
                    </div>
                    <a :href="`/area/vita/documenti/${d.id}`" target="_blank" rel="noopener" class="text-accent hover:underline">Apri ({{ d.size }})</a>
                </li>
            </ul>
        </section>
    </MemberLayout>
</template>
