<script setup>
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { reactive } from 'vue';
import AppLayout from '../../layouts/AppLayout.vue';
import PersonPicker from '../../components/PersonPicker.vue';

const props = defineProps({
    funds: Array, available: Object, accounts: Array, methods: Array, today: String,
    canEdit: Boolean, canSettle: Boolean, canSettings: Boolean, selfSettle: Boolean, coinName: { type: String, default: 'unità di moneta interna' },
    fundWatch: Boolean, expired: { type: Array, default: () => [] }, unbalanced: { type: Array, default: () => [] },
});
// «Porta a zero» un fondo sotto zero (regola dei fondi del plugin): data scelta, conferma prima di registrare.
const zeroForms = reactive({});
const zf = (u) => (zeroForms[u.id] ??= { date: props.today, errors: {} });
const toZero = (u) => window.confirm(`Portare a zero il fondo «${u.name}» con un accantonamento di ${u.amount.replace('-', '').replace('−', '')}?`)
    && router.post(`/gestionale/fondi/${u.id}/porta-a-zero`, { date: zf(u).date },
        { preserveScroll: true, onSuccess: () => { delete zeroForms[u.id]; }, onError: (err) => { zf(u).errors = err; } });
// «Riattiva» la moneta scaduta a fine anno sociale: quantità (di partenza tutta) e motivo obbligatorio.
const reviveForms = reactive({});
const rf = (e) => (reviveForms[e.id] ??= { coins: e.coins, reason: '', errors: {} });
const revive = (e) => router.post(`/gestionale/fondi/scaduti/${e.id}/riattiva`, { coins: rf(e).coins, reason: rf(e).reason },
    { preserveScroll: true, onSuccess: () => { delete reviveForms[e.id]; }, onError: (err) => { rf(e).errors = err; } });
const field = 'field';
const forms = reactive({});
const f = (fund) => (forms[fund.id] ??= { deposit: '', release: '', account_id: props.accounts[0]?.id ?? '', method: '', date: props.today, confirm: false, coins: '', coinsEuro: '', credit: '', errors: {} });
const post = (fund, path, data, done) => router.post(`/gestionale/fondi/${fund.id}/${path}`, data, { preserveScroll: true, onSuccess: done, onError: (e) => { f(fund).errors = e; } });
const deposit = (fund) => post(fund, 'accantona', { amount: f(fund).deposit, date: props.today }, () => { f(fund).deposit = ''; });
const release = (fund) => post(fund, 'libera', { amount: f(fund).release, date: props.today }, () => { f(fund).release = ''; });
const settle = (fund) => window.confirm('Registrare il rimborso e chiudere il fondo?')
    && post(fund, 'liquida', { account_id: f(fund).account_id, method: f(fund).method || null, date: f(fund).date, confirm: f(fund).confirm });
const convert = (fund) => post(fund, 'converti', { coins: f(fund).coins, amount: f(fund).coinsEuro }, () => { f(fund).coins = ''; f(fund).coinsEuro = ''; });
const credit = (fund) => post(fund, 'accredita', { coins: f(fund).credit }, () => { f(fund).credit = ''; });
const create = useForm({ name: '', initial: '', person_id: '' });
const submit = () => create.transform((d) => ({ ...d, person_id: d.person_id || null })).post('/gestionale/fondi', { preserveScroll: true, onSuccess: () => create.reset() });
const toggleSelf = (on) => router.post('/gestionale/fondi/impostazioni', { on }, { preserveScroll: true });
</script>

<template>
    <Head title="Fondi per i rimborsi" />
    <AppLayout>
        <p class="mb-2 text-sm"><Link href="/gestionale/conti" class="text-accent hover:underline">← Conti</Link></p>
        <h1 class="mb-1 text-2xl font-bold">Fondi per i rimborsi</h1>
        <p class="mb-6 text-sm text-muted">Un corso o un evento può destinare una parte di ogni pagamento al rimborso del volontario. Il pagamento resta nel conto in cui è entrato; la parte accantonata sta qui e non fa parte della disponibilità reale finché il fondo non è chiuso o liberato.</p>
        <p v-if="fundWatch" class="mb-6 text-sm"><Link href="/gestionale/fondi/spese" class="font-semibold text-accent hover:underline">Spese e fondi →</Link>
            <span class="text-muted"> spese documentate attribuite ai fondi, rimborsi per persona e verifiche di fine anno.</span></p>

        <section class="card mb-6 p-4 sm:p-5" aria-labelledby="real-title">
            <h2 id="real-title" class="text-lg font-bold">Disponibilità reale dell'associazione</h2>
            <p class="text-2xl font-bold tabular-nums">{{ available.real }}</p>
            <p class="text-sm text-muted">Saldi dei conti {{ available.balances }} meno fondi accantonati {{ available.funds }}.</p>
        </section>

        <p v-if="!funds.length" class="mb-6 text-sm text-muted">Nessun fondo aperto. Si creano da soli quando incassi un corso o un evento con una parte per il rimborso (si imposta nella scheda dell'attività), oppure a mano con «Nuovo fondo» qui sotto.</p>

        <section v-for="fund in funds" :key="fund.id" class="card mb-6 space-y-3 p-4 sm:p-5" :aria-label="fund.name">
            <div class="flex flex-wrap items-baseline justify-between gap-3">
                <h2 class="text-lg font-bold">{{ fund.name }}</h2>
                <p class="text-2xl font-bold tabular-nums">{{ fund.amount }}<span v-if="fund.coins" class="ml-2 text-base font-normal">· {{ fund.coins }} {{ coinName }}</span></p>
            </div>
            <details>
                <summary class="cursor-pointer text-sm font-semibold">Movimenti</summary>
                <table class="mt-2 w-full text-sm">
                    <thead class="text-left text-muted"><tr><th class="py-1">Data</th><th class="py-1">Movimento</th><th class="py-1 text-right">Importo</th></tr></thead>
                    <tbody>
                        <tr v-for="(e, i) in fund.entries" :key="i" :class="e.voided ? 'text-muted' : ''">
                            <td class="py-1">{{ e.date }}</td><td class="py-1">{{ e.kind }} · {{ e.note }}</td><td class="py-1 text-right tabular-nums">{{ e.amount }}</td>
                        </tr>
                    </tbody>
                </table>
            </details>
            <div v-if="canEdit" class="grid gap-3 text-sm sm:grid-cols-2">
                <form class="space-y-1" @submit.prevent="deposit(fund)">
                    <span class="block font-semibold">Accantona una somma</span>
                    <span class="block text-xs text-muted">Aggiunge soldi al fondo: si sottraggono dalla disponibilità reale.</span>
                    <div class="flex gap-2"><input v-model="f(fund).deposit" inputmode="decimal" :class="field" class="w-28" aria-label="Importo da accantonare" /><button type="submit" class="btn btn-secondary btn-sm">Accantona</button></div>
                </form>
                <form class="space-y-1" @submit.prevent="release(fund)">
                    <span class="block font-semibold">Libera una parte del fondo</span>
                    <span class="block text-xs text-muted">Restituisce una parte all'associazione: torna nella disponibilità reale. Non muove contanti né conti.</span>
                    <div class="flex gap-2"><input v-model="f(fund).release" inputmode="decimal" :class="field" class="w-28" aria-label="Importo da liberare" /><button type="submit" class="btn btn-secondary btn-sm">Libera</button></div>
                </form>
            </div>
            <div v-if="canEdit && fund.coins" class="space-y-3 border-t border-line pt-3 text-sm">
                <p class="text-muted">Quota dei mesi di corso pagati in {{ coinName }}: non è denaro e non entra nei saldi dei conti né nel rendiconto. Convertila in euro per liquidarla, oppure accreditala al volontario socio.</p>
                <form class="space-y-1" @submit.prevent="convert(fund)">
                    <span class="block font-semibold">Converti {{ coinName }} in euro</span>
                    <span class="block text-xs text-muted">Scrivi quanto vale in euro la quota da convertire: entra nel fondo e si liquida come sempre. Restano scritti i due movimenti.</span>
                    <div class="flex flex-wrap items-center gap-2"><input v-model="f(fund).coins" type="number" min="1" :max="fund.coins" :class="field" class="w-24" :aria-label="coinName" /> {{ coinName }} =
                        <input v-model="f(fund).coinsEuro" inputmode="decimal" :class="field" class="w-28" aria-label="Importo in euro" /> € <button type="submit" class="btn btn-secondary btn-sm">Converti</button></div>
                </form>
                <form v-if="fund.has_person" class="space-y-1" @submit.prevent="credit(fund)">
                    <span class="block font-semibold">Accredita {{ coinName }} al volontario</span>
                    <span class="block text-xs text-muted">Vanno sul saldo {{ coinName }} del volontario, se è socio. Il fondo scende della stessa quantità.</span>
                    <div class="flex items-center gap-2"><input v-model="f(fund).credit" type="number" min="1" :max="fund.coins" :class="field" class="w-24" :aria-label="coinName" /><button type="submit" class="btn btn-secondary btn-sm">Accredita</button></div>
                </form>
            </div>
            <form v-if="canSettle" class="space-y-2 border-t border-line pt-3 text-sm" @submit.prevent="settle(fund)">
                <span class="block font-semibold">Chiudi il fondo e paga il rimborso</span>
                <span class="block text-xs text-muted">Registra in prima nota l'uscita di {{ fund.amount }} ({{ fund.has_person ? 'rimborso al volontario' : 'spesa generale' }}) e chiude il fondo.</span>
                <div class="flex flex-wrap items-center gap-2">
                    <span>Pagato da</span>
                    <select v-model="f(fund).account_id" :class="field" class="w-auto" aria-label="Conto"><option v-for="a in accounts" :key="a.id" :value="a.id">{{ a.name }}</option></select>
                    <select v-model="f(fund).method" :class="field" class="w-auto" aria-label="Modalità"><option value="">modalità del conto</option><option v-for="m in methods" :key="m.value" :value="m.value">{{ m.label }}</option></select>
                    <input v-model="f(fund).date" type="date" :class="field" class="w-auto" aria-label="Data" />
                </div>
                <label v-if="fund.cents > 0" class="flex items-start gap-2"><input v-model="f(fund).confirm" type="checkbox" class="mt-1" />
                    <span>Confermo il rimborso senza documenti di spesa allegati: resta scritto nel registro delle azioni.</span></label>
                <button type="submit" class="btn btn-secondary btn-sm" :disabled="fund.cents > 0 && !f(fund).confirm">Chiudi il fondo e paga il rimborso</button>
            </form>
            <p v-if="f(fund).errors.ledger" class="font-semibold text-danger" role="alert">{{ f(fund).errors.ledger }}</p>
        </section>

        <section v-if="unbalanced.length" class="card mb-6 p-4 sm:p-5" aria-labelledby="unbalanced-title">
            <h2 id="unbalanced-title" class="mb-1 text-lg font-bold">Fondi da sistemare</h2>
            <p class="mb-3 text-sm text-muted">Un fondo sotto zero ha pagato o liberato più di quanto aveva accantonato: «Porta a zero» registra un accantonamento pari alla differenza, alla data che scegli, e il fondo torna in pari. Un fondo chiuso con un saldo è un rimborso annullato quando l'attività aveva già un fondo nuovo: libera il saldo o spostalo a mano nel fondo aperto.</p>
            <ul class="divide-y divide-line text-sm">
                <li v-for="u in unbalanced" :key="u.id" class="space-y-2 py-2">
                    <p>{{ u.name }}: <span class="tabular-nums" :class="u.below_zero ? 'text-danger' : ''">{{ u.amount }}</span>
                        <span v-if="u.closed" class="text-muted"> (chiuso)</span></p>
                    <form v-if="canEdit && u.below_zero" class="flex flex-wrap items-end gap-2" @submit.prevent="toZero(u)">
                        <label class="space-y-1"><span class="block">Data</span><input v-model="zf(u).date" type="date" required :class="field" /></label>
                        <button type="submit" class="btn btn-secondary btn-sm">Porta a zero</button>
                    </form>
                    <p v-if="zf(u).errors.ledger || zf(u).errors.date" class="font-semibold text-danger" role="alert">{{ zf(u).errors.ledger || zf(u).errors.date }}</p>
                </li>
            </ul>
        </section>

        <section v-if="expired.length" class="card mb-6 p-4 sm:p-5" aria-labelledby="expired-title">
            <h2 id="expired-title" class="mb-1 text-lg font-bold">{{ coinName }} scaduti a fine anno sociale</h2>
            <p class="mb-3 text-sm text-muted">La parte in {{ coinName }} dei fondi scade a fine anno sociale, se l'associazione lo ha scelto; gli euro non si toccano. Riattivare la rimette nel fondo come nuova, senza un incasso e senza movimenti in prima nota, una volta sola, per tutto o per una parte. Se il fondo è stato liquidato, va nel fondo aperto dello stesso referente e attività, o in uno nuovo con lo stesso nome.</p>
            <ul class="divide-y divide-line text-sm">
                <li v-for="e in expired" :key="e.id" class="space-y-2 py-2">
                    <p>{{ e.fund }} — {{ e.note }}: <span class="tabular-nums text-danger">−{{ e.coins }} {{ coinName }}</span></p>
                    <form v-if="canEdit" class="flex flex-wrap items-end gap-2" @submit.prevent="revive(e)">
                        <label class="space-y-1"><span class="block">Quanti riattivare</span><input v-model="rf(e).coins" type="number" min="1" :max="e.coins" :class="field" class="w-24" /></label>
                        <label class="min-w-0 flex-1 space-y-1"><span class="block">Motivo (obbligatorio)</span><input v-model="rf(e).reason" required maxlength="120" :class="field" /></label>
                        <button type="submit" class="btn btn-secondary btn-sm">Riattiva</button>
                    </form>
                    <p v-if="rf(e).errors.ledger || rf(e).errors.reason" class="font-semibold text-danger" role="alert">{{ rf(e).errors.ledger || rf(e).errors.reason }}</p>
                </li>
            </ul>
        </section>

        <section v-if="canEdit" class="card mb-6 p-4 sm:p-5" aria-labelledby="new-title">
            <h2 id="new-title" class="text-lg font-bold">Nuovo fondo</h2>
            <p class="mb-3 text-sm text-muted">Per mettere da parte una somma che hai in cassa ma non è tua (una gita, un rimborso, una raccolta…). Si sottrae dalla disponibilità reale finché non lo chiudi.</p>
            <form class="grid gap-3 text-sm sm:grid-cols-3" @submit.prevent="submit">
                <label class="space-y-1"><span class="block font-semibold">Nome</span><input v-model="create.name" :class="field" maxlength="200" placeholder="es. Rimborso Mario — Gita" /></label>
                <label class="space-y-1"><span class="block font-semibold">Somma già accantonata</span><input v-model="create.initial" :class="field" inputmode="decimal" placeholder="0,00" /></label>
                <div class="space-y-1"><label for="fund-person" class="block font-semibold">Da rimborsare a</label><PersonPicker id="fund-person" v-model="create.person_id" />
                    <span class="block text-xs text-muted">Facoltativo: il volontario o socio che riceverà il rimborso.</span></div>
                <p v-if="create.errors.ledger || create.errors.name || create.errors.initial" class="font-semibold text-danger sm:col-span-3" role="alert">{{ create.errors.ledger || create.errors.name || create.errors.initial }}</p>
                <div class="sm:col-span-3"><button type="submit" class="btn btn-primary" :disabled="create.processing">Crea il fondo</button></div>
            </form>
        </section>

        <section v-if="canSettings" class="card p-4 text-sm sm:p-5">
            <label class="flex items-start gap-2"><input type="checkbox" class="mt-1" :checked="selfSettle" @change="toggleSelf($event.target.checked)" />
                <span>Permetti di pagare un rimborso a chi è intestatario del fondo (di partenza no: deve farlo un'altra persona della segreteria o del direttivo).</span></label>
        </section>
    </AppLayout>
</template>
