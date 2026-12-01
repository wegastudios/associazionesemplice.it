<script setup>
import { Head, Link, useForm } from '@inertiajs/vue3';
import AppLayout from '../../layouts/AppLayout.vue';

const props = defineProps({
    activity: Object, person: String, booking: { type: String, default: null }, sessionDate: { type: String, default: null },
    open: Array, openTotal: String, favor: { type: String, default: null }, kept: String, canVoid: Boolean, blockers: Array, needsRefundRight: Boolean,
});
const form = useForm({ mode: 'refund', notify: true });
const submit = () => form.post(window.location.pathname, { preserveScroll: true });
const what = props.booking ? 'la prenotazione' : 'l\'iscrizione';
</script>

<template>
    <Head :title="`Cancella ${what} · ${activity.name}`" />
    <AppLayout>
        <p class="mb-2 text-sm"><Link :href="`/gestionale/attivita/${activity.id}`" class="text-accent hover:underline">← {{ activity.name }}</Link></p>
        <h1 class="mb-4 text-2xl font-bold">Cancella {{ what }}</h1>
        <section class="card space-y-3 p-4 text-sm sm:p-5">
            <p class="font-semibold">{{ person }} · {{ activity.name }}<template v-if="sessionDate"> · {{ sessionDate }}</template></p>
            <p v-for="(b, i) in blockers" :key="i" class="font-semibold text-danger" role="alert">{{ b }}</p>
            <template v-if="open.length">
                <p>Incassi non ancora fruiti ({{ openTotal }}):</p>
                <ul class="list-inside list-disc"><li v-for="(o, i) in open" :key="i">incasso del {{ o.date }}: {{ o.amount }}</li></ul>
            </template>
            <p v-else>Nessun incasso da restituire o annullare.</p>
            <p v-if="favor">Importi a favore delle lezioni annullate: {{ favor }}. Si restituiscono insieme.</p>
            <p v-if="kept" class="text-muted">{{ kept }}</p>
            <p v-if="needsRefundRight" class="font-semibold text-danger">Per restituire o annullare gli incassi serve anche il permesso dei rimborsi.</p>
            <form v-if="!blockers.length && !needsRefundRight" class="space-y-3" @submit.prevent="submit">
                <fieldset v-if="open.length" class="space-y-1">
                    <legend class="font-semibold">Cosa fare delle somme incassate</legend>
                    <label class="flex items-start gap-2"><input v-model="form.mode" type="radio" value="refund" class="mt-1" />
                        <span>Restituisci: in prima nota resta l'incasso e si registra oggi la restituzione come storno, sulla stessa voce dell'incasso, con lo stesso conto e lo stesso modo di pagamento.</span></label>
                    <label class="flex items-start gap-2" :class="{ 'opacity-50': !canVoid }"><input v-model="form.mode" type="radio" value="void" class="mt-1" :disabled="!canVoid" />
                        <span>Annulla gli incassi: come se non fossero mai avvenuti (restano tra gli annullamenti e nel registro delle azioni).<template v-if="!canVoid"> Non si può: anno fiscale chiuso, incasso già in parte restituito o ricevuta con altri incassi.</template></span></label>
                </fieldset>
                <label class="flex items-center gap-2"><input v-model="form.notify" type="checkbox" /> avvisa {{ person }} via email</label>
                <p v-if="form.errors.ledger" class="font-semibold text-danger" role="alert">{{ form.errors.ledger }}</p>
                <button type="submit" class="btn btn-danger" :disabled="form.processing">Cancella {{ what }}</button>
            </form>
        </section>
    </AppLayout>
</template>
