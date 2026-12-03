<script setup>
import { computed, ref } from 'vue';
import { Head, router, useForm } from '@inertiajs/vue3';
import AppLayout from '../../layouts/AppLayout.vue';
import PageHeader from '../../components/ui/PageHeader.vue';

const props = defineProps({
    hasVat: Boolean, years: Array, year: Number, regime: String, opening: String, prorata: String, regimes: Object, locked: Boolean,
    rows: Array, period: String, periodLabel: String, registers: Object, canEdit: Boolean,
});

const field = 'field';
const tabs = [
    { key: 'sales', label: 'Vendite', file: 'vendite', what: 'Fatture emesse registrate dalla Fatturazione e le loro note di credito.' },
    { key: 'fees', label: 'Corrispettivi', file: 'corrispettivi', what: 'Gli altri incassi con l’aliquota, sommati per giorno e per aliquota, meno le restituzioni.' },
    { key: 'purchases', label: 'Acquisti', file: 'acquisti', what: 'Le spese con l’aliquota. In liquidazione conta l’IVA detraibile: tutta, oppure la percentuale scritta sulla spesa in uso promiscuo e il pro-rata dell’anno. Le spese dell’attività istituzionale si registrano senza aliquota.' },
    { key: 'reverse_charge', label: 'Reverse charge', file: 'reverse-charge', what: 'Spese in reverse charge: la prima nota non ha la loro IVA, la integra il commercialista.' },
];
const tab = ref('sales');
const current = computed(() => tabs.find((t) => t.key === tab.value));

const yearForm = useForm({ regime: props.regime, opening: props.opening });
const saveYear = () => yearForm.put(`/gestionale/registri-iva/${props.year}`, { preserveScroll: true });
const prorataForm = useForm({ prorata: props.prorata.replace('%', '') });
const saveProrata = () => prorataForm.put(`/gestionale/registri-iva/${props.year}/pro-rata`, { preserveScroll: true });
const goYear = (y) => router.get('/gestionale/registri-iva', { anno: y });
const goPeriod = (p) => router.get('/gestionale/registri-iva', { anno: props.year, periodo: p }, { preserveScroll: true, preserveState: true });
const close = (r) => {
    if (confirm(`Chiudere la liquidazione di ${r.label.toLowerCase()}? I numeri restano com’erano anche se poi si correggono i movimenti.`)) {
        router.post(`/gestionale/registri-iva/${props.year}/${r.key}/chiudi`, {}, { preserveScroll: true });
    }
};
const reopen = (r) => {
    if (confirm(`Riaprire la liquidazione di ${r.label.toLowerCase()}? Si ricalcola dai movimenti di oggi.`)) {
        router.post(`/gestionale/registri-iva/${props.year}/${r.key}/riapri`, {}, { preserveScroll: true });
    }
};
const paidDate = ref({});
const pay = (r) => router.put(`/gestionale/registri-iva/${props.year}/${r.key}/versamento`, { paid_on: paidDate.value[r.key] ?? '' }, { preserveScroll: true });
const unpay = (r) => router.put(`/gestionale/registri-iva/${props.year}/${r.key}/versamento`, { paid_on: '' }, { preserveScroll: true });
const lastClosed = computed(() => [...props.rows].reverse().find((r) => r.status === 'closed')?.key);
const firstOpen = computed(() => props.rows.find((r) => r.status !== 'closed')?.key);
const print = () => window.print();
</script>

<template>
    <Head title="Registri IVA" />
    <AppLayout>
        <PageHeader title="Registri IVA" subtitle="I registri delle vendite, dei corrispettivi e degli acquisti, letti dalla prima nota, e il riepilogo di ogni periodo con la scadenza, come promemoria. Niente va all’Agenzia delle Entrate da qui: stampa o scarica i registri per il commercialista, che li controlla.">
            <template #actions>
                <button type="button" class="btn btn-secondary btn-sm print:hidden" @click="print">Stampa</button>
            </template>
        </PageHeader>

        <p v-if="!hasVat" class="card p-4 text-sm text-muted">L’associazione non ha la partita IVA (si indica nei dati dell’ente): non ci sono registri IVA da tenere.</p>
        <template v-else>
            <section class="card p-4 sm:p-5 print:hidden">
                <div class="flex flex-wrap items-end gap-4">
                    <label class="space-y-1 text-sm"><span class="block font-semibold">Anno</span>
                        <select :class="field" :value="year" @change="goYear($event.target.value)"><option v-for="y in years" :key="y" :value="y">{{ y }}</option></select></label>
                    <form class="flex flex-wrap items-end gap-4" @submit.prevent="saveYear">
                        <label class="space-y-1 text-sm"><span class="block font-semibold">Liquidazione</span>
                            <select v-model="yearForm.regime" :class="field" :disabled="!canEdit || locked"><option v-for="(label, k) in regimes" :key="k" :value="k">{{ label }}</option></select></label>
                        <label class="space-y-1 text-sm"><span class="block font-semibold">Credito IVA di inizio anno</span>
                            <input v-model="yearForm.opening" type="text" inputmode="decimal" :class="field" class="max-w-36" :disabled="!canEdit || locked" /></label>
                        <button v-if="canEdit && !locked" type="submit" class="btn btn-secondary" :disabled="yearForm.processing">Salva</button>
                    </form>
                    <form class="flex flex-wrap items-end gap-2" @submit.prevent="saveProrata">
                        <label class="space-y-1 text-sm"><span class="block font-semibold">Pro-rata dell’anno (%)</span>
                            <input v-model="prorataForm.prorata" type="text" inputmode="decimal" :class="field" class="max-w-24" placeholder="nessuno" :disabled="!canEdit" /></label>
                        <button v-if="canEdit" type="submit" class="btn btn-secondary" :disabled="prorataForm.processing">Salva il pro-rata</button>
                    </form>
                </div>
                <p class="mt-2 text-xs text-muted">La periodicità trimestrale è un’opzione che si comunica nella dichiarazione IVA e ha dei limiti di volume d’affari: chiedi al commercialista. Il credito di inizio anno si propone da solo se l’anno prima è stato liquidato qui. Il pro-rata (chi ha anche operazioni esenti) lo calcola il commercialista: scrivilo qui e riduce l’IVA detraibile di tutti gli acquisti dell’anno; lascialo vuoto se non serve. Si può cambiare anche dopo: le liquidazioni chiuse restano com’erano e si segnalano. <span v-if="locked">Con liquidazioni chiuse queste scelte non si cambiano: riapri prima le liquidazioni, dall’ultima.</span></p>
            </section>

            <section class="mt-6">
                <div class="mb-3 flex flex-wrap items-end justify-between gap-3">
                    <h2 class="text-lg font-bold">Liquidazioni {{ year }}</h2>
                    <a :href="`/gestionale/registri-iva/${year}/esporta/liquidazioni`" class="btn btn-secondary btn-sm print:hidden">Scarica CSV</a>
                </div>
                <div class="card overflow-x-auto">
                    <table class="w-full text-sm">
                        <thead class="text-left text-muted"><tr>
                            <th class="px-3 py-3">Periodo</th><th class="px-3 py-3 text-right">IVA vendite e corrispettivi</th><th class="px-3 py-3 text-right">IVA acquisti</th>
                            <th class="px-3 py-3 text-right">Dal periodo prima</th><th class="px-3 py-3 text-right">Saldo a debito (indicativo)</th>
                            <th class="px-3 py-3">Scadenza</th><th class="px-3 py-3">Stato</th><th class="px-3 py-3 print:hidden"></th>
                        </tr></thead>
                        <tbody>
                            <tr v-for="r in rows" :key="r.key" class="border-t border-line" :class="r.key === period ? 'bg-info-soft' : ''">
                                <td class="px-3 py-2"><button type="button" class="font-semibold text-accent hover:underline" @click="goPeriod(r.key)">{{ r.label }}</button></td>
                                <template v-if="r.status !== 'future'">
                                    <td class="px-3 py-2 text-right tabular-nums">{{ r.sales }} + {{ r.fees }}</td>
                                    <td class="px-3 py-2 text-right tabular-nums">{{ r.purchases }}</td>
                                    <td class="px-3 py-2 text-right tabular-nums">{{ r.carried_in ?? '—' }}</td>
                                    <td class="px-3 py-2 text-right font-semibold tabular-nums">{{ r.payable ?? '—' }}
                                        <span v-if="r.payable_cents === 0 && r.carried_out" class="block text-xs font-normal text-muted">{{ r.carried_debt ? 'rinviati' : 'credito' }} {{ r.carried_out }}</span></td>
                                </template>
                                <td v-else colspan="4" class="px-3 py-2 text-right text-muted">—</td>
                                <td class="px-3 py-2">{{ r.due }}</td>
                                <td class="px-3 py-2">
                                    <span :class="r.status === 'to_close' ? 'font-semibold text-warn-ink' : 'text-muted'">{{ r.status_label }}</span>
                                    <span v-if="r.paid_on" class="block text-xs text-muted">versata il {{ r.paid_on }}</span>
                                    <span v-if="r.changed" class="block text-xs text-warn-ink">i movimenti sono cambiati dopo la chiusura</span>
                                </td>
                                <td class="px-3 py-2 text-right print:hidden">
                                    <template v-if="canEdit">
                                        <button v-if="r.status === 'to_close' && r.key === firstOpen" type="button" class="btn btn-primary btn-sm" @click="close(r)">Chiudi</button>
                                        <template v-if="r.status === 'closed' && r.payable_cents > 0">
                                            <span v-if="!r.paid_on" class="inline-flex items-center gap-1"><input v-model="paidDate[r.key]" type="date" :class="field" class="max-w-40" aria-label="Data del versamento" />
                                                <button type="button" class="btn btn-secondary btn-sm" @click="pay(r)">Versata</button></span>
                                            <button v-else type="button" class="text-xs text-muted hover:underline" @click="unpay(r)">togli il versamento</button>
                                        </template>
                                        <button v-if="r.key === lastClosed" type="button" class="ml-2 text-xs text-muted hover:underline" @click="reopen(r)">riapri</button>
                                    </template>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                <p class="mt-2 text-xs text-muted">Il saldo è un riepilogo: la liquidazione definitiva, con gli interessi della trimestrale, il rinvio dei versamenti piccoli e le soglie, la fa il commercialista. Le scadenze tengono conto della proroga di agosto, dei sabati e dei festivi. L’acconto di dicembre e la dichiarazione annuale li cura il commercialista.</p>
            </section>

            <section class="mt-8">
                <div class="mb-3 flex flex-wrap items-end justify-between gap-3">
                    <h2 class="text-lg font-bold">Registri: {{ periodLabel.toLowerCase() }}</h2>
                    <div class="flex gap-2 print:hidden">
                        <a :href="`/gestionale/registri-iva/${year}/esporta/${current.file}?periodo=${period}`" class="btn btn-secondary btn-sm">CSV del periodo</a>
                        <a :href="`/gestionale/registri-iva/${year}/esporta/${current.file}`" class="btn btn-secondary btn-sm">CSV dell’anno</a>
                    </div>
                </div>
                <div class="mb-3 flex flex-wrap gap-2 print:hidden" role="tablist">
                    <button v-for="t in tabs" :key="t.key" type="button" role="tab" :aria-selected="tab === t.key" class="btn btn-sm" :class="tab === t.key ? 'btn-primary' : 'btn-secondary'" @click="tab = t.key">
                        {{ t.label }} <span class="ml-1 text-xs opacity-75">{{ registers[t.key].lines.length }}</span></button>
                </div>
                <p class="mb-2 text-sm text-muted">{{ current.what }} Le date sono quelle dei movimenti della prima nota.</p>
                <p v-if="!registers[tab].lines.length" class="card p-4 text-sm text-muted">Nessun movimento in questo periodo.</p>
                <div v-else class="card overflow-x-auto">
                    <table class="w-full text-sm">
                        <thead class="text-left text-muted"><tr><th class="px-3 py-3">Data</th><th class="px-3 py-3">Documento</th><th class="px-3 py-3">Descrizione</th>
                            <th class="px-3 py-3 text-right">Aliquota</th><th class="px-3 py-3 text-right">Imponibile</th><th class="px-3 py-3 text-right">IVA</th><th v-if="tab === 'purchases'" class="px-3 py-3 text-right">IVA detraibile</th><th class="px-3 py-3 text-right">Totale</th></tr></thead>
                        <tbody>
                            <tr v-for="l in registers[tab].lines" :key="l.id" class="border-t border-line">
                                <td class="px-3 py-2">{{ l.date }}</td><td class="px-3 py-2">{{ l.ref }}<span v-if="l.credit_note" class="ml-1 text-xs text-muted">nota di credito</span></td>
                                <td class="px-3 py-2">{{ l.description }}</td><td class="px-3 py-2 text-right">{{ l.rate }}</td>
                                <td class="px-3 py-2 text-right tabular-nums">{{ l.taxable }}</td><td class="px-3 py-2 text-right tabular-nums">{{ l.vat }}</td>
                                <td v-if="tab === 'purchases'" class="px-3 py-2 text-right tabular-nums" :class="l.partial ? 'font-semibold' : ''">{{ l.deductible }}</td><td class="px-3 py-2 text-right tabular-nums">{{ l.total }}</td>
                            </tr>
                        </tbody>
                        <tfoot v-if="registers[tab].summary.length" class="border-t-2 border-line">
                            <tr v-for="s in registers[tab].summary" :key="s.rate" class="font-semibold">
                                <td class="px-3 py-2" colspan="3">Totale aliquota {{ s.rate }}</td><td></td>
                                <td class="px-3 py-2 text-right tabular-nums">{{ s.taxable }}</td><td class="px-3 py-2 text-right tabular-nums">{{ s.vat }}</td>
                                <td v-if="tab === 'purchases'" class="px-3 py-2 text-right tabular-nums">{{ s.deductible }}</td><td class="px-3 py-2 text-right tabular-nums">{{ s.total }}</td>
                            </tr>
                        </tfoot>
                    </table>
                </div>
            </section>
        </template>
    </AppLayout>
</template>
