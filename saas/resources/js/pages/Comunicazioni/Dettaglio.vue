<script setup>
import { Head, Link, router } from '@inertiajs/vue3';
import AppLayout from '../../layouts/AppLayout.vue';

const props = defineProps({ broadcast: Object, recipients: Array, canEdit: Boolean });

const labels = { queued: 'In coda', sent: 'Partita', failed: 'Non partita' };
const retry = () => router.post(`/gestionale/comunicazioni/${props.broadcast.id}/riprova`, {}, { preserveScroll: true });
</script>

<template>
    <Head :title="broadcast.subject" />
    <AppLayout>
        <p class="mb-2 text-sm"><Link :href="broadcast.channel === 'sms' ? '/gestionale/comunicazioni/sms' : '/gestionale/comunicazioni'" class="text-accent hover:underline">← {{ broadcast.channel === 'sms' ? 'SMS ai soci' : 'Email ai soci' }}</Link></p>
        <div class="mb-6">
            <h1 class="text-2xl font-bold">{{ broadcast.subject }}</h1>
            <p class="text-sm text-muted">
                {{ broadcast.audience }} · {{ broadcast.sent }} partite su {{ broadcast.total }}<span v-if="broadcast.failed"> · {{ broadcast.failed }} non partite</span><span v-if="broadcast.no_email"> · {{ broadcast.no_email }} senza indirizzo</span><span v-if="broadcast.status === 'sending'"> · invio in corso</span>
            </p>
        </div>

        <div class="card mb-6 whitespace-pre-wrap p-4 text-sm">{{ broadcast.body }}</div>

        <div v-if="canEdit && broadcast.failed && broadcast.channel !== 'sms'" class="mb-4">
            <button type="button" class="btn btn-secondary" @click="retry">Rimanda quelle non partite</button>
        </div>

        <h2 class="mb-2 text-lg font-semibold">Destinatari</h2>
        <p v-if="!recipients.length" class="text-sm text-muted">Testo ed elenco dei destinatari si conservano 12 mesi dalla chiusura dell’anno fiscale dell’invio, o 24 mesi dall’invio se l’anno non è chiuso, poi si cancellano: restano solo i totali.</p>
        <ul v-else class="card divide-y divide-line text-sm" aria-label="Destinatari">
            <li v-for="r in recipients" :key="r.person_id" class="flex justify-between gap-3 p-2">
                <span>{{ r.name }}</span>
                <span :class="r.status === 'failed' ? 'text-danger' : 'text-muted'">{{ labels[r.status] ?? r.status }}<span v-if="r.error"> ({{ r.error }})</span></span>
            </li>
        </ul>
    </AppLayout>
</template>
