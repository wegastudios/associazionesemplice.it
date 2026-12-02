<script setup>
import { Head, Link, router } from '@inertiajs/vue3';
import AppLayout from '../../layouts/AppLayout.vue';
import PageHeader from '../../components/ui/PageHeader.vue';

defineProps({
    years: Array, year: Number, liquidity: Object, centers: Array, general: Object, totals: Object, resultNegative: Boolean, budget: { type: Object, default: null },
});

const go = (y) => router.get(`/gestionale/report-di-gestione/${y}`);
const print = () => window.print();
const field = 'field';
</script>

<template>
    <Head :title="`Report di gestione ${year}`" />
    <AppLayout>
        <PageHeader title="Report di gestione" subtitle="Dove sono i soldi oggi e come è andato l’anno fiscale, attività per attività. È uno strumento per chi amministra: il documento da depositare resta il rendiconto.">
            <template #actions>
                <button type="button" class="btn btn-secondary btn-sm print:hidden" @click="print">Stampa</button>
            </template>
        </PageHeader>

        <section class="card p-4 sm:p-5">
            <h2 class="mb-3 text-lg font-bold">Conti e disponibilità, oggi</h2>
            <table class="w-full text-sm">
                <tbody>
                    <tr v-for="a in liquidity.accounts" :key="a.name" class="border-t border-line first:border-t-0">
                        <td class="py-2">{{ a.name }}<span class="ml-2 text-xs text-muted">{{ a.type }}{{ a.closed ? ' · chiuso' : '' }}</span></td>
                        <td class="py-2 text-right tabular-nums" :class="a.negative ? 'text-danger' : ''">{{ a.amount }}</td>
                    </tr>
                </tbody>
                <tfoot>
                    <tr class="border-t border-line font-semibold"><td class="py-2">Totale saldi</td><td class="py-2 text-right tabular-nums">{{ liquidity.balances }}</td></tr>
                    <tr v-if="liquidity.funds !== null" class="border-t border-line"><td class="py-2">Fondi accantonati per i rimborsi</td><td class="py-2 text-right tabular-nums">− {{ liquidity.funds }}</td></tr>
                    <tr class="border-t border-line font-bold"><td class="py-2">Disponibilità reale <span class="font-normal text-muted">(saldi meno fondi)</span></td><td class="py-2 text-right tabular-nums" :class="liquidity.availableNegative ? 'text-danger' : ''">{{ liquidity.available }}</td></tr>
                </tfoot>
            </table>
            <p v-if="liquidity.availableNegative" class="mt-3 rounded border border-warn-ink/30 bg-warn-soft p-3 text-sm text-warn-ink" role="note">La disponibilità è sotto zero: è solo un avviso, i movimenti si registrano lo stesso.</p>
        </section>

        <div class="mt-8 mb-3 flex flex-wrap items-end justify-between gap-3">
            <h2 class="text-lg font-bold">Anno fiscale {{ year }} per attività</h2>
            <label v-if="years.length" class="space-y-1 text-sm print:hidden">
                <span class="block font-semibold">Anno fiscale</span>
                <select :class="field" :value="year" @change="go($event.target.value)"><option v-for="y in years" :key="y" :value="y">{{ y }}</option></select>
            </label>
        </div>
        <section class="card overflow-x-auto">
            <table class="w-full text-sm">
                <thead class="text-left text-muted"><tr><th class="px-4 py-3">Attività</th><th class="px-4 py-3 text-right">Entrate</th><th class="px-4 py-3 text-right">Uscite</th><th class="px-4 py-3 text-right">Margine</th></tr></thead>
                <tbody>
                    <tr v-if="!centers.length"><td colspan="4" class="px-4 py-3 text-muted">Nessun movimento legato a un’attività in quest’anno fiscale.</td></tr>
                    <tr v-for="c in centers" :key="c.name" class="border-t border-line">
                        <td class="px-4 py-2">{{ c.name }}</td><td class="px-4 py-2 text-right tabular-nums">{{ c.income }}</td><td class="px-4 py-2 text-right tabular-nums">{{ c.expense }}</td>
                        <td class="px-4 py-2 text-right font-semibold tabular-nums" :class="c.negative ? 'text-danger' : ''">{{ c.margin }}</td>
                    </tr>
                    <tr class="border-t border-line">
                        <td class="px-4 py-2">{{ general.name }}</td><td class="px-4 py-2 text-right tabular-nums">{{ general.income }}</td><td class="px-4 py-2 text-right tabular-nums">{{ general.expense }}</td>
                        <td class="px-4 py-2 text-right font-semibold tabular-nums" :class="general.negative ? 'text-danger' : ''">{{ general.margin }}</td>
                    </tr>
                </tbody>
                <tfoot class="font-bold">
                    <tr class="border-t border-line"><td class="px-4 py-2">Totale</td><td class="px-4 py-2 text-right tabular-nums">{{ totals.income }}</td><td class="px-4 py-2 text-right tabular-nums">{{ totals.expense }}</td>
                        <td class="px-4 py-2 text-right tabular-nums" :class="resultNegative ? 'text-danger' : ''">{{ totals.result }}</td></tr>
                </tfoot>
            </table>
        </section>
        <p class="mt-2 text-xs text-muted">Somme per cassa, come nel rendiconto ma senza gli accantonamenti ai fondi: se ci sono fondi, il risultato può essere diverso da quello del rendiconto.</p>

        <section class="mt-8 card p-4 sm:p-5">
            <h2 class="mb-2 text-lg font-bold">Preventivo {{ year }}</h2>
            <template v-if="budget">
                <p class="text-sm">{{ budget.approved ? 'Approvato' : 'In preparazione' }} · entrate previste {{ budget.income_planned }}, uscite previste {{ budget.expense_planned }}, risultato previsto {{ budget.result_planned }}.</p>
                <p v-if="budget.over" class="mt-2 text-sm font-semibold text-warn-ink">{{ budget.over === 1 ? 'Una voce di spesa è oltre il preventivo o non era prevista.' : `${budget.over} voci di spesa sono oltre il preventivo o non erano previste.` }}</p>
                <Link :href="`/gestionale/preventivo/${budget.id}`" class="mt-2 inline-block text-sm font-semibold text-accent hover:underline print:hidden">Apri il confronto voce per voce →</Link>
            </template>
            <p v-else class="text-sm text-muted">Nessun preventivo per quest’anno fiscale. <Link href="/gestionale/preventivo" class="font-semibold text-accent hover:underline print:hidden">Scrivilo ora</Link></p>
        </section>
    </AppLayout>
</template>
