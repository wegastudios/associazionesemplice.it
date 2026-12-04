<script setup>
import { Head, Link, useForm } from '@inertiajs/vue3';
import AppLayout from '../../layouts/AppLayout.vue';

defineProps({ rows: Array, kinds: Array, canEdit: Boolean });

const form = useForm({ kind: 'ordinary', title: '', first_call_at: '', second_call_at: '', place: '', agenda: '' });
const create = () => form.post('/gestionale/vita-associativa/assemblee', { preserveScroll: true });
const when = (d) => (d ? d.replace('T', ' ').split(' ').map((p, i) => (i === 0 ? p.split('-').reverse().join('/') : p)).join(' alle ') : '');
</script>

<template>
    <Head title="Assemblee" />
    <AppLayout>
        <div class="mb-6">
            <h1 class="text-2xl font-bold">Assemblee</h1>
            <p class="text-sm text-muted">Convocazione per email ai soci con diritto di voto, presenze, deleghe, numero legale e verbale. Un'assemblea di un anno fiscale chiuso non si modifica più.</p>
        </div>

        <form v-if="canEdit" class="card mb-6 grid gap-3 p-4 sm:grid-cols-2 lg:grid-cols-4" @submit.prevent="create">
            <div>
                <label for="as-kind" class="mb-1 block text-sm font-semibold">Tipo</label>
                <select id="as-kind" v-model="form.kind" class="field w-full"><option v-for="k in kinds" :key="k.value" :value="k.value">{{ k.label }}</option></select>
            </div>
            <div>
                <label for="as-first" class="mb-1 block text-sm font-semibold">Prima convocazione</label>
                <input id="as-first" v-model="form.first_call_at" type="datetime-local" class="field w-full" required />
            </div>
            <div>
                <label for="as-second" class="mb-1 block text-sm font-semibold">Seconda convocazione</label>
                <input id="as-second" v-model="form.second_call_at" type="datetime-local" class="field w-full" />
            </div>
            <div>
                <label for="as-place" class="mb-1 block text-sm font-semibold">Luogo</label>
                <input id="as-place" v-model="form.place" class="field w-full" maxlength="190" />
            </div>
            <div class="sm:col-span-2 lg:col-span-4">
                <label for="as-title" class="mb-1 block text-sm font-semibold">Titolo</label>
                <input id="as-title" v-model="form.title" class="field w-full" maxlength="190" required placeholder="Assemblea ordinaria dei soci" />
            </div>
            <div class="sm:col-span-2 lg:col-span-4">
                <label for="as-agenda" class="mb-1 block text-sm font-semibold">Ordine del giorno</label>
                <textarea id="as-agenda" v-model="form.agenda" class="field w-full" rows="4" maxlength="5000"></textarea>
            </div>
            <p v-if="form.errors.form" class="text-sm text-danger sm:col-span-2 lg:col-span-4" role="alert">{{ form.errors.form }}</p>
            <div class="sm:col-span-2 lg:col-span-4">
                <button type="submit" class="btn btn-primary" :disabled="form.processing">Crea l'assemblea in bozza</button>
            </div>
        </form>

        <div class="card overflow-x-auto">
            <table class="w-full text-sm">
                <thead class="text-left text-muted">
                    <tr><th class="px-4 py-3 font-semibold">Prima convocazione</th><th class="px-4 py-3 font-semibold">Titolo</th><th class="px-4 py-3 font-semibold">Tipo</th><th class="px-4 py-3 font-semibold">Stato</th></tr>
                </thead>
                <tbody>
                    <tr v-if="!rows.length"><td colspan="4" class="px-4 py-6 text-center text-muted">Nessuna assemblea nel registro.</td></tr>
                    <tr v-for="r in rows" :key="r.id" class="border-t border-line">
                        <td class="whitespace-nowrap px-4 py-3">{{ when(r.first_call_at) }}</td>
                        <td class="px-4 py-3 font-semibold"><Link :href="`/gestionale/vita-associativa/assemblee/${r.id}`" class="text-accent hover:underline">{{ r.title }}</Link></td>
                        <td class="px-4 py-3">{{ r.kind_label }}</td>
                        <td class="px-4 py-3">{{ r.status_label }}</td>
                    </tr>
                </tbody>
            </table>
        </div>
    </AppLayout>
</template>
