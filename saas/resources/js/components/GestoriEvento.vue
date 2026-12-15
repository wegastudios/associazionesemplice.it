<script setup>
import { router, useForm, usePage } from '@inertiajs/vue3';
import { computed } from 'vue';
import PersonPicker from './PersonPicker.vue';

// Riquadro «Gestori dell'evento» della scheda di un evento con le date (dal plugin, staff_card): la pagina lo mostra solo se il server lo manda.
const props = defineProps({ activityId: { type: String, required: true }, people: { type: Array, required: true }, canEdit: Boolean, archived: Boolean });

const addForm = useForm({ person_id: '', can_cash: false });
const error = computed(() => usePage().props.errors?.staff);
const add = () => addForm.post(`/gestionale/attivita/${props.activityId}/staff`, { preserveScroll: true, onSuccess: () => addForm.reset() });
const setCash = (p, value) => router.post(`/gestionale/attivita/${props.activityId}/staff/${p.person_id}/cassa`, { can_cash: value ? 1 : 0 }, { preserveScroll: true });
const remove = (p) => window.confirm('Togliere questa persona dallo staff?') && router.post(`/gestionale/attivita/${props.activityId}/staff/${p.person_id}/togli`, {}, { preserveScroll: true });
</script>

<template>
    <section class="mt-6 card p-4 sm:p-5" aria-labelledby="staff-title">
        <h2 id="staff-title" class="mb-1 text-lg font-bold">Gestori dell'evento</h2>
        <p class="mb-3 text-sm text-muted">Vedono i prenotati e registrano gli ingressi dall'area soci, solo per questo evento. Con «può incassare sul posto» registrano anche l'ingresso di un socio che arriva senza prenotazione (se c'è posto) e incassano sul posto, in contanti o con il POS, sui conti di cassa dell'associazione. Il referente può già fare tutto questo.</p>
        <p v-if="!people.length" class="mb-3 text-sm text-muted">Nessun gestore oltre al referente.</p>
        <ul v-else class="mb-3 divide-y divide-line text-sm">
            <li v-for="p in people" :key="p.person_id" class="flex flex-wrap items-center gap-3 py-2">
                <span class="font-semibold">{{ p.name }}</span>
                <span class="text-muted">{{ p.type }}</span>
                <label class="flex min-h-11 items-center gap-2">
                    <input type="checkbox" class="size-5" :checked="p.can_cash" :disabled="!canEdit" @change="setCash(p, $event.target.checked)" /> può incassare sul posto
                </label>
                <button v-if="canEdit" type="button" class="font-semibold text-danger hover:underline" @click="remove(p)">togli</button>
            </li>
        </ul>
        <p v-if="error" role="alert" class="mb-3 text-sm font-semibold text-danger">{{ error }}</p>
        <form v-if="canEdit && !archived" class="flex flex-wrap items-end gap-3 text-sm" @submit.prevent="add">
            <div class="min-w-64 flex-1 space-y-1"><label for="staff-person" class="font-semibold">Aggiungi un socio</label><PersonPicker id="staff-person" v-model="addForm.person_id" /></div>
            <label class="flex min-h-11 items-center gap-2"><input v-model="addForm.can_cash" type="checkbox" class="size-5" /> può incassare sul posto</label>
            <button type="submit" class="btn btn-secondary" :disabled="!addForm.person_id || addForm.processing">Aggiungi</button>
        </form>
    </section>
</template>
