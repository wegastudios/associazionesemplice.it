<script setup>
import { Head, router, useForm } from '@inertiajs/vue3';
import { ref } from 'vue';
import AppLayout from '../../layouts/AppLayout.vue';

const props = defineProps({ documents: Array, categories: Array, visibilities: Array, filters: Object, canEdit: Boolean });

const base = '/gestionale/vita-associativa';
const editing = ref(null);
const blank = () => ({ title: '', category: '', doc_date: '', visibility: 'staff', description: '', file: null });
const form = useForm(blank());
const fileInput = ref(null);
const reset = () => { editing.value = null; form.defaults(blank()); form.reset(); form.clearErrors(); if (fileInput.value) fileInput.value.value = ''; };
const edit = (d) => {
    editing.value = d.id;
    form.defaults({ title: d.title, category: d.category, doc_date: d.doc_date, visibility: d.visibility, description: d.description, file: null });
    form.reset();
    window.scrollTo({ top: 0, behavior: 'smooth' });
};
// Un modulo con file viaggia sempre in POST (anche per modificare).
const save = () => form.post(editing.value ? `${base}/documenti/${editing.value}` : `${base}/documenti`, { forceFormData: true, preserveScroll: true, onSuccess: reset });
const remove = (d) => {
    if (window.confirm(`Togliere «${d.title}»? Il file viene cancellato.`)) router.post(`${base}/documenti/${d.id}/togli`, {}, { preserveScroll: true });
};
const filter = (value) => router.get(`${base}/documenti`, { categoria: value }, { preserveState: true, replace: true });
const date = (d) => (d ? d.split('-').reverse().join('/') : '');
</script>

<template>
    <Head title="Documenti" />
    <AppLayout>
        <div class="mb-6">
            <h1 class="text-2xl font-bold">Documenti</h1>
            <p class="text-sm text-muted">Statuto, regolamenti, verbali firmati e moduli. I file sono conservati cifrati e si aprono solo da qui. «Soci» e «Pubblico» avranno effetto con l'area soci e con il sito; per ora li legge solo la segreteria.</p>
        </div>

        <form v-if="canEdit" class="card mb-6 grid gap-3 p-4 sm:grid-cols-2 lg:grid-cols-4" @submit.prevent="save">
            <div class="sm:col-span-2">
                <label for="dc-title" class="mb-1 block text-sm font-semibold">Titolo</label>
                <input id="dc-title" v-model="form.title" class="field w-full" maxlength="190" required />
            </div>
            <div>
                <label for="dc-cat" class="mb-1 block text-sm font-semibold">Categoria</label>
                <input id="dc-cat" v-model="form.category" class="field w-full" maxlength="80" list="dc-cats" />
                <datalist id="dc-cats"><option v-for="c in categories" :key="c" :value="c" /></datalist>
            </div>
            <div>
                <label for="dc-date" class="mb-1 block text-sm font-semibold">Data del documento</label>
                <input id="dc-date" v-model="form.doc_date" type="date" class="field w-full" />
            </div>
            <div>
                <label for="dc-vis" class="mb-1 block text-sm font-semibold">Chi lo vede</label>
                <select id="dc-vis" v-model="form.visibility" class="field w-full"><option v-for="v in visibilities" :key="v.value" :value="v.value">{{ v.label }}</option></select>
            </div>
            <div class="sm:col-span-2">
                <label for="dc-desc" class="mb-1 block text-sm font-semibold">Descrizione</label>
                <input id="dc-desc" v-model="form.description" class="field w-full" maxlength="255" />
            </div>
            <div>
                <label for="dc-file" class="mb-1 block text-sm font-semibold">{{ editing ? 'Nuovo file (se vuoi sostituirlo)' : 'File' }}</label>
                <input id="dc-file" ref="fileInput" type="file" class="field w-full" accept=".pdf,.jpg,.jpeg,.png,.webp,.txt,.doc,.docx,.odt,.xls,.xlsx,.ods" :required="!editing" @input="form.file = $event.target.files[0]" />
                <span class="text-xs text-muted">PDF, foto, testi e fogli, fino a 10 MB.</span>
            </div>
            <p v-if="form.errors.form" class="text-sm text-danger sm:col-span-2 lg:col-span-4" role="alert">{{ form.errors.form }}</p>
            <div class="flex gap-3 sm:col-span-2 lg:col-span-4">
                <button type="submit" class="btn btn-primary" :disabled="form.processing">{{ editing ? 'Salva' : 'Carica il documento' }}</button>
                <button v-if="editing" type="button" class="btn btn-secondary" @click="reset">Annulla</button>
            </div>
        </form>

        <div class="mb-3 flex flex-wrap items-center gap-3 text-sm">
            <select class="field" aria-label="Categoria" :value="filters.category" @change="filter($event.target.value)">
                <option value="">Tutte le categorie</option><option v-for="c in categories" :key="c" :value="c">{{ c }}</option>
            </select>
            <a :href="`${base}/documenti.csv`" class="text-accent hover:underline">Elenco (CSV)</a>
        </div>

        <div class="card overflow-x-auto">
            <table class="w-full text-sm">
                <thead class="text-left text-muted">
                    <tr><th class="px-4 py-3 font-semibold">Documento</th><th class="px-4 py-3 font-semibold">Categoria</th><th class="px-4 py-3 font-semibold">Data</th><th class="px-4 py-3 font-semibold">Chi lo vede</th><th class="px-4 py-3 font-semibold">File</th><th class="px-4 py-3"></th></tr>
                </thead>
                <tbody>
                    <tr v-if="!documents.length"><td colspan="6" class="px-4 py-6 text-center text-muted">Nessun documento caricato.</td></tr>
                    <tr v-for="d in documents" :key="d.id" class="border-t border-line">
                        <td class="px-4 py-3 font-semibold">{{ d.title }}<span v-if="d.description" class="block text-xs font-normal text-muted">{{ d.description }}</span></td>
                        <td class="px-4 py-3">{{ d.category }}</td>
                        <td class="whitespace-nowrap px-4 py-3">{{ date(d.doc_date) }}</td>
                        <td class="px-4 py-3">{{ d.visibility_label }}</td>
                        <td class="px-4 py-3">{{ d.file_name }} <span class="text-xs text-muted">({{ d.size }})</span></td>
                        <td class="whitespace-nowrap px-4 py-3 text-right">
                            <a :href="`${base}/documenti/${d.id}/apri`" class="text-accent hover:underline" target="_blank" rel="noopener">Apri</a>
                            <template v-if="canEdit">
                                <button type="button" class="ml-3 text-accent hover:underline" @click="edit(d)">Modifica</button>
                                <button type="button" class="ml-3 text-accent hover:underline" @click="remove(d)">Togli</button>
                            </template>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>
    </AppLayout>
</template>
