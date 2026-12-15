<script setup>
import { router } from '@inertiajs/vue3';
import { reactive, ref } from 'vue';

const props = defineProps({ siteId: String, services: Object });

const values = reactive(Object.fromEntries(props.services.items.map((s) => [s.code, Object.fromEntries(s.params.map((p) => [p.key, p.value]))])));
const accepted = reactive({});
const error = ref('');
const busy = ref('');

const verb = (method, url, data, opts) => (method === 'delete' ? router.delete(url, { data, ...opts }) : router[method](url, data, opts));
const send = (method, code, data) => {
    error.value = '';
    busy.value = code;
    verb(method, `/gestionale/sito/${props.siteId}/servizi/${code}`, data, {
        preserveScroll: true,
        onError: (e) => { error.value = e.service ?? 'Non è stato possibile salvare.'; },
        onFinish: () => { busy.value = ''; },
    });
};
const turnOn = (code) => send('put', code, { params: values[code], accepted: accepted[code] ? props.services.version : null });
const turnOff = (code) => send('delete', code, {});
</script>

<template>
    <details class="card mb-4 p-4">
        <summary class="cursor-pointer font-semibold">Servizi e cookie ({{ services.items.filter((s) => s.active).length }} attivi)</summary>
        <p class="mt-2 text-sm text-muted">Collega al sito servizi di altri, per esempio le statistiche. Quelli che usano cookie partono solo dopo il consenso di chi visita; la pagina «Cookie e servizi» e l'informativa si aggiornano da sole. La mappa compare in fondo alla pagina dei contatti, i video in fondo alla pagina principale. Le modifiche valgono sul sito pubblicato entro un paio di minuti.</p>
        <p v-if="error" class="mt-2 text-sm font-semibold text-danger" role="alert">{{ error }}</p>
        <ul class="mt-3 divide-y divide-line">
            <li v-for="s in services.items" :key="s.code" class="space-y-2 py-3">
                <p class="font-semibold">{{ s.name }} <span class="ml-1 text-sm font-normal text-muted">{{ s.category }}{{ s.consent ? ', con consenso' : ', senza consenso' }}{{ s.active ? ' · attivo' : '' }}</span></p>
                <p class="text-sm text-muted">{{ s.purpose }} Fornitore: {{ s.vendor }}.</p>
                <div v-for="p in s.params" :key="p.key" class="max-w-xl">
                    <label :for="`sv-${s.code}-${p.key}`" class="block text-sm font-semibold">{{ p.label }}</label>
                    <input :id="`sv-${s.code}-${p.key}`" v-model="values[s.code][p.key]" class="field" type="text" autocomplete="off" />
                </div>
                <label class="flex items-start gap-2 text-sm">
                    <input v-model="accepted[s.code]" type="checkbox" class="mt-1" />
                    <span>{{ services.text }}</span>
                </label>
                <div class="flex flex-wrap gap-2">
                    <button type="button" class="btn btn-primary" :disabled="busy === s.code || !accepted[s.code]" @click="turnOn(s.code)">{{ s.active ? 'Salva' : 'Attiva' }}</button>
                    <button v-if="s.active" type="button" class="btn btn-secondary" :disabled="busy === s.code" @click="turnOff(s.code)">Spegni</button>
                </div>
            </li>
        </ul>
    </details>
</template>
