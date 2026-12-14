<script setup>
import { Head, Link } from '@inertiajs/vue3';
import AppLayout from '../../layouts/AppLayout.vue';
import EmptyState from '../../components/ui/EmptyState.vue';
import PageHeader from '../../components/ui/PageHeader.vue';

defineProps({ count: Number, items: Array });
</script>

<template>
    <Head title="Schede da completare" />
    <AppLayout>
        <PageHeader title="Schede da completare" :subtitle="count === 1 ? '1 socio in carica ha la scheda incompleta' : `${count} soci in carica hanno la scheda incompleta`" />
        <div v-if="!items.length" class="card"><EmptyState title="Tutte le schede sono complete" text="Codice fiscale, nascita, residenza, recapiti e genitore o tutore dei minori: non manca nulla." /></div>
        <ul v-else class="divide-y divide-line rounded-xl border border-line bg-card">
            <li v-for="p in items" :key="p.id">
                <Link :href="`/gestionale/soci/${p.id}`" class="flex flex-wrap items-baseline justify-between gap-2 px-4 py-3 hover:bg-surface">
                    <span class="font-semibold">{{ p.name }}</span>
                    <span class="text-sm text-muted">Manca: {{ p.missing.join(', ') }}</span>
                </Link>
            </li>
        </ul>
    </AppLayout>
</template>
