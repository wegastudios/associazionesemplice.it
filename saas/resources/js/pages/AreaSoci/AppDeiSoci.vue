<script setup>
import { Head, router, useForm } from '@inertiajs/vue3';
import AppLayout from '../../layouts/AppLayout.vue';

const props = defineProps({ app: Object });
const appForm = useForm({ enabled: props.app.enabled, push: props.app.push, name: props.app.name, short_name: props.app.short_name });
const resetPushKeys = () => window.confirm('Rifare le chiavi? I dispositivi dei soci smettono di ricevere le notifiche finché non le riattivano.')
    && router.delete('/gestionale/area-soci/app/chiavi', { preserveScroll: true });
const saveApp = () => appForm.put('/gestionale/area-soci/app', { preserveScroll: true });
</script>

<template>
    <Head title="App dei soci" />
    <AppLayout>
        <h1 class="mb-1 text-2xl font-bold">App dei soci</h1>
        <p class="mb-6 text-sm text-muted">L'area soci diventa un'app che i soci installano sul telefono, con le notifiche. Spenta di partenza: resta com'è finché non la accendi.</p>
        <form class="card space-y-3 p-4 text-sm sm:p-5" novalidate @submit.prevent="saveApp">
            <h2 class="text-lg font-bold">App dei soci</h2>
            <label class="flex items-start gap-2"><input v-model="appForm.enabled" type="checkbox" class="mt-1" />
                <span>I soci possono installare l'area soci come app sul telefono
                    <span class="block text-muted">Spenta, non cambia nulla. Accesa, l'area soci propone l'installazione e mostra una pagina «Sei offline» senza connessione; le pagine con i dati personali non si salvano mai sul telefono.</span></span></label>
            <label class="flex items-start gap-2"><input v-model="appForm.push" type="checkbox" class="mt-1" :disabled="!appForm.enabled || !app.push_supported" />
                <span>Notifiche sul telefono dei soci
                    <span class="block text-muted">Ogni socio le attiva dal suo profilo, su ogni dispositivo. Le email continuano a partire come sempre. Le chiavi si creano da sole e restano cifrate.</span></span></label>
            <label class="block max-w-sm space-y-1"><span class="font-semibold">Nome dell'app</span><input v-model="appForm.name" class="field" maxlength="45" placeholder="Il nome dell'associazione" /></label>
            <label class="block max-w-xs space-y-1"><span class="font-semibold">Nome corto (sotto l'icona)</span><input v-model="appForm.short_name" class="field" maxlength="12" /></label>
            <div class="flex flex-wrap items-center gap-3">
                <button type="submit" class="btn btn-primary" :disabled="appForm.processing">Salva</button>
                <button v-if="app.push" type="button" class="btn btn-ghost text-danger" @click="resetPushKeys">Rifai le chiavi delle notifiche</button>
            </div>
        </form>
    </AppLayout>
</template>
