<script setup>
import { computed } from 'vue';
import { Head, router, useForm } from '@inertiajs/vue3';
import AppLayout from '../../layouts/AppLayout.vue';
import PageHeader from '../../components/ui/PageHeader.vue';

const props = defineProps({ year: Number, years: Array, sections: Array, closed: Boolean, canEdit: Boolean, maxLength: Number });

const form = useForm({ texts: Object.fromEntries(props.sections.map((s) => [s.key, s.body])) });
const editable = computed(() => props.canEdit && !props.closed);
const written = computed(() => props.sections.filter((s) => (form.texts[s.key] ?? '').trim() !== '').length);
const save = () => form.put(`/gestionale/relazione-di-missione/${props.year}`, { preserveScroll: true });
const pick = (e) => router.get('/gestionale/relazione-di-missione', { anno: e.target.value });
</script>

<template>
    <Head title="Relazione di missione" />
    <AppLayout>
        <PageHeader title="Relazione di missione" subtitle="Il Mod. C del bilancio: un testo per ogni punto del modello, per anno fiscale. I numeri restano nello stato patrimoniale e nel rendiconto gestionale della partita doppia." />

        <p class="mb-4 rounded border border-warn-ink/30 bg-warn-soft p-3 text-sm text-warn-ink" role="note">
            I punti seguono il modello dei bilanci degli enti del Terzo settore. Scrivi solo quelli che riguardano l’associazione e fai rileggere la relazione al commercialista prima dell’assemblea.
        </p>

        <div class="mb-4 flex flex-wrap items-center gap-3 text-sm">
            <label v-if="years.length > 1" class="flex items-center gap-2"><span class="font-semibold">Anno</span>
                <select :value="year" class="field" @change="pick"><option v-for="y in years" :key="y" :value="y">{{ y }}</option></select>
            </label>
            <span v-else class="font-semibold">Anno {{ year }}</span>
            <span class="text-muted">{{ written }} punti scritti su {{ sections.length }}</span>
            <span v-if="closed" class="text-warn-ink">Anno chiuso: la relazione si legge soltanto.</span>
        </div>

        <form class="space-y-3" @submit.prevent="save">
            <div v-for="s in sections" :key="s.key" class="card space-y-2 p-4">
                <label :for="`mc-${s.key}`" class="block font-semibold">{{ s.title }}</label>
                <p class="text-sm text-muted">{{ s.hint }}</p>
                <textarea v-if="editable" :id="`mc-${s.key}`" v-model="form.texts[s.key]" rows="4" :maxlength="maxLength" class="field w-full"></textarea>
                <p v-else :id="`mc-${s.key}`" class="whitespace-pre-line text-sm">{{ s.body || '—' }}</p>
                <p v-if="form.errors[`texts.${s.key}`]" class="text-sm text-danger" role="alert">{{ form.errors[`texts.${s.key}`] }}</p>
            </div>
            <div v-if="editable" class="sticky bottom-0 bg-surface py-3">
                <button type="submit" class="btn btn-primary" :disabled="form.processing">Salva la relazione</button>
            </div>
        </form>
    </AppLayout>
</template>
