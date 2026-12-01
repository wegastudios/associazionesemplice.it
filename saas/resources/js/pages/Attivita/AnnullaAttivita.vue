<script setup>
import { Head, Link, useForm } from '@inertiajs/vue3';
import AppLayout from '../../layouts/AppLayout.vue';

const props = defineProps({
    activity: Object, counts: Object, refund: Object, toVoid: Object, kept: Object, expenses: Object, favor: { type: String, default: null },
    canVoid: Boolean, blockers: Array, needsRefundRight: Boolean,
});
const form = useForm({ mode: 'refund', notify: true, void_costs: false });
const submit = () => window.confirm(`Annullare «${props.activity.name}»? L'attività viene archiviata e non si può riaprire da qui.`)
    && form.post(`/gestionale/attivita/${props.activity.id}/annulla-attivita`, { preserveScroll: true });
const money = props.refund.count > 0 || props.toVoid.count > 0 || props.favor !== null;
</script>

<template>
    <Head :title="`Annulla l'attività · ${activity.name}`" />
    <AppLayout>
        <p class="mb-2 text-sm"><Link :href="`/gestionale/attivita/${activity.id}`" class="text-accent hover:underline">← {{ activity.name }}</Link></p>
        <h1 class="mb-4 text-2xl font-bold">Annulla l'attività</h1>
        <section class="card space-y-3 p-4 text-sm sm:p-5">
            <p>Si annullano le date non ancora svolte ({{ counts.sessions }}) e le loro prenotazioni ({{ counts.bookings }}), si chiudono le iscrizioni ({{ counts.enrollments }}) all'ultimo mese frequentato e l'attività viene archiviata. Nessun dato si cancella: la trovi tra le archiviate.</p>
            <p v-for="(b, i) in blockers" :key="i" class="font-semibold text-danger" role="alert">{{ b }}</p>
            <p v-if="kept.count">Incassi del periodo già svolto: {{ kept.amount }}. Restano in prima nota.</p>
            <p v-if="toVoid.count">Incassi non ancora fruiti: {{ toVoid.count }}, {{ toVoid.amount }}.</p>
            <p v-if="refund.partial_count">Mesi in parte svolti: con la restituzione si rende la quota delle lezioni non tenute ({{ refund.partial }}).</p>
            <p v-if="favor">Importi a favore delle lezioni annullate: {{ favor }}. Si restituiscono insieme, in ogni caso.</p>
            <p v-if="!money">Nessun incasso da restituire o annullare.</p>
            <p v-if="needsRefundRight" class="font-semibold text-danger">Per restituire o annullare gli incassi serve anche il permesso dei rimborsi.</p>
            <form v-if="!blockers.length && !needsRefundRight" class="space-y-3" @submit.prevent="submit">
                <fieldset v-if="money" class="space-y-1">
                    <legend class="font-semibold">Cosa fare delle somme incassate</legend>
                    <label class="flex items-start gap-2"><input v-model="form.mode" type="radio" value="refund" class="mt-1" />
                        <span>Restituisci ({{ refund.amount }}): in prima nota restano gli incassi e si registrano oggi le restituzioni come storni, sulla stessa voce degli incassi, con lo stesso conto e lo stesso modo di pagamento.</span></label>
                    <label class="flex items-start gap-2" :class="{ 'opacity-50': !canVoid }"><input v-model="form.mode" type="radio" value="void" class="mt-1" :disabled="!canVoid" />
                        <span>Annulla gli incassi non fruiti ({{ toVoid.amount }}): come se non fossero mai avvenuti. Il già svolto resta com'è.<template v-if="!canVoid"> Non si può: anno fiscale chiuso o ricevuta con altri incassi.</template></span></label>
                </fieldset>
                <label v-if="form.mode === 'void' && expenses.count" class="flex items-start gap-2"><input v-model="form.void_costs" type="checkbox" class="mt-1" />
                    <span>Annulla anche le spese dell'attività ({{ expenses.count }}, {{ expenses.amount }}), solo quelle negli anni aperti</span></label>
                <label v-if="counts.recipients" class="flex items-center gap-2"><input v-model="form.notify" type="checkbox" /> avvisa iscritti e prenotati via email ({{ counts.recipients }})</label>
                <p v-if="form.errors.ledger" class="font-semibold text-danger" role="alert">{{ form.errors.ledger }}</p>
                <button type="submit" class="btn btn-danger" :disabled="form.processing">Annulla l'attività</button>
            </form>
        </section>
    </AppLayout>
</template>
