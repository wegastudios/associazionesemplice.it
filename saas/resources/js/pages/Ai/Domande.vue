<script setup>
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import AppLayout from '../../layouts/AppLayout.vue';
import PageHeader from '../../components/ui/PageHeader.vue';

defineProps({ history: Array, topics: Array, ready: Boolean, maxLength: Number, keepDays: Number });

const form = useForm({ question: '' });
const ask = () => form.post('/gestionale/domande-sui-dati', { preserveScroll: true, onSuccess: () => form.reset('question') });
const remove = (id) => router.delete(`/gestionale/domande-sui-dati/${id}`, { preserveScroll: true });
const clear = () => {
    if (window.confirm('Cancellare tutta la tua cronologia delle domande?')) {
        router.delete('/gestionale/domande-sui-dati', { preserveScroll: true });
    }
};
</script>

<template>
    <Head title="Domande sui dati" />
    <AppLayout>
        <PageHeader title="Domande sui dati" subtitle="Chiedi in italiano, per esempio «quanti soci avevamo negli ultimi due anni?» o «giro d’affari medio degli ultimi 5 anni». L’AI sceglie il calcolo giusto, i numeri li calcola il gestionale." />

        <section class="card p-4 sm:p-5">
            <p v-if="!ready" class="mb-3 rounded border border-warn-ink/30 bg-warn-soft p-3 text-sm text-warn-ink" role="note">
                Per fare domande serve il fornitore di AI con la tua chiave: lo imposta chi gestisce l’associazione in <Link href="/gestionale/ai" class="underline">AI con la tua chiave</Link>.
            </p>
            <form class="space-y-3" @submit.prevent="ask">
                <label for="ai-question" class="block text-sm font-semibold">La tua domanda</label>
                <textarea id="ai-question" v-model="form.question" class="field w-full" rows="2" :maxlength="maxLength" :disabled="!ready || form.processing" />
                <p v-if="form.errors.question" class="text-sm font-semibold text-danger" role="alert">{{ form.errors.question }}</p>
                <div class="flex flex-wrap items-center gap-3">
                    <button type="submit" class="btn btn-primary" :disabled="!ready || form.processing || form.question.trim() === ''">{{ form.processing ? 'Calcolo…' : 'Chiedi' }}</button>
                    <span class="text-xs text-muted">Non scrivere nomi o dati delle persone: la domanda va al fornitore di AI. All’AI non arrivano mai i dati, solo la domanda.</span>
                </div>
            </form>
            <details v-if="topics.length" class="mt-4 text-sm">
                <summary class="cursor-pointer text-muted">Su cosa puoi chiedere</summary>
                <ul class="mt-2 list-disc pl-5">
                    <li v-for="t in topics" :key="t">{{ t }}</li>
                </ul>
            </details>
        </section>

        <section v-for="q in history" :key="q.id" class="card mt-4 p-4 sm:p-5">
            <div class="mb-2 flex items-start justify-between gap-3">
                <div>
                    <p class="font-semibold">{{ q.question }}</p>
                    <p class="text-xs text-muted">{{ q.created_at }}</p>
                </div>
                <button type="button" class="btn btn-secondary btn-sm" @click="remove(q.id)">Cancella</button>
            </div>
            <p v-if="!q.answer.found" class="text-sm">{{ q.answer.reason }}</p>
            <template v-else>
                <h2 class="text-lg font-bold">{{ q.answer.title }}</h2>
                <p v-if="q.answer.empty" class="mt-2 text-sm text-muted">Nessun dato per il periodo scelto.</p>
                <div v-else class="mt-2 overflow-x-auto">
                    <table class="w-full text-sm">
                        <thead>
                            <tr>
                                <th v-for="(h, i) in q.answer.header" :key="i" class="py-2 text-left font-semibold" :class="i > 0 ? 'text-right' : ''">{{ h }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="(row, r) in q.answer.rows" :key="r" class="border-t border-line">
                                <td v-for="(c, i) in row" :key="i" class="py-2" :class="i > 0 ? 'text-right tabular-nums' : ''">{{ c }}</td>
                            </tr>
                        </tbody>
                        <tfoot v-if="q.answer.extra">
                            <tr class="border-t border-line font-bold">
                                <td v-for="(c, i) in q.answer.extra" :key="i" class="py-2" :class="i > 0 ? 'text-right tabular-nums' : ''">{{ c }}</td>
                            </tr>
                        </tfoot>
                    </table>
                </div>
                <p v-if="q.answer.note" class="mt-2 text-xs text-muted">{{ q.answer.note }}</p>
                <p class="mt-1 text-xs text-muted">{{ q.answer.computed }}</p>
            </template>
        </section>

        <div v-if="history.length" class="mt-4 flex flex-wrap items-center gap-3 text-xs text-muted">
            <span>Le domande restano {{ keepDays }} giorni e le vedi solo tu.</span>
            <button type="button" class="btn btn-secondary btn-sm" @click="clear">Cancella la cronologia</button>
        </div>
    </AppLayout>
</template>
