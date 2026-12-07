<script setup>
import { Head, Link } from '@inertiajs/vue3';
import MemberLayout from '../../layouts/MemberLayout.vue';

defineProps({ ticket: Object });
</script>

<template>
    <Head title="Il tuo biglietto" />
    <MemberLayout>
        <p class="mb-2 text-sm"><Link href="/area/eventi" class="text-accent hover:underline">← Eventi</Link></p>
        <h1 class="mb-1 text-2xl font-bold">{{ ticket.activity }}</h1>
        <p class="mb-4 text-sm text-muted">{{ ticket.label }}<span v-if="ticket.start"> · {{ ticket.start }}<span v-if="ticket.end">–{{ ticket.end }}</span></span><span v-if="ticket.location"> · {{ ticket.location }}</span></p>
        <div class="card mx-auto max-w-xs bg-white p-4 text-center">
            <div class="mx-auto w-full max-w-64" v-html="ticket.svg"></div>
            <p class="mt-2 break-all text-xs text-muted">{{ ticket.code }}</p>
        </div>
        <p class="mt-4 text-center text-sm text-muted">Mostra questo codice all’ingresso. Vale solo per questa prenotazione.</p>
    </MemberLayout>
</template>
