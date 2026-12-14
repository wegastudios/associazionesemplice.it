<script setup>
import { router } from '@inertiajs/vue3';
import { ref } from 'vue';

const props = defineProps({ siteId: String, years: Array, present: Boolean });
const emit = defineEmits(['changed']);

const year = ref(props.years[0]?.year);
const error = ref('');
const busy = ref(false);
const options = () => ({
    preserveScroll: true,
    onStart: () => { error.value = ''; busy.value = true; },
    onSuccess: () => emit('changed'),
    onError: (e) => { error.value = e.transparency ?? 'Non è stato possibile preparare la pagina.'; },
    onFinish: () => { busy.value = false; },
});
const prepare = () => router.put(`/gestionale/sito/${props.siteId}/trasparenza`, { year: year.value }, options());
const remove = () => router.delete(`/gestionale/sito/${props.siteId}/trasparenza`, options());
</script>

<template>
    <details class="card mb-4 p-4">
        <summary class="cursor-pointer font-semibold">Trasparenza: contributi pubblici</summary>
        <p class="mt-2 text-sm text-muted">Copia in una pagina del sito i contributi pubblici registrati in contabilità. Prepara solo la bozza: controlla che cosa va pubblicato con il tuo commercialista, poi pubblica il sito.</p>
        <ul class="mt-2 list-disc pl-5 text-sm">
            <li v-for="y in years" :key="y.year">{{ y.year }}: {{ y.rows }} voci, {{ y.total }} (soglia {{ y.threshold }}; {{ y.mustPublish ? 'da pubblicare' : 'sotto la soglia' }}, entro il {{ y.due }})</li>
        </ul>
        <p v-if="error" class="mt-2 text-sm font-semibold text-danger" role="alert">{{ error }}</p>
        <div class="mt-3 flex flex-wrap items-center gap-2">
            <label for="trasparenza-anno" class="text-sm font-semibold">Anno</label>
            <select id="trasparenza-anno" v-model="year" class="field w-auto">
                <option v-for="y in years" :key="y.year" :value="y.year">{{ y.year }}</option>
            </select>
            <button type="button" class="btn btn-primary" :disabled="busy" @click="prepare">{{ present ? 'Aggiorna la pagina' : 'Prepara la pagina' }}</button>
            <button v-if="present" type="button" class="btn btn-secondary" :disabled="busy" @click="remove">Togli la pagina</button>
        </div>
    </details>
</template>
