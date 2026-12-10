<script setup>
import { computed } from 'vue';
import { Head, Link, useForm } from '@inertiajs/vue3';
import AppLayout from '../../layouts/AppLayout.vue';

const props = defineProps({ broadcasts: Array, audiences: Object, activities: Array, contactsOk: Boolean, canEdit: Boolean });

const form = useForm({ subject: '', body: '', audience: 'active', ref: '', date: '' });
const needsActivity = computed(() => form.audience === 'enrolled' || form.audience === 'booked');
const payload = () => ({ ...form.data(), ref: needsActivity.value ? form.ref : '', date: form.audience === 'booked' ? form.date : '' });

const send = () => {
    if (window.confirm('Mandare la comunicazione a tutto il gruppo scelto?')) {
        form.transform(payload).post('/gestionale/comunicazioni');
    }
};
const test = () => form.transform(payload).post('/gestionale/comunicazioni/prova', { preserveScroll: true });
const when = (iso) => new Date(iso).toLocaleString('it-IT', { dateStyle: 'short', timeStyle: 'short' });
</script>

<template>
    <Head title="Email ai soci" />
    <AppLayout>
        <div class="mb-6">
            <h1 class="text-2xl font-bold">Email ai soci</h1>
            <p class="text-sm text-muted">
                Un messaggio a un gruppo di persone: ognuno riceve la propria email, senza vedere gli indirizzi degli altri. Chi non ha un indirizzo non lo riceve.
                Nel testo puoi scrivere {nome} e {associazione}.
                Le email a gruppi sono solo avvisi di servizio (corsi, eventi, tessere): per tutto il resto usa la newsletter, che parte solo per chi ha dato il consenso.
            </p>
        </div>

        <p v-if="!contactsOk" role="alert" class="mb-4 rounded-lg bg-giallo px-4 py-3 text-sm font-semibold text-warn-ink">
            Manca l’email o il telefono della segreteria nei Dati dell’ente: finché non li inserisci puoi leggere lo storico, ma non mandare comunicazioni. Gli avvisi automatici continuano a partire.
        </p>

        <form v-if="canEdit" class="card mb-8 grid gap-4 p-4" @submit.prevent="send">
            <p v-if="form.errors.broadcast" role="alert" class="text-sm text-danger">{{ form.errors.broadcast }}</p>
            <div>
                <label for="aud" class="mb-1 block text-sm font-semibold">A chi</label>
                <select id="aud" v-model="form.audience" class="input w-full">
                    <option v-for="(label, key) in audiences" :key="key" :value="key">{{ label }}</option>
                </select>
            </div>
            <div v-if="needsActivity" class="grid gap-4 sm:grid-cols-2">
                <div>
                    <label for="act" class="mb-1 block text-sm font-semibold">{{ form.audience === 'enrolled' ? 'Corso' : 'Evento o lezione' }}</label>
                    <select id="act" v-model="form.ref" class="input w-full">
                        <option value="">Scegli…</option>
                        <option v-for="a in activities" :key="a.id" :value="a.id">{{ a.name }}</option>
                    </select>
                </div>
                <div v-if="form.audience === 'booked'">
                    <label for="day" class="mb-1 block text-sm font-semibold">Giorno (facoltativo: senza, tutte le date future)</label>
                    <input id="day" v-model="form.date" type="date" class="input w-full" />
                </div>
            </div>
            <div>
                <label for="subj" class="mb-1 block text-sm font-semibold">Oggetto</label>
                <input id="subj" v-model="form.subject" class="input w-full" maxlength="120" />
                <p v-if="form.errors.subject" class="mt-1 text-sm text-danger">{{ form.errors.subject }}</p>
            </div>
            <div>
                <label for="body" class="mb-1 block text-sm font-semibold">Messaggio</label>
                <textarea id="body" v-model="form.body" rows="8" class="input w-full" maxlength="5000"></textarea>
                <p v-if="form.errors.body" class="mt-1 text-sm text-danger">{{ form.errors.body }}</p>
            </div>
            <div class="flex flex-wrap gap-3">
                <button type="submit" class="btn btn-primary" :disabled="form.processing || !contactsOk || !form.subject.trim() || !form.body.trim()">Manda al gruppo</button>
                <button type="button" class="btn btn-secondary" :disabled="form.processing || !contactsOk || !form.subject.trim() || !form.body.trim()" @click="test">Mandami una prova</button>
            </div>
        </form>

        <h2 class="mb-2 text-lg font-semibold">Storico</h2>
        <div class="card overflow-x-auto">
            <table class="w-full text-sm">
                <thead>
                    <tr class="border-b border-line text-left">
                        <th class="p-2">Data</th>
                        <th class="p-2">Oggetto</th>
                        <th class="p-2">Gruppo</th>
                        <th class="p-2 text-right">Partite</th>
                        <th class="p-2 text-right">Non partite</th>
                        <th class="p-2"></th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-if="!broadcasts.length"><td colspan="6" class="p-3 text-muted">Nessuna comunicazione ancora.</td></tr>
                    <tr v-for="b in broadcasts" :key="b.id" class="border-b border-line">
                        <td class="p-2">{{ when(b.created_at) }}</td>
                        <td class="p-2">{{ b.subject }}</td>
                        <td class="p-2">{{ b.audience }}</td>
                        <td class="p-2 text-right">{{ b.sent }} / {{ b.total }}<span v-if="b.status === 'sending'"> · in invio</span></td>
                        <td class="p-2 text-right">{{ b.failed }}</td>
                        <td class="p-2"><Link :href="`/gestionale/comunicazioni/${b.id}`" class="text-accent hover:underline">Apri</Link></td>
                    </tr>
                </tbody>
            </table>
        </div>
    </AppLayout>
</template>
