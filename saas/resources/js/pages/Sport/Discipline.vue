<script setup>
import { Head, router, useForm } from '@inertiajs/vue3';
import AppLayout from '../../layouts/AppLayout.vue';

defineProps({ sports: Array, isDefault: Boolean, canEdit: Boolean });

const form = useForm({ text: '' });
const add = () => form.post('/gestionale/sport/discipline', { preserveScroll: true, onSuccess: () => form.reset() });
const remove = (sport) => router.post('/gestionale/sport/discipline/togli', { sport }, { preserveScroll: true });
const reset = () => {
    if (window.confirm('Tornare all’elenco di base del CONI? Gli sport che hai aggiunto o tolto non saranno più nell’elenco.')) {
        router.post('/gestionale/sport/discipline/base', {}, { preserveScroll: true });
    }
};
</script>

<template>
    <Head title="Sport e discipline" />
    <AppLayout>
        <div class="mb-6">
            <h1 class="text-2xl font-bold">Sport e discipline</h1>
            <p class="text-sm text-muted">
                L’elenco degli sport tra cui scegliere per le attività. {{ isDefault ? 'È l’elenco di base del CONI (delibera n. 1730 del 23 febbraio 2023).' : 'È l’elenco della tua associazione.' }}
                Togliere uno sport dall’elenco non lo toglie dalle attività che già lo usano.
            </p>
        </div>

        <form v-if="canEdit" class="card mb-6 p-4" @submit.prevent="add">
            <label for="sport-text" class="mb-1 block text-sm font-semibold">Aggiungi sport (uno per riga)</label>
            <textarea id="sport-text" v-model="form.text" rows="3" class="field w-full" maxlength="4000"></textarea>
            <p v-if="form.errors.text" class="mt-1 text-sm text-danger">{{ form.errors.text }}</p>
            <div class="mt-3 flex flex-wrap items-center gap-3">
                <button type="submit" class="btn btn-primary" :disabled="form.processing || !form.text.trim()">Aggiungi</button>
                <button v-if="!isDefault" type="button" class="btn btn-secondary" @click="reset">Torna all’elenco di base</button>
            </div>
        </form>

        <ul class="card grid gap-x-6 p-4 text-sm sm:grid-cols-2 lg:grid-cols-3" aria-label="Sport dell’associazione">
            <li v-if="!sports.length" class="text-muted">Elenco vuoto.</li>
            <li v-for="s in sports" :key="s" class="flex items-center justify-between gap-2 border-b border-line py-1.5">
                <span>{{ s }}</span>
                <button v-if="canEdit" type="button" class="text-xs text-accent hover:underline" :aria-label="`Togli ${s}`" @click="remove(s)">togli</button>
            </li>
        </ul>
    </AppLayout>
</template>
