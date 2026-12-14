<script setup>
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import AppLayout from '../../layouts/AppLayout.vue';

const props = defineProps({ poll: Object, options: Array, results: Object, voters: Array, hidden: Boolean, kinds: Array, audiences: Array, activities: Array, locked: Boolean, canEdit: Boolean });

const form = useForm({
    kind: props.poll.kind, title: props.poll.title, question: props.poll.question, opens_at: props.poll.opens_at, closes_at: props.poll.closes_at,
    options: props.options.map((o) => o.label).join('\n'), multiple: props.poll.multiple, max_choices: props.poll.max_choices, secret: props.poll.secret,
    show_results: props.poll.show_results, notify: props.poll.notify, audience: props.poll.audience, activity_id: props.poll.activity_id ?? '',
});
const save = () => form.put(`/gestionale/vita-associativa/votazioni/${props.poll.id}`, { preserveScroll: true });
const remove = () => {
    if (window.confirm(`Togliere dal registro «${props.poll.title}»?`)) router.post(`/gestionale/vita-associativa/votazioni/${props.poll.id}/togli`, {});
};
</script>

<template>
    <Head :title="poll.title" />
    <AppLayout>
        <div class="mb-6">
            <Link href="/gestionale/vita-associativa/votazioni" class="text-sm text-accent hover:underline">← Votazioni e sondaggi</Link>
            <h1 class="text-2xl font-bold">{{ poll.title }}</h1>
            <p class="text-sm text-muted">{{ poll.kind_label }} · {{ poll.status_label }}<span v-if="poll.secret"> · voto segreto</span></p>
        </div>

        <section class="card mb-6 p-4">
            <h2 class="mb-2 text-lg font-semibold">Risultati</h2>
            <p class="mb-3 text-sm">Hanno votato <strong>{{ results.voters }}</strong> su <strong>{{ results.eligible }}</strong> con diritto di voto.</p>
            <p v-if="hidden" class="text-sm text-muted">Voto segreto: i risultati e chi ha votato si vedono a votazione chiusa.</p>
            <p v-else class="mb-3 flex flex-wrap gap-3">
                <a class="btn btn-secondary" :href="`/gestionale/vita-associativa/votazioni/${poll.id}/risultati.pdf`">Verbale dei risultati (PDF)</a>
                <a class="btn btn-secondary" :href="`/gestionale/vita-associativa/votazioni/${poll.id}/risultati.csv`">Risultati (CSV)</a>
            </p>
            <ul class="space-y-2 text-sm">
                <li v-for="o in results.options" :key="o.id">
                    <div class="flex justify-between"><span :class="results.winners.includes(o.id) ? 'font-semibold' : ''">{{ o.label }}</span><span class="tabular-nums">{{ o.count }} ({{ o.percent }}%)</span></div>
                    <div class="h-2 rounded bg-line"><div class="h-2 rounded bg-accent" :style="{ width: o.percent + '%' }"></div></div>
                    <p v-if="o.names.length" class="mt-1 text-xs text-muted">{{ o.names.join(', ') }}</p>
                </li>
            </ul>
            <details v-if="voters.length" class="mt-3 text-sm">
                <summary class="cursor-pointer text-accent">Chi ha votato ({{ voters.length }})</summary>
                <p class="mt-1 text-muted">{{ voters.join(', ') }}</p>
            </details>
        </section>

        <form v-if="canEdit" class="card mb-6 grid gap-3 p-4 sm:grid-cols-2 xl:grid-cols-4" @submit.prevent="save">
            <p v-if="locked" class="text-sm text-muted sm:col-span-2 xl:col-span-4">Ci sono già dei voti: risposte, tipo di scelta, segretezza e chi vota non si cambiano più.</p>
            <div>
                <label for="v-open" class="mb-1 block text-sm font-semibold">Si apre</label>
                <input id="v-open" v-model="form.opens_at" type="datetime-local" class="field w-full" required />
            </div>
            <div>
                <label for="v-close" class="mb-1 block text-sm font-semibold">Si chiude</label>
                <input id="v-close" v-model="form.closes_at" type="datetime-local" class="field w-full" required />
            </div>
            <div class="sm:col-span-2">
                <label for="v-title" class="mb-1 block text-sm font-semibold">Titolo</label>
                <input id="v-title" v-model="form.title" class="field w-full" maxlength="190" required />
            </div>
            <div class="sm:col-span-2">
                <label for="v-q" class="mb-1 block text-sm font-semibold">Testo</label>
                <textarea id="v-q" v-model="form.question" class="field w-full" rows="4" maxlength="3000"></textarea>
            </div>
            <div class="sm:col-span-2">
                <label for="v-opt" class="mb-1 block text-sm font-semibold">Risposte (una per riga)</label>
                <textarea id="v-opt" v-model="form.options" class="field w-full" rows="4" :disabled="locked"></textarea>
            </div>
            <div class="flex flex-wrap items-center gap-4 text-sm sm:col-span-2 xl:col-span-4">
                <label class="flex items-center gap-2"><input v-model="form.multiple" type="checkbox" :disabled="locked" /> Più risposte</label>
                <label class="flex items-center gap-2"><input v-model="form.secret" type="checkbox" :disabled="locked" /> Voto segreto</label>
                <label class="flex items-center gap-2"><input v-model="form.show_results" type="checkbox" /> Risultati ai soci a votazione chiusa</label>
                <label class="flex items-center gap-2"><input v-model="form.notify" type="checkbox" /> Avvisa i soci</label>
            </div>
            <p v-if="form.errors.form" class="text-sm text-danger sm:col-span-2 xl:col-span-4" role="alert">{{ form.errors.form }}</p>
            <div class="flex gap-3 sm:col-span-2 xl:col-span-4">
                <button type="submit" class="btn btn-primary" :disabled="form.processing">Salva</button>
                <button type="button" class="btn btn-secondary" @click="remove">Togli dal registro</button>
            </div>
        </form>
    </AppLayout>
</template>
