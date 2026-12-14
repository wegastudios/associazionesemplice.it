<script setup>
import { Head, Link } from '@inertiajs/vue3';
import AppLayout from '../../layouts/AppLayout.vue';

defineProps({ title: String, subtitle: String, sections: Array, missing: Array });
const print = () => window.print();
</script>

<template>
    <Head :title="title" />
    <AppLayout>
        <p class="mb-2 text-sm print:hidden"><Link href="/gestionale/soci" class="text-accent hover:underline">← Soci</Link></p>
        <div class="mb-4 rounded border border-warn bg-warn-soft p-4 text-sm text-warn-ink print:hidden" role="note">
            <p class="font-bold">Modello da verificare</p>
            <p>Il testo si compila con i Dati dell'ente. È un modello: va letto e fatto verificare dal consulente dell'associazione prima di usarlo. Qui si consulta soltanto.</p>
            <p v-if="missing.length" class="mt-2 font-semibold text-danger">Mancano nei Dati dell'ente: {{ missing.join(', ') }}.</p>
        </div>
        <article class="card p-5 text-sm leading-relaxed">
            <h1 class="text-2xl font-bold">{{ title }}</h1>
            <p class="mb-4 text-muted">{{ subtitle }}</p>
            <section v-for="s in sections" :key="s.title" class="mb-4">
                <h2 class="mb-1 text-base font-bold">{{ s.title }}</h2>
                <template v-for="(p, i) in s.paragraphs" :key="i">
                    <ul v-if="typeof p === 'object'" class="mb-2 list-disc space-y-1 pl-5"><li v-for="li in p.ul" :key="li">{{ li }}</li></ul>
                    <p v-else class="mb-2">{{ p }}</p>
                </template>
            </section>
        </article>
        <p class="mt-3 print:hidden"><button type="button" class="btn btn-secondary" @click="print">Stampa o salva in PDF</button></p>
    </AppLayout>
</template>
