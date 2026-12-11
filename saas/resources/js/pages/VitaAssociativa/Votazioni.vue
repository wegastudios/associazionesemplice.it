<script setup>
import { Head, Link, useForm } from '@inertiajs/vue3';
import AppLayout from '../../layouts/AppLayout.vue';

defineProps({ rows: Array, kinds: Array, audiences: Array, activities: Array, canEdit: Boolean });

const form = useForm({ kind: 'vote', title: '', question: '', opens_at: '', closes_at: '', options: '', multiple: false, max_choices: 0, secret: false, show_results: false, notify: false, audience: 'members', activity_id: '' });
const create = () => form.post('/gestionale/vita-associativa/votazioni', { preserveScroll: true });
const when = (d) => (d ? d.split('T').map((p, i) => (i === 0 ? p.split('-').reverse().join('/') : p)).join(' ') : '');
</script>

<template>
    <Head title="Votazioni e sondaggi" />
    <AppLayout>
        <div class="mb-6">
            <h1 class="text-2xl font-bold">Votazioni e sondaggi</h1>
            <p class="text-sm text-muted">Un voto per persona. Nel voto segreto si registra chi ha votato ma non cosa. Dopo il primo voto restano modificabili solo titolo, testo e chiusura.</p>
        </div>

        <form v-if="canEdit" class="card mb-6 grid gap-3 p-4 sm:grid-cols-2 xl:grid-cols-4" @submit.prevent="create">
            <div>
                <label for="po-kind" class="mb-1 block text-sm font-semibold">Tipo</label>
                <select id="po-kind" v-model="form.kind" class="field w-full"><option v-for="k in kinds" :key="k.value" :value="k.value">{{ k.label }}</option></select>
            </div>
            <div>
                <label for="po-open" class="mb-1 block text-sm font-semibold">Si apre</label>
                <input id="po-open" v-model="form.opens_at" type="datetime-local" class="field w-full" required />
            </div>
            <div>
                <label for="po-close" class="mb-1 block text-sm font-semibold">Si chiude</label>
                <input id="po-close" v-model="form.closes_at" type="datetime-local" class="field w-full" required />
            </div>
            <div>
                <label for="po-aud" class="mb-1 block text-sm font-semibold">Chi risponde</label>
                <select id="po-aud" v-model="form.audience" class="field w-full"><option v-for="a in audiences" :key="a.value" :value="a.value">{{ a.label }}</option></select>
            </div>
            <div v-if="form.audience === 'activity'" class="sm:col-span-2">
                <label for="po-act" class="mb-1 block text-sm font-semibold">Attività</label>
                <select id="po-act" v-model="form.activity_id" class="field w-full"><option value="">—</option><option v-for="a in activities" :key="a.id" :value="a.id">{{ a.name }}</option></select>
            </div>
            <div class="sm:col-span-2 lg:col-span-4">
                <label for="po-title" class="mb-1 block text-sm font-semibold">Titolo</label>
                <input id="po-title" v-model="form.title" class="field w-full" maxlength="190" required />
            </div>
            <div class="sm:col-span-2">
                <label for="po-q" class="mb-1 block text-sm font-semibold">Testo</label>
                <textarea id="po-q" v-model="form.question" class="field w-full" rows="4" maxlength="3000"></textarea>
            </div>
            <div class="sm:col-span-2">
                <label for="po-opt" class="mb-1 block text-sm font-semibold">Risposte (una per riga)</label>
                <textarea id="po-opt" v-model="form.options" class="field w-full" rows="4"></textarea>
            </div>
            <div class="flex flex-wrap items-center gap-4 text-sm sm:col-span-2 lg:col-span-4">
                <label class="flex items-center gap-2"><input v-model="form.multiple" type="checkbox" /> Più risposte</label>
                <label v-if="form.multiple" class="flex items-center gap-2">al massimo <input v-model="form.max_choices" type="number" min="0" max="20" class="field w-20" /> (0 = senza limite)</label>
                <label class="flex items-center gap-2"><input v-model="form.secret" type="checkbox" /> Voto segreto</label>
                <label class="flex items-center gap-2"><input v-model="form.show_results" type="checkbox" /> Risultati ai soci a votazione chiusa</label>
                <label class="flex items-center gap-2"><input v-model="form.notify" type="checkbox" /> Avvisa i soci</label>
            </div>
            <p v-if="form.errors.form" class="text-sm text-danger sm:col-span-2 lg:col-span-4" role="alert">{{ form.errors.form }}</p>
            <div class="sm:col-span-2 lg:col-span-4"><button type="submit" class="btn btn-primary" :disabled="form.processing">Crea</button></div>
        </form>

        <div class="card overflow-x-auto">
            <table class="w-full text-sm">
                <thead class="text-left text-muted">
                    <tr><th class="px-4 py-3 font-semibold">Si apre</th><th class="px-4 py-3 font-semibold">Titolo</th><th class="px-4 py-3 font-semibold">Tipo</th><th class="px-4 py-3 font-semibold">Si chiude</th><th class="px-4 py-3 font-semibold">Stato</th></tr>
                </thead>
                <tbody>
                    <tr v-if="!rows.length"><td colspan="5" class="px-4 py-6 text-center text-muted">Nessuna votazione o sondaggio.</td></tr>
                    <tr v-for="r in rows" :key="r.id" class="border-t border-line">
                        <td class="whitespace-nowrap px-4 py-3">{{ when(r.opens_at) }}</td>
                        <td class="px-4 py-3 font-semibold"><Link :href="`/gestionale/vita-associativa/votazioni/${r.id}`" class="text-accent hover:underline">{{ r.title }}</Link><span v-if="r.secret" class="ml-2 text-xs font-normal text-muted">segreto</span></td>
                        <td class="px-4 py-3">{{ r.kind_label }}</td>
                        <td class="whitespace-nowrap px-4 py-3">{{ when(r.closes_at) }}</td>
                        <td class="px-4 py-3">{{ r.status_label }}</td>
                    </tr>
                </tbody>
            </table>
        </div>
    </AppLayout>
</template>
