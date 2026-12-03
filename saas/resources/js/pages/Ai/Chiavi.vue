<script setup>
import { Head, router, useForm } from '@inertiajs/vue3';
import { computed } from 'vue';
import AppLayout from '../../layouts/AppLayout.vue';
import FormField from '../../components/FormField.vue';
import TextInput from '../../components/TextInput.vue';
const props = defineProps({ settings: Object, providers: Array });
const form = useForm({
    provider: props.settings.provider ?? props.providers[0].id,
    model: props.settings.model ?? props.providers[0].models[0],
    api_key: '',
});
const models = computed(() => props.providers.find((p) => p.id === form.provider)?.models ?? []);
const others = computed(() => props.providers.find((p) => p.id === form.provider)?.others ?? []);
const changeProvider = () => { form.model = models.value[0] ?? ''; };
const check = () => router.post('/gestionale/ai/prova', {}, { preserveScroll: true });
const clear = () => router.delete('/gestionale/ai', { preserveScroll: true });
</script>
<template>
    <Head title="AI con la tua chiave" />
    <AppLayout>
        <div class="mb-6">
            <h1 class="text-2xl font-bold">AI con la tua chiave</h1>
            <p class="text-sm text-muted">Puoi usare l'AI del gestionale (per esempio per scrivere il sito) con il fornitore che preferisci e la tua chiave: paghi direttamente a lui, da noi non costa nulla. La chiave resta cifrata e non viene mai mostrata. Per evitare abusi c'è un tetto tecnico di richieste al mese per ogni funzione, che si azzera ogni mese.</p>
        </div>
        <p v-if="form.errors.ai" class="mb-3 text-sm font-semibold text-danger" role="alert">{{ form.errors.ai }}</p>
        <form class="card max-w-xl space-y-4 p-5" @submit.prevent="form.put('/gestionale/ai', { preserveScroll: true, onSuccess: () => form.reset('api_key') })">
            <FormField id="ai-provider" label="Fornitore">
                <select id="ai-provider" v-model="form.provider" class="field" @change="changeProvider">
                    <option v-for="p in providers" :key="p.id" :value="p.id">{{ p.label }}</option>
                </select>
            </FormField>
            <FormField id="ai-model" label="Modello" :error="form.errors.model">
                <select id="ai-model" v-model="form.model" class="field">
                    <option v-for="m in models" :key="m" :value="m">{{ m }}</option>
                    <optgroup v-if="others.length" label="Altri modelli">
                        <option v-for="m in others" :key="m" :value="m">{{ m }}</option>
                    </optgroup>
                </select>
            </FormField>
            <FormField id="ai-key" label="Chiave" :hint="settings.hasKey ? 'Una chiave è già salvata: lasciala vuota per tenerla.' : 'Incolla la chiave che ti ha dato il fornitore.'" :error="form.errors.api_key">
                <TextInput id="ai-key" v-model="form.api_key" type="password" autocomplete="off" />
            </FormField>
            <div class="flex flex-wrap gap-2">
                <button type="submit" class="btn btn-primary" :disabled="form.processing">Salva</button>
                <button v-if="settings.hasKey" type="button" class="btn btn-secondary" @click="check">Prova il collegamento</button>
                <button v-if="settings.hasKey" type="button" class="btn btn-secondary" @click="clear">Togli la chiave</button>
            </div>
        </form>
    </AppLayout>
</template>
