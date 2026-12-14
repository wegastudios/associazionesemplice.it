<script setup>
import { Head, router, useForm } from '@inertiajs/vue3';
import { ref } from 'vue';
import AppLayout from '../../layouts/AppLayout.vue';

const props = defineProps({ conventions: Array, expiring: Number, categories: Array, audiences: Array, memberTypes: Array, filters: Object, canEdit: Boolean });

const base = '/gestionale/vita-associativa';
const editing = ref(null);
const blank = () => ({ name: '', category: '', benefit: '', terms: '', valid_from: '', valid_to: '', address: '', phone: '', email: '', website: '', audience: 'all', types: [], is_public: false, code: '' });
const form = useForm(blank());
const reset = () => { editing.value = null; form.defaults(blank()); form.reset(); form.clearErrors(); };
const edit = (c) => {
    editing.value = c.id;
    form.defaults({ name: c.name, category: c.category, benefit: c.benefit, terms: c.terms, valid_from: c.valid_from, valid_to: c.valid_to, address: c.address, phone: c.phone, email: c.email, website: c.website, audience: c.audience, types: [...c.types], is_public: c.is_public, code: c.code });
    form.reset();
    window.scrollTo({ top: 0, behavior: 'smooth' });
};
const save = () => (editing.value
    ? form.put(`${base}/convenzioni/${editing.value}`, { preserveScroll: true, onSuccess: reset })
    : form.post(`${base}/convenzioni`, { preserveScroll: true, onSuccess: reset }));
const act = (c, what, ask) => {
    if (!ask || window.confirm(ask)) router.post(`${base}/convenzioni/${c.id}/${what}`, {}, { preserveScroll: true });
};
const filter = (value) => router.get(`${base}/convenzioni`, { categoria: value }, { preserveState: true, replace: true });
const date = (d) => (d ? d.split('-').reverse().join('/') : '');

// Logo della convenzione (solo in modifica): un'immagine JPG, PNG o WebP, fino a 5 MB.
const logo = useForm({ image: null });
const logoInput = ref(null);
const editingConv = () => props.conventions.find((i) => i.id === editing.value) || null;
const sendLogo = () => logo.post(`${base}/convenzioni/${editing.value}/logo`, { forceFormData: true, preserveScroll: true, onSuccess: () => { logo.reset(); if (logoInput.value) logoInput.value.value = ''; } });
const dropLogo = () => router.post(`${base}/convenzioni/${editing.value}/logo/togli`, {}, { preserveScroll: true });

const catsText = ref(props.categories.join('\n'));
const saveCats = () => router.post(`${base}/convenzioni/categorie`, { categories: catsText.value }, { preserveScroll: true });
</script>

<template>
    <Head title="Convenzioni" />
    <AppLayout>
        <div class="mb-6">
            <h1 class="text-2xl font-bold">Convenzioni</h1>
            <p class="text-sm text-muted">Sconti e vantaggi di esercenti ed enti partner per i soci. Quelle scadute o archiviate non risultano valide.</p>
            <p v-if="expiring" class="mt-2 text-sm text-danger" role="alert">Convenzioni in scadenza entro 30 giorni: {{ expiring }}.</p>
        </div>

        <form v-if="canEdit" class="card mb-6 grid gap-3 p-4 sm:grid-cols-2 xl:grid-cols-4" @submit.prevent="save">
            <div class="sm:col-span-2">
                <label for="cv-name" class="mb-1 block text-sm font-semibold">Esercente o ente</label>
                <input id="cv-name" v-model="form.name" class="field w-full" maxlength="190" required />
            </div>
            <div>
                <label for="cv-cat" class="mb-1 block text-sm font-semibold">Categoria</label>
                <input id="cv-cat" v-model="form.category" class="field w-full" maxlength="80" list="cv-cats" />
                <datalist id="cv-cats"><option v-for="c in categories" :key="c" :value="c" /></datalist>
            </div>
            <div>
                <label for="cv-code" class="mb-1 block text-sm font-semibold">Codice sconto</label>
                <input id="cv-code" v-model="form.code" class="field w-full" maxlength="60" />
            </div>
            <div class="sm:col-span-2 xl:col-span-4">
                <label for="cv-benefit" class="mb-1 block text-sm font-semibold">Vantaggio</label>
                <input id="cv-benefit" v-model="form.benefit" class="field w-full" maxlength="500" placeholder="Per esempio: sconto del 10% sulla spesa" required />
            </div>
            <div class="sm:col-span-2 xl:col-span-4">
                <label for="cv-terms" class="mb-1 block text-sm font-semibold">Condizioni</label>
                <textarea id="cv-terms" v-model="form.terms" class="field w-full" rows="2" maxlength="3000"></textarea>
            </div>
            <div>
                <label for="cv-from" class="mb-1 block text-sm font-semibold">Valida dal</label>
                <input id="cv-from" v-model="form.valid_from" type="date" class="field w-full" />
            </div>
            <div>
                <label for="cv-to" class="mb-1 block text-sm font-semibold">Valida fino al</label>
                <input id="cv-to" v-model="form.valid_to" type="date" class="field w-full" />
            </div>
            <div>
                <label for="cv-aud" class="mb-1 block text-sm font-semibold">A chi spetta</label>
                <select id="cv-aud" v-model="form.audience" class="field w-full"><option v-for="a in audiences" :key="a.value" :value="a.value">{{ a.label }}</option></select>
            </div>
            <fieldset v-if="form.audience === 'types'">
                <legend class="mb-1 block text-sm font-semibold">Tipi di socio</legend>
                <label v-for="t in memberTypes" :key="t.value" class="mr-3 inline-flex items-center gap-1 text-sm"><input v-model="form.types" type="checkbox" :value="t.value" /> {{ t.label }}</label>
            </fieldset>
            <div>
                <label for="cv-addr" class="mb-1 block text-sm font-semibold">Indirizzo</label>
                <input id="cv-addr" v-model="form.address" class="field w-full" maxlength="190" />
            </div>
            <div>
                <label for="cv-tel" class="mb-1 block text-sm font-semibold">Telefono</label>
                <input id="cv-tel" v-model="form.phone" class="field w-full" maxlength="40" />
            </div>
            <div>
                <label for="cv-mail" class="mb-1 block text-sm font-semibold">Email</label>
                <input id="cv-mail" v-model="form.email" type="email" class="field w-full" maxlength="190" />
            </div>
            <div>
                <label for="cv-web" class="mb-1 block text-sm font-semibold">Sito</label>
                <input id="cv-web" v-model="form.website" class="field w-full" maxlength="190" placeholder="https://" />
            </div>
            <label class="inline-flex items-center gap-2 text-sm sm:col-span-2 xl:col-span-4"><input v-model="form.is_public" type="checkbox" /> Visibile anche a chi non è socio (per il sito pubblico, quando sarà attivo)</label>
            <p v-if="form.errors.form" class="text-sm text-danger sm:col-span-2 xl:col-span-4" role="alert">{{ form.errors.form }}</p>
            <div class="flex gap-3 sm:col-span-2 xl:col-span-4">
                <button type="submit" class="btn btn-primary" :disabled="form.processing">{{ editing ? 'Salva' : 'Registra la convenzione' }}</button>
                <button v-if="editing" type="button" class="btn btn-secondary" @click="reset">Annulla</button>
            </div>
        </form>

        <div v-if="canEdit && editing" class="card mb-6 flex flex-wrap items-end gap-3 p-4">
            <img v-if="editingConv()?.has_image" :src="`${base}/convenzioni/${editing}/logo`" alt="Logo" class="h-20 w-20 rounded object-cover" />
            <div>
                <label for="cv-logo" class="mb-1 block text-sm font-semibold">Logo</label>
                <input id="cv-logo" ref="logoInput" type="file" accept=".jpg,.jpeg,.png,.webp" class="field" @input="logo.image = $event.target.files[0]" />
            </div>
            <button type="button" class="btn btn-secondary" :disabled="!logo.image || logo.processing" @click="sendLogo">Carica il logo</button>
            <button v-if="editingConv()?.has_image" type="button" class="text-accent hover:underline" @click="dropLogo">Togli il logo</button>
            <p v-if="logo.errors.form" class="w-full text-sm text-danger" role="alert">{{ logo.errors.form }}</p>
        </div>

        <div class="mb-3 flex flex-wrap items-center gap-3 text-sm">
            <select class="field" aria-label="Categoria" :value="filters.category" @change="filter($event.target.value)">
                <option value="">Tutte le categorie</option><option v-for="c in categories" :key="c" :value="c">{{ c }}</option>
            </select>
            <a :href="`${base}/convenzioni.csv`" class="text-accent hover:underline">Elenco (CSV)</a>
        </div>

        <div class="card mb-6 overflow-x-auto">
            <table class="w-full text-sm">
                <thead class="text-left text-muted">
                    <tr><th class="px-4 py-3 font-semibold">Esercente</th><th class="px-4 py-3 font-semibold">Vantaggio</th><th class="px-4 py-3 font-semibold">Categoria</th><th class="px-4 py-3 font-semibold">Validità</th><th class="px-4 py-3 font-semibold">Situazione</th><th v-if="canEdit" class="px-4 py-3"></th></tr>
                </thead>
                <tbody>
                    <tr v-if="!conventions.length"><td colspan="6" class="px-4 py-6 text-center text-muted">Nessuna convenzione registrata.</td></tr>
                    <tr v-for="c in conventions" :key="c.id" class="border-t border-line">
                        <td class="px-4 py-3 font-semibold">{{ c.name }}<span v-if="c.code" class="block text-xs font-normal text-muted">Codice: {{ c.code }}</span></td>
                        <td class="px-4 py-3">{{ c.benefit }}</td>
                        <td class="px-4 py-3">{{ c.category }}</td>
                        <td class="whitespace-nowrap px-4 py-3">{{ c.valid_from ? date(c.valid_from) : '' }}{{ c.valid_from || c.valid_to ? ' – ' : '' }}{{ date(c.valid_to) }}</td>
                        <td class="px-4 py-3" :class="c.expiring ? 'text-danger' : ''">{{ c.status_label }}<span v-if="c.expiring"> (in scadenza)</span></td>
                        <td v-if="canEdit" class="whitespace-nowrap px-4 py-3 text-right">
                            <button type="button" class="text-accent hover:underline" @click="edit(c)">Modifica</button>
                            <button v-if="c.status !== 'archived'" type="button" class="ml-3 text-accent hover:underline" @click="act(c, 'archivia', `Archiviare «${c.name}»?`)">Archivia</button>
                            <button v-else type="button" class="ml-3 text-accent hover:underline" @click="act(c, 'ripristina')">Riporta in elenco</button>
                            <button v-if="c.status === 'active' && !c.announced" type="button" class="ml-3 text-accent hover:underline" @click="act(c, 'avvisa', `Mandare l'avviso email ai soci a cui spetta «${c.name}»? Si manda una volta sola.`)">Avvisa i soci</button>
                            <span v-else-if="c.announced" class="ml-3 text-xs text-muted">Soci avvisati</span>
                            <button type="button" class="ml-3 text-accent hover:underline" @click="act(c, 'togli', `Togliere «${c.name}»?`)">Togli</button>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>

        <form v-if="canEdit" class="card p-4" @submit.prevent="saveCats">
            <label for="cv-catlist" class="mb-1 block text-sm font-semibold">Categorie proposte (una per riga)</label>
            <textarea id="cv-catlist" v-model="catsText" class="field w-full" rows="4"></textarea>
            <button type="submit" class="btn btn-secondary mt-3">Salva le categorie</button>
        </form>
    </AppLayout>
</template>
