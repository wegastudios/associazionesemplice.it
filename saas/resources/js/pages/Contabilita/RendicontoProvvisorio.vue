<script setup>
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import AppLayout from '../../layouts/AppLayout.vue';
import PageHeader from '../../components/ui/PageHeader.vue';

const props = defineProps({
    status: { type: Object, default: null }, snapshots: Array, snapshotYears: Array, snapshotYear: { type: Number, default: null },
    settings: Array, values: Object, canSettings: Boolean,
});

const form = useForm({ ...props.values });
const save = () => form.put('/gestionale/rendiconto-provvisorio/impostazioni', { preserveScroll: true });
const goYear = (y) => router.get('/gestionale/rendiconto-provvisorio', { anno: y }, { preserveScroll: true });
const print = () => window.print();
const field = 'field';
</script>

<template>
    <Head title="Rendiconto provvisorio" />
    <AppLayout>
        <PageHeader title="Rendiconto provvisorio" subtitle="Come sta andando l’anno fiscale in corso: la situazione a fine del mese scorso, il mese in corso e la stima di fine anno. È uno strumento per chi amministra: il documento da depositare resta il rendiconto.">
            <template #actions>
                <button type="button" class="btn btn-secondary btn-sm print:hidden" @click="print">Stampa</button>
            </template>
        </PageHeader>

        <p v-if="!status" class="card p-4 text-sm text-muted">L’anno fiscale di oggi non è ancora stato aperto: si apre da solo con il primo movimento, oppure dagli Anni fiscali.</p>
        <template v-else>
            <div v-for="a in status.alerts" :key="a.kind" class="mb-4 rounded border border-warn-ink/30 bg-warn-soft p-3 text-sm text-warn-ink" role="note">
                <p class="font-semibold">{{ a.title }}</p><p>{{ a.message }}</p>
            </div>

            <section class="card overflow-x-auto">
                <table class="w-full text-sm">
                    <thead class="text-left text-muted"><tr><th class="px-4 py-3">Anno fiscale {{ status.year }} ({{ status.from }} – {{ status.to }})</th><th class="px-4 py-3 text-right">Entrate</th><th class="px-4 py-3 text-right">Uscite</th><th class="px-4 py-3 text-right">Risultato</th></tr></thead>
                    <tbody>
                        <tr class="border-t border-line">
                            <td class="px-4 py-2">Fino al {{ status.provisional_to ?? '—' }} <span class="text-muted">(mesi conclusi: {{ status.completed_months }})</span></td>
                            <template v-if="status.provisional"><td class="px-4 py-2 text-right tabular-nums">{{ status.provisional.income }}</td><td class="px-4 py-2 text-right tabular-nums">{{ status.provisional.expense }}</td>
                                <td class="px-4 py-2 text-right font-semibold tabular-nums" :class="status.provisional.negative ? 'text-danger' : ''">{{ status.provisional.result }}</td></template>
                            <td v-else colspan="3" class="px-4 py-2 text-right text-muted">primo mese dell’anno</td>
                        </tr>
                        <tr class="border-t border-line">
                            <td class="px-4 py-2">Mese in corso, dal {{ status.month_from }} a oggi</td>
                            <td class="px-4 py-2 text-right tabular-nums">{{ status.month.income }}</td><td class="px-4 py-2 text-right tabular-nums">{{ status.month.expense }}</td>
                            <td class="px-4 py-2 text-right tabular-nums" :class="status.month.negative ? 'text-danger' : ''">{{ status.month.result }}</td>
                        </tr>
                        <tr class="border-t border-line font-semibold">
                            <td class="px-4 py-2">Da inizio anno a oggi ({{ status.elapsed_days }} giorni su {{ status.total_days }})</td>
                            <td class="px-4 py-2 text-right tabular-nums">{{ status.to_date.income }}</td><td class="px-4 py-2 text-right tabular-nums">{{ status.to_date.expense }}</td>
                            <td class="px-4 py-2 text-right tabular-nums" :class="status.to_date.negative ? 'text-danger' : ''">{{ status.to_date.result }}</td>
                        </tr>
                        <tr class="border-t border-line">
                            <td class="px-4 py-2">Stima di fine anno, di questo passo</td>
                            <td class="px-4 py-2 text-right tabular-nums">{{ status.projection.income }}</td><td class="px-4 py-2 text-right tabular-nums">{{ status.projection.expense }}</td>
                            <td class="px-4 py-2 text-right tabular-nums" :class="status.projection.negative ? 'text-danger' : ''">{{ status.projection.result }}</td>
                        </tr>
                    </tbody>
                </table>
            </section>
            <p class="mt-2 text-xs text-muted">Somme per cassa come nel rendiconto: storni tolti dalle entrate, accantonamenti ai fondi tra le uscite. <span v-if="!status.enough">Nei primi mesi la stima di fine anno è poco affidabile: gli avvisi partono più avanti.</span></p>

            <section class="mt-8 card p-4 sm:p-5">
                <h2 class="mb-2 text-lg font-bold">Confronto con il preventivo</h2>
                <template v-if="status.budget">
                    <p class="text-sm">{{ status.budget.title }} ({{ status.budget.approved ? 'approvato' : 'in preparazione' }}): per i mesi conclusi entrate previste {{ status.budget.share_income }} e uscite previste {{ status.budget.share_expense }}, su {{ status.budget.income }} e {{ status.budget.expense }} dell’anno.</p>
                    <table v-if="status.rows.length" class="mt-3 w-full text-sm">
                        <thead class="text-left text-muted"><tr><th class="py-2">Voce</th><th class="py-2 text-right">Quota prevista</th><th class="py-2 text-right">Consuntivo</th><th class="py-2 text-right">Stato</th></tr></thead>
                        <tbody>
                            <tr v-for="r in status.rows" :key="r.name + r.type" class="border-t border-line">
                                <td class="py-2">{{ r.name }} <span class="text-xs text-muted">{{ r.type === 'income' ? 'entrata' : 'uscita' }}</span></td>
                                <td class="py-2 text-right tabular-nums">{{ r.planned }}</td><td class="py-2 text-right tabular-nums">{{ r.actual }}</td>
                                <td class="py-2 text-right" :class="r.status === 'over' ? 'font-semibold text-warn-ink' : 'text-muted'">{{ r.status_label }}</td>
                            </tr>
                        </tbody>
                    </table>
                    <p v-else class="mt-2 text-sm text-muted">Il confronto voce per voce compare dalla fine del primo mese.</p>
                    <Link :href="`/gestionale/preventivo/${status.budget.id}`" class="mt-3 inline-block text-sm font-semibold text-accent hover:underline print:hidden">Apri il preventivo →</Link>
                </template>
                <p v-else class="text-sm text-muted">Nessun preventivo per quest’anno fiscale (o l’add-on Tesoreria non è attivo).</p>
            </section>
        </template>

        <section class="mt-8">
            <div class="mb-3 flex flex-wrap items-end justify-between gap-3">
                <h2 class="text-lg font-bold">Situazione a fine mese</h2>
                <div class="flex items-end gap-3 print:hidden">
                    <label v-if="snapshotYears.length > 1" class="space-y-1 text-sm"><span class="block font-semibold">Anno fiscale</span>
                        <select :class="field" :value="snapshotYear" @change="goYear($event.target.value)"><option v-for="y in snapshotYears" :key="y" :value="y">{{ y }}</option></select></label>
                    <a v-if="snapshots.length" :href="`/gestionale/rendiconto-provvisorio/esporta${snapshotYear ? '/' + snapshotYear : ''}`" class="btn btn-secondary btn-sm">Scarica CSV</a>
                </div>
            </div>
            <p v-if="!snapshots.length" class="text-sm text-muted">Nessuna situazione salvata: la prima si salva da sola dopo la fine del mese.</p>
            <div v-else class="card overflow-x-auto">
                <table class="w-full text-sm">
                    <thead class="text-left text-muted"><tr><th class="px-4 py-3">Mese</th><th class="px-4 py-3 text-right">Entrate del mese</th><th class="px-4 py-3 text-right">Uscite del mese</th><th class="px-4 py-3 text-right">Risultato da inizio anno</th></tr></thead>
                    <tbody>
                        <tr v-for="x in snapshots" :key="x.month" class="border-t border-line">
                            <td class="px-4 py-2">{{ x.month }}<span v-if="x.rebuilt" class="ml-2 text-xs text-muted">ricostruita</span></td>
                            <td class="px-4 py-2 text-right tabular-nums">{{ x.month_income }}</td><td class="px-4 py-2 text-right tabular-nums">{{ x.month_expense }}</td>
                            <td class="px-4 py-2 text-right font-semibold tabular-nums" :class="x.negative ? 'text-danger' : ''">{{ x.ytd_result }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </section>

        <form v-if="canSettings" class="mt-8 card space-y-4 p-4 sm:p-5 print:hidden" @submit.prevent="save">
            <h2 class="text-lg font-bold">Impostazioni</h2>
            <label v-for="s in settings" :key="s.key" class="block space-y-1 text-sm">
                <span class="font-semibold">{{ s.label }}</span>
                <span class="block text-muted">{{ s.what }}</span>
                <select v-if="s.unit === 'flag'" v-model.number="form[s.key]" :class="field"><option :value="1">Sì</option><option :value="0">No</option></select>
                <span v-else class="flex items-center gap-2"><input v-model.number="form[s.key]" type="number" :min="s.min" :max="s.max" required :class="field" class="max-w-32" /><span class="text-muted">{{ s.unit }}</span></span>
            </label>
            <button type="submit" class="btn btn-primary" :disabled="form.processing">Salva le impostazioni</button>
        </form>
    </AppLayout>
</template>
