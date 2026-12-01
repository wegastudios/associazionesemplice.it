<script setup>
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';
import { computed, reactive } from 'vue';
import AppLayout from '../../layouts/AppLayout.vue';
import PersonPicker from '../../components/PersonPicker.vue';

const props = defineProps({ coin: Object, saved_name: Object, outstanding: String, packs_text: String, movements: Array, canAdmin: Boolean, canEdit: Boolean, canSell: Boolean,
    packs: { type: Array, default: () => [] }, accounts: { type: Array, default: () => [] }, methods: { type: Array, default: () => [] },
    rules: { type: Object, default: () => ({ months: true, refund_in_coins: true, for_minors: true, year_end: 'keep' }) }, rules_draft: { type: String, default: '' },
    expiry: { type: Object, default: null }, revivable: { type: Array, default: () => [] },
    euro_to_return: { type: Array, default: () => [] }, failed_refunds: { type: Array, default: () => [] },
    packs_vat: { type: Object, default: () => ({ rate: null, has_vat: false, rates: [] }) } });
const handled = (r) => router.post(`/gestionale/crediti/restituzioni/${r.id}/sistemata`, {}, { preserveScroll: true });
const back = useForm({ account_id: props.accounts[0]?.id ?? '', date: new Date().toISOString().slice(0, 10), method: '' });
const returnEuro = (r) => confirm('Registrare la restituzione in prima nota?') && back.post(`/gestionale/crediti/restituzioni/${r.id}`, { preserveScroll: true });
const page = usePage();
const error = computed(() => page.props.errors?.credits ?? null);

const name = useForm({ singular: props.saved_name.singular, plural: props.saved_name.plural });
const rulesForm = useForm({ ...props.rules });
const saveRules = () => rulesForm.put('/gestionale/crediti/regole', { preserveScroll: true });
const vat = useForm({ with_vat: props.packs_vat.rate !== null, rate: props.packs_vat.rate ?? props.packs_vat.rates[0]?.value ?? null });
const saveVat = () => vat.put('/gestionale/crediti/iva-pacchetti', { preserveScroll: true });
const packsForm = useForm({ packs: props.packs_text });
const sale = useForm({ person_id: '', credits: '', account_id: props.accounts[0]?.id ?? '', method: '' });
const sell = () => sale.post('/gestionale/crediti/vendita', { preserveScroll: true, onSuccess: () => sale.reset('person_id', 'credits') });
const adjust = useForm({ person_id: '', delta: '', note: '' });
const saveName = () => name.put('/gestionale/crediti/nome', { preserveScroll: true });
const savePacks = () => packsForm.put('/gestionale/crediti/pacchetti', { preserveScroll: true });
const applyAdjust = () => adjust.post('/gestionale/crediti/rettifica', { preserveScroll: true, onSuccess: () => adjust.reset() });
// «Riattiva» per ogni scadenza: quantità (di partenza tutta) e motivo obbligatorio.
const reviveForms = reactive({});
const rf = (e) => (reviveForms[e.id] ??= { credits: e.left, reason: '' });
const revive = (e) => router.post(`/gestionale/crediti/scaduti/${e.id}/riattiva`, rf(e), { preserveScroll: true, onSuccess: () => { delete reviveForms[e.id]; } });
const field = 'field';
const label = 'space-y-1 text-sm';
</script>

<template>
    <Head :title="coin.plural" />
    <AppLayout>
        <div class="mb-1 flex flex-wrap items-center justify-between gap-3"><h1 class="text-2xl font-bold">{{ coin.plural }}</h1>
            <Link v-if="canSell" href="/gestionale/crediti/incasso" class="btn btn-primary">Incasso in {{ coin.plural }}</Link></div>
        <p class="mb-4 text-sm text-muted">Il socio compra pacchetti di {{ coin.plural }} e li spende nelle risorse e nelle attività che li accettano, anche dal vivo con un QR. In circolazione: <span class="font-semibold">{{ outstanding }}</span>. Quando vendi un pacchetto l'incasso entra in prima nota; quando il socio li spende la prima nota non cambia.</p>
        <p v-if="error" class="mb-4 rounded-lg border border-danger/40 bg-danger/10 px-3 py-2 text-sm font-semibold text-danger" role="alert">{{ error }}</p>

        <section v-if="failed_refunds.length" class="card mb-6 border-danger/40 p-4 sm:p-5" aria-labelledby="failed-title">
            <h2 id="failed-title" class="mb-1 text-lg font-bold">Restituzioni non riuscite</h2>
            <p class="mb-3 text-sm text-muted">Iscrizioni chiuse in cui {{ coin.plural }} non sono tornati sul saldo (per esempio la persona non è più socia): il mese resta pagato. Sistemale con una rettifica a mano, poi segnale come sistemate.</p>
            <ul class="divide-y divide-line text-sm">
                <li v-for="r in failed_refunds" :key="r.id" class="flex flex-wrap items-center gap-3 py-2"><span class="min-w-0 flex-1">{{ r.label }}</span>
                    <button type="button" class="btn btn-secondary" @click="handled(r)">Sistemata</button></li>
            </ul>
        </section>

        <section v-if="euro_to_return.length" class="card mb-6 p-4 sm:p-5" aria-labelledby="eur-title">
            <h2 id="eur-title" class="mb-1 text-lg font-bold">Da restituire in euro</h2>
            <p class="mb-3 text-sm text-muted">Mesi di corso pagati in {{ coin.plural }} e poi cancellati, con la restituzione in moneta spenta: la restituzione entra in prima nota sul conto e alla data scelti.</p>
            <div class="mb-3 grid gap-3 text-sm sm:grid-cols-3">
                <label class="space-y-1"><span class="block font-semibold">Conto</span><select v-model="back.account_id" :class="field"><option v-for="a in accounts" :key="a.id" :value="a.id">{{ a.name }}</option></select></label>
                <label class="space-y-1"><span class="block font-semibold">Data</span><input v-model="back.date" type="date" :class="field" /></label>
                <label class="space-y-1"><span class="block font-semibold">Modalità</span><select v-model="back.method" :class="field"><option value="">Quella del conto</option><option v-for="m in methods" :key="m.value" :value="m.value">{{ m.label }}</option></select></label>
            </div>
            <ul class="divide-y divide-line text-sm">
                <li v-for="r in euro_to_return" :key="r.id" class="flex flex-wrap items-center gap-3 py-2"><span class="min-w-0 flex-1">{{ r.label }}</span>
                    <button type="button" class="btn btn-secondary" :disabled="back.processing" @click="returnEuro(r)">Restituisci</button></li>
            </ul>
        </section>

        <section v-if="expiry || revivable.length" id="scaduti" class="card mb-6 p-4 sm:p-5" aria-labelledby="expiry-title">
            <h2 id="expiry-title" class="mb-1 text-lg font-bold">{{ coin.plural }} a fine anno sociale</h2>
            <p v-if="expiry" class="mb-3 text-sm">Scadenza del {{ expiry.end }}: {{ expiry.people }} soci con un saldo, per un totale di {{ expiry.coins }}. L'email di avviso parte il {{ expiry.notice }}.</p>
            <template v-if="revivable.length">
                <h3 class="mb-1 font-semibold">Scaduti</h3>
                <ul class="divide-y divide-line text-sm">
                    <li v-for="e in revivable" :key="e.id" class="space-y-2 py-2">
                        <p>{{ e.name }} — {{ e.label }} ({{ e.day_label }}): <span class="tabular-nums text-danger">−{{ e.left }}</span></p>
                        <form v-if="canEdit" class="flex flex-wrap items-end gap-2" @submit.prevent="revive(e)">
                            <label class="space-y-1"><span class="block">Quanti riattivare</span><input v-model="rf(e).credits" type="number" min="1" :max="e.left" class="field w-24" /></label>
                            <label class="min-w-0 flex-1 space-y-1"><span class="block">Motivo (obbligatorio)</span><input v-model="rf(e).reason" required maxlength="120" class="field" /></label>
                            <button type="submit" class="btn btn-secondary">Riattiva</button>
                        </form>
                    </li>
                </ul>
                <p class="mt-2 text-sm text-muted">Riattivare rimette la moneta nel saldo come nuova, senza un incasso e senza movimenti in prima nota. Si può fare una volta sola per ogni scadenza, per tutto o per una parte. La moneta scaduta dei fondi degli istruttori si riattiva dalla pagina dei fondi.</p>
            </template>
        </section>

        <section v-if="canAdmin" class="card mb-6 p-4 sm:p-5" aria-labelledby="rules-title">
            <h2 id="rules-title" class="mb-2 text-lg font-bold">Regole dei corsi in {{ coin.plural }}</h2>
            <form class="space-y-2 text-sm" @submit.prevent="saveRules">
                <label class="flex items-center gap-2"><input v-model="rulesForm.months" type="checkbox" /> Il mese di un corso si può pagare in {{ coin.plural }}</label>
                <label class="flex items-center gap-2"><input v-model="rulesForm.refund_in_coins" type="checkbox" /> Lezioni annullate e iscrizioni cancellate restituiscono {{ coin.plural }}</label>
                <label class="flex items-center gap-2"><input v-model="rulesForm.for_minors" type="checkbox" /> Il genitore può pagare in {{ coin.plural }} per il figlio minorenne</label>
                <p class="text-muted">Spegnere una scelta vale da quel momento: quanto è già stato pagato in {{ coin.plural }} resta com'è. Con la restituzione spenta, per un'iscrizione cancellata la segreteria restituisce gli euro.</p>
                <fieldset class="space-y-1 pt-2">
                    <legend class="font-semibold">A fine anno sociale</legend>
                    <label class="flex items-center gap-2"><input v-model="rulesForm.year_end" type="radio" value="keep" name="year_end" /> La moneta resta valida (di partenza)</label>
                    <label class="flex items-center gap-2"><input v-model="rulesForm.year_end" type="radio" value="expire" name="year_end" /> La moneta non usata scade</label>
                </fieldset>
                <p class="text-muted">Vale per i saldi dei soci e per la parte in {{ coin.plural }} dei fondi degli istruttori. Se scade, il saldo rimasto si azzera il primo giorno del nuovo anno sociale, a partire dalla prossima fine d'anno: i saldi degli anni passati non scadono. Nei movimenti resta la voce «Scaduti» e la segreteria può riattivarli. Un mese prima i soci con un saldo ricevono un'email, una sola. La parte fiscale e contrattuale è dell'associazione: il gestionale registra la scelta, non dà consigli fiscali.</p>
                <button type="submit" class="btn btn-secondary" :disabled="rulesForm.processing">Salva le regole</button>
            </form>
            <form class="mt-4 space-y-2 border-t border-line pt-4 text-sm" aria-labelledby="packs-vat-title" @submit.prevent="saveVat">
                <h3 id="packs-vat-title" class="font-semibold">IVA dei pacchetti</h3>
                <label class="flex items-center gap-2"><input v-model="vat.with_vat" type="radio" :value="false" name="packs_vat" /> Pacchetti senza IVA (di partenza)</label>
                <label class="flex flex-wrap items-center gap-2"><input v-model="vat.with_vat" type="radio" :value="true" name="packs_vat" :disabled="!packs_vat.has_vat" /> Pacchetti con IVA
                    <select v-if="packs_vat.has_vat" v-model="vat.rate" :disabled="!vat.with_vat" aria-label="Aliquota IVA dei pacchetti" class="field w-auto">
                        <option v-for="r in packs_vat.rates" :key="r.value" :value="r.value">{{ r.label }}</option></select></label>
                <p v-if="!packs_vat.has_vat" class="text-muted">Senza partita IVA l'IVA non si applica.</p>
                <p class="text-muted">Il prezzo dei pacchetti è quello che il socio paga: con IVA l'IVA è compresa e compare sulla ricevuta. La scelta vale dagli acquisti successivi, quelli già registrati non cambiano.</p>
                <p class="text-muted">La parte fiscale e contrattuale è dell'associazione: il gestionale registra la scelta, non dà consigli fiscali.</p>
                <button type="submit" class="btn btn-secondary" :disabled="vat.processing">Salva l'IVA dei pacchetti</button>
            </form>
            <details class="mt-4"><summary class="cursor-pointer font-semibold">Regolamento {{ coin.plural }} (bozza)</summary>
                <p class="my-2 text-sm text-muted">Un testo di partenza con il nome della moneta e le scelte di adesso: copialo, adattalo e fallo approvare prima di pubblicarlo. Il programma non lo pubblica da solo.</p>
                <textarea :value="rules_draft" readonly rows="14" aria-label="Bozza del regolamento" class="field font-mono text-xs"></textarea>
            </details>
        </section>

        <section v-if="canAdmin" class="card mb-6 p-4 sm:p-5" aria-labelledby="name-title">
            <h2 id="name-title" class="mb-1 text-lg font-bold">Nome della moneta</h2>
            <p class="mb-3 text-sm text-muted">Come i soci vedono la moneta in area soci, email, ricevute ed esportazioni (per esempio «Stella» e «Stelle»). Vuoto = AssoCredito / AssoCrediti. I saldi non cambiano.</p>
            <form class="grid gap-3 sm:grid-cols-[1fr_1fr_auto]" @submit.prevent="saveName">
                <label :class="label"><span class="block font-semibold">Singolare</span><input v-model="name.singular" placeholder="AssoCredito" maxlength="24" :class="field" /></label>
                <label :class="label"><span class="block font-semibold">Plurale</span><input v-model="name.plural" placeholder="AssoCrediti" maxlength="24" :class="field" /></label>
                <button type="submit" class="self-end btn btn-secondary" :disabled="name.processing">Salva</button>
            </form>
        </section>

        <section class="card mb-6 p-4 sm:p-5" aria-labelledby="packs-title">
            <h2 id="packs-title" class="mb-1 text-lg font-bold">Pacchetti in vendita</h2>
            <p v-if="!canAdmin" class="text-sm text-muted">Il listino dei pacchetti lo modifica un amministratore.</p>
            <pre v-if="!canAdmin && packs_text" class="mt-2 text-sm">{{ packs_text }}</pre>
            <form v-if="canAdmin" class="space-y-3" @submit.prevent="savePacks">
                <textarea v-model="packsForm.packs" rows="5" :placeholder="'10 = 10,00\n50 = 45,00'" aria-label="Pacchetti in vendita" :class="field"></textarea>
                <p class="text-sm text-muted">Una riga per pacchetto: quantità = prezzo in euro (al massimo 12). Il socio li compra online dalla sua area; in segreteria si vendono qui sotto.</p>
                <button type="submit" class="btn btn-secondary" :disabled="packsForm.processing">Salva i pacchetti</button>
            </form>
        </section>

        <section v-if="canSell && packs.length && accounts.length" class="card mb-6 p-4 sm:p-5" aria-labelledby="sell-title">
            <h2 id="sell-title" class="mb-1 text-lg font-bold">Vendi un pacchetto in segreteria</h2>
            <p class="mb-3 text-sm text-muted">L'incasso entra in prima nota come «Altra entrata» e il socio li riceve subito.</p>
            <form class="grid gap-3 text-sm sm:grid-cols-2" @submit.prevent="sell">
                <div class="space-y-1"><label for="sell-person" class="font-semibold">Socio</label><PersonPicker id="sell-person" v-model="sale.person_id" /></div>
                <label class="space-y-1"><span class="block font-semibold">Pacchetto</span>
                    <select v-model="sale.credits" :class="field"><option value="">— scegli —</option><option v-for="p in packs" :key="p.credits" :value="p.credits">{{ p.label }}</option></select></label>
                <label class="space-y-1"><span class="block font-semibold">Conto</span>
                    <select v-model="sale.account_id" :class="field"><option v-for="a in accounts" :key="a.id" :value="a.id">{{ a.name }}</option></select></label>
                <label class="space-y-1"><span class="block font-semibold">Modalità</span>
                    <select v-model="sale.method" :class="field"><option value="">Quella del conto</option><option v-for="m in methods" :key="m.value" :value="m.value">{{ m.label }}</option></select></label>
                <div class="sm:col-span-2"><button type="submit" class="btn btn-primary" :disabled="!sale.person_id || !sale.credits || sale.processing">Vendi</button></div>
            </form>
        </section>

        <section v-if="canEdit" class="card mb-6 p-4 sm:p-5" aria-labelledby="adjust-title">
            <h2 id="adjust-title" class="mb-1 text-lg font-bold">Rettifica a mano</h2>
            <p class="mb-3 text-sm text-muted">Per regali, errori o rimborsi: si aggiunge o si toglie una quantità con il motivo, che resta nei movimenti. Il saldo non scende sotto zero.</p>
            <form class="grid gap-3 text-sm sm:grid-cols-[2fr_1fr_2fr_auto]" @submit.prevent="applyAdjust">
                <div class="space-y-1"><label for="adjust-person" class="font-semibold">Socio</label><PersonPicker id="adjust-person" v-model="adjust.person_id" /></div>
                <label class="space-y-1"><span class="block font-semibold">± quantità</span><input v-model="adjust.delta" inputmode="numeric" placeholder="-5 / 10" :class="field" /></label>
                <label class="space-y-1"><span class="block font-semibold">Motivo (obbligatorio)</span><input v-model="adjust.note" maxlength="190" :class="field" /></label>
                <button type="submit" class="self-end btn btn-secondary" :disabled="!adjust.person_id || adjust.processing">Applica</button>
            </form>
        </section>

        <section class="card p-4 sm:p-5" aria-labelledby="moves-title">
            <h2 id="moves-title" class="mb-3 text-lg font-bold">Ultimi movimenti</h2>
            <p v-if="!movements.length" class="text-sm text-muted">Nessun movimento.</p>
            <div v-else class="overflow-x-auto">
                <table class="w-full text-left text-sm">
                    <thead><tr class="text-muted"><th class="py-1 pr-3">Data</th><th class="py-1 pr-3">Socio</th><th class="py-1 pr-3">Tipo</th><th class="py-1 pr-3 text-right">{{ coin.plural }}</th><th class="py-1">Note</th></tr></thead>
                    <tbody class="divide-y divide-line">
                        <tr v-for="(m, i) in movements" :key="i">
                            <td class="py-1 pr-3 tabular-nums">{{ m.day }}</td><td class="py-1 pr-3">{{ m.name }}</td><td class="py-1 pr-3">{{ m.kind_label }}</td>
                            <td class="py-1 pr-3 text-right tabular-nums" :class="m.delta < 0 ? 'text-danger' : ''">{{ m.delta_label }}</td><td class="py-1">{{ m.label }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </section>
    </AppLayout>
</template>
