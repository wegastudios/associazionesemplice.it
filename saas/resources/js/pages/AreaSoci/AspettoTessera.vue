<script setup>
import { Head, useForm } from '@inertiajs/vue3';
import AppLayout from '../../layouts/AppLayout.vue';

const props = defineProps({ color: String, hasLogo: Boolean, hasBackground: Boolean });
const form = useForm({ color: props.color, logo: null, background: null, remove_logo: false, remove_background: false });
const save = () => form.post('/gestionale/area-soci/tessera', { forceFormData: true, preserveScroll: true, onSuccess: () => form.reset('logo', 'background', 'remove_logo', 'remove_background') });
</script>

<template>
    <Head title="Aspetto della tessera" />
    <AppLayout>
        <h1 class="mb-1 text-2xl font-bold">Aspetto della tessera</h1>
        <p class="mb-6 text-sm text-muted">Colore della fascia, logo e immagine di sfondo della tessera in PDF dei soci.</p>
        <form class="card space-y-4 p-4 text-sm sm:p-5" novalidate @submit.prevent="save">
            <label class="block space-y-1"><span class="font-semibold">Colore della fascia</span>
                <input v-model="form.color" type="color" class="block h-10 w-24" />
                <span class="block text-muted">Il nome dell'associazione è scritto in bianco: scegli un colore scuro.</span>
                <span v-if="form.errors.color" class="block text-danger">{{ form.errors.color }}</span></label>
            <div class="space-y-1">
                <label class="block space-y-1"><span class="font-semibold">Logo</span>
                    <input type="file" accept="image/png,image/jpeg,image/webp" class="field" @change="form.logo = $event.target.files[0] ?? null" /></label>
                <label v-if="hasLogo" class="flex items-center gap-2"><input v-model="form.remove_logo" type="checkbox" /> Togli il logo attuale</label>
                <p v-if="form.errors.logo" class="text-danger">{{ form.errors.logo }}</p>
            </div>
            <div class="space-y-1">
                <label class="block space-y-1"><span class="font-semibold">Immagine di sfondo</span>
                    <input type="file" accept="image/png,image/jpeg,image/webp" class="field" @change="form.background = $event.target.files[0] ?? null" />
                    <span class="block text-muted">Meglio chiara: sopra ci sono i dati del socio in nero.</span></label>
                <label v-if="hasBackground" class="flex items-center gap-2"><input v-model="form.remove_background" type="checkbox" /> Togli lo sfondo attuale</label>
                <p v-if="form.errors.background" class="text-danger">{{ form.errors.background }}</p>
            </div>
            <div class="flex flex-wrap gap-2">
                <button type="submit" class="btn btn-primary" :disabled="form.processing">Salva</button>
                <a class="btn btn-secondary" href="/gestionale/area-soci/tessera/anteprima" target="_blank" rel="noopener">Anteprima (PDF)</a>
            </div>
        </form>
    </AppLayout>
</template>
