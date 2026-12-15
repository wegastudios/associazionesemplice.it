<script setup>
import { Head, Link } from '@inertiajs/vue3';
import MemberLayout from '../../layouts/MemberLayout.vue';

defineProps({ ticket: Object, back: { type: Object, default: () => ({ href: '/area/eventi', label: 'Eventi' }) } });
</script>

<template>
    <Head title="Il tuo biglietto" />
    <MemberLayout>
        <p class="mb-2 text-sm"><Link :href="back.href" class="text-accent hover:underline">← {{ back.label }}</Link></p>
        <h1 class="mb-1 text-2xl font-bold">{{ ticket.activity }}</h1>
        <p class="mb-4 text-sm text-muted">{{ ticket.label }}<span v-if="ticket.start"> · {{ ticket.start }}<span v-if="ticket.end">–{{ ticket.end }}</span></span><span v-if="ticket.location"> · {{ ticket.location }}</span></p>
        <div class="card mx-auto max-w-xs bg-white p-4 text-center">
            <div class="mx-auto w-full max-w-64" v-html="ticket.svg"></div>
            <p class="mt-2 break-all text-xs text-black/70">{{ ticket.code }}</p>
        </div>
        <p class="mt-4 text-center text-sm text-muted">Mostra questo codice all’ingresso. Vale solo per questa prenotazione.</p>
    </MemberLayout>
</template>
