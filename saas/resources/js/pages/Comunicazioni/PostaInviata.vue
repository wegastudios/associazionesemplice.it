<script setup>
import { Head } from '@inertiajs/vue3';
import AppLayout from '../../layouts/AppLayout.vue';

defineProps({ rows: Array, keep: Number });
const when = (iso) => new Date(iso).toLocaleString('it-IT', { dateStyle: 'short', timeStyle: 'short' });
</script>

<template>
    <Head title="Posta inviata" />
    <AppLayout>
        <h1 class="mb-1 text-2xl font-bold">Posta inviata</h1>
        <p class="mb-6 text-sm text-muted">Gli ultimi {{ keep }} messaggi partiti dall'associazione. L'indirizzo è in parte nascosto e il testo non si conserva. «Partito» vuol dire consegnato al server di posta, non letto.</p>
        <p v-if="!rows.length" class="card p-4 text-sm">Ancora nessun messaggio.</p>
        <ul v-else class="card divide-y divide-line text-sm">
            <li v-for="(r, i) in rows" :key="i" class="flex flex-wrap justify-between gap-2 p-3">
                <span><span class="font-semibold">{{ r.subject }}</span><span class="block text-muted">{{ r.to }} · {{ when(r.at) }}</span></span>
                <span :class="r.ok ? '' : 'font-semibold text-danger'">{{ r.ok ? 'Partito' : 'Non partito' }}</span>
            </li>
        </ul>
    </AppLayout>
</template>
