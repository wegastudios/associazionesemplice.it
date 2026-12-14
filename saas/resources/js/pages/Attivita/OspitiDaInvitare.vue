<script setup>
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import AppLayout from '../../layouts/AppLayout.vue';

const props = defineProps({ rows: Array, limit: Number, canEdit: Boolean, canSettings: Boolean });
const limitForm = useForm({ limit: props.limit });
const saveLimit = () => limitForm.put('/gestionale/attivita/ospiti-da-invitare/soglia', { preserveScroll: true });
const done = (r) => router.post(`/gestionale/attivita/ospiti-da-invitare/${r.person_id}/fatto`, {}, { preserveScroll: true });
</script>

<template>
    <Head title="Ospiti da invitare" />
    <AppLayout>
        <p class="mb-2 text-sm"><Link href="/gestionale/attivita" class="text-accent hover:underline">← Attività</Link></p>
        <h1 class="text-2xl font-bold">Ospiti da invitare ad associarsi</h1>
        <p class="mb-4 text-sm text-muted">Nascono quando si registra l'ingresso di un ospite non socio a un evento o oltre la soglia di ingressi. Nessuna email: sono un promemoria per la segreteria.</p>
        <section class="card p-4">
            <p v-if="!rows.length" class="text-sm text-muted">Nessun ospite da invitare.</p>
            <ul v-else class="divide-y divide-line text-sm">
                <li v-for="r in rows" :key="r.person_id" class="flex flex-wrap items-center gap-3 py-2">
                    <div><Link :href="`/gestionale/soci/${r.person_id}`" class="font-semibold hover:underline">{{ r.name }}</Link>
                        <span class="block text-xs text-muted">{{ r.date }} · {{ r.activity }} · {{ r.reasons }}</span></div>
                    <button v-if="canEdit" type="button" class="btn btn-secondary ml-auto" @click="done(r)">Fatto</button>
                </li>
            </ul>
        </section>
        <section v-if="canSettings" class="mt-6 card p-4" aria-labelledby="soglia">
            <h2 id="soglia" class="mb-2 text-lg font-bold">Soglia di ingressi</h2>
            <form class="flex flex-wrap items-end gap-3 text-sm" @submit.prevent="saveLimit">
                <label class="space-y-1"><span class="block font-semibold">Proponi l'adesione a un ospite dopo</span>
                    <input v-model.number="limitForm.limit" type="number" min="0" max="999" class="field w-28" /> ingressi</label>
                <button type="submit" class="btn btn-secondary" :disabled="limitForm.processing">Salva</button>
            </form>
            <p class="mt-2 text-xs text-muted">0 = nessuna soglia: l'avviso nasce solo per gli ingressi agli eventi.</p>
            <p v-if="limitForm.errors.limit" class="font-semibold text-danger" role="alert">{{ limitForm.errors.limit }}</p>
        </section>
    </AppLayout>
</template>
