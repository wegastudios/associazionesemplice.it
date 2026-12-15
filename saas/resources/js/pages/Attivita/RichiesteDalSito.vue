<script setup>
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import { computed } from 'vue';
import AppLayout from '../../layouts/AppLayout.vue';

defineProps({ rows: Array, alert: Object, canEdit: Boolean });
const error = computed(() => usePage().props.errors?.request);
const approve = (r) => router.post(`/gestionale/attivita/richieste-dal-sito/${r.id}/approva`, {}, { preserveScroll: true });
const reject = (r) => {
    if (window.confirm(`Rifiutare la richiesta di ${r.name}? Riceverà un'email.`)) {
        router.post(`/gestionale/attivita/richieste-dal-sito/${r.id}/rifiuta`, {}, { preserveScroll: true });
    }
};
</script>

<template>
    <Head title="Richieste dal sito" />
    <AppLayout>
        <p class="mb-2 text-sm"><Link href="/gestionale/attivita" class="text-accent hover:underline">← Attività</Link></p>
        <h1 class="text-2xl font-bold">Richieste dal sito</h1>
        <p class="mb-4 text-sm text-muted">Persone non socie che dal sito hanno chiesto un posto a un evento o l'iscrizione a un corso, e hanno confermato l'email. Approvando si registrano come ospiti e si prenotano (o si iscrivono dal mese in corso); chi ha scritto riceve un'email con come pagare, se c'è un contributo, e paga per tutte le persone della sua richiesta.</p>
        <p v-if="error" role="alert" class="mb-3 text-sm font-semibold text-danger">{{ error }}</p>
        <p v-if="alert.full" role="status" class="mb-3 text-sm"><strong class="text-warn">Le richieste dal sito sono al limite.</strong> {{ alert.full }}</p>
        <p v-if="alert.seats" role="status" class="mb-3 text-sm">{{ alert.seats }}</p>
        <section class="card p-4">
            <p v-if="!rows.length" class="text-sm text-muted">Nessuna richiesta da approvare.</p>
            <ul v-else class="divide-y divide-line text-sm">
                <li v-for="r in rows" :key="r.id" class="flex flex-wrap items-center gap-3 py-2">
                    <div>
                        <span class="font-semibold">{{ r.name }}</span>
                        <span v-if="r.others.length" class="block">Con: {{ r.others.join(', ') }} ({{ r.seats }} posti)</span>
                        <span class="block text-xs text-muted">
                            <Link :href="`/gestionale/attivita/${r.activity_id}`" class="hover:underline">{{ r.activity }}</Link>
                            · {{ r.course ? 'iscrizione al corso' : r.date }}<template v-if="r.slot">, turno chiesto: {{ r.slot }}</template> · {{ r.email }} · {{ r.phone }} · dal {{ r.since }}
                        </span>
                        <span v-if="r.member" class="block text-xs font-semibold text-danger">Il codice fiscale è quello del socio {{ r.member }}: non si può {{ r.course ? 'iscrivere' : 'prenotare' }} come ospite. Rifiuta la richiesta o contatta il socio.</span>
                        <span v-if="!r.member && r.join" class="block text-xs font-semibold text-danger">Da invitare ad associarsi, ha raggiunto il limite di partecipazioni da ospite: {{ r.join }}. Contatta la persona o rifiuta la richiesta.</span>
                        <span v-if="!r.member && r.differs" class="block text-xs font-semibold text-warn">Il codice fiscale è già in anagrafica con altri dati ({{ r.differs }}). Approvando si usa la scheda esistente.</span>
                    </div>
                    <div v-if="canEdit" class="ml-auto flex gap-2">
                        <button v-if="!r.member && !r.join" type="button" class="btn btn-primary" @click="approve(r)">Approva</button>
                        <button type="button" class="btn btn-secondary" @click="reject(r)">Rifiuta</button>
                    </div>
                </li>
            </ul>
        </section>
    </AppLayout>
</template>
