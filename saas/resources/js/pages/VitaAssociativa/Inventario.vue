<script setup>
import { Head, router, useForm } from '@inertiajs/vue3';
import { ref } from 'vue';
import AppLayout from '../../layouts/AppLayout.vue';

const props = defineProps({ items: Array, loans: Array, overdue: Number, categories: Array, states: Array, people: Array, filters: Object, today: String, canEdit: Boolean });

const base = '/gestionale/vita-associativa';
const editing = ref(null);
const blank = () => ({ name: '', category: '', code: '', quantity: 1, state: 'good', location: '', value: '', purchased_on: '', notes: '' });
const form = useForm(blank());
const reset = () => { editing.value = null; form.defaults(blank()); form.reset(); form.clearErrors(); };
const edit = (i) => {
    editing.value = i.id;
    form.defaults({ name: i.name, category: i.category, code: i.code, quantity: i.quantity, state: i.state, location: i.location, value: i.value, purchased_on: i.purchased_on, notes: i.notes });
    form.reset();
    window.scrollTo({ top: 0, behavior: 'smooth' });
};
const save = () => (editing.value
    ? form.put(`${base}/inventario/${editing.value}`, { preserveScroll: true, onSuccess: reset })
    : form.post(`${base}/inventario`, { preserveScroll: true, onSuccess: reset }));
const remove = (i) => {
    if (window.confirm(`Togliere «${i.name}» dall'inventario?`)) router.post(`${base}/inventario/${i.id}/togli`, {}, { preserveScroll: true });
};
const filter = (key, value) => router.get(`${base}/inventario`, { q: props.filters.q, categoria: props.filters.category, [key]: value }, { preserveState: true, replace: true });

const lending = ref(null);
const lend = useForm({ person_id: '', quantity: 1, lent_on: props.today, due_on: props.today, notes: '' });
const openLend = (i) => { lending.value = i.id; lend.reset(); lend.lent_on = props.today; lend.due_on = props.today; lend.clearErrors(); };
const doLend = () => lend.post(`${base}/inventario/${lending.value}/prestito`, { preserveScroll: true, onSuccess: () => { lending.value = null; } });
const giveBack = (l) => {
    if (window.confirm(`Registrare il rientro di «${l.item_name}» da ${l.person_name}, oggi?`)) router.post(`${base}/prestiti/${l.id}/rientro`, { returned_on: props.today }, { preserveScroll: true });
};
const date = (d) => (d ? d.split('-').reverse().join('/') : '');

// Foto del bene (solo in modifica): un'immagine JPG, PNG o WebP, fino a 5 MB.
const photo = useForm({ image: null });
const photoInput = ref(null);
const editingItem = () => props.items.find((i) => i.id === editing.value) || null;
const sendPhoto = () => photo.post(`${base}/inventario/${editing.value}/foto`, { forceFormData: true, preserveScroll: true, onSuccess: () => { photo.reset(); if (photoInput.value) photoInput.value.value = ''; } });
const dropPhoto = () => router.post(`${base}/inventario/${editing.value}/foto/togli`, {}, { preserveScroll: true });
</script>

<template>
    <Head title="Inventario e prestiti" />
    <AppLayout>
        <div class="mb-6">
            <h1 class="text-2xl font-bold">Inventario e prestiti</h1>
            <p class="text-sm text-muted">I beni dell'associazione e i prestiti a soci e volontari. Non sono le risorse da prenotare (sale e attrezzature).</p>
            <p v-if="overdue" class="mt-2 text-sm text-danger" role="alert">Prestiti con il rientro scaduto: {{ overdue }}.</p>
        </div>

        <form v-if="canEdit" class="card mb-6 grid gap-3 p-4 sm:grid-cols-2 xl:grid-cols-4" @submit.prevent="save">
            <div class="sm:col-span-2">
                <label for="it-name" class="mb-1 block text-sm font-semibold">Nome del bene</label>
                <input id="it-name" v-model="form.name" class="field w-full" maxlength="190" required />
            </div>
            <div>
                <label for="it-code" class="mb-1 block text-sm font-semibold">Codice</label>
                <input id="it-code" v-model="form.code" class="field w-full" maxlength="60" />
            </div>
            <div>
                <label for="it-cat" class="mb-1 block text-sm font-semibold">Categoria</label>
                <input id="it-cat" v-model="form.category" class="field w-full" maxlength="80" list="it-cats" />
                <datalist id="it-cats"><option v-for="c in categories" :key="c" :value="c" /></datalist>
            </div>
            <div>
                <label for="it-qty" class="mb-1 block text-sm font-semibold">Pezzi</label>
                <input id="it-qty" v-model="form.quantity" type="number" min="1" class="field w-full" required />
            </div>
            <div>
                <label for="it-state" class="mb-1 block text-sm font-semibold">Stato</label>
                <select id="it-state" v-model="form.state" class="field w-full"><option v-for="s in states" :key="s.value" :value="s.value">{{ s.label }}</option></select>
            </div>
            <div>
                <label for="it-loc" class="mb-1 block text-sm font-semibold">Ubicazione</label>
                <input id="it-loc" v-model="form.location" class="field w-full" maxlength="190" />
            </div>
            <div>
                <label for="it-val" class="mb-1 block text-sm font-semibold">Valore (€)</label>
                <input id="it-val" v-model="form.value" class="field w-full" inputmode="decimal" />
            </div>
            <div>
                <label for="it-buy" class="mb-1 block text-sm font-semibold">Acquistato il</label>
                <input id="it-buy" v-model="form.purchased_on" type="date" class="field w-full" />
            </div>
            <div class="sm:col-span-2 lg:col-span-4">
                <label for="it-notes" class="mb-1 block text-sm font-semibold">Note</label>
                <textarea id="it-notes" v-model="form.notes" class="field w-full" rows="2" maxlength="3000"></textarea>
            </div>
            <p v-if="form.errors.form" class="text-sm text-danger sm:col-span-2 lg:col-span-4" role="alert">{{ form.errors.form }}</p>
            <div class="flex gap-3 sm:col-span-2 lg:col-span-4">
                <button type="submit" class="btn btn-primary" :disabled="form.processing">{{ editing ? 'Salva' : 'Registra il bene' }}</button>
                <button v-if="editing" type="button" class="btn btn-secondary" @click="reset">Annulla</button>
            </div>
        </form>

        <div v-if="canEdit && editing" class="card mb-6 flex flex-wrap items-end gap-3 p-4">
            <img v-if="editingItem()?.has_image" :src="`${base}/inventario/${editing}/foto`" alt="Foto del bene" class="h-20 w-20 rounded object-cover" />
            <div>
                <label for="it-photo" class="mb-1 block text-sm font-semibold">Foto del bene</label>
                <input id="it-photo" ref="photoInput" type="file" accept=".jpg,.jpeg,.png,.webp" class="field" @input="photo.image = $event.target.files[0]" />
            </div>
            <button type="button" class="btn btn-secondary" :disabled="!photo.image || photo.processing" @click="sendPhoto">Carica la foto</button>
            <button v-if="editingItem()?.has_image" type="button" class="text-accent hover:underline" @click="dropPhoto">Togli la foto</button>
            <p v-if="photo.errors.form" class="w-full text-sm text-danger" role="alert">{{ photo.errors.form }}</p>
        </div>

        <div class="mb-3 flex flex-wrap items-center gap-3 text-sm">
            <input class="field" type="search" placeholder="Cerca per nome, codice, ubicazione" :value="filters.q" aria-label="Cerca" @change="filter('q', $event.target.value)" />
            <select class="field" aria-label="Categoria" :value="filters.category" @change="filter('categoria', $event.target.value)">
                <option value="">Tutte le categorie</option><option v-for="c in categories" :key="c" :value="c">{{ c }}</option>
            </select>
            <a :href="`${base}/inventario/beni.csv`" class="text-accent hover:underline">Beni (CSV)</a>
            <a :href="`${base}/inventario/prestiti.csv`" class="text-accent hover:underline">Prestiti (CSV)</a>
        </div>

        <div class="card mb-6 overflow-x-auto">
            <table class="w-full text-sm">
                <thead class="text-left text-muted">
                    <tr><th class="px-4 py-3 font-semibold">Bene</th><th class="px-4 py-3 font-semibold">Categoria</th><th class="px-4 py-3 font-semibold">Pezzi</th><th class="px-4 py-3 font-semibold">Fuori</th><th class="px-4 py-3 font-semibold">Stato</th><th class="px-4 py-3 font-semibold">Ubicazione</th><th v-if="canEdit" class="px-4 py-3"></th></tr>
                </thead>
                <tbody>
                    <tr v-if="!items.length"><td colspan="7" class="px-4 py-6 text-center text-muted">Nessun bene in inventario.</td></tr>
                    <template v-for="i in items" :key="i.id">
                        <tr class="border-t border-line">
                            <td class="px-4 py-3 font-semibold">{{ i.name }}<span v-if="i.code" class="block text-xs font-normal text-muted">{{ i.code }}</span></td>
                            <td class="px-4 py-3">{{ i.category }}</td>
                            <td class="px-4 py-3 tabular-nums">{{ i.quantity }}</td>
                            <td class="px-4 py-3 tabular-nums">{{ i.out }}</td>
                            <td class="px-4 py-3">{{ i.state_label }}</td>
                            <td class="px-4 py-3">{{ i.location }}</td>
                            <td v-if="canEdit" class="whitespace-nowrap px-4 py-3 text-right">
                                <button type="button" class="text-accent hover:underline" @click="openLend(i)">Presta</button>
                                <button type="button" class="ml-3 text-accent hover:underline" @click="edit(i)">Modifica</button>
                                <button type="button" class="ml-3 text-accent hover:underline" @click="remove(i)">Togli</button>
                            </td>
                        </tr>
                        <tr v-if="lending === i.id" class="border-t border-line bg-surface">
                            <td colspan="7" class="px-4 py-3">
                                <form class="grid gap-3 sm:grid-cols-5" @submit.prevent="doLend">
                                    <div class="sm:col-span-2">
                                        <label :for="`l-p-${i.id}`" class="mb-1 block text-sm font-semibold">A chi</label>
                                        <select :id="`l-p-${i.id}`" v-model="lend.person_id" class="field w-full" required><option value="">—</option><option v-for="p in people" :key="p.id" :value="p.id">{{ p.name }}</option></select>
                                    </div>
                                    <div>
                                        <label :for="`l-q-${i.id}`" class="mb-1 block text-sm font-semibold">Pezzi</label>
                                        <input :id="`l-q-${i.id}`" v-model="lend.quantity" type="number" min="1" :max="i.available" class="field w-full" required />
                                    </div>
                                    <div>
                                        <label :for="`l-o-${i.id}`" class="mb-1 block text-sm font-semibold">Esce il</label>
                                        <input :id="`l-o-${i.id}`" v-model="lend.lent_on" type="date" class="field w-full" required />
                                    </div>
                                    <div>
                                        <label :for="`l-d-${i.id}`" class="mb-1 block text-sm font-semibold">Rientra entro</label>
                                        <input :id="`l-d-${i.id}`" v-model="lend.due_on" type="date" class="field w-full" required />
                                    </div>
                                    <p v-if="lend.errors.form" class="text-sm text-danger sm:col-span-5" role="alert">{{ lend.errors.form }}</p>
                                    <div class="flex gap-3 sm:col-span-5">
                                        <button type="submit" class="btn btn-primary" :disabled="lend.processing">Registra il prestito</button>
                                        <button type="button" class="btn btn-secondary" @click="lending = null">Annulla</button>
                                        <span class="self-center text-xs text-muted">Disponibili: {{ i.available }}</span>
                                    </div>
                                </form>
                            </td>
                        </tr>
                    </template>
                </tbody>
            </table>
        </div>

        <h2 class="mb-2 text-lg font-semibold">Prestiti in corso</h2>
        <div class="card overflow-x-auto">
            <table class="w-full text-sm">
                <thead class="text-left text-muted">
                    <tr><th class="px-4 py-3 font-semibold">Bene</th><th class="px-4 py-3 font-semibold">Persona</th><th class="px-4 py-3 font-semibold">Pezzi</th><th class="px-4 py-3 font-semibold">Uscita</th><th class="px-4 py-3 font-semibold">Rientro previsto</th><th class="px-4 py-3 font-semibold">Situazione</th><th v-if="canEdit" class="px-4 py-3"></th></tr>
                </thead>
                <tbody>
                    <tr v-if="!loans.length"><td colspan="7" class="px-4 py-6 text-center text-muted">Nessun bene in prestito.</td></tr>
                    <tr v-for="l in loans" :key="l.id" class="border-t border-line">
                        <td class="px-4 py-3 font-semibold">{{ l.item_name }}</td>
                        <td class="px-4 py-3">{{ l.person_name }}</td>
                        <td class="px-4 py-3 tabular-nums">{{ l.quantity }}</td>
                        <td class="whitespace-nowrap px-4 py-3">{{ date(l.lent_on) }}</td>
                        <td class="whitespace-nowrap px-4 py-3">{{ date(l.due_on) }}</td>
                        <td class="px-4 py-3" :class="l.status === 'overdue' ? 'text-danger' : ''">{{ l.status_label }}<span v-if="l.days_late"> ({{ l.days_late }} gg)</span></td>
                        <td v-if="canEdit" class="whitespace-nowrap px-4 py-3 text-right"><button type="button" class="text-accent hover:underline" @click="giveBack(l)">Rientrato</button></td>
                    </tr>
                </tbody>
            </table>
        </div>
    </AppLayout>
</template>
