<script setup>
import { ref } from 'vue';
import { Head, router, useForm } from '@inertiajs/vue3';
import AppLayout from '../../layouts/AppLayout.vue';
import PageHeader from '../../components/ui/PageHeader.vue';

const props = defineProps({
    eligible: Boolean, since: { type: String, default: null }, sinceLabel: { type: String, default: null }, year: Number, years: Array, kinds: Object,
    categories: Array, months: Array, quarters: Array, proceeds: String, cap: String, counter: String, percent: Number, endsFrom: { type: String, default: null },
    previous: String, previousCounter: String, gains: String, income: String, canEdit: Boolean, canSettings: Boolean,
});

const field = 'field';
const optionForm = useForm({ since: props.since ?? '' });
const saveOption = () => optionForm.put('/gestionale/legge-398/opzione', { preserveScroll: true });
const removeOption = () => {
    if (confirm('Togliere il regime L.398? Il prospetto non conterà più l’IVA dovuta; i dati restano.')) {
        router.put('/gestionale/legge-398/opzione', { since: '' }, { preserveScroll: true });
    }
};
const kindsForm = useForm({ kinds: Object.fromEntries(props.categories.map((c) => [c.id, c.kind ?? ''])) });
const saveKinds = () => kindsForm.put('/gestionale/legge-398/voci', { preserveScroll: true });
const gainsForm = useForm({ gains: props.gains });
const saveGains = () => gainsForm.put(`/gestionale/legge-398/${props.year}/plusvalenze`, { preserveScroll: true });
const paidDate = ref({});
const pay = (q) => router.put(`/gestionale/legge-398/${props.year}/${q.quarter}/versamento`, { paid_on: paidDate.value[q.quarter] ?? '' }, { preserveScroll: true });
const unpay = (q) => router.put(`/gestionale/legge-398/${props.year}/${q.quarter}/versamento`, { paid_on: '' }, { preserveScroll: true });
const goYear = (y) => router.get('/gestionale/legge-398', { anno: y });
const print = () => window.print();
</script>

<template>
    <Head title="Regime L.398" />
    <AppLayout>
        <PageHeader title="Regime L.398" subtitle="Per le associazioni sportive dilettantistiche che hanno scelto la L. 398/1991: i proventi commerciali dalla prima nota, l’IVA con la detrazione forfettaria, il versamento trimestrale e il limite dei 400.000 €. È un aiuto per il commercialista, che controlla e decide.">
            <template #actions>
                <button type="button" class="btn btn-secondary btn-sm print:hidden" @click="print">Stampa</button>
            </template>
        </PageHeader>

        <p v-if="!eligible && !since" class="card p-4 text-sm text-muted">La L. 398 vale solo per le associazioni sportive dilettantistiche con la partita IVA. Nei dati dell’ente la forma non è «ASD» o manca la partita IVA.</p>

        <section v-if="eligible || since" class="card p-4 sm:p-5 print:hidden">
            <h2 class="mb-2 text-lg font-bold">Opzione</h2>
            <p v-if="since" class="text-sm">In regime L.398 dal <strong>{{ sinceLabel }}</strong>.</p>
            <p v-else class="text-sm text-muted">L’opzione si comunica all’Agenzia delle Entrate e alla SIAE e vale almeno tre anni: indica qui da quando vale.</p>
            <form v-if="canSettings" class="mt-3 flex flex-wrap items-end gap-3" @submit.prevent="saveOption">
                <label class="space-y-1 text-sm"><span class="block font-semibold">In regime dal</span><input v-model="optionForm.since" type="date" required :class="field" /></label>
                <button type="submit" class="btn btn-primary" :disabled="optionForm.processing">Salva</button>
                <button v-if="since" type="button" class="text-sm text-muted hover:underline" @click="removeOption">togli il regime</button>
            </form>
        </section>

        <template v-if="since">
            <div v-if="previousCounter === 'over'" class="mt-4 rounded border border-danger/30 bg-danger-soft p-3 text-sm" role="note">Nel {{ year - 1 }} i proventi commerciali ({{ previous }}) hanno superato i {{ cap }}: chiedi al commercialista se il regime vale ancora.</div>
            <div v-if="counter !== 'ok'" class="mt-4 rounded border p-3 text-sm" :class="counter === 'over' ? 'border-danger/30 bg-danger-soft' : 'border-warn-ink/30 bg-warn-soft text-warn-ink'" role="note">
                <template v-if="counter === 'over'">I proventi commerciali del {{ year }} hanno superato i {{ cap }}: il regime cessa dal mese dopo ({{ endsFrom }}). Parlane subito con il commercialista.</template>
                <template v-else>I proventi commerciali del {{ year }} sono vicini al limite di {{ cap }}.</template>
            </div>

            <section class="mt-6 grid gap-4 sm:grid-cols-3">
                <div class="card p-4"><p class="text-sm text-muted">Proventi commerciali {{ year }}</p><p class="text-xl font-bold tabular-nums">{{ proceeds }}</p><p class="text-xs text-muted">{{ percent }}% del limite di {{ cap }}</p></div>
                <div class="card p-4"><p class="text-sm text-muted">Proventi {{ year - 1 }}</p><p class="text-xl font-bold tabular-nums">{{ previous }}</p></div>
                <div class="card p-4"><p class="text-sm text-muted">Reddito stimato (3% più plusvalenze)</p><p class="text-xl font-bold tabular-nums">{{ income }}</p></div>
            </section>

            <section class="mt-8">
                <div class="mb-3 flex flex-wrap items-end justify-between gap-3">
                    <h2 class="text-lg font-bold">Prospetto {{ year }}</h2>
                    <div class="flex items-end gap-3 print:hidden">
                        <label class="space-y-1 text-sm"><span class="block font-semibold">Anno</span>
                            <select :class="field" :value="year" @change="goYear($event.target.value)"><option v-for="y in years" :key="y" :value="y">{{ y }}</option></select></label>
                        <a :href="`/gestionale/legge-398/${year}/esporta`" class="btn btn-secondary btn-sm">Scarica CSV</a>
                    </div>
                </div>
                <div class="card overflow-x-auto">
                    <table class="w-full text-sm">
                        <thead class="text-left text-muted"><tr><th class="px-3 py-3">Mese</th><th class="px-3 py-3 text-right">Proventi</th><th class="px-3 py-3 text-right">IVA</th>
                            <th class="px-3 py-3 text-right">Detrazione forfettaria</th><th class="px-3 py-3 text-right">IVA dovuta</th><th class="px-3 py-3 text-right">Dall’inizio dell’anno</th></tr></thead>
                        <tbody>
                            <tr v-for="m in months" :key="m.month" class="border-t border-line" :class="m.in_regime ? '' : 'text-muted'">
                                <td class="px-3 py-2">{{ m.label }}<span v-if="!m.in_regime" class="ml-1 text-xs">prima dell’opzione</span>
                                    <span v-for="k in m.by_kind" :key="k.kind" class="block text-xs text-muted">{{ k.kind }}: {{ k.taxable }}</span></td>
                                <td class="px-3 py-2 text-right tabular-nums">{{ m.taxable }}</td><td class="px-3 py-2 text-right tabular-nums">{{ m.vat }}</td>
                                <td class="px-3 py-2 text-right tabular-nums">{{ m.deduction }}</td><td class="px-3 py-2 text-right font-semibold tabular-nums">{{ m.due }}</td>
                                <td class="px-3 py-2 text-right tabular-nums">{{ m.cumulative }}</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </section>

            <section class="mt-8">
                <h2 class="mb-3 text-lg font-bold">Versamenti trimestrali {{ year }}</h2>
                <div class="card overflow-x-auto">
                    <table class="w-full text-sm">
                        <thead class="text-left text-muted"><tr><th class="px-3 py-3">Trimestre</th><th class="px-3 py-3 text-right">Da versare</th><th class="px-3 py-3">Scadenza</th><th class="px-3 py-3"></th></tr></thead>
                        <tbody>
                            <tr v-for="q in quarters" :key="q.quarter" class="border-t border-line">
                                <td class="px-3 py-2">{{ q.quarter }}º trimestre</td><td class="px-3 py-2 text-right font-semibold tabular-nums">{{ q.amount }}</td><td class="px-3 py-2">{{ q.due }}</td>
                                <td class="px-3 py-2 text-right">
                                    <span v-if="q.paid_on" class="text-muted">versato il {{ q.paid_on }} <button v-if="canEdit" type="button" class="ml-2 text-xs hover:underline print:hidden" @click="unpay(q)">togli</button></span>
                                    <span v-else-if="canEdit && q.ended && q.amount_cents > 0" class="inline-flex items-center gap-1 print:hidden"><input v-model="paidDate[q.quarter]" type="date" :class="field" class="max-w-40" aria-label="Data del versamento" />
                                        <button type="button" class="btn btn-secondary btn-sm" @click="pay(q)">Versato</button></span>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                <p class="mt-2 text-xs text-muted">Versamento entro il 16 del secondo mese dopo il trimestre, senza interessi; il quarto trimestre entro il 16 febbraio. Nessuna dichiarazione IVA annuale. Le percentuali di detrazione e le scadenze sono da confermare con il commercialista.</p>
            </section>

            <form v-if="canEdit" class="mt-8 card space-y-3 p-4 sm:p-5 print:hidden" @submit.prevent="saveGains">
                <h2 class="text-lg font-bold">Plusvalenze {{ year }}</h2>
                <p class="text-sm text-muted">Le plusvalenze patrimoniali si sommano al 3% dei proventi nella stima del reddito: scrivile come te le indica il commercialista.</p>
                <div class="flex items-end gap-3"><input v-model="gainsForm.gains" type="text" inputmode="decimal" :class="field" class="max-w-40" aria-label="Plusvalenze" />
                    <button type="submit" class="btn btn-secondary" :disabled="gainsForm.processing">Salva</button></div>
            </form>
        </template>

        <form v-if="(eligible || since) && canEdit" class="mt-8 card space-y-3 p-4 sm:p-5 print:hidden" @submit.prevent="saveKinds">
            <h2 class="text-lg font-bold">Voci d’entrata commerciali</h2>
            <p class="text-sm text-muted">Scegli il tipo di provento per le voci d’entrata dell’attività commerciale. Le voci senza tipo (quote, attività istituzionale) non entrano nei proventi.</p>
            <label v-for="c in categories" :key="c.id" class="flex flex-wrap items-center justify-between gap-2 border-t border-line pt-2 text-sm">
                <span>{{ c.name }}</span>
                <select v-model="kindsForm.kinds[c.id]" :class="field" class="max-w-72"><option value="">Non commerciale</option><option v-for="(label, k) in kinds" :key="k" :value="k">{{ label }}</option></select>
            </label>
            <button type="submit" class="btn btn-primary" :disabled="kindsForm.processing">Salva i tipi di provento</button>
        </form>
    </AppLayout>
</template>
