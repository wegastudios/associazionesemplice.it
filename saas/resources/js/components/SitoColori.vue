<script setup>
import { router } from '@inertiajs/vue3';
import { ref } from 'vue';

const props = defineProps({ siteId: String, theme: Object });
const emit = defineEmits(['changed']);

const primary = ref(props.theme.primary ?? props.theme.palettes.find((p) => p.value === props.theme.palette)?.color ?? '#0b5c8a');
const error = ref('');
const busy = ref(false);
const send = (data) => router.put(`/gestionale/sito/${props.siteId}/colori`, data, {
    preserveScroll: true,
    onStart: () => { error.value = ''; busy.value = true; },
    onSuccess: () => emit('changed'),
    onError: (e) => { error.value = e.colors ?? 'Non è stato possibile salvare i colori.'; },
    onFinish: () => { busy.value = false; },
});
const uploadLogo = (event) => {
    const file = event.target.files?.[0];
    if (!file) return;
    router.post(`/gestionale/sito/${props.siteId}/logo`, { logo: file }, {
        forceFormData: true,
        preserveScroll: true,
        onStart: () => { error.value = ''; busy.value = true; },
        onSuccess: () => emit('changed'),
        onError: (e) => { error.value = e.logo ?? 'Non è stato possibile caricare il logo.'; },
        onFinish: () => { busy.value = false; event.target.value = ''; },
    });
};
const removeLogo = () => router.delete(`/gestionale/sito/${props.siteId}/logo`, { preserveScroll: true, onSuccess: () => emit('changed') });
</script>

<template>
    <details class="card mb-4 p-4">
        <summary class="cursor-pointer font-semibold">Colori del sito</summary>
        <p class="mt-2 text-sm text-muted">Scegli una palette già controllata per la leggibilità, oppure il colore ufficiale della tua associazione. Se il colore è troppo chiaro per leggere il testo, lo scuriamo quel tanto che basta.</p>
        <div class="mt-3 flex flex-wrap gap-2" role="group" aria-label="Palette">
            <button v-for="p in theme.palettes" :key="p.value" type="button" class="btn btn-secondary" :aria-pressed="theme.palette === p.value && !theme.primary" :disabled="busy" @click="send({ palette: p.value, reset: true })">
                <span class="mr-2 inline-block h-4 w-4 rounded-full border border-line align-middle" :style="{ background: p.color }" aria-hidden="true"></span>{{ p.label }}
            </button>
        </div>
        <div class="mt-3 flex flex-wrap items-end gap-2">
            <div class="space-y-1">
                <label for="colore-marchio" class="block text-sm font-semibold">Colore ufficiale</label>
                <div class="flex gap-2">
                    <input id="colore-marchio-selettore" v-model="primary" type="color" class="h-11 w-14 rounded border border-line" aria-label="Scegli il colore" />
                    <input id="colore-marchio" v-model="primary" class="field w-32" type="text" maxlength="7" placeholder="#1f6b3a" />
                </div>
            </div>
            <button type="button" class="btn btn-primary" :disabled="busy" @click="send({ primary })">Usa questo colore</button>
            <button v-if="theme.primary" type="button" class="btn btn-secondary" :disabled="busy" @click="send({ reset: true })">Torna ai colori della palette</button>
        </div>
        <p v-if="theme.primary" class="mt-2 text-sm text-muted">In uso: {{ theme.primary }}</p>
        <div class="mt-4 space-y-1">
            <label for="logo-file" class="block text-sm font-semibold">Logo dell’associazione</label>
            <div class="flex flex-wrap items-center gap-2">
                <input id="logo-file" class="field" type="file" accept="image/jpeg,image/png,image/gif,image/webp" @change="uploadLogo" />
                <button v-if="theme.logo" type="button" class="btn btn-secondary" :disabled="busy" @click="removeLogo">Togli il logo</button>
            </div>
            <p v-if="theme.logo" class="text-sm text-muted">Il logo compare nell’intestazione del sito.</p>
        </div>
        <div v-if="theme.suggested?.length" class="mt-3">
            <p class="text-sm font-semibold">Colori trovati nel tuo logo</p>
            <div class="mt-1 flex flex-wrap gap-2">
                <button v-for="c in theme.suggested" :key="c" type="button" class="btn btn-secondary" :disabled="busy" :aria-label="`Usa il colore ${c}`" @click="primary = c; send({ primary: c })">
                    <span class="mr-2 inline-block h-4 w-4 rounded-full border border-line align-middle" :style="{ background: c }" aria-hidden="true"></span>{{ c }}
                </button>
            </div>
        </div>
        <p v-if="error" class="mt-2 text-sm font-semibold text-danger" role="alert">{{ error }}</p>
    </details>
</template>
