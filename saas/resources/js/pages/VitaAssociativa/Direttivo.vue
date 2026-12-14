<script setup>
import { Head, router, useForm } from '@inertiajs/vue3';
import PersonPicker from '../../components/PersonPicker.vue';
import AppLayout from '../../layouts/AppLayout.vue';

const props = defineProps({ roster: Array, roles: Array, councillors: Number, canEdit: Boolean });

const form = useForm({ person_id: '', role: 'president' });
const seats = useForm({ councillors: props.councillors });
const assign = () => form.post('/gestionale/vita-associativa/direttivo', { preserveScroll: true, onSuccess: () => form.reset() });
const saveSeats = () => seats.post('/gestionale/vita-associativa/direttivo/posti', { preserveScroll: true });
const remove = (r) => {
    if (window.confirm(`Togliere la carica di ${r.role_label.toLowerCase()} a ${r.name}?`)) {
        router.post(`/gestionale/vita-associativa/direttivo/${r.person_id}/togli`, {}, { preserveScroll: true });
    }
};
</script>

<template>
    <Head title="Consiglio direttivo" />
    <AppLayout>
        <div class="mb-6">
            <h1 class="text-2xl font-bold">Consiglio direttivo</h1>
            <p class="text-sm text-muted">Un presidente, un vicepresidente e i consiglieri. Possono avere una carica solo i soci fondatori e ordinari in regola con la tessera.</p>
        </div>

        <form v-if="canEdit" class="card mb-6 grid gap-3 p-4 sm:grid-cols-2" @submit.prevent="assign">
            <div>
                <label for="board-person" class="mb-1 block text-sm font-semibold">Socio</label>
                <PersonPicker id="board-person" v-model="form.person_id" />
            </div>
            <div>
                <label for="board-role" class="mb-1 block text-sm font-semibold">Carica</label>
                <select id="board-role" v-model="form.role" class="field w-full"><option v-for="r in roles" :key="r.value" :value="r.value">{{ r.label }}</option></select>
            </div>
            <p v-if="form.errors.form" class="text-sm text-danger sm:col-span-2" role="alert">{{ form.errors.form }}</p>
            <div class="sm:col-span-2"><button type="submit" class="btn btn-primary" :disabled="form.processing || !form.person_id">Assegna la carica</button></div>
        </form>

        <div class="card mb-6 overflow-x-auto">
            <table class="w-full text-sm">
                <thead class="text-left text-muted">
                    <tr><th class="px-4 py-3 font-semibold">Carica</th><th class="px-4 py-3 font-semibold">Socio</th><th v-if="canEdit" class="px-4 py-3"></th></tr>
                </thead>
                <tbody>
                    <tr v-if="!roster.length"><td colspan="3" class="px-4 py-6 text-center text-muted">Nessuna carica assegnata.</td></tr>
                    <tr v-for="r in roster" :key="r.person_id" class="border-t border-line">
                        <td class="px-4 py-3 font-semibold">{{ r.role_label }}</td>
                        <td class="px-4 py-3">{{ r.name }}<span v-if="!r.in_good_standing" class="block text-xs text-danger">Tessera non in regola</span></td>
                        <td v-if="canEdit" class="px-4 py-3 text-right"><button type="button" class="text-accent hover:underline" @click="remove(r)">Togli</button></td>
                    </tr>
                </tbody>
            </table>
        </div>

        <form v-if="canEdit" class="card flex flex-wrap items-end gap-3 p-4" @submit.prevent="saveSeats">
            <div>
                <label for="board-seats" class="mb-1 block text-sm font-semibold">Quanti consiglieri</label>
                <input id="board-seats" v-model="seats.councillors" type="number" min="0" max="30" class="field" required />
            </div>
            <button type="submit" class="btn btn-secondary" :disabled="seats.processing">Salva</button>
            <p v-if="seats.errors.form" class="text-sm text-danger" role="alert">{{ seats.errors.form }}</p>
        </form>
    </AppLayout>
</template>
