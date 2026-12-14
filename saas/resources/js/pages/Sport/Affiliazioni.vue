<script setup>
import { Head, router, useForm } from '@inertiajs/vue3';
import { ref } from 'vue';
import AppLayout from '../../layouts/AppLayout.vue';

const props = defineProps({ rows: Array, bodies: Array, statuses: Array, filters: Object, defaultSeason: String, reminders: Boolean, canEdit: Boolean });
const setReminders = (e) => router.post('/gestionale/sport/promemoria', { on: e.target.checked ? 1 : 0 }, { preserveScroll: true });

const editing = ref(null);
const blank = () => ({ body: 'coni', body_label: '', code: '', disciplines: '', season: props.defaultSeason, expires_on: '', cost: '' });
const form = useForm(blank());

const filter = (key, value) => router.get('/gestionale/sport/affiliazioni', { ente: props.filters.body, stato: props.filters.status, [key]: value }, { preserveState: true, replace: true });
const reset = () => { editing.value = null; form.defaults(blank()); form.reset(); form.clearErrors(); };
const edit = (r) => {
    editing.value = r.id;
    form.defaults({ body: r.body, body_label: r.body === 'other' ? r.body_name : '', code: r.code, disciplines: r.disciplines, season: r.season, expires_on: r.expires_on ?? '', cost: r.cost_cents === null ? '' : (r.cost_cents / 100).toFixed(2).replace('.', ',') });
    form.reset();
};
const save = () => (editing.value
    ? form.put(`/gestionale/sport/affiliazioni/${editing.value}`, { preserveScroll: true, onSuccess: reset })
    : form.post('/gestionale/sport/affiliazioni', { preserveScroll: true, onSuccess: reset }));
const remove = (r) => {
    if (window.confirm(`Togliere l’affiliazione ${r.body_name} ${r.season}?`)) {
        router.post(`/gestionale/sport/affiliazioni/${r.id}/togli`, {}, { preserveScroll: true });
    }
};
const eur = (c) => (c === null ? '' : `${(c / 100).toFixed(2).replace('.', ',')} €`);
const date = (d) => (d ? d.split('-').reverse().join('/') : 'senza scadenza');
const tone = (s) => ({ valid: 'text-ok', expiring: 'text-warn-ink', expired: 'text-danger' })[s] ?? '';
</script>

<template>
    <Head title="Affiliazioni" />
    <AppLayout>
        <div class="mb-6">
            <h1 class="text-2xl font-bold">Affiliazioni</h1>
            <p class="text-sm text-muted">L’affiliazione dell’associazione al CONI/RAS e agli enti di promozione sportiva: codice, stagione, scadenza e costo.</p>
            <label v-if="canEdit" class="mt-3 flex items-center gap-2 text-sm">
                <input type="checkbox" :checked="reminders" @change="setReminders" />
                Scrivimi un’email quando un’affiliazione o una tessera sta per scadere o è scaduta (una volta per scadenza, all’email della segreteria)
            </label>
        </div>

        <form v-if="canEdit" class="card mb-6 grid gap-3 p-4 sm:grid-cols-2 xl:grid-cols-4" @submit.prevent="save">
            <div>
                <label for="aff-body" class="mb-1 block text-sm font-semibold">Ente</label>
                <select id="aff-body" v-model="form.body" class="field w-full"><option v-for="b in bodies" :key="b.value" :value="b.value">{{ b.label }}</option></select>
            </div>
            <div v-if="form.body === 'other'">
                <label for="aff-label" class="mb-1 block text-sm font-semibold">Nome dell’ente</label>
                <input id="aff-label" v-model="form.body_label" class="field w-full" maxlength="80" />
            </div>
            <div>
                <label for="aff-code" class="mb-1 block text-sm font-semibold">Codice di affiliazione</label>
                <input id="aff-code" v-model="form.code" class="field w-full" maxlength="60" required />
            </div>
            <div>
                <label for="aff-season" class="mb-1 block text-sm font-semibold">Stagione</label>
                <input id="aff-season" v-model="form.season" class="field w-full" placeholder="2025/2026" required />
            </div>
            <div>
                <label for="aff-exp" class="mb-1 block text-sm font-semibold">Scade il</label>
                <input id="aff-exp" v-model="form.expires_on" type="date" class="field w-full" />
            </div>
            <div>
                <label for="aff-cost" class="mb-1 block text-sm font-semibold">Costo (€)</label>
                <input id="aff-cost" v-model="form.cost" class="field w-full" inputmode="decimal" placeholder="150,00" />
            </div>
            <div class="sm:col-span-2">
                <label for="aff-disc" class="mb-1 block text-sm font-semibold">Discipline</label>
                <input id="aff-disc" v-model="form.disciplines" class="field w-full" maxlength="190" />
            </div>
            <p v-if="form.errors.form" class="text-sm text-danger sm:col-span-2 lg:col-span-4" role="alert">{{ form.errors.form }}</p>
            <div class="flex items-end gap-3 sm:col-span-2 lg:col-span-4">
                <button type="submit" class="btn btn-primary" :disabled="form.processing">{{ editing ? 'Salva' : 'Aggiungi affiliazione' }}</button>
                <button v-if="editing" type="button" class="btn btn-secondary" @click="reset">Annulla</button>
            </div>
        </form>

        <div class="mb-3 flex flex-wrap gap-3 text-sm">
            <select class="field" aria-label="Ente" :value="filters.body" @change="filter('ente', $event.target.value)">
                <option value="">Tutti gli enti</option><option v-for="b in bodies" :key="b.value" :value="b.value">{{ b.label }}</option>
            </select>
            <select class="field" aria-label="Stato" :value="filters.status" @change="filter('stato', $event.target.value)">
                <option value="">Tutti gli stati</option><option v-for="s in statuses" :key="s.value" :value="s.value">{{ s.label }}</option>
            </select>
        </div>

        <div class="card overflow-x-auto">
            <table class="w-full text-sm">
                <thead class="text-left text-muted">
                    <tr><th class="px-4 py-3 font-semibold">Ente</th><th class="px-4 py-3 font-semibold">Codice</th><th class="px-4 py-3 font-semibold">Stagione</th><th class="px-4 py-3 font-semibold">Scadenza</th><th class="px-4 py-3 font-semibold">Costo</th><th class="px-4 py-3 font-semibold">Stato</th><th v-if="canEdit" class="px-4 py-3"></th></tr>
                </thead>
                <tbody>
                    <tr v-if="!rows.length"><td colspan="7" class="px-4 py-6 text-center text-muted">Nessuna affiliazione registrata.</td></tr>
                    <tr v-for="r in rows" :key="r.id" class="border-t border-line">
                        <td class="px-4 py-3 font-semibold">{{ r.body_name }}<span v-if="r.disciplines" class="block text-xs font-normal text-muted">{{ r.disciplines }}</span></td>
                        <td class="px-4 py-3">{{ r.code }}</td>
                        <td class="px-4 py-3">{{ r.season }}</td>
                        <td class="whitespace-nowrap px-4 py-3">{{ date(r.expires_on) }}</td>
                        <td class="whitespace-nowrap px-4 py-3 tabular-nums">{{ eur(r.cost_cents) }}</td>
                        <td class="px-4 py-3 font-semibold" :class="tone(r.status)">{{ statuses.find((s) => s.value === r.status)?.label }}</td>
                        <td v-if="canEdit" class="whitespace-nowrap px-4 py-3 text-right">
                            <button type="button" class="text-accent hover:underline" @click="edit(r)">Modifica</button>
                            <button type="button" class="ml-3 text-accent hover:underline" @click="remove(r)">Togli</button>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>
    </AppLayout>
</template>
