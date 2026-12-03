<script setup>
import { Head, router, useForm } from '@inertiajs/vue3';
import AppLayout from '../../layouts/AppLayout.vue';
import PersonPicker from '../../components/PersonPicker.vue';

const props = defineProps({ rows: Array, counts: Object, labels: Object, canEdit: Boolean });

const form = useForm({ person_id: '', company: '', policy_no: '', valid_from: '', valid_to: '', notes: '' });
const add = () => form.post('/gestionale/sport/assicurazioni', { preserveScroll: true, onSuccess: () => form.reset() });
const remove = (r) => {
    if (window.confirm(`Togliere la polizza di ${r.name}?`)) {
        router.post(`/gestionale/sport/assicurazioni/${r.policy.id}/togli`, {}, { preserveScroll: true });
    }
};
const date = (d) => (d ? d.split('-').reverse().join('/') : '');
const tone = (s) => ({ valid: 'text-ok', expiring: 'text-warn-ink', expired: 'text-danger', none: 'text-danger' })[s] ?? '';
</script>

<template>
    <Head title="Assicurazioni dei volontari" />
    <AppLayout>
        <div class="mb-6">
            <h1 class="text-2xl font-bold">Assicurazioni dei volontari</h1>
            <p class="text-sm text-muted">Il registro delle polizze: per ogni volontario la copertura che dura di più e se è in regola.</p>
        </div>

        <section class="mb-6 grid gap-3 sm:grid-cols-4" aria-label="Riepilogo">
            <div v-for="(label, key) in labels" :key="key" class="card p-4">
                <p class="text-sm text-muted">{{ label }}</p>
                <p class="text-xl font-bold tabular-nums" :class="tone(key)">{{ counts[key] }}</p>
            </div>
        </section>

        <form v-if="canEdit" class="card mb-6 grid gap-3 p-4 sm:grid-cols-2 lg:grid-cols-3" @submit.prevent="add">
            <div class="sm:col-span-2 lg:col-span-3">
                <label for="ins-person" class="mb-1 block text-sm font-semibold">Socio</label>
                <PersonPicker id="ins-person" v-model="form.person_id" />
            </div>
            <div>
                <label for="ins-company" class="mb-1 block text-sm font-semibold">Compagnia</label>
                <input id="ins-company" v-model="form.company" class="field w-full" maxlength="120" required />
            </div>
            <div>
                <label for="ins-no" class="mb-1 block text-sm font-semibold">Numero polizza</label>
                <input id="ins-no" v-model="form.policy_no" class="field w-full" maxlength="80" />
            </div>
            <div>
                <label for="ins-notes" class="mb-1 block text-sm font-semibold">Note</label>
                <input id="ins-notes" v-model="form.notes" class="field w-full" maxlength="255" />
            </div>
            <div>
                <label for="ins-from" class="mb-1 block text-sm font-semibold">Dal</label>
                <input id="ins-from" v-model="form.valid_from" type="date" class="field w-full" required />
            </div>
            <div>
                <label for="ins-to" class="mb-1 block text-sm font-semibold">Al</label>
                <input id="ins-to" v-model="form.valid_to" type="date" class="field w-full" required />
            </div>
            <p v-if="form.errors.form" class="text-sm text-danger sm:col-span-2 lg:col-span-3" role="alert">{{ form.errors.form }}</p>
            <div class="sm:col-span-2 lg:col-span-3">
                <button type="submit" class="btn btn-primary" :disabled="form.processing || !form.person_id">Registra polizza</button>
            </div>
        </form>

        <div class="card overflow-x-auto">
            <table class="w-full text-sm">
                <thead class="text-left text-muted">
                    <tr><th class="px-4 py-3 font-semibold">Volontario</th><th class="px-4 py-3 font-semibold">Compagnia</th><th class="px-4 py-3 font-semibold">Polizza</th><th class="px-4 py-3 font-semibold">Copertura</th><th class="px-4 py-3 font-semibold">Stato</th><th v-if="canEdit" class="px-4 py-3"></th></tr>
                </thead>
                <tbody>
                    <tr v-if="!rows.length"><td colspan="6" class="px-4 py-6 text-center text-muted">Nessun volontario.</td></tr>
                    <tr v-for="r in rows" :key="r.person_id" class="border-t border-line">
                        <td class="px-4 py-3 font-semibold">{{ r.name }}</td>
                        <td class="px-4 py-3">{{ r.policy?.company }}</td>
                        <td class="px-4 py-3">{{ r.policy?.policy_no }}</td>
                        <td class="whitespace-nowrap px-4 py-3">{{ r.policy ? `${date(r.policy.valid_from)} – ${date(r.policy.valid_to)}` : '' }}</td>
                        <td class="px-4 py-3 font-semibold" :class="tone(r.status)">{{ labels[r.status] }}</td>
                        <td v-if="canEdit" class="px-4 py-3 text-right"><button v-if="r.policy" type="button" class="text-accent hover:underline" @click="remove(r)">Togli</button></td>
                    </tr>
                </tbody>
            </table>
        </div>
    </AppLayout>
</template>
