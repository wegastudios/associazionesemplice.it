<script setup>
import { computed, ref } from 'vue';
import { Head, router, useForm } from '@inertiajs/vue3';
import AppLayout from '../../layouts/AppLayout.vue';
import PageHeader from '../../components/ui/PageHeader.vue';

const props = defineProps({
    year: { type: Number, default: null }, years: Array, month: String, months: Array, journal: Array, trial: { type: Object, default: null },
    account: { type: String, default: null }, accountName: { type: String, default: null }, ledger: Array,
    chart: Array, sections: Object, natures: Object, categories: Array, canEdit: Boolean,
});

const field = 'field';
const tab = ref(props.account ? 'mastrino' : 'giornale');
const go = (params) => router.get('/gestionale/partita-doppia', { anno: props.year, mese: props.month || undefined, conto: props.account || undefined, ...params }, { preserveScroll: true });
const openLedger = (code) => {
    tab.value = 'mastrino';
    go({ conto: code });
};

const economic = computed(() => props.chart.filter((a) => a.economic));
const codesForm = useForm({ codes: Object.fromEntries(props.categories.map((c) => [c.id, c.chosen ? c.code : ''])) });
const saveCodes = () => codesForm.put('/gestionale/partita-doppia/conti', { preserveScroll: true });

const subForm = useForm({ parent: '', name: '' });
const addSub = () => subForm.post('/gestionale/partita-doppia/sottoconti', { preserveScroll: true, onSuccess: () => subForm.reset() });
const removeSub = (a) => {
    if (confirm(`Togliere il sottoconto «${a.name}»?`)) {
        router.delete(`/gestionale/partita-doppia/sottoconti/${a.code}`, { preserveScroll: true });
    }
};
const sectionOf = (a) => props.sections[a.section] ?? '';
const print = () => window.print();
</script>

<template>
    <Head title="Partita doppia" />
    <AppLayout>
        <PageHeader title="Partita doppia" subtitle="Le scritture in partita doppia ricavate dalla prima nota, sul piano dei conti degli schemi di bilancio degli enti del Terzo settore. La prima nota resta l’unica cosa da scrivere: qui si legge, si controlla e si scarica per il commercialista.">
            <template #actions>
                <button type="button" class="btn btn-secondary btn-sm print:hidden" @click="print">Stampa</button>
            </template>
        </PageHeader>

        <p class="rounded border border-warn-ink/30 bg-warn-soft p-3 text-sm text-warn-ink" role="note">Il piano dei conti e i conti di partenza delle categorie sono una proposta: falli controllare al commercialista e cambiali qui sotto se serve.</p>

        <p v-if="year === null" class="mt-4 card p-4 text-sm text-muted">Non c’è ancora nessun anno fiscale.</p>

        <template v-else>
            <div class="mt-4 flex flex-wrap items-end gap-3 print:hidden">
                <label class="space-y-1 text-sm"><span class="block font-semibold">Anno</span>
                    <select :class="field" :value="year" @change="go({ anno: $event.target.value, mese: undefined, conto: undefined })"><option v-for="y in years" :key="y" :value="y">{{ y }}</option></select></label>
                <div class="flex gap-1" role="tablist">
                    <button v-for="t in [['giornale', 'Libro giornale'], ['verifica', 'Bilancio di verifica'], ['mastrino', 'Mastrino'], ['piano', 'Piano dei conti']]" :key="t[0]" type="button" role="tab"
                        :aria-selected="tab === t[0]" class="btn btn-sm" :class="tab === t[0] ? 'btn-primary' : 'btn-secondary'" @click="tab = t[0]">{{ t[1] }}</button>
                </div>
            </div>

            <section v-if="trial" class="mt-4 grid gap-4 sm:grid-cols-3">
                <div class="card p-4"><p class="text-sm text-muted">Totale dare</p><p class="text-xl font-bold tabular-nums">{{ trial.debit }}</p></div>
                <div class="card p-4"><p class="text-sm text-muted">Totale avere</p><p class="text-xl font-bold tabular-nums">{{ trial.credit }}</p>
                    <p class="text-xs" :class="trial.balanced ? 'text-muted' : 'text-danger'">{{ trial.balanced ? 'Dare e avere coincidono.' : 'Dare e avere non coincidono: segnalacelo.' }}</p></div>
                <div class="card p-4"><p class="text-sm text-muted">{{ trial.surplus ? 'Avanzo' : 'Disavanzo' }} {{ year }}</p><p class="text-xl font-bold tabular-nums">{{ trial.result }}</p></div>
            </section>

            <section v-if="tab === 'giornale'" class="mt-6">
                <div class="mb-3 flex flex-wrap items-end justify-between gap-3">
                    <h2 class="text-lg font-bold">Libro giornale {{ year }}</h2>
                    <div class="flex items-end gap-3 print:hidden">
                        <label class="space-y-1 text-sm"><span class="block font-semibold">Mese</span>
                            <select :class="field" :value="month" @change="go({ mese: $event.target.value || undefined })"><option value="">Tutto l’anno</option><option v-for="m in months" :key="m.value" :value="m.value">{{ m.label }}</option></select></label>
                        <a :href="`/gestionale/partita-doppia/${year}/esporta/giornale`" class="btn btn-secondary btn-sm">Scarica CSV</a>
                    </div>
                </div>
                <p v-if="!journal.length" class="card p-4 text-sm text-muted">Nessuna scrittura.</p>
                <div v-else class="card overflow-x-auto">
                    <table class="w-full text-sm">
                        <thead class="text-left text-muted"><tr><th class="px-3 py-3">N.</th><th class="px-3 py-3">Data</th><th class="px-3 py-3">Conto</th><th class="px-3 py-3 text-right">Dare</th><th class="px-3 py-3 text-right">Avere</th></tr></thead>
                        <tbody>
                            <template v-for="e in journal" :key="e.n">
                                <tr class="border-t border-line bg-surface-2">
                                    <td class="px-3 py-2 tabular-nums">{{ e.n }}</td><td class="px-3 py-2">{{ e.date }}</td>
                                    <td colspan="3" class="px-3 py-2 font-semibold">{{ e.description || 'Movimento senza descrizione' }}<span v-if="e.ref" class="ml-2 text-xs font-normal text-muted">{{ e.ref }}</span></td>
                                </tr>
                                <tr v-for="(l, i) in e.lines" :key="e.n + '-' + i">
                                    <td></td><td></td>
                                    <td class="px-3 py-1" :class="l.credit ? 'pl-8' : ''">
                                        <button type="button" class="text-left hover:underline" @click="openLedger(l.code)"><span class="text-xs text-muted">{{ l.code }}</span> {{ l.name }}</button>
                                        <span v-if="l.detail" class="ml-1 text-xs text-muted">· {{ l.detail }}</span></td>
                                    <td class="px-3 py-1 text-right tabular-nums">{{ l.debit }}</td><td class="px-3 py-1 text-right tabular-nums">{{ l.credit }}</td>
                                </tr>
                            </template>
                        </tbody>
                    </table>
                </div>
            </section>

            <section v-if="tab === 'verifica' && trial" class="mt-6">
                <div class="mb-3 flex flex-wrap items-end justify-between gap-3">
                    <h2 class="text-lg font-bold">Bilancio di verifica {{ year }}</h2>
                    <a :href="`/gestionale/partita-doppia/${year}/esporta/verifica`" class="btn btn-secondary btn-sm print:hidden">Scarica CSV</a>
                </div>
                <div class="card overflow-x-auto">
                    <table class="w-full text-sm">
                        <thead class="text-left text-muted"><tr><th class="px-3 py-3">Conto</th><th class="px-3 py-3">Natura</th><th class="px-3 py-3 text-right">Dare</th><th class="px-3 py-3 text-right">Avere</th><th class="px-3 py-3 text-right">Saldo</th></tr></thead>
                        <tbody>
                            <tr v-for="r in trial.rows" :key="r.code" class="border-t border-line">
                                <td class="px-3 py-2"><button type="button" class="text-left hover:underline" @click="openLedger(r.code)"><span class="text-xs text-muted">{{ r.code }}</span> {{ r.name }}</button></td>
                                <td class="px-3 py-2 text-muted">{{ r.nature }}</td>
                                <td class="px-3 py-2 text-right tabular-nums">{{ r.debit }}</td><td class="px-3 py-2 text-right tabular-nums">{{ r.credit }}</td><td class="px-3 py-2 text-right font-semibold tabular-nums">{{ r.balance }}</td>
                            </tr>
                            <tr class="border-t-2 border-line font-bold"><td class="px-3 py-2" colspan="2">Totale</td><td class="px-3 py-2 text-right tabular-nums">{{ trial.debit }}</td><td class="px-3 py-2 text-right tabular-nums">{{ trial.credit }}</td><td></td></tr>
                        </tbody>
                    </table>
                </div>
                <p class="mt-2 text-xs text-muted">Saldo con il segno della natura del conto: attivo e costi in dare, passivo e ricavi in avere.</p>
            </section>

            <section v-if="tab === 'mastrino'" class="mt-6">
                <div class="mb-3 flex flex-wrap items-end justify-between gap-3">
                    <h2 class="text-lg font-bold">Mastrino {{ year }}<span v-if="accountName">: {{ accountName }}</span></h2>
                    <div class="flex items-end gap-3 print:hidden">
                        <label class="space-y-1 text-sm"><span class="block font-semibold">Conto</span>
                            <select :class="field" class="max-w-80" :value="account ?? ''" @change="go({ conto: $event.target.value || undefined })">
                                <option value="">Scegli il conto</option><option v-for="a in chart" :key="a.code" :value="a.code">{{ a.code }} {{ a.name }}</option></select></label>
                        <a v-if="account" :href="`/gestionale/partita-doppia/${year}/esporta/mastrino?conto=${encodeURIComponent(account)}`" class="btn btn-secondary btn-sm">Scarica CSV</a>
                    </div>
                </div>
                <p v-if="!account" class="card p-4 text-sm text-muted">Scegli un conto, oppure tocca un conto nel libro giornale o nel bilancio di verifica.</p>
                <p v-else-if="!ledger.length" class="card p-4 text-sm text-muted">Nessun movimento su questo conto nel {{ year }}.</p>
                <div v-else class="card overflow-x-auto">
                    <table class="w-full text-sm">
                        <thead class="text-left text-muted"><tr><th class="px-3 py-3">Data</th><th class="px-3 py-3">Descrizione</th><th class="px-3 py-3 text-right">Dare</th><th class="px-3 py-3 text-right">Avere</th><th class="px-3 py-3 text-right">Saldo</th></tr></thead>
                        <tbody>
                            <tr v-for="(l, i) in ledger" :key="i" class="border-t border-line">
                                <td class="px-3 py-2">{{ l.date }}</td>
                                <td class="px-3 py-2">{{ l.description }}<span v-if="l.ref" class="ml-2 text-xs text-muted">{{ l.ref }}</span><span v-if="l.detail" class="block text-xs text-muted">{{ l.detail }}</span></td>
                                <td class="px-3 py-2 text-right tabular-nums">{{ l.debit }}</td><td class="px-3 py-2 text-right tabular-nums">{{ l.credit }}</td><td class="px-3 py-2 text-right font-semibold tabular-nums">{{ l.balance }}</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </section>
        </template>

        <section v-if="tab === 'piano' || year === null" class="mt-6 space-y-6">
            <form v-if="canEdit" class="card space-y-3 p-4 sm:p-5 print:hidden" @submit.prevent="saveCodes">
                <h2 class="text-lg font-bold">Conto di ogni categoria</h2>
                <p class="text-sm text-muted">Ogni categoria della prima nota va su un conto del rendiconto gestionale. «Di partenza» è la nostra proposta: cambiala se il commercialista usa un altro conto.</p>
                <label v-for="c in categories" :key="c.id" class="flex flex-wrap items-center justify-between gap-2 border-t border-line pt-2 text-sm">
                    <span>{{ c.name }}</span>
                    <select v-model="codesForm.codes[c.id]" :class="field" class="max-w-96">
                        <option value="">Di partenza: {{ c.default_name }}</option>
                        <option v-for="a in economic" :key="a.code" :value="a.code">{{ a.code }} {{ a.name }}</option>
                    </select>
                </label>
                <button type="submit" class="btn btn-primary" :disabled="codesForm.processing">Salva i conti delle categorie</button>
            </form>

            <form v-if="canEdit" class="card space-y-3 p-4 sm:p-5 print:hidden" @submit.prevent="addSub">
                <h2 class="text-lg font-bold">Aggiungi un sottoconto</h2>
                <p class="text-sm text-muted">Per tenere separati, per esempio, due conti in banca o due tipi di quota sotto lo stesso conto.</p>
                <div class="flex flex-wrap items-end gap-3">
                    <label class="space-y-1 text-sm"><span class="block font-semibold">Sotto il conto</span>
                        <select v-model="subForm.parent" :class="field" class="max-w-96" required><option value="" disabled>Scegli</option><option v-for="a in chart.filter((x) => !x.sub)" :key="a.code" :value="a.code">{{ a.code }} {{ a.name }}</option></select></label>
                    <label class="space-y-1 text-sm"><span class="block font-semibold">Nome</span><input v-model="subForm.name" type="text" maxlength="120" required :class="field" /></label>
                    <button type="submit" class="btn btn-secondary" :disabled="subForm.processing">Aggiungi</button>
                </div>
            </form>

            <div class="card overflow-x-auto">
                <table class="w-full text-sm">
                    <thead class="text-left text-muted"><tr><th class="px-3 py-3">Codice</th><th class="px-3 py-3">Conto</th><th class="px-3 py-3">Sezione</th><th class="px-3 py-3">Natura</th><th class="px-3 py-3"></th></tr></thead>
                    <tbody>
                        <tr v-for="a in chart" :key="a.code" class="border-t border-line">
                            <td class="px-3 py-2 text-xs text-muted tabular-nums" :class="a.sub ? 'pl-8' : ''">{{ a.code }}</td>
                            <td class="px-3 py-2" :class="a.sub ? 'pl-8' : ''">{{ a.name }}</td>
                            <td class="px-3 py-2 text-muted">{{ sectionOf(a) }}</td><td class="px-3 py-2 text-muted">{{ natures[a.nature] }}</td>
                            <td class="px-3 py-2 text-right"><button v-if="a.sub && canEdit" type="button" class="text-xs text-muted hover:underline print:hidden" @click="removeSub(a)">togli</button></td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </section>
    </AppLayout>
</template>
