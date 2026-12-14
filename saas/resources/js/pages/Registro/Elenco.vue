<script setup>
import { Head, Link, router } from '@inertiajs/vue3';
import AppLayout from '../../layouts/AppLayout.vue';
import EmptyState from '../../components/ui/EmptyState.vue';
import PageHeader from '../../components/ui/PageHeader.vue';

const props = defineProps({ rows: Array, type: String, types: Array, next: { type: Number, default: null } });
const filter = (tipo) => router.get('/gestionale/registro', tipo ? { tipo } : {}, { preserveState: true, replace: true });
const when = (at) => {
    const d = new Date(at);
    return Number.isNaN(d.getTime()) ? at : d.toLocaleString('it-IT', { timeZone: 'Europe/Rome', day: '2-digit', month: '2-digit', year: 'numeric', hour: '2-digit', minute: '2-digit' });
};
const nextUrl = () => `/gestionale/registro?${new URLSearchParams({ ...(props.type ? { tipo: props.type } : {}), prima: String(props.next) })}`;
</script>

<template>
    <Head title="Registro delle azioni" />
    <AppLayout>
        <PageHeader title="Registro delle azioni" subtitle="Chi ha fatto cosa e quando, le azioni più recenti per prime. Il registro non si modifica: ogni riga è sigillata con la precedente." />
        <div class="card mb-4 p-4">
            <label class="flex flex-col gap-1 text-sm sm:max-w-xs"><span class="font-semibold">Tipo di azione</span>
                <select :value="type" class="rounded-lg border border-line bg-card px-3 py-2" @change="filter($event.target.value)">
                    <option value="">Tutte le azioni</option>
                    <option v-for="t in types" :key="t.value" :value="t.value">{{ t.label }}</option>
                </select></label>
        </div>
        <div v-if="!rows.length" class="card"><EmptyState title="Nessuna azione registrata" :text="type ? 'Prova con un altro tipo di azione.' : null" /></div>
        <div v-else class="card overflow-x-auto">
            <table class="w-full text-left text-sm">
                <thead class="text-muted"><tr><th class="px-3 py-2">Quando</th><th class="px-3 py-2">Chi</th><th class="px-3 py-2">Azione</th><th class="px-3 py-2">Oggetto</th><th class="px-3 py-2">Dettagli</th></tr></thead>
                <tbody class="divide-y divide-line">
                    <tr v-for="r in rows" :key="r.seq" class="align-top">
                        <td class="whitespace-nowrap px-3 py-2">{{ when(r.at) }}</td>
                        <td class="px-3 py-2">{{ r.who }}</td>
                        <td class="px-3 py-2"><code>{{ r.action }}</code></td>
                        <td class="break-all px-3 py-2 text-muted">{{ r.subject }}</td>
                        <td class="break-words px-3 py-2 text-muted">{{ r.details }}</td>
                    </tr>
                </tbody>
            </table>
        </div>
        <p v-if="next" class="mt-4"><Link :href="nextUrl()" class="btn btn-secondary">Azioni precedenti</Link></p>
    </AppLayout>
</template>
