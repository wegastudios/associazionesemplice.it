<script setup>
import { Head, Link, router } from '@inertiajs/vue3';
import AppLayout from '../../layouts/AppLayout.vue';

const props = defineProps({ filter: String, rows: Array, warnDays: Number, retention: Array, keepMonths: Number, canEdit: Boolean });
const filters = [['', 'Tutti'], ['expiring', 'In scadenza'], ['expired', 'Scaduti'], ['none', 'Mancanti'], ['valid', 'Validi']];
const badge = { valid: 'bg-salvia/15', expiring: 'bg-giallo/25', expired: 'bg-danger/15 text-danger', none: 'bg-surface' };
// «Tienilo ancora 12 mesi»: la cancellazione di quel certificato si rimanda.
const keep = (c) => router.post(`/gestionale/certificati/${c.id}/tieni`, {}, { preserveScroll: true });
</script>

<template>
    <Head title="Certificati medici" />
    <AppLayout>
        <p class="mb-2 text-sm"><Link href="/gestionale/soci" class="font-semibold text-accent hover:underline">← Soci</Link></p>
        <h1 class="mb-1 text-2xl font-bold">Certificati medici</h1>
        <p class="mb-6 text-sm text-muted">Scadenze dei soci; «in scadenza» vuol dire entro {{ warnDays }} giorni. Qui non si aprono i dati sanitari.</p>

        <section v-if="retention && retention.length" class="mb-6 card border-giallo p-4 sm:p-5" aria-labelledby="retention-title">
            <h2 id="retention-title" class="mb-1 text-lg font-bold">{{ retention.length === 1 ? '1 certificato si cancella entro 30 giorni' : `${retention.length} certificati si cancellano entro 30 giorni` }}</h2>
            <p class="mb-3 text-sm text-muted">Un certificato si cancella da solo, con il suo file, 30 giorni dopo che ne è iniziato uno più recente, oppure {{ keepMonths }} mesi dopo la scadenza. Se ti serve ancora, premi «Tienilo ancora 12 mesi».</p>
            <div class="overflow-x-auto">
                <table class="w-full text-sm">
                    <thead class="text-left text-muted"><tr><th class="px-3 py-2">Persona</th><th class="px-3 py-2">Tipo</th><th class="px-3 py-2">Scaduto il</th><th class="px-3 py-2">Perché</th><th class="px-3 py-2">Si cancella il</th><th class="px-3 py-2"><span class="sr-only">Azioni</span></th></tr></thead>
                    <tbody>
                        <tr v-for="c in retention" :key="c.id" class="border-t border-line">
                            <td class="px-3 py-2 font-semibold">{{ c.person }}</td>
                            <td class="px-3 py-2">{{ c.kind || '—' }}</td>
                            <td class="px-3 py-2">{{ c.expires_on }}</td>
                            <td class="px-3 py-2">{{ c.reason_label }}</td>
                            <td class="px-3 py-2">{{ c.due }}</td>
                            <td class="px-3 py-2 text-right"><button v-if="canEdit" type="button" class="btn btn-secondary btn-sm" @click="keep(c)">Tienilo ancora 12 mesi</button></td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </section>

        <div class="mb-4 flex flex-wrap gap-2 text-sm font-semibold">
            <button v-for="f in filters" :key="f[0]" type="button" class="rounded-lg border border-line px-3 py-1.5"
                :class="filter === f[0] ? 'bg-accent text-accent-ink' : 'bg-card'" @click="router.get('/gestionale/certificati', { stato: f[0] }, { only: ['filter', 'rows'] })">{{ f[1] }}</button>
        </div>
        <div class="card overflow-x-auto">
            <table class="w-full text-sm">
                <thead class="text-left text-muted"><tr><th class="px-4 py-3">Tessera</th><th class="px-4 py-3">Socio</th><th class="px-4 py-3">Scadenza</th><th class="px-4 py-3">Stato</th></tr></thead>
                <tbody>
                    <tr v-if="!rows.length"><td colspan="4" class="px-4 py-6 text-center text-muted">Nessun socio.</td></tr>
                    <tr v-for="r in rows" :key="r.id" class="border-t border-line">
                        <td class="px-4 py-3 tabular-nums">{{ r.card ?? '—' }}</td>
                        <td class="px-4 py-3 font-semibold"><Link :href="`/gestionale/soci/${r.id}`" class="text-accent hover:underline">{{ r.name }}</Link></td>
                        <td class="px-4 py-3">{{ r.expires_on ?? '—' }}</td>
                        <td class="px-4 py-3"><span class="rounded px-2 py-0.5 font-semibold" :class="badge[r.status]">{{ r.label }}</span></td>
                    </tr>
                </tbody>
            </table>
        </div>
    </AppLayout>
</template>
