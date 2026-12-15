<script setup>
import { Head, router, useForm } from '@inertiajs/vue3';
import { ref } from 'vue';
import AppLayout from '../../layouts/AppLayout.vue';
import PersonPicker from '../../components/PersonPicker.vue';

const props = defineProps({ rows: Array, bodies: Array, statuses: Array, seasons: Array, activities: Array, filters: Object, defaultSeason: String, canEdit: Boolean, canExport: Boolean });

const form = useForm({ person_id: '', body: 'coni', body_label: '', card_number: '', card_type: '', season: props.defaultSeason, issued_on: '', expires_on: '', cost: '' });
const add = () => form.post('/gestionale/sport/tessere', { preserveScroll: true, onSuccess: () => form.reset('person_id', 'card_number', 'card_type', 'issued_on', 'expires_on', 'cost') });

const activityId = ref('');
const addActivity = () => {
    if (window.confirm(`Creare la tessera ${form.season} per i soci attivi iscritti all’attività scelta che non l’hanno già?`)) {
        form.transform(({ person_id, card_number, ...rest }) => ({ ...rest, activity_id: activityId.value })).post('/gestionale/sport/tessere/attivita', { preserveScroll: true });
    }
};
const addAll = () => {
    if (window.confirm(`Creare la tessera ${form.season} per tutti i soci attivi che non l’hanno già? Il numero si aggiunge poi, socio per socio.`)) {
        form.transform(({ person_id, card_number, ...rest }) => rest).post('/gestionale/sport/tessere/tutti', { preserveScroll: true });
    }
};
const filter = (key, value) => router.get('/gestionale/sport/tessere', { ente: props.filters.body, stagione: props.filters.season, stato: props.filters.status, [key]: value }, { preserveState: true, replace: true });
// Nel template Vue non conosce URLSearchParams: l'indirizzo si compone qui.
const portalsUrl = () => `/gestionale/sport/tessere/portali.csv?${new URLSearchParams({ ente: props.filters.body ?? '', stagione: props.filters.season ?? '', stato: props.filters.status ?? '' })}`;
const remove = (r) => {
    if (window.confirm(`Togliere la tessera ${r.body_name} ${r.season} di ${r.person}?`)) {
        router.post(`/gestionale/sport/tessere/${r.id}/togli`, {}, { preserveScroll: true });
    }
};
const eur = (c) => (c === null ? '' : `${(c / 100).toFixed(2).replace('.', ',')} €`);
const date = (d) => (d ? d.split('-').reverse().join('/') : '');
const tone = (s) => ({ valid: 'text-ok', expiring: 'text-warn-ink', expired: 'text-danger' })[s] ?? '';
</script>

<template>
    <Head title="Tessere degli enti" />
    <AppLayout>
        <div class="mb-6">
            <h1 class="text-2xl font-bold">Tessere degli enti</h1>
            <p class="text-sm text-muted">Il tesseramento dei soci presso il CONI/RAS e gli enti di promozione: numero, tipo, stagione, scadenza e costo. Si tessera solo chi è socio attivo.</p>
        </div>

        <form v-if="canEdit" class="card mb-6 grid gap-3 p-4 sm:grid-cols-2 xl:grid-cols-4" @submit.prevent="add">
            <div class="sm:col-span-2">
                <label for="card-person" class="mb-1 block text-sm font-semibold">Socio</label>
                <PersonPicker id="card-person" v-model="form.person_id" />
            </div>
            <div>
                <label for="card-body" class="mb-1 block text-sm font-semibold">Ente</label>
                <select id="card-body" v-model="form.body" class="field w-full"><option v-for="b in bodies" :key="b.value" :value="b.value">{{ b.label }}</option></select>
            </div>
            <div v-if="form.body === 'other'">
                <label for="card-label" class="mb-1 block text-sm font-semibold">Nome dell’ente</label>
                <input id="card-label" v-model="form.body_label" class="field w-full" maxlength="80" />
            </div>
            <div>
                <label for="card-season" class="mb-1 block text-sm font-semibold">Stagione</label>
                <input id="card-season" v-model="form.season" class="field w-full" placeholder="2025/2026" required />
            </div>
            <div>
                <label for="card-num" class="mb-1 block text-sm font-semibold">Numero tessera</label>
                <input id="card-num" v-model="form.card_number" class="field w-full" maxlength="60" />
            </div>
            <div>
                <label for="card-type" class="mb-1 block text-sm font-semibold">Tipo tessera</label>
                <input id="card-type" v-model="form.card_type" class="field w-full" maxlength="60" />
            </div>
            <div>
                <label for="card-issued" class="mb-1 block text-sm font-semibold">Data</label>
                <input id="card-issued" v-model="form.issued_on" type="date" class="field w-full" />
            </div>
            <div>
                <label for="card-exp" class="mb-1 block text-sm font-semibold">Scade il</label>
                <input id="card-exp" v-model="form.expires_on" type="date" class="field w-full" />
            </div>
            <div>
                <label for="card-cost" class="mb-1 block text-sm font-semibold">Costo (€)</label>
                <input id="card-cost" v-model="form.cost" class="field w-full" inputmode="decimal" />
            </div>
            <p v-if="form.errors.form || form.errors.person_id" class="text-sm text-danger sm:col-span-2 lg:col-span-4" role="alert">{{ form.errors.form || form.errors.person_id }}</p>
            <div class="sm:col-span-2 lg:col-span-4">
                <button type="button" class="btn mr-3" :disabled="form.processing" @click="addAll">Tessera tutti i soci attivi</button>
                <select v-if="activities.length" v-model="activityId" class="field mr-2" aria-label="Attività">
                    <option value="">Iscritti a un’attività…</option>
                    <option v-for="a in activities" :key="a.id" :value="a.id">{{ a.name }} ({{ a.count }})</option>
                </select>
                <button v-if="activities.length" type="button" class="btn mr-3" :disabled="form.processing || !activityId" @click="addActivity">Tessera gli iscritti</button>
                <button type="submit" class="btn btn-primary" :disabled="form.processing || !form.person_id">Aggiungi tessera</button>
            </div>
        </form>

        <div class="mb-3 flex flex-wrap gap-3 text-sm">
            <select class="field" aria-label="Ente" :value="filters.body" @change="filter('ente', $event.target.value)">
                <option value="">Tutti gli enti</option><option v-for="b in bodies" :key="b.value" :value="b.value">{{ b.label }}</option>
            </select>
            <select class="field" aria-label="Stagione" :value="filters.season" @change="filter('stagione', $event.target.value)">
                <option value="">Tutte le stagioni</option><option v-for="s in seasons" :key="s" :value="s">{{ s }}</option>
            </select>
            <select class="field" aria-label="Stato" :value="filters.status" @change="filter('stato', $event.target.value)">
                <option value="">Tutti gli stati</option><option v-for="s in statuses" :key="s.value" :value="s.value">{{ s.label }}</option>
            </select>
            <a v-if="canExport" class="btn ml-auto" :href="portalsUrl()">Scarica il file per i portali degli enti</a>
        </div>

        <div class="card overflow-x-auto">
            <table class="w-full text-sm">
                <thead class="text-left text-muted">
                    <tr><th class="px-4 py-3 font-semibold">Socio</th><th class="px-4 py-3 font-semibold">Ente</th><th class="px-4 py-3 font-semibold">Tessera</th><th class="px-4 py-3 font-semibold">Stagione</th><th class="px-4 py-3 font-semibold">Scade il</th><th class="px-4 py-3 font-semibold">Costo</th><th class="px-4 py-3 font-semibold">Stato</th><th v-if="canEdit" class="px-4 py-3"></th></tr>
                </thead>
                <tbody>
                    <tr v-if="!rows.length"><td colspan="8" class="px-4 py-6 text-center text-muted">Nessuna tessera registrata.</td></tr>
                    <tr v-for="r in rows" :key="r.id" class="border-t border-line">
                        <td class="px-4 py-3 font-semibold">{{ r.person }}</td>
                        <td class="px-4 py-3">{{ r.body_name }}</td>
                        <td class="px-4 py-3">{{ r.card_number }}<span v-if="r.card_type" class="block text-xs text-muted">{{ r.card_type }}</span></td>
                        <td class="px-4 py-3">{{ r.season }}</td>
                        <td class="whitespace-nowrap px-4 py-3">{{ date(r.expires_on) }}</td>
                        <td class="whitespace-nowrap px-4 py-3 tabular-nums">{{ eur(r.cost_cents) }}</td>
                        <td class="px-4 py-3 font-semibold" :class="tone(r.status)">{{ statuses.find((s) => s.value === r.status)?.label }}</td>
                        <td v-if="canEdit" class="px-4 py-3 text-right"><button type="button" class="text-accent hover:underline" @click="remove(r)">Togli</button></td>
                    </tr>
                </tbody>
            </table>
        </div>
    </AppLayout>
</template>
