<script setup>
import { Head, router, useForm } from '@inertiajs/vue3';
import { ref } from 'vue';
import AppLayout from '../../layouts/AppLayout.vue';

const props = defineProps({ rows: Array, kinds: Array, years: Array, filters: Object, canEdit: Boolean });

const editing = ref(null);
const blank = () => ({ kind: 'assembly', meeting_date: '', place: '', title: '', attendees: '', agenda: '', body: '', approved_on: '' });
const form = useForm(blank());

const filter = (key, value) => router.get('/gestionale/vita-associativa/verbali', { tipo: props.filters.kind, anno: props.filters.year ?? '', [key]: value }, { preserveState: true, replace: true });
const reset = () => { editing.value = null; form.defaults(blank()); form.reset(); form.clearErrors(); };
const edit = (r) => {
    editing.value = r.id;
    form.defaults({ kind: r.kind, meeting_date: r.meeting_date, place: r.place, title: r.title, attendees: r.attendees, agenda: r.agenda, body: r.body, approved_on: r.approved_on ?? '' });
    form.reset();
    window.scrollTo({ top: 0, behavior: 'smooth' });
};
const save = () => (editing.value
    ? form.put(`/gestionale/vita-associativa/verbali/${editing.value}`, { preserveScroll: true, onSuccess: reset })
    : form.post('/gestionale/vita-associativa/verbali', { preserveScroll: true, onSuccess: reset }));
const remove = (r) => {
    if (window.confirm(`Togliere dal libro il verbale ${r.number} «${r.title}»? Il numero non verrà riusato.`)) {
        router.post(`/gestionale/vita-associativa/verbali/${r.id}/togli`, {}, { preserveScroll: true });
    }
};
const date = (d) => (d ? d.split('-').reverse().join('/') : '');
</script>

<template>
    <Head title="Libro dei verbali" />
    <AppLayout>
        <div class="mb-6">
            <h1 class="text-2xl font-bold">Libro dei verbali</h1>
            <p class="text-sm text-muted">I verbali delle assemblee dei soci e del consiglio direttivo, numerati per tipo e anno (1/2026, 2/2026…). Il numero si assegna una volta sola e non cambia. Un verbale di un anno fiscale chiuso non si modifica più.</p>
        </div>

        <form v-if="canEdit" class="card mb-6 grid gap-3 p-4 sm:grid-cols-2 xl:grid-cols-4" @submit.prevent="save">
            <div>
                <label for="min-kind" class="mb-1 block text-sm font-semibold">Riunione</label>
                <select id="min-kind" v-model="form.kind" class="field w-full"><option v-for="k in kinds" :key="k.value" :value="k.value">{{ k.label }}</option></select>
            </div>
            <div>
                <label for="min-date" class="mb-1 block text-sm font-semibold">Data</label>
                <input id="min-date" v-model="form.meeting_date" type="date" class="field w-full" required />
            </div>
            <div>
                <label for="min-place" class="mb-1 block text-sm font-semibold">Luogo</label>
                <input id="min-place" v-model="form.place" class="field w-full" maxlength="190" />
            </div>
            <div>
                <label for="min-appr" class="mb-1 block text-sm font-semibold">Approvato il</label>
                <input id="min-appr" v-model="form.approved_on" type="date" class="field w-full" />
            </div>
            <div class="sm:col-span-2 xl:col-span-4">
                <label for="min-title" class="mb-1 block text-sm font-semibold">Titolo</label>
                <input id="min-title" v-model="form.title" class="field w-full" maxlength="190" required placeholder="Approvazione del rendiconto" />
            </div>
            <div class="sm:col-span-2">
                <label for="min-att" class="mb-1 block text-sm font-semibold">Presenti</label>
                <textarea id="min-att" v-model="form.attendees" class="field w-full" rows="3" maxlength="5000"></textarea>
            </div>
            <div class="sm:col-span-2">
                <label for="min-agenda" class="mb-1 block text-sm font-semibold">Ordine del giorno</label>
                <textarea id="min-agenda" v-model="form.agenda" class="field w-full" rows="3" maxlength="5000"></textarea>
            </div>
            <div class="sm:col-span-2 xl:col-span-4">
                <label for="min-body" class="mb-1 block text-sm font-semibold">Testo del verbale</label>
                <textarea id="min-body" v-model="form.body" class="field w-full" rows="8" maxlength="60000" required></textarea>
            </div>
            <p v-if="form.errors.form" class="text-sm text-danger sm:col-span-2 xl:col-span-4" role="alert">{{ form.errors.form }}</p>
            <div class="flex items-end gap-3 sm:col-span-2 xl:col-span-4">
                <button type="submit" class="btn btn-primary" :disabled="form.processing">{{ editing ? 'Salva' : 'Registra il verbale' }}</button>
                <button v-if="editing" type="button" class="btn btn-secondary" @click="reset">Annulla</button>
            </div>
        </form>

        <div class="mb-3 flex flex-wrap gap-3 text-sm">
            <select class="field" aria-label="Riunione" :value="filters.kind" @change="filter('tipo', $event.target.value)">
                <option value="">Tutte le riunioni</option><option v-for="k in kinds" :key="k.value" :value="k.value">{{ k.label }}</option>
            </select>
            <select class="field" aria-label="Anno" :value="filters.year ?? ''" @change="filter('anno', $event.target.value)">
                <option value="">Tutti gli anni</option><option v-for="y in years" :key="y" :value="y">{{ y }}</option>
            </select>
        </div>

        <div class="card overflow-x-auto">
            <table class="w-full text-sm">
                <thead class="text-left text-muted">
                    <tr><th class="px-4 py-3 font-semibold">N.</th><th class="px-4 py-3 font-semibold">Data</th><th class="px-4 py-3 font-semibold">Riunione</th><th class="px-4 py-3 font-semibold">Titolo</th><th class="px-4 py-3 font-semibold">Approvato</th><th v-if="canEdit" class="px-4 py-3"></th></tr>
                </thead>
                <tbody>
                    <tr v-if="!rows.length"><td colspan="6" class="px-4 py-6 text-center text-muted">Nessun verbale nel libro.</td></tr>
                    <tr v-for="r in rows" :key="r.id" class="border-t border-line">
                        <td class="whitespace-nowrap px-4 py-3 font-semibold tabular-nums">{{ r.number }}</td>
                        <td class="whitespace-nowrap px-4 py-3">{{ date(r.meeting_date) }}</td>
                        <td class="px-4 py-3">{{ r.kind_label }}</td>
                        <td class="px-4 py-3 font-semibold">{{ r.title }}<span v-if="r.place" class="block text-xs font-normal text-muted">{{ r.place }}</span></td>
                        <td class="whitespace-nowrap px-4 py-3">{{ date(r.approved_on) || '—' }}</td>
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
