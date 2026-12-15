<script setup>
import { router } from '@inertiajs/vue3';
import { ref } from 'vue';

const props = defineProps({ siteId: String, page: String, section: Object, first: Boolean, last: Boolean, only: Boolean });
const emit = defineEmits(['changed']);
const error = ref('');
const base = `/gestionale/sito/${props.siteId}/blocchi`;
const verb = (method, url, data, opts) => (method === 'delete' ? router.delete(url, { data, ...opts }) : router[method](url, data, opts));
const call = (method, url, data) => verb(method, url, data, {
    preserveScroll: true,
    onStart: () => { error.value = ''; },
    onSuccess: () => emit('changed'),
    onError: (e) => { error.value = e.blocks ?? 'Non è stato possibile salvare.'; },
});
const move = (direction) => call('put', `${base}/sposta`, { page: props.page, section: props.section.id, direction });
const variant = (v) => call('put', `${base}/variante`, { page: props.page, section: props.section.id, variant: Number(v) });
const remove = () => { if (window.confirm('Togliere questo blocco dalla pagina? I testi che hai scritto andranno persi.')) call('delete', base, { page: props.page, section: props.section.id }); };
</script>

<template>
    <div class="flex flex-wrap items-center gap-2 text-sm" role="group" :aria-label="`Strumenti del blocco ${section.label}`">
        <button type="button" class="btn btn-secondary" :disabled="first" :aria-label="`Sposta su: ${section.label}`" @click="move('up')">↑ Su</button>
        <button type="button" class="btn btn-secondary" :disabled="last" :aria-label="`Sposta giù: ${section.label}`" @click="move('down')">↓ Giù</button>
        <label v-if="section.variants > 1" class="flex items-center gap-1">
            Aspetto
            <select class="field" :value="section.variant" @change="variant($event.target.value)">
                <option v-for="n in section.variants" :key="n" :value="n">{{ n }}</option>
            </select>
        </label>
        <button type="button" class="btn btn-secondary" :disabled="only" :aria-label="`Togli il blocco ${section.label}`" @click="remove">Togli</button>
        <span v-if="error" class="font-semibold text-danger" role="alert">{{ error }}</span>
    </div>
</template>
