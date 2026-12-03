<script setup>
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { computed, reactive } from 'vue';
import AppLayout from '../../layouts/AppLayout.vue';
import PageHeader from '../../components/ui/PageHeader.vue';

const props = defineProps({
    budgets: Array, budget: { type: Object, default: null }, categories: Array, years: Array, nextYear: Number, today: String, canEdit: Boolean,
});

const create = useForm({ year: props.nextYear, title: '', notes: '' });
const submitCreate = () => create.post('/gestionale/preventivo', { preserveScroll: true });

const editable = computed(() => props.canEdit && props.budget && !props.budget.closed && props.budget.status === 'draft');
const head = useForm({ year: props.budget?.year ?? props.nextYear, title: props.budget?.title ?? '', notes: props.budget?.notes ?? '' });
const saveHead = () => head.put(`/gestionale/preventivo/${props.budget.id}`, { preserveScroll: true });

// Voci: un importo (e una nota) per categoria, già riempiti con quelli salvati.
const amounts = reactive({});
const notes = reactive({});
for (const c of props.categories) {
    amounts[c.id] = props.budget?.planned?.[c.id]?.amount ?? '';
    notes[c.id] = props.budget?.planned?.[c.id]?.notes ?? '';
}
const income = computed(() => props.categories.filter((c) => c.type === 'income'));
const expense = computed(() => props.categories.filter((c) => c.type === 'expense'));
const saveLines = () => router.put(`/gestionale/preventivo/${props.budget.id}/voci`, { amounts, notes }, { preserveScroll: true });

const copy = useForm({ source: 'actual', percent: 0 });
const submitCopy = () => window.confirm('Le voci scritte finora vengono sostituite. Continuare?') && copy.post(`/gestionale/preventivo/${props.budget.id}/copia`, { preserveScroll: true });

const approve = useForm({ approved_on: props.today, approved_by: 'Assemblea dei soci' });
const submitApprove = () => approve.post(`/gestionale/preventivo/${props.budget.id}/approva`, { preserveScroll: true });
const reopen = () => window.confirm('Riaprire il preventivo? Tornerà in preparazione e potrai cambiare le voci.') && router.post(`/gestionale/preventivo/${props.budget.id}/riapri`, {}, { preserveScroll: true });
const remove = () => window.confirm(`Eliminare il preventivo ${props.budget.year}?`) && router.delete(`/gestionale/preventivo/${props.budget.id}`);

const tone = (s) => ({ over: 'text-danger font-semibold', near: 'text-warn-ink font-semibold', unplanned: 'text-warn-ink' })[s] ?? 'text-muted';
const print = () => window.print();
const field = 'field';
</script>

<template>
    <Head :title="budget ? `Preventivo ${budget.year}` : 'Bilancio preventivo'" />
    <AppLayout>
        <PageHeader v-if="!budget" title="Bilancio preventivo" subtitle="Quanto l’associazione prevede di incassare e spendere nell’anno fiscale, voce per voce, messo a confronto con quello che risulta dalla prima nota." />
        <PageHeader v-else :title="budget.title" :subtitle="`Anno fiscale ${budget.year} · ${budget.status_label}${budget.approved_on_label ? ` il ${budget.approved_on_label}` : ''}${budget.approved_by ? ` (${budget.approved_by})` : ''}${budget.closed ? ' · anno fiscale chiuso' : ''}`" :back="{ href: '/gestionale/preventivo', label: 'Tutti i preventivi' }">
            <template #actions>
                <a :href="`/gestionale/preventivo/${budget.id}/esporta`" class="btn btn-secondary btn-sm">Esporta CSV</a>
                <button type="button" class="btn btn-secondary btn-sm print:hidden" @click="print">Stampa</button>
            </template>
        </PageHeader>

        <!-- Elenco e nuovo preventivo -->
        <template v-if="!budget">
            <ul v-if="budgets.length" class="mb-8 divide-y divide-line card">
                <li v-for="b in budgets" :key="b.id">
                    <Link :href="`/gestionale/preventivo/${b.id}`" class="flex items-center justify-between gap-3 px-4 py-3 hover:bg-surface-2">
                        <span><span class="font-semibold">{{ b.title }}</span><span class="block text-sm text-muted">Anno fiscale {{ b.year }}</span></span>
                        <span class="text-sm text-muted">{{ b.status_label }}{{ b.closed ? ' · chiuso' : '' }}</span>
                    </Link>
                </li>
            </ul>
            <p v-else class="mb-8 text-sm text-muted">Nessun preventivo ancora.</p>

            <form v-if="canEdit" class="card space-y-3 p-4 sm:p-5" @submit.prevent="submitCreate">
                <h2 class="text-lg font-bold">Nuovo preventivo</h2>
                <div class="grid gap-3 sm:grid-cols-[10rem_1fr]">
                    <label class="space-y-1 text-sm"><span class="font-semibold">Anno fiscale</span><input v-model.number="create.year" type="number" min="2000" max="2100" required :class="field" /></label>
                    <label class="space-y-1 text-sm"><span class="font-semibold">Titolo</span><input v-model="create.title" maxlength="190" :placeholder="`Preventivo ${create.year}`" :class="field" /></label>
                </div>
                <p v-if="create.errors.year" class="text-sm text-danger" role="alert">{{ create.errors.year }}</p>
                <button type="submit" class="btn btn-primary" :disabled="create.processing">Crea il preventivo</button>
            </form>
        </template>

        <!-- Confronto con il consuntivo -->
        <template v-else>
            <section class="card overflow-x-auto">
                <table class="w-full text-sm">
                    <thead class="text-left text-muted">
                        <tr><th class="px-4 py-3">Voce</th><th class="px-4 py-3 text-right">Preventivo</th><th class="px-4 py-3 text-right">Consuntivo</th><th class="px-4 py-3 text-right">Differenza a favore</th><th class="px-4 py-3 text-right">%</th><th class="px-4 py-3">Stato</th></tr>
                    </thead>
                    <tbody>
                        <tr v-if="!budget.rows.length"><td colspan="6" class="px-4 py-3 text-muted">Ancora nessuna voce né movimento in quest’anno fiscale.</td></tr>
                        <tr v-for="r in budget.rows" :key="r.category_id" class="border-t border-line">
                            <td class="px-4 py-2"><span class="block text-xs text-muted">{{ r.type === 'income' ? 'Entrata' : 'Uscita' }}</span>{{ r.name }}<span v-if="r.notes" class="block text-xs text-muted">{{ r.notes }}</span></td>
                            <td class="px-4 py-2 text-right tabular-nums">{{ r.planned }}</td>
                            <td class="px-4 py-2 text-right tabular-nums">{{ r.actual }}</td>
                            <td class="px-4 py-2 text-right tabular-nums" :class="r.negative ? 'text-danger' : ''">{{ r.diff }}</td>
                            <td class="px-4 py-2 text-right tabular-nums">{{ r.percent === null ? '' : r.percent + '%' }}</td>
                            <td class="px-4 py-2" :class="tone(r.status)">{{ r.status_label }}</td>
                        </tr>
                    </tbody>
                    <tfoot class="font-semibold">
                        <tr class="border-t border-line"><td class="px-4 py-2">Totale entrate</td><td class="px-4 py-2 text-right tabular-nums">{{ budget.totals.income_planned }}</td><td class="px-4 py-2 text-right tabular-nums">{{ budget.totals.income_actual }}</td><td colspan="3"></td></tr>
                        <tr class="border-t border-line"><td class="px-4 py-2">Totale uscite</td><td class="px-4 py-2 text-right tabular-nums">{{ budget.totals.expense_planned }}</td><td class="px-4 py-2 text-right tabular-nums">{{ budget.totals.expense_actual }}</td><td colspan="3"></td></tr>
                        <tr class="border-t border-line"><td class="px-4 py-2">Risultato</td><td class="px-4 py-2 text-right tabular-nums">{{ budget.totals.result_planned }}</td><td class="px-4 py-2 text-right tabular-nums">{{ budget.totals.result_actual }}</td><td colspan="3"></td></tr>
                    </tfoot>
                </table>
            </section>
            <p class="mt-2 text-xs text-muted">Il consuntivo è quello della prima nota per cassa, come nel rendiconto: movimenti non stornati, senza i giroconti, con le restituzioni di incassi tolte dalla loro voce d’entrata.</p>

            <!-- Voci -->
            <form v-if="editable" class="mt-6 card space-y-4 p-4 sm:p-5 print:hidden" @submit.prevent="saveLines">
                <h2 class="text-lg font-bold">Voci del preventivo</h2>
                <p class="text-sm text-muted">Scrivi l’importo previsto per ogni voce; quelle lasciate vuote non entrano nel preventivo.</p>
                <div v-for="side in [['Entrate', income], ['Uscite', expense]]" :key="side[0]" class="space-y-2">
                    <h3 class="font-semibold">{{ side[0] }}</h3>
                    <div v-for="c in side[1]" :key="c.id" class="grid items-center gap-2 sm:grid-cols-[1fr_9rem_1fr]">
                        <label :for="`a-${c.id}`" class="text-sm">{{ c.name }}</label>
                        <input :id="`a-${c.id}`" v-model="amounts[c.id]" inputmode="decimal" placeholder="0,00" :class="field" />
                        <input v-model="notes[c.id]" maxlength="255" placeholder="Nota (facoltativa)" :aria-label="`Nota per ${c.name}`" :class="field" />
                    </div>
                </div>
                <button type="submit" class="btn btn-primary">Salva le voci</button>
            </form>

            <form v-if="editable" class="mt-6 card flex flex-wrap items-end gap-3 p-4 sm:p-5 print:hidden" @submit.prevent="submitCopy">
                <h2 class="w-full text-lg font-bold">Parti dall’anno fiscale {{ budget.year - 1 }}</h2>
                <label class="space-y-1 text-sm"><span class="font-semibold">Da</span>
                    <select v-model="copy.source" :class="field"><option value="actual">Consuntivo</option><option value="budget">Preventivo</option></select></label>
                <label class="w-36 space-y-1 text-sm"><span class="font-semibold">Variazione %</span><input v-model.number="copy.percent" type="number" min="-100" max="1000" :class="field" /></label>
                <button type="submit" class="btn btn-secondary">Copia le voci</button>
            </form>

            <section v-if="canEdit && !budget.closed" class="mt-6 card space-y-3 p-4 sm:p-5 print:hidden">
                <h2 class="text-lg font-bold">{{ budget.status === 'draft' ? 'Approvazione' : 'Preventivo approvato' }}</h2>
                <form v-if="budget.status === 'draft'" class="flex flex-wrap items-end gap-3" @submit.prevent="submitApprove">
                    <label class="space-y-1 text-sm"><span class="font-semibold">Approvato il</span><input v-model="approve.approved_on" type="date" required :class="field" /></label>
                    <label class="min-w-56 flex-1 space-y-1 text-sm"><span class="font-semibold">Da</span><input v-model="approve.approved_by" maxlength="255" :class="field" /></label>
                    <button type="submit" class="btn btn-primary">Segna come approvato</button>
                </form>
                <button v-else type="button" class="btn btn-secondary" @click="reopen">Riapri per modificarlo</button>
                <details v-if="budget.status === 'draft'" class="text-sm">
                    <summary class="cursor-pointer font-semibold">Titolo, anno e note</summary>
                    <form class="mt-3 space-y-3" @submit.prevent="saveHead">
                        <div class="grid gap-3 sm:grid-cols-[10rem_1fr]">
                            <label class="space-y-1"><span class="font-semibold">Anno fiscale</span><input v-model.number="head.year" type="number" min="2000" max="2100" required :class="field" /></label>
                            <label class="space-y-1"><span class="font-semibold">Titolo</span><input v-model="head.title" maxlength="190" :class="field" /></label>
                        </div>
                        <label class="block space-y-1"><span class="font-semibold">Note</span><textarea v-model="head.notes" rows="3" maxlength="5000" :class="field"></textarea></label>
                        <div class="flex flex-wrap gap-3">
                            <button type="submit" class="btn btn-secondary">Salva</button>
                            <button type="button" class="btn btn-ghost text-danger" @click="remove">Elimina il preventivo</button>
                        </div>
                    </form>
                </details>
            </section>
            <p v-if="budget.notes" class="mt-6 whitespace-pre-line text-sm text-muted">{{ budget.notes }}</p>
        </template>
    </AppLayout>
</template>
