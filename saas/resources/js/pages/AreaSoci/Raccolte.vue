<script setup>
import { Head, router, useForm } from '@inertiajs/vue3';
import AppLayout from '../../layouts/AppLayout.vue';

defineProps({ campaigns: Array });
const empty = { id: null, name: '', purpose: '', amounts: '', note: '', active: true };
const form = useForm({ ...empty });
const edit = (c) => { Object.assign(form, { id: c.id, name: c.name, purpose: c.purpose, amounts: c.amounts, note: c.note, active: c.active }); form.clearErrors(); };
const reset = () => { Object.assign(form, empty); form.clearErrors(); };
const save = () => form.post('/gestionale/pagamenti-online/raccolte', { preserveScroll: true, onSuccess: reset });
const remove = (c) => window.confirm(`Eliminare la raccolta «${c.name}»? Il suo collegamento torna alla donazione generale.`)
    && router.delete(`/gestionale/pagamenti-online/raccolte/${c.id}`, { preserveScroll: true });
</script>

<template>
    <Head title="Raccolte di donazioni" />
    <AppLayout>
        <h1 class="mb-1 text-2xl font-bold">Raccolte di donazioni</h1>
        <p class="mb-6 text-sm text-muted">Ogni raccolta ha il suo collegamento da condividere. La pagina si apre solo con le donazioni e un metodo di pagamento accesi.</p>
        <ul v-if="campaigns.length" class="card mb-6 divide-y divide-line text-sm">
            <li v-for="c in campaigns" :key="c.id" class="flex flex-wrap items-center justify-between gap-2 p-4">
                <span><span class="font-semibold">{{ c.name }}</span> <span v-if="!c.active" class="text-muted">(chiusa)</span>
                    <span class="block break-all text-muted">{{ c.link }}</span></span>
                <span class="flex gap-2">
                    <button type="button" class="btn btn-secondary" @click="edit(c)">Modifica</button>
                    <button type="button" class="btn btn-ghost text-danger" @click="remove(c)">Elimina</button>
                </span>
            </li>
        </ul>
        <form class="card space-y-3 p-4 text-sm sm:p-5" novalidate @submit.prevent="save">
            <h2 class="text-lg font-bold">{{ form.id ? 'Modifica la raccolta' : 'Nuova raccolta' }}</h2>
            <label class="block space-y-1"><span class="font-semibold">Nome</span><input v-model="form.name" class="field" maxlength="80" />
                <span v-if="form.errors.name" class="block text-danger">{{ form.errors.name }}</span></label>
            <label class="block space-y-1"><span class="font-semibold">Scopo (nella causale del pagamento)</span><input v-model="form.purpose" class="field" maxlength="120" placeholder="Se vuoto vale il nome" /></label>
            <label class="block space-y-1"><span class="font-semibold">Importi proposti in euro</span><input v-model="form.amounts" class="field" maxlength="100" placeholder="5; 10; 25" /></label>
            <label class="block space-y-1"><span class="font-semibold">Due righe di spiegazione</span><textarea v-model="form.note" class="field" rows="3" maxlength="400"></textarea></label>
            <label class="flex items-center gap-2"><input v-model="form.active" type="checkbox" /> Raccolta aperta</label>
            <div class="flex gap-2">
                <button type="submit" class="btn btn-primary" :disabled="form.processing">Salva</button>
                <button v-if="form.id" type="button" class="btn btn-ghost" @click="reset">Annulla</button>
            </div>
        </form>
    </AppLayout>
</template>
