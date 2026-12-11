<script setup>
import { computed, ref } from 'vue';
import { Head, router, useForm } from '@inertiajs/vue3';
import AppLayout from '../../layouts/AppLayout.vue';
import PageHeader from '../../components/ui/PageHeader.vue';

const props = defineProps({
    year: { type: Number, default: null }, years: Array, month: String, months: Array, journal: Array, trial: { type: Object, default: null },
    account: { type: String, default: null }, accountName: { type: String, default: null }, ledger: Array,
    chart: Array, sections: Object, natures: Object, categories: Array, canEdit: Boolean,
    yearOpen: Boolean, yearEnd: { type: String, default: null }, templates: Object, manual: Array, proposals: Array, dues: { type: Object, default: null },
    assetKinds: Object, assets: Array, linkable: Array, smallThreshold: String,
    startYear: Number, startEditable: Boolean, allYears: Array, startLines: Array, balanceSheet: { type: Object, default: null }, operating: { type: Object, default: null }, statementsFrozen: Boolean,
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
const entryForm = useForm({ template: 'invoice_to_receive', date: props.yearEnd ?? '', description: '', code: '', amount: '', reverse_next: false,
    lines: [{ code: '', debit: '', credit: '', detail: '' }, { code: '', debit: '', credit: '', detail: '' }] });
const isFree = computed(() => entryForm.template === 'free');
const templateAccounts = computed(() => {
    const t = props.templates[entryForm.template];
    return t ? props.chart.filter((a) => a.nature === t.economic) : [];
});
const addLine = () => entryForm.lines.push({ code: '', debit: '', credit: '', detail: '' });
const removeLine = (i) => entryForm.lines.splice(i, 1);
const saveEntry = () => entryForm.post(`/gestionale/partita-doppia/${props.year}/scritture`, { preserveScroll: true, onSuccess: () => entryForm.reset('description', 'code', 'amount', 'lines') });
const voidEntry = (e) => {
    if (confirm(`Annullare la scrittura «${e.description}»?`)) {
        router.put(`/gestionale/partita-doppia/scritture/${e.id}/annulla`, {}, { preserveScroll: true });
    }
};
const chosenProposals = ref(props.proposals.filter((p) => !p.done).map((p) => p.key));
const adjust = () => router.post(`/gestionale/partita-doppia/${props.year}/assestamento`, { keys: chosenProposals.value }, { preserveScroll: true });
// Quote dei soci ancora da incassare (F): spunta, importo modificabile, conto di ricavo.
const duesChosen = ref((props.dues?.candidates ?? []).map((c) => c.person_id));
const duesAmounts = ref(Object.fromEntries((props.dues?.candidates ?? []).map((c) => [c.person_id, c.amount])));
const duesCode = ref(props.dues?.code ?? '');
const revenueAccounts = computed(() => props.chart.filter((a) => a.nature === 'revenue'));
const bookDues = () => router.post(`/gestionale/partita-doppia/${props.year}/quote-da-incassare`, {
    code: duesCode.value, rows: duesChosen.value.map((id) => ({ person_id: id, amount: duesAmounts.value[id] ?? '' })),
}, { preserveScroll: true });
const costAccounts = computed(() => props.chart.filter((a) => a.nature === 'cost'));
const assetForm = useForm({ name: '', kind: 'equipment', rate: props.assetKinds.equipment?.rate.replace('%', '') ?? '', half_first: true, method: 'straight', donated: false, cost_code: 'RG.A.C5', tx_id: '', cost: '', acquired_on: '', prior: '' });
const pickKind = () => {
    assetForm.rate = props.assetKinds[assetForm.kind]?.rate.replace('%', '') ?? '';
};
const addAsset = () => assetForm.transform((d) => ({ ...d, tx_id: d.tx_id || null })).post('/gestionale/partita-doppia/cespiti', { preserveScroll: true, onSuccess: () => assetForm.reset('name', 'tx_id', 'cost', 'acquired_on', 'prior', 'donated') });
const disposeDate = ref({});
const dispose = (a) => router.put(`/gestionale/partita-doppia/cespiti/${a.id}/dismissione`, { date: disposeDate.value[a.id] ?? '' }, { preserveScroll: true });
const undispose = (a) => router.put(`/gestionale/partita-doppia/cespiti/${a.id}/dismissione`, { date: '' }, { preserveScroll: true });
const thresholdForm = useForm({ threshold: props.smallThreshold });
const saveThreshold = () => thresholdForm.put('/gestionale/partita-doppia/cespiti/soglia', { preserveScroll: true });
const removeAsset = (a) => {
    if (confirm(`Togliere «${a.name}» dal registro dei cespiti?`)) {
        router.delete(`/gestionale/partita-doppia/cespiti/${a.id}`, { preserveScroll: true });
    }
};
const sheetAccounts = computed(() => props.chart.filter((a) => !a.economic));
const emptyLine = () => ({ code: '', debit: '', credit: '', detail: '' });
const startForm = useForm({ year: props.startYear, lines: props.startLines.length ? props.startLines.map((l) => ({ ...l })) : [emptyLine(), emptyLine()] });
const saveStart = () => startForm.put('/gestionale/partita-doppia/apertura', { preserveScroll: true });
const sectionOf = (a) => props.sections[a.section] ?? '';
const print = () => window.print();
</script>

<template>
    <Head title="Partita doppia" />
    <AppLayout>
        <PageHeader title="Partita doppia" subtitle="Le scritture in partita doppia ricavate dalla prima nota, sul piano dei conti degli schemi di bilancio degli enti del Terzo settore. Si scrivono a mano solo le scritture che non muovono denaro (crediti, debiti, ratei e risconti); il resto viene dalla prima nota.">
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
                <div class="flex flex-wrap gap-1" role="tablist">
                    <button v-for="t in [['bilancio', 'Mod. A e B'], ['giornale', 'Libro giornale'], ['verifica', 'Bilancio di verifica'], ['mastrino', 'Mastrino'], ['scritture', 'Scritture e assestamento'], ['cespiti', 'Cespiti'], ['apertura', 'Apertura'], ['piano', 'Piano dei conti']]" :key="t[0]" type="button" role="tab"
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
            <section v-if="tab === 'bilancio' && balanceSheet && operating" class="mt-6 space-y-8">
                <div>
                    <div class="mb-3 flex flex-wrap items-end justify-between gap-3">
                        <h2 class="text-lg font-bold">Stato patrimoniale {{ year }} (Mod. A)<span v-if="!statementsFrozen" class="ml-2 rounded bg-warn-soft px-2 py-0.5 text-xs font-semibold text-warn-ink">Bozza da confermare con il commercialista</span></h2>
                        <a :href="`/gestionale/partita-doppia/${year}/esporta/stato-patrimoniale`" class="btn btn-secondary btn-sm print:hidden">Scarica CSV</a>
                    </div>
                    <p v-if="!balanceSheet.balanced" class="mb-3 rounded border border-danger/30 bg-danger-soft p-3 text-sm" role="note">Attivo e passivo non coincidono: segnalacelo.</p>
                    <div class="grid gap-4 lg:grid-cols-2">
                        <div v-for="side in [['Attivo', balanceSheet.assets, balanceSheet.total_assets, balanceSheet.previous_assets], ['Passivo', balanceSheet.liabilities, balanceSheet.total_liabilities, balanceSheet.previous_liabilities]]" :key="side[0]" class="card overflow-x-auto">
                            <table class="w-full text-sm">
                                <thead class="text-left text-muted"><tr><th class="px-3 py-2">{{ side[0] }}</th><th class="px-3 py-2 text-right">{{ year }}</th><th v-if="balanceSheet.has_previous" class="px-3 py-2 text-right">{{ year - 1 }}</th></tr></thead>
                                <tbody>
                                    <template v-for="s in side[1]" :key="s.key">
                                        <tr class="border-t border-line bg-surface-2 font-semibold"><td class="px-3 py-2">{{ s.label }}</td><td class="px-3 py-2 text-right tabular-nums">{{ s.current }}</td><td v-if="balanceSheet.has_previous" class="px-3 py-2 text-right tabular-nums">{{ s.previous }}</td></tr>
                                        <tr v-for="r in s.rows" :key="r.code"><td class="px-3 py-1 pl-6">{{ r.name }}</td><td class="px-3 py-1 text-right tabular-nums">{{ r.current }}</td><td v-if="balanceSheet.has_previous" class="px-3 py-1 text-right tabular-nums">{{ r.previous }}</td></tr>
                                    </template>
                                    <tr class="border-t-2 border-line font-bold"><td class="px-3 py-2">Totale {{ side[0].toLowerCase() }}</td><td class="px-3 py-2 text-right tabular-nums">{{ side[2] }}</td><td v-if="balanceSheet.has_previous" class="px-3 py-2 text-right tabular-nums">{{ side[3] }}</td></tr>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>

                <div>
                    <div class="mb-3 flex flex-wrap items-end justify-between gap-3">
                        <h2 class="text-lg font-bold">Rendiconto gestionale {{ year }} (Mod. B)<span v-if="!statementsFrozen" class="ml-2 rounded bg-warn-soft px-2 py-0.5 text-xs font-semibold text-warn-ink">Bozza da confermare con il commercialista</span></h2>
                        <a :href="`/gestionale/partita-doppia/${year}/esporta/rendiconto-gestionale`" class="btn btn-secondary btn-sm print:hidden">Scarica CSV</a>
                    </div>
                    <div class="card overflow-x-auto">
                        <table class="w-full text-sm">
                            <thead class="text-left text-muted"><tr><th class="px-3 py-2">Costi e oneri</th><th class="px-3 py-2 text-right">{{ year }}</th><th class="px-3 py-2">Proventi e ricavi</th><th class="px-3 py-2 text-right">{{ year }}</th></tr></thead>
                            <tbody>
                                <template v-for="a in operating.areas" :key="a.key">
                                    <tr class="border-t border-line bg-surface-2 font-semibold"><td colspan="4" class="px-3 py-2">{{ a.label }}</td></tr>
                                    <tr v-for="i in Math.max(a.costs.length, a.revenues.length)" :key="a.key + i">
                                        <td class="px-3 py-1 pl-6">{{ a.costs[i - 1]?.name }}</td><td class="px-3 py-1 text-right tabular-nums">{{ a.costs[i - 1]?.current }}</td>
                                        <td class="px-3 py-1 pl-6">{{ a.revenues[i - 1]?.name }}</td><td class="px-3 py-1 text-right tabular-nums">{{ a.revenues[i - 1]?.current }}</td>
                                    </tr>
                                    <tr class="text-muted"><td class="px-3 py-1 pl-6">Totale</td><td class="px-3 py-1 text-right tabular-nums">{{ a.costs_total }}</td><td class="px-3 py-1 pl-6">Totale · avanzo/disavanzo dell’area {{ a.result }}<template v-if="a.previous_result !== null"> ({{ year - 1 }}: {{ a.previous_result }})</template></td><td class="px-3 py-1 text-right tabular-nums">{{ a.revenues_total }}</td></tr>
                                </template>
                                <tr class="border-t-2 border-line"><td colspan="3" class="px-3 py-2">Avanzo/disavanzo prima delle imposte</td><td class="px-3 py-2 text-right tabular-nums">{{ operating.before_taxes }}</td></tr>
                                <tr><td colspan="3" class="px-3 py-2">Imposte</td><td class="px-3 py-2 text-right tabular-nums">{{ operating.taxes }}</td></tr>
                                <tr class="font-bold"><td colspan="3" class="px-3 py-2">{{ operating.surplus ? 'Avanzo' : 'Disavanzo' }} d’esercizio<template v-if="operating.previous_result !== null"> ({{ year - 1 }}: {{ operating.previous_result }})</template></td><td class="px-3 py-2 text-right tabular-nums">{{ operating.result }}</td></tr>
                            </tbody>
                        </table>
                    </div>
                    <p class="mt-2 text-xs text-muted">Schemi del D.M. 5/3/2020 dalla partita doppia: una bozza da confermare con il commercialista, che controlla voci e conti. <template v-if="statementsFrozen">Anno fiscale chiuso: Mod. A e B sono quelli salvati alla chiusura e non cambiano più; per correggerli si riapre l’anno (solo l’ultimo chiuso).</template><template v-else>Alla chiusura dell’anno fiscale si salvano così come sono.</template> Il risultato degli anni prima resta in «avanzo/disavanzo d’esercizi precedenti da destinare» finché non registri la delibera dell’assemblea con una scrittura libera (per esempio verso le riserve di avanzi). Il Mod. C (relazione di missione) non è qui.</p>
                </div>
            </section>

            <section v-if="tab === 'apertura'" class="mt-6 space-y-4">
                <form class="card space-y-3 p-4 sm:p-5" @submit.prevent="saveStart">
                    <h2 class="text-lg font-bold">Partenza della partita doppia</h2>
                    <p class="text-sm text-muted">Il primo anno tenuto in partita doppia e lo stato patrimoniale di quel giorno. Cassa e banca vengono dai conti della prima nota, i beni dal registro dei cespiti; scrivi qui crediti, debiti, fondi e patrimonio. La differenza va nelle riserve di avanzi. Gli anni dopo partono da soli dalla chiusura dell’anno prima.</p>
                    <p v-if="!startEditable" class="text-sm font-semibold">Un anno fiscale della partita doppia è già chiuso: la partenza non si cambia più.</p>
                    <label class="space-y-1 text-sm"><span class="block font-semibold">Primo anno</span>
                        <select v-model="startForm.year" :class="field" :disabled="!startEditable || !canEdit"><option v-for="y in allYears" :key="y" :value="y">{{ y }}</option></select></label>
                    <div v-for="(l, i) in startForm.lines" :key="i" class="flex flex-wrap items-end gap-2">
                        <select v-model="l.code" :class="field" class="max-w-96" :disabled="!startEditable || !canEdit" :aria-label="`Conto della riga ${i + 1}`"><option value="">Conto</option><option v-for="a in sheetAccounts" :key="a.code" :value="a.code">{{ a.code }} {{ a.name }}</option></select>
                        <input v-model="l.debit" type="text" inputmode="decimal" placeholder="Dare" :class="field" class="max-w-32" :disabled="!startEditable || !canEdit" :aria-label="`Dare della riga ${i + 1}`" />
                        <input v-model="l.credit" type="text" inputmode="decimal" placeholder="Avere" :class="field" class="max-w-32" :disabled="!startEditable || !canEdit" :aria-label="`Avere della riga ${i + 1}`" />
                        <input v-model="l.detail" type="text" maxlength="120" placeholder="Dettaglio" :class="field" class="max-w-48" :disabled="!startEditable || !canEdit" :aria-label="`Dettaglio della riga ${i + 1}`" />
                        <button v-if="startEditable && canEdit" type="button" class="text-xs text-muted hover:underline" @click="startForm.lines.splice(i, 1)">togli</button>
                    </div>
                    <template v-if="startEditable && canEdit">
                        <button type="button" class="text-sm hover:underline" @click="startForm.lines.push(emptyLine())">+ riga</button>
                        <div><button type="submit" class="btn btn-primary" :disabled="startForm.processing">Salva la partenza</button></div>
                    </template>
                </form>
            </section>

            <section v-if="tab === 'cespiti'" class="mt-6 space-y-6">
                <div>
                    <h2 class="mb-1 text-lg font-bold">Registro dei cespiti {{ year }}</h2>
                    <p class="mb-3 text-sm text-muted">I beni che durano più anni: la spesa va sul conto del bene e il costo entra un po’ per anno con la quota di ammortamento, scritta da sola all’ultimo giorno dell’anno. Aliquote proposte dai coefficienti ministeriali: da far controllare al commercialista.</p>
                    <p v-if="!assets.length" class="card p-4 text-sm text-muted">Nessun bene nel registro.</p>
                    <div v-else class="card overflow-x-auto">
                        <table class="w-full text-sm">
                            <thead class="text-left text-muted"><tr><th class="px-3 py-3">Bene</th><th class="px-3 py-3 text-right">Costo</th><th class="px-3 py-3">Aliquota</th><th class="px-3 py-3 text-right">Quota {{ year }}</th>
                                <th class="px-3 py-3 text-right">Fondo a fine anno</th><th class="px-3 py-3 text-right">Residuo</th><th class="px-3 py-3"></th></tr></thead>
                            <tbody>
                                <tr v-for="a in assets" :key="a.id" class="border-t border-line align-top">
                                    <td class="px-3 py-2"><span class="font-semibold">{{ a.name }}</span><span class="block text-xs text-muted">{{ a.kind }} · dal {{ a.acquired_on }}<template v-if="a.donated"> · ricevuto in dono</template><template v-else-if="!a.linked"> · di prima del gestionale</template><template v-if="a.disposed_on"> · dismesso il {{ a.disposed_on }}</template></span><span v-if="a.disposed_on && a.disposed_on.endsWith(String(year))" class="mt-1 block text-xs text-warn-ink">Anno della dismissione: niente quota di ammortamento (regola di partenza, da verificare con il commercialista).</span></td>
                                    <td class="px-3 py-2 text-right tabular-nums">{{ a.cost }}</td><td class="px-3 py-2 text-muted">{{ a.rate }}</td>
                                    <td class="px-3 py-2 text-right font-semibold tabular-nums">{{ a.quota }}</td><td class="px-3 py-2 text-right tabular-nums">{{ a.fund }}</td><td class="px-3 py-2 text-right tabular-nums">{{ a.residual }}</td>
                                    <td class="px-3 py-2 text-right print:hidden">
                                        <template v-if="canEdit && yearOpen">
                                            <button v-if="a.disposed_on" type="button" class="text-xs text-muted hover:underline" @click="undispose(a)">togli la dismissione</button>
                                            <span v-else class="inline-flex items-center gap-1"><input v-model="disposeDate[a.id]" type="date" :class="field" class="max-w-36" :aria-label="`Data di dismissione di ${a.name}`" />
                                                <button type="button" class="btn btn-secondary btn-sm" @click="dispose(a)">Dismetti</button></span>
                                            <button type="button" class="ml-2 text-xs text-muted hover:underline" @click="removeAsset(a)">togli</button>
                                        </template>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                    <p v-if="assets.length" class="mt-2 text-xs text-muted">Nell’anno della dismissione la quota di ammortamento arriva fino alla data (si cambia dalle Regole fiscali); poi il valore residuo del bene esce dal registro tra gli oneri. Se il bene è venduto, registra l’incasso nella prima nota: plusvalenza o minusvalenza le indica il commercialista e si scrivono a mano con una scrittura libera.</p>
                </div>

                <form v-if="canEdit && yearOpen" class="card space-y-3 p-4 sm:p-5 print:hidden" @submit.prevent="addAsset">
                    <h2 class="text-lg font-bold">Aggiungi un bene</h2>
                    <div class="flex flex-wrap items-end gap-3">
                        <label class="space-y-1 text-sm"><span class="block font-semibold">Nome</span><input v-model="assetForm.name" type="text" maxlength="120" required :class="field" /></label>
                        <label class="space-y-1 text-sm"><span class="block font-semibold">Tipo</span>
                            <select v-model="assetForm.kind" :class="field" class="max-w-72" @change="pickKind"><option v-for="(k, key) in assetKinds" :key="key" :value="key">{{ k.label }} ({{ k.rate }})</option></select></label>
                        <label class="space-y-1 text-sm"><span class="block font-semibold">Aliquota %</span><input v-model="assetForm.rate" type="text" inputmode="decimal" required :class="field" class="max-w-24" /></label>
                        <label class="flex items-center gap-2 text-sm"><input v-model="assetForm.half_first" type="checkbox" /> Metà quota il primo anno</label>
                        <label class="space-y-1 text-sm"><span class="block font-semibold">Piano di ammortamento</span>
                            <select v-model="assetForm.method" :class="field" class="max-w-72"><option value="straight">Quote costanti (aliquota sul costo)</option><option value="declining">Quote decrescenti (aliquota sul residuo, da verificare con il commercialista)</option></select></label>
                        <label class="space-y-1 text-sm"><span class="block font-semibold">Conto degli ammortamenti</span>
                            <select v-model="assetForm.cost_code" :class="field" class="max-w-80"><option v-for="a in costAccounts" :key="a.code" :value="a.code">{{ a.code }} {{ a.name }}</option></select></label>
                    </div>
                    <label class="block space-y-1 text-sm"><span class="block font-semibold">Spesa della prima nota con cui l’hai comprato</span>
                        <select v-model="assetForm.tx_id" :class="field" class="max-w-xl"><option value="">Comprato prima di usare il gestionale</option><option v-for="t in linkable" :key="t.id" :value="t.id">{{ t.label }}</option></select></label>
                    <label v-if="!assetForm.tx_id" class="flex items-center gap-2 text-sm"><input v-model="assetForm.donated" type="checkbox" /> Ricevuto in dono (entra al valore normale, con il provento tra le erogazioni liberali)</label>
                    <div v-if="!assetForm.tx_id" class="flex flex-wrap items-end gap-3">
                        <label class="space-y-1 text-sm"><span class="block font-semibold">{{ assetForm.donated ? 'Ricevuto il' : 'Data d’acquisto' }}</span><input v-model="assetForm.acquired_on" type="date" required :class="field" /></label>
                        <label class="space-y-1 text-sm"><span class="block font-semibold">{{ assetForm.donated ? 'Valore normale' : 'Costo' }}</span><input v-model="assetForm.cost" type="text" inputmode="decimal" required :class="field" class="max-w-40" /></label>
                        <label v-if="!assetForm.donated" class="space-y-1 text-sm"><span class="block font-semibold">Ammortamento già fatto</span><input v-model="assetForm.prior" type="text" inputmode="decimal" :class="field" class="max-w-40" /></label>
                    </div>
                    <p v-else class="text-sm text-muted">Costo (senza IVA) e data vengono dalla spesa.</p>
                    <button type="submit" class="btn btn-primary" :disabled="assetForm.processing">Aggiungi al registro</button>
                </form>

                <form v-if="canEdit" class="card space-y-2 p-4 sm:p-5 print:hidden" @submit.prevent="saveThreshold">
                    <h2 class="text-lg font-bold">Beni di piccolo valore</h2>
                    <p class="text-sm text-muted">Un bene che costa fino a questa cifra (senza IVA) va tutto a costo dell’anno e non entra nel registro. Di partenza 516,46 € (TUIR, art. 102): cambiala solo se te lo indica il commercialista.</p>
                    <div class="flex items-end gap-3"><input v-model="thresholdForm.threshold" type="text" inputmode="decimal" :class="field" class="max-w-40" aria-label="Soglia dei beni di piccolo valore" />
                        <button type="submit" class="btn btn-secondary" :disabled="thresholdForm.processing">Salva</button></div>
                </form>
            </section>

            <section v-if="tab === 'scritture'" class="mt-6 space-y-6">
                <p v-if="!yearOpen" class="card p-4 text-sm text-muted">L’anno fiscale {{ year }} è chiuso: le sue scritture si leggono soltanto.</p>

                <div v-if="proposals.length" class="card space-y-3 p-4 sm:p-5">
                    <h2 class="text-lg font-bold">Assestamento di fine anno</h2>
                    <p class="text-sm text-muted">Movimenti del {{ year }} con il mese di competenza nell’anno dopo: la loro parte si rinvia con un risconto, registrato all’ultimo giorno dell’anno e stornato da solo il primo giorno dell’anno dopo. È una proposta da far controllare al commercialista.</p>
                    <label v-for="p in proposals" :key="p.key" class="flex flex-wrap items-center justify-between gap-2 border-t border-line pt-2 text-sm">
                        <span><input v-if="canEdit && yearOpen && !p.done" v-model="chosenProposals" type="checkbox" :value="p.key" class="mr-2" />{{ p.label }}: <span class="text-xs text-muted">{{ p.code }}</span> {{ p.name }}</span>
                        <span class="tabular-nums">{{ p.amount }}<span v-if="p.done" class="ml-2 text-xs text-muted">già registrato</span></span>
                    </label>
                    <button v-if="canEdit && yearOpen && proposals.some((p) => !p.done)" type="button" class="btn btn-primary" :disabled="!chosenProposals.length" @click="adjust">Registra i risconti scelti</button>
                </div>

                <div v-if="dues && (dues.candidates.length || dues.rows.length)" class="card space-y-3 p-4 sm:p-5">
                    <h2 class="text-lg font-bold">Quote dei soci ancora da incassare</h2>
                    <p class="text-sm text-muted">Soci con almeno una presenza a lezione nel {{ year }} e senza la tessera {{ dues.label }}: devono pagarla. Per chi scegli nasce un credito verso il socio contro il ricavo delle quote, all’ultimo giorno dell’anno; non si storna l’anno dopo, lo chiude l’incasso della tessera. Chi non ha presenze non è in elenco. È una proposta da far controllare al commercialista.</p>
                    <template v-if="dues.candidates.length">
                        <label v-for="c in dues.candidates" :key="c.person_id" class="flex flex-wrap items-center justify-between gap-2 border-t border-line pt-2 text-sm">
                            <span><input v-if="canEdit && yearOpen" v-model="duesChosen" type="checkbox" :value="c.person_id" class="mr-2" />{{ c.name }}</span>
                            <input v-model="duesAmounts[c.person_id]" inputmode="decimal" :disabled="!canEdit || !yearOpen" :aria-label="`Quota di ${c.name}`" :class="field" class="w-28 text-right" />
                        </label>
                        <div v-if="canEdit && yearOpen" class="flex flex-wrap items-end gap-3">
                            <label class="space-y-1 text-sm"><span class="block font-semibold">Conto di ricavo</span>
                                <select v-model="duesCode" :class="field"><option v-for="a in revenueAccounts" :key="a.code" :value="a.code">{{ a.code }} {{ a.name }}</option></select></label>
                            <button type="button" class="btn btn-primary" :disabled="!duesChosen.length || !duesCode" @click="bookDues">Registra le quote scelte</button>
                        </div>
                    </template>
                    <div v-if="dues.rows.length" class="space-y-1">
                        <h3 class="font-semibold">Già tra i crediti</h3>
                        <p v-for="(r, i) in dues.rows" :key="i" class="flex justify-between gap-2 border-t border-line pt-1 text-sm">
                            <span>{{ r.name }}</span><span class="tabular-nums">{{ r.amount }} <span class="text-xs" :class="r.paid ? 'text-muted' : 'text-danger'">{{ r.paid ? (r.lost ? 'pagata dopo la sospensione' : 'pagata') : (r.lost ? 'persa: socio sospeso' : 'in attesa') }}</span></span>
                        </p>
                    </div>
                </div>

                <form v-if="canEdit && yearOpen" class="card space-y-3 p-4 sm:p-5 print:hidden" @submit.prevent="saveEntry">
                    <h2 class="text-lg font-bold">Nuova scrittura</h2>
                    <div class="flex flex-wrap items-end gap-3">
                        <label class="space-y-1 text-sm"><span class="block font-semibold">Modello</span>
                            <select v-model="entryForm.template" :class="field" class="max-w-80">
                                <option v-for="(t, key) in templates" :key="key" :value="key">{{ t.label }}</option><option value="free">Scrittura libera</option></select></label>
                        <label class="space-y-1 text-sm"><span class="block font-semibold">Data</span><input v-model="entryForm.date" type="date" required :class="field" /></label>
                        <label class="space-y-1 text-sm"><span class="block font-semibold">Descrizione</span><input v-model="entryForm.description" type="text" maxlength="200" :required="isFree" :class="field" /></label>
                    </div>
                    <p v-if="!isFree" class="text-sm text-muted">{{ templates[entryForm.template]?.hint }} Si storna da sola il primo giorno dell’anno dopo.</p>
                    <div v-if="!isFree" class="flex flex-wrap items-end gap-3">
                        <label class="space-y-1 text-sm"><span class="block font-semibold">{{ templates[entryForm.template]?.economic === 'cost' ? 'Conto di costo' : 'Conto di ricavo' }}</span>
                            <select v-model="entryForm.code" :class="field" class="max-w-96" required><option value="" disabled>Scegli</option><option v-for="a in templateAccounts" :key="a.code" :value="a.code">{{ a.code }} {{ a.name }}</option></select></label>
                        <label class="space-y-1 text-sm"><span class="block font-semibold">Importo</span><input v-model="entryForm.amount" type="text" inputmode="decimal" required :class="field" class="max-w-40" /></label>
                    </div>
                    <div v-else class="space-y-2">
                        <div v-for="(l, i) in entryForm.lines" :key="i" class="flex flex-wrap items-end gap-2">
                            <select v-model="l.code" :class="field" class="max-w-80" :aria-label="`Conto della riga ${i + 1}`"><option value="">Conto</option><option v-for="a in chart" :key="a.code" :value="a.code">{{ a.code }} {{ a.name }}</option></select>
                            <input v-model="l.debit" type="text" inputmode="decimal" placeholder="Dare" :class="field" class="max-w-32" :aria-label="`Dare della riga ${i + 1}`" />
                            <input v-model="l.credit" type="text" inputmode="decimal" placeholder="Avere" :class="field" class="max-w-32" :aria-label="`Avere della riga ${i + 1}`" />
                            <input v-model="l.detail" type="text" maxlength="120" placeholder="Dettaglio" :class="field" class="max-w-48" :aria-label="`Dettaglio della riga ${i + 1}`" />
                            <button v-if="entryForm.lines.length > 2" type="button" class="text-xs text-muted hover:underline" @click="removeLine(i)">togli</button>
                        </div>
                        <button type="button" class="text-sm hover:underline" @click="addLine">+ riga</button>
                        <label class="flex items-center gap-2 text-sm"><input v-model="entryForm.reverse_next" type="checkbox" /> Stornala da sola il primo giorno dell’anno dopo</label>
                    </div>
                    <button type="submit" class="btn btn-primary" :disabled="entryForm.processing">Registra</button>
                </form>

                <div>
                    <h2 class="mb-3 text-lg font-bold">Scritture del {{ year }}</h2>
                    <p v-if="!manual.length" class="card p-4 text-sm text-muted">Nessuna scrittura scritta a mano.</p>
                    <div v-else class="card overflow-x-auto">
                        <table class="w-full text-sm">
                            <thead class="text-left text-muted"><tr><th class="px-3 py-3">Data</th><th class="px-3 py-3">Conto</th><th class="px-3 py-3 text-right">Dare</th><th class="px-3 py-3 text-right">Avere</th></tr></thead>
                            <tbody>
                                <template v-for="e in manual" :key="e.id">
                                    <tr class="border-t border-line bg-surface-2" :class="e.voided ? 'text-muted line-through' : ''">
                                        <td class="px-3 py-2">{{ e.date }}</td>
                                        <td colspan="2" class="px-3 py-2 font-semibold">{{ e.description }} <span class="text-xs font-normal text-muted">{{ e.template }}<template v-if="e.reverse_next"> · si storna il primo giorno dell’anno dopo</template></span></td>
                                        <td class="px-3 py-2 text-right"><span v-if="e.voided" class="text-xs">annullata</span>
                                            <button v-else-if="canEdit && yearOpen" type="button" class="text-xs text-muted hover:underline print:hidden" @click="voidEntry(e)">annulla</button></td>
                                    </tr>
                                    <tr v-for="(l, i) in e.lines" :key="e.id + '-' + i" :class="e.voided ? 'text-muted line-through' : ''">
                                        <td></td>
                                        <td class="px-3 py-1" :class="l.credit ? 'pl-8' : ''"><span class="text-xs text-muted">{{ l.code }}</span> {{ l.name }}<span v-if="l.detail" class="ml-1 text-xs text-muted">· {{ l.detail }}</span></td>
                                        <td class="px-3 py-1 text-right tabular-nums">{{ l.debit }}</td><td class="px-3 py-1 text-right tabular-nums">{{ l.credit }}</td>
                                    </tr>
                                </template>
                            </tbody>
                        </table>
                    </div>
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
