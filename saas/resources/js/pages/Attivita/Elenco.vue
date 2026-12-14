<script setup>
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import AppLayout from '../../layouts/AppLayout.vue';

const props = defineProps({ year: String, years: Array, rows: Array, totals: Array, canEdit: Boolean,
    red: { type: Object, default: () => ({ patron: '', closures: '' }) }, canSettings: Boolean, cancelDefault: { type: String, default: '48h' }, cancelLabels: { type: Object, default: () => ({}) }, expired: { type: Array, default: () => [] } });
const expiredForm = useForm({ confirm: false });
const closeExpired = () => expiredForm.post('/gestionale/attivita/a-favore/scaduti/chiudi', { preserveScroll: true, onSuccess: () => expiredForm.reset() });
const redForm = useForm({ patron: props.red.patron, closures: props.red.closures });
const saveRed = () => redForm.put('/gestionale/attivita/giorni-senza-lezioni', { preserveScroll: true });
const cancelForm = useForm({ policy: props.cancelDefault });
const saveCancel = () => cancelForm.put('/gestionale/attivita/termine-annullamento', { preserveScroll: true });
const field = 'field';
</script>

<template>
    <Head title="Corsi ed eventi" />
    <AppLayout>
        <div class="mb-6 flex flex-wrap items-end justify-between gap-4">
            <div>
                <h1 class="text-2xl font-bold">Corsi ed eventi</h1>
                <p class="text-sm text-muted">Corsi ed eventi: ognuno raccoglie i suoi incassi e le sue spese.</p>
            </div>
            <div class="flex flex-wrap items-end gap-3 text-sm">
                <label class="space-y-1"><span class="block font-semibold">Anno delle attività</span>
                    <select :class="field" :value="year" @change="router.get('/gestionale/attivita', { anno: $event.target.value })"><option v-for="y in years" :key="y" :value="y">{{ y }}</option></select>
                </label>
                <Link href="/gestionale/calendario" class="btn btn-secondary">Calendario</Link>
                <Link href="/gestionale/attivita/ingresso" class="btn btn-secondary">Ingresso con il biglietto</Link>
                <Link v-if="canEdit" href="/gestionale/attivita/nuova" class="btn btn-primary">Nuovo corso o evento</Link>
            </div>
        </div>

        <div class="sm:hidden">
            <p v-if="!rows.length" class="card p-4 text-center text-sm text-muted">Ancora nessun corso o evento per questo anno delle attività. Crea il primo con «Nuovo corso o evento».</p>
            <ul v-else class="space-y-3">
                <li v-for="r in rows" :key="r.id" class="card space-y-2 p-4" :class="r.archived ? 'text-muted' : ''">
                    <Link :href="`/gestionale/attivita/${r.id}`" class="font-semibold text-accent hover:underline">{{ r.name }}</Link>
                    <p class="text-xs text-muted">{{ r.kind }}<template v-if="r.archived"> · archiviata</template> · {{ r.participants === 1 ? '1 partecipante' : `${r.participants} partecipanti` }}</p>
                    <p class="flex justify-between text-sm"><span>Entrate</span><span class="tabular-nums">{{ r.income_label }}</span></p>
                    <p class="flex justify-between text-sm"><span>Uscite</span><span class="tabular-nums">{{ r.expense_label }}</span></p>
                    <p class="flex justify-between text-sm font-semibold" :class="r.negative ? 'text-danger' : ''"><span>Risultato</span><span class="tabular-nums">{{ r.balance_label }}</span></p>
                </li>
            </ul>
        </div>

        <div class="hidden card overflow-x-auto sm:block">
            <table class="w-full text-sm">
                <thead class="text-left text-muted">
                    <tr>
                        <th class="px-4 py-3 font-semibold">Corso o evento</th>
                        <th class="px-4 py-3 font-semibold">Partecipanti</th>
                        <th class="px-4 py-3 text-right font-semibold">Entrate</th>
                        <th class="px-4 py-3 text-right font-semibold">Uscite</th>
                        <th class="px-4 py-3 text-right font-semibold">Risultato</th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-if="!rows.length"><td colspan="5" class="px-4 py-6 text-center text-muted">Ancora nessun corso o evento per questo anno delle attività. Crea il primo con «Nuovo corso o evento».</td></tr>
                    <tr v-for="r in rows" :key="r.id" class="border-t border-line" :class="r.archived ? 'text-muted' : ''">
                        <td class="px-4 py-3">
                            <Link :href="`/gestionale/attivita/${r.id}`" class="font-semibold text-accent hover:underline">{{ r.name }}</Link>
                            <span class="ml-2 text-xs text-muted">{{ r.kind }}<template v-if="r.archived"> · archiviata</template></span>
                        </td>
                        <td class="px-4 py-3 tabular-nums">{{ r.participants }}</td>
                        <td class="whitespace-nowrap px-4 py-3 text-right tabular-nums">{{ r.income_label }}</td>
                        <td class="whitespace-nowrap px-4 py-3 text-right tabular-nums">{{ r.expense_label }}</td>
                        <td class="whitespace-nowrap px-4 py-3 text-right font-semibold tabular-nums" :class="r.negative ? 'text-danger' : ''">{{ r.balance_label }}</td>
                    </tr>
                </tbody>
                <tfoot v-if="rows.length" class="border-t-2 border-line font-semibold">
                    <tr v-for="t in totals" :key="t.label">
                        <td class="px-4 py-3" colspan="2">{{ totals.length > 1 ? 'Totale ' + t.label : 'Totale' }}</td>
                        <td class="px-4 py-3 text-right tabular-nums">{{ t.income }}</td>
                        <td class="px-4 py-3 text-right tabular-nums">{{ t.expense }}</td>
                        <td class="px-4 py-3 text-right tabular-nums">{{ t.balance }}</td>
                    </tr>
                </tfoot>
            </table>
        </div>
        <section v-if="expired.length" class="mt-6 card p-4 sm:p-5" aria-labelledby="expired-title">
            <h2 id="expired-title" class="text-lg font-bold">Importi a favore scaduti da chiudere</h2>
            <p class="mt-1 text-sm text-muted">Lezioni annullate di corsi già pagati: nessuno ha chiesto lo scalo, il recupero o la restituzione entro la scadenza.</p>
            <ul class="mt-3 space-y-1 text-sm"><li v-for="(e, i) in expired" :key="i">{{ e }}</li></ul>
            <form class="mt-3 space-y-3 text-sm" @submit.prevent="closeExpired">
                <label class="flex items-start gap-2"><input v-model="expiredForm.confirm" type="checkbox" class="mt-1" />
                    <span>Confermo: questi importi restano all'associazione come contributo per le attività dell'associazione. Non si potranno più scalare né restituire.</span></label>
                <p v-if="expiredForm.errors.confirm" class="font-semibold text-danger" role="alert">{{ expiredForm.errors.confirm }}</p>
                <p v-if="expiredForm.errors.ledger" class="font-semibold text-danger" role="alert">{{ expiredForm.errors.ledger }}</p>
                <button type="submit" class="btn btn-secondary" :disabled="expiredForm.processing || !expiredForm.confirm">Chiudi gli importi scaduti</button>
            </form>
        </section>
        <section v-if="canSettings" class="mt-6 card p-4 sm:p-5" aria-labelledby="red-title">
            <details><summary id="red-title" class="cursor-pointer text-lg font-bold">Giorni senza lezioni</summary>
                <form class="mt-3 space-y-3 text-sm" @submit.prevent="saveRed">
                    <label class="block space-y-1"><span class="block font-semibold">Festa del patrono</span><input v-model="redForm.patron" placeholder="29/06" maxlength="10" class="field w-32" /></label>
                    <label class="block space-y-1"><span class="block font-semibold">Chiusure dell'associazione</span>
                        <textarea v-model="redForm.closures" rows="4" :placeholder="'24/12/2026 - 06/01/2027 Vacanze di Natale'" class="field"></textarea></label>
                    <p class="text-muted">Una chiusura per riga. Con le festività nazionali valgono solo per i corsi che scelgono «Nessuna lezione nei giorni festivi e di chiusura». Un cambiamento vale da oggi: le lezioni già passate non cambiano.</p>
                    <p v-if="redForm.errors.ledger" class="font-semibold text-danger" role="alert">{{ redForm.errors.ledger }}</p>
                    <button type="submit" class="btn btn-secondary" :disabled="redForm.processing">Salva</button>
                </form>
            </details>
        </section>
        <section v-if="canSettings" class="mt-6 card p-4 sm:p-5" aria-labelledby="cancel-title">
            <details><summary id="cancel-title" class="cursor-pointer text-lg font-bold">Termine per annullare o cambiare data</summary>
                <form class="mt-3 space-y-3 text-sm" @submit.prevent="saveCancel">
                    <label class="block space-y-1"><span class="block font-semibold">Negli eventi annullabili il socio può annullare o cambiare data fino a</span>
                        <select v-model="cancelForm.policy" class="field sm:w-64"><option v-for="(label, key) in cancelLabels" :key="key" :value="key">{{ label }}</option></select></label>
                    <p class="text-muted">Vale per gli eventi annullabili che non hanno un termine proprio, da subito anche per le prenotazioni già fatte. Le prenotazioni gratuite si annullano sempre fino all'inizio.</p>
                    <p v-if="cancelForm.errors.policy" class="font-semibold text-danger" role="alert">{{ cancelForm.errors.policy }}</p>
                    <button type="submit" class="btn btn-secondary" :disabled="cancelForm.processing">Salva</button>
                </form>
            </details>
        </section>
    </AppLayout>
</template>
