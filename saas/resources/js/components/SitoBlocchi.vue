<script setup>
// Strumenti base per i blocchi di una pagina: rinomina la pagina, aggiungi un blocco, e (per ogni blocco) sposta, cambia
// aspetto, togli. Niente trascinamenti: pochi pulsanti, tutti raggiungibili da tastiera.
import { router } from '@inertiajs/vue3';
import { ref } from 'vue';

const props = defineProps({ siteId: String, page: Object, addable: Array });
const emit = defineEmits(['changed']);

const title = ref(props.page.title);
const type = ref('');
const error = ref('');
const busy = ref(false);
const base = `/gestionale/sito/${props.siteId}`;
const verb = (method, url, data, opts) => (method === 'delete' ? router.delete(url, { data, ...opts }) : router[method](url, data, opts));
const call = (method, url, data) => verb(method, url, data, {
    preserveScroll: true,
    onStart: () => { error.value = ''; busy.value = true; },
    onSuccess: () => emit('changed'),
    onError: (e) => { error.value = e.blocks ?? 'Non è stato possibile salvare.'; },
    onFinish: () => { busy.value = false; },
});
const rename = () => { if (title.value !== props.page.title) call('put', `${base}/pagina`, { page: props.page.page, title: title.value }); };
const add = () => { if (type.value) { call('post', `${base}/blocchi`, { page: props.page.page, type: type.value }); type.value = ''; } };
</script>

<template>
    <section class="card space-y-3 p-4" aria-label="Strumenti della pagina">
        <div class="flex flex-wrap items-end gap-2">
            <div class="space-y-1">
                <label for="pagina-nome" class="block text-sm font-semibold">Nome della pagina</label>
                <input id="pagina-nome" v-model="title" class="field" type="text" maxlength="60" @change="rename" />
            </div>
            <div class="space-y-1">
                <label for="blocco-nuovo" class="block text-sm font-semibold">Aggiungi un blocco</label>
                <select id="blocco-nuovo" v-model="type" class="field">
                    <option value="">Scegli…</option>
                    <option v-for="a in addable" :key="a.type" :value="a.type">{{ a.label }}</option>
                </select>
            </div>
            <button type="button" class="btn btn-secondary" :disabled="!type || busy" @click="add">Aggiungi</button>
        </div>
        <p v-if="error" class="text-sm font-semibold text-danger" role="alert">{{ error }}</p>
    </section>
</template>
