<script setup>
import { Head, Link, useForm } from '@inertiajs/vue3';
import AppLayout from '../../layouts/AppLayout.vue';
import FormField from '../../components/FormField.vue';
import TextInput from '../../components/TextInput.vue';

const props = defineProps({ sites: Array, allowed: Number, profiles: Array });

const create = useForm({ label: '', profile: props.profiles?.[0]?.value ?? 'aps', subdomain: '' });
const statusLabel = { draft: 'in preparazione', published: 'online', offline: 'offline' };
</script>

<template>
    <Head title="Siti web" />
    <AppLayout>
        <div class="mb-6">
            <h1 class="text-2xl font-bold">Siti web</h1>
            <p class="text-sm text-muted">Il sito dell’associazione si prepara qui: scegli il tipo di ente e ritocca i testi. Siti nel tuo piano: {{ allowed }}.</p>
        </div>

        <div class="card mb-6 overflow-x-auto">
            <table class="w-full text-sm">
                <thead class="text-left text-muted">
                    <tr>
                        <th class="px-4 py-3 font-semibold">Sito</th>
                        <th class="px-4 py-3 font-semibold">Indirizzo</th>
                        <th class="px-4 py-3 font-semibold">Stato</th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-if="!sites.length"><td colspan="3" class="px-4 py-6 text-center text-muted">Nessun sito: crea il primo qui sotto.</td></tr>
                    <tr v-for="s in sites" :key="s.id" class="border-t border-line">
                        <td class="px-4 py-3"><Link :href="`/gestionale/sito/${s.id}`" class="font-semibold text-accent hover:underline">{{ s.label }}</Link></td>
                        <td class="px-4 py-3">{{ s.subdomain }}.associazionesemplice.it</td>
                        <td class="px-4 py-3 text-muted">{{ statusLabel[s.status] ?? s.status }}</td>
                    </tr>
                </tbody>
            </table>
        </div>

        <form v-if="sites.length < allowed" class="card max-w-xl space-y-4 p-5" @submit.prevent="create.post('/gestionale/sito')">
            <h2 class="text-lg font-semibold">Nuovo sito</h2>
            <FormField id="site-label" label="Nome del sito (lo vedi solo tu)" :error="create.errors.label">
                <TextInput id="site-label" v-model="create.label" :invalid="!!create.errors.label" />
            </FormField>
            <FormField id="site-profile" label="Che tipo di associazione siete?" :error="create.errors.profile">
                <select id="site-profile" v-model="create.profile" class="field">
                    <option v-for="p in profiles" :key="p.value" :value="p.value">{{ p.label }}</option>
                </select>
            </FormField>
            <FormField id="site-subdomain" label="Indirizzo del sito" hint="Da 3 a 63 lettere minuscole, numeri e trattini. Si può cambiare una volta l’anno." :error="create.errors.subdomain">
                <div class="flex items-center gap-2">
                    <TextInput id="site-subdomain" v-model="create.subdomain" :invalid="!!create.errors.subdomain" />
                    <span class="whitespace-nowrap text-sm text-muted">.associazionesemplice.it</span>
                </div>
            </FormField>
            <button type="submit" class="btn btn-primary" :disabled="create.processing">Crea il sito</button>
        </form>
        <p v-else class="text-sm text-muted">Hai creato tutti i siti compresi nel tuo piano.</p>
    </AppLayout>
</template>
