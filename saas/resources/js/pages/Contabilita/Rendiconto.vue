<script setup>
import { Head, router, useForm } from '@inertiajs/vue3';
import { ref } from 'vue';
import AppLayout from '../../layouts/AppLayout.vue';

const props = defineProps({ years: Array, statement: Object, source: String, version: Number, versions: Array, canClose: Boolean, closeNotes: { type: Array, default: () => [] }, closeBlocks: { type: Array, default: () => [] },
    closeConfirms: { type: Array, default: () => [] },
    funds: { type: String, default: null }, fundYears: { type: Array, default: () => [] }, fundsBound: { type: Object, default: null }, views: { type: Object, default: null } });

// Cassa e competenza (Fiscalità): la scelta della gestione per cassa pura.
const setCashOnly = (on) => router.put('/gestionale/rendiconto/gestione', { cash_only: on }, { preserveScroll: true });

const reopen = useForm({ reason: '', confirm_year: '' });
// Le cose da confermare (rimborsi non documentati): la chiusura parte solo con la spunta.
const confirmGaps = ref(false);
const close = () => window.confirm(`Emettere il rendiconto definitivo dell'anno fiscale ${props.statement.year}? Non potrai più registrare né annullare movimenti con date di quell'anno finché non lo riapri.`) && router.post(`/gestionale/esercizi/${props.statement.year}/chiudi`, { confirm_gaps: confirmGaps.value }, { preserveScroll: true });
const submitReopen = () => reopen.post(`/gestionale/esercizi/${props.statement.year}/riapri`, { preserveScroll: true, onSuccess: () => reopen.reset() });
const print = () => window.print();
const go = (year) => router.get(`/gestionale/rendiconto/${year}`);
const field = 'field';
</script>

<template>
    <Head :title="`Rendiconto ${statement.year}`" />
    <AppLayout>
        <div class="mb-6 flex flex-wrap items-end justify-between gap-4">
            <div>
                <h1 class="text-2xl font-bold">Rendiconto per {{ views && !views.cash_only ? 'competenza' : 'cassa' }} {{ statement.year }}</h1>
                <p class="text-sm text-muted">Entrate e uscite dell’anno per voce, nello schema del Mod. D degli enti del Terzo settore: il documento da portare in assemblea e al commercialista.</p>
                <p class="text-sm text-muted">Dal {{ statement.starts_on }} al {{ statement.ends_on }} · {{ statement.status === 'closed' ? 'anno fiscale chiuso' : 'anno fiscale aperto' }}</p>
                <p class="text-sm font-semibold text-muted">{{ statement.status === 'closed' ? (source === 'snapshot' ? `Rendiconto definitivo: emesso e bloccato alla chiusura dell'anno fiscale ${statement.year}, non cambia più.` : '') : `Bozza: i numeri sono quelli di oggi e possono cambiare. Alla chiusura dell'anno fiscale il rendiconto viene emesso e bloccato.` }}</p>
            </div>
            <div class="flex items-end gap-3 print:hidden">
            <button type="button" class="btn btn-secondary" @click="print">Stampa o salva in PDF</button>
            <label class="space-y-1 text-sm">
                <span class="block font-semibold">Anno fiscale</span>
                <select :class="field" :value="statement.year" @change="go($event.target.value)">
                    <option v-for="y in years" :key="y.year" :value="y.year">{{ y.year }}</option>
                </select>
            </label>
            </div>
        </div>

        <div class="grid gap-6 lg:grid-cols-2">
            <section v-for="side in [['Entrate', statement.income, statement.totals.income], ['Uscite', statement.expense, statement.totals.expense]]" :key="side[0]" class="card p-4 sm:p-5">
                <h2 class="mb-3 text-lg font-bold">{{ side[0] }}</h2>
                <p v-if="!side[1].length" class="text-sm text-muted">Nessun movimento.</p>
                <table v-else class="w-full text-sm">
                    <tbody>
                        <tr v-for="l in side[1]" :key="l.group + l.category" class="border-t border-line">
                            <td class="py-2"><span class="block text-xs text-muted">{{ l.group }}</span>{{ l.category }}</td>
                            <td class="py-2 text-right tabular-nums">{{ l.amount }}</td>
                        </tr>
                    </tbody>
                </table>
                <p class="mt-3 flex justify-between border-t border-line pt-3 font-bold"><span>Totale</span><span class="tabular-nums">{{ side[2] }}</span></p>
                <p v-if="side[0] === 'Entrate' && statement.net_note" class="mt-2 text-xs text-muted">{{ statement.net_note }}</p>
            </section>
        </div>

        <p class="mt-6 card p-4 sm:p-5 text-lg font-bold">Avanzo (o disavanzo) dell’anno fiscale: <span class="tabular-nums">{{ statement.totals.result }}</span></p>
        <p v-if="funds" class="mt-3 text-sm text-muted">{{ funds }}</p>
        <section v-if="views" class="mt-6 card space-y-3 p-4 sm:p-5">
            <h2 class="text-lg font-bold">Cassa e competenza</h2>
            <template v-if="views.cash_only">
                <p class="text-sm">Gestione per cassa pura: il rendiconto conta entrate e uscite quando passano dalla cassa o dalla banca. I fondi dicono ancora quanto si deve ai volontari, ma non entrano nel rendiconto.</p>
            </template>
            <template v-else>
                <p class="text-sm text-muted">Il rendiconto qui sopra è per competenza: i fondi per i rimborsi contano nell’anno in cui si accantonano. Per il commercialista, ecco la vista per cassa pura (fac simile del Mod. D, da far controllare e presentare al commercialista) e il raccordo tra le due.</p>
                <p class="text-sm">Per cassa pura: entrate <span class="tabular-nums">{{ views.cash.income }}</span>, uscite <span class="tabular-nums">{{ views.cash.expense }}</span>, risultato <strong class="tabular-nums">{{ views.cash.result }}</strong>.</p>
                <table class="w-full text-sm">
                    <tbody>
                        <tr class="border-t border-line"><td class="py-1">Risultato per cassa</td><td class="py-1 text-right tabular-nums">{{ views.reconciliation.cash }}</td></tr>
                        <tr v-for="(l, i) in views.reconciliation.lines" :key="i" class="border-t border-line text-muted"><td class="py-1">{{ l.label }}</td><td class="py-1 text-right tabular-nums">{{ l.amount }}</td></tr>
                        <tr class="border-t border-line font-semibold"><td class="py-1">Risultato per competenza</td><td class="py-1 text-right tabular-nums">{{ views.reconciliation.accrual }}</td></tr>
                    </tbody>
                </table>
            </template>
            <div v-if="views.can_change" class="print:hidden">
                <button v-if="views.cash_only" type="button" class="btn btn-secondary btn-sm" @click="setCashOnly(false)">Torna alla gestione per competenza</button>
                <button v-else type="button" class="btn btn-secondary btn-sm" @click="setCashOnly(true)">Passa alla gestione per cassa pura</button>
            </div>
        </section>
        <section v-if="fundYears.length" class="mt-6 card p-4 sm:p-5">
            <h2 class="mb-3 text-lg font-bold">Fondi per anno fiscale</h2>
            <table class="w-full text-sm">
                <thead class="text-left text-muted"><tr><th class="py-2">Anno fiscale</th><th class="py-2 text-right">Accantonato</th><th class="py-2 text-right">Già rimborsato o liberato</th><th class="py-2 text-right">Ancora da rimborsare</th></tr></thead>
                <tbody><tr v-for="r in fundYears" :key="r.year" class="border-t border-line"><td class="py-2">{{ r.year }}</td><td class="py-2 text-right tabular-nums">{{ r.accrued }}</td><td class="py-2 text-right tabular-nums">{{ r.settled }}</td><td class="py-2 text-right tabular-nums">{{ r.unsettled }}</td></tr></tbody>
            </table>
        </section>

        <section class="mt-6 card p-4 sm:p-5">
            <h2 class="mb-3 text-lg font-bold">Conti</h2>
            <table class="w-full text-sm">
                <thead class="text-left text-muted"><tr><th class="py-2">Conto</th><th class="py-2 text-right">Inizio anno fiscale</th><th class="py-2 text-right">Fine anno fiscale</th></tr></thead>
                <tbody>
                    <tr v-for="a in statement.accounts" :key="a.name" class="border-t border-line">
                        <td class="py-2">{{ a.name }}</td><td class="py-2 text-right tabular-nums">{{ a.opening }}</td><td class="py-2 text-right tabular-nums">{{ a.closing }}</td>
                    </tr>
                    <tr v-if="fundsBound" class="border-t border-line text-muted">
                        <td class="py-2">di cui vincolato nei fondi (rimborsi da pagare ai volontari)</td><td class="py-2 text-right tabular-nums">{{ fundsBound.opening }}</td><td class="py-2 text-right tabular-nums">{{ fundsBound.closing }}</td>
                    </tr>
                </tbody>
            </table>
        </section>

        <section v-if="versions.length" class="mt-6 card p-4 sm:p-5 print:hidden">
            <h2 class="mb-2 text-lg font-bold">Rendiconti emessi alla chiusura</h2>
            <p class="mb-3 text-sm text-muted">Un anno fiscale chiuso si legge sempre dal rendiconto emesso e bloccato alla chiusura, anche se voci e conti cambiano dopo. Se lo riapri e lo richiudi nasce una nuova versione; le precedenti restano.</p>
            <ul class="divide-y divide-line text-sm">
                <li v-for="v in versions" :key="v.version" class="flex justify-between gap-3 py-2">
                    <span>Versione {{ v.version }} · {{ v.date }}</span>
                    <span class="text-muted">{{ v.superseded ? 'superata dopo una riapertura' : 'in uso' }}</span>
                </li>
            </ul>
        </section>
        <p v-else-if="statement.status === 'closed'" class="mt-6 text-sm text-muted print:hidden">Questo anno fiscale è stato chiuso senza rendiconto definitivo: i numeri sono ricalcolati dai dati di oggi. Riaprilo e richiudilo per emetterlo.</p>

        <section v-if="canClose" class="mt-6 card p-4 sm:p-5 print:hidden">
            <h2 class="mb-3 text-lg font-bold">Chiusura dell'anno fiscale</h2>
            <template v-if="statement.status === 'open'">
                <p class="mb-3 text-sm text-muted">Dopo l'approvazione dell'assemblea, emetti il rendiconto definitivo. Da quel momento non si registrano né si annullano movimenti con date di quell’anno; se serve, si può riaprire.</p>
                <p v-for="(b, i) in closeBlocks" :key="'b' + i" class="mb-3 rounded border border-danger/40 bg-danger/10 p-3 text-sm font-semibold text-danger" role="alert">{{ b }}</p>
                <p v-for="(n, i) in closeNotes" :key="i" class="mb-3 rounded border border-warn-ink/30 bg-warn-soft p-3 text-sm text-warn-ink" role="note">{{ n }}</p>
                <div v-for="(c, i) in closeConfirms" :key="'c' + i" class="mb-3 rounded border border-warn-ink/30 bg-warn-soft p-3 text-sm text-warn-ink" role="note">
                    <p class="font-semibold">Da confermare prima di chiudere:</p>
                    <ul class="ml-5 list-disc"><li v-for="(item, j) in c.items" :key="j">{{ item }}</li></ul>
                </div>
                <label v-if="closeConfirms.length" class="mb-3 flex items-start gap-2 text-sm"><input v-model="confirmGaps" type="checkbox" class="mt-1" />
                    <span>{{ closeConfirms.map((c) => c.label).join(' ') }}</span></label>
                <button type="button" class="btn btn-secondary" @click="close">Emetti il rendiconto definitivo {{ statement.year }}</button>
            </template>
            <form v-else class="flex flex-wrap items-end gap-3" @submit.prevent="submitReopen">
                <label class="min-w-64 flex-1 space-y-1 text-sm"><span class="font-semibold">Motivo della riapertura</span><input v-model="reopen.reason" required :class="field" /></label>
                <label class="w-48 space-y-1 text-sm"><span class="font-semibold">Scrivi {{ statement.year }} per confermare</span><input v-model="reopen.confirm_year" required inputmode="numeric" autocomplete="off" :class="field" /></label>
                <button type="submit" class="btn btn-secondary">Riapri l'anno fiscale</button>
            </form>
        </section>
    </AppLayout>
</template>
