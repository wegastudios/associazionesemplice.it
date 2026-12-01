<script setup>
import { Head, Link, router } from '@inertiajs/vue3';
import { reactive } from 'vue';
import AppLayout from '../../layouts/AppLayout.vue';

const props = defineProps({
    uncovered: Array, unassigned: { type: Array, default: () => [] }, candidates: Array, undocumented: Array, credits: Array, recent: Array, recon: Object,
    discrepancyYear: Number, discrepancies: Array, notice: { type: Object, default: null },
    settings: Array, values: Object, canEdit: Boolean, canSettings: Boolean,
});
const field = 'field';
const choice = reactive({});
const notes = reactive({});
const valuesForm = reactive({ ...props.values });
const opts = { preserveScroll: true };
const attach = (r) => choice[r.id] && router.post('/gestionale/fondi/spese/attribuisci', { tx_id: r.id, fund_id: choice[r.id] }, opts);
const undo = (r) => window.confirm('Annullare l\'attribuzione di questa spesa ai fondi?') && router.post(`/gestionale/fondi/spese/${r.tx_id}/annulla`, {}, opts);
const key = (d) => `${d.kind}:${d.ref}`;
const approve = (d) => window.confirm('Approvare questa discrepanza e portarla al nuovo anno?')
    && router.post('/gestionale/fondi/spese/approvazioni', { kind: d.kind, ref: d.ref, cents: d.cents, note: notes[key(d)] ?? '', year: props.discrepancyYear }, opts);
const revoke = (d) => router.post(`/gestionale/fondi/spese/approvazioni/${d.approval.id}/togli`, {}, opts);
const goYear = (y) => router.get('/gestionale/fondi/spese', { anno: y }, { preserveScroll: true, preserveState: true, only: ['recon'] });
const saveSettings = () => router.post('/gestionale/fondi/spese/impostazioni', { ...valuesForm }, opts);
const closeModes = [{ value: 3, label: '3 — si ferma e mostra l\'elenco' }, { value: 2, label: '2 — chiede una conferma' }, { value: 1, label: '1 — chiude comunque (resta l\'avviso)' }, { value: 0, label: '0 — nessun controllo' }];
</script>

<template>
    <Head title="Spese e fondi" />
    <AppLayout>
        <p class="mb-2 text-sm"><Link href="/gestionale/fondi" class="text-accent hover:underline">← Fondi per i rimborsi</Link></p>
        <h1 class="mb-1 text-2xl font-bold">Spese e fondi</h1>
        <p class="mb-6 text-sm text-muted">Un fondo accantona i pagamenti di un corso per rimborsare il volontario; la spesa che il volontario ha sostenuto, quando è documentata (scontrino o fattura allegati, o file del rimborso), dimostra a cosa servono quelle somme.</p>

        <p v-if="$page.props.errors?.ledger" class="mb-4 font-semibold text-danger" role="alert">{{ $page.props.errors.ledger }}</p>

        <div v-if="notice" class="mb-6 rounded border border-warn-ink/30 bg-warn-soft p-3 text-sm text-warn-ink" role="note">
            <p v-if="notice.phase === 'fixed'"><strong>Verifiche di fine anno fiscale.</strong> L'anno finisce il {{ notice.end }}: conviene sistemare ora queste discrepanze, così non restano correzioni da fare dopo la chiusura. Ogni discrepanza si può anche approvare a mano per portarla al nuovo anno.</p>
            <p v-else><strong>Verifiche in vista della fine dell'anno fiscale</strong> ({{ notice.end }}).</p>
            <ul class="ml-5 mt-1 list-disc"><li v-for="(i, n) in notice.items" :key="n">{{ i.count }} {{ i.label }}</li></ul>
        </div>

        <section id="spese" class="card mb-6 p-4 sm:p-5">
            <h2 class="text-lg font-bold">Spese documentate non rimborsate<span v-if="uncovered.length"> ({{ uncovered.length }})</span></h2>
            <p class="mb-3 text-sm text-muted">Spese con scontrino o fattura allegati e un beneficiario, che non risultano ancora attribuite a nessun fondo (o solo in parte).
                <a href="/gestionale/fondi/spese/esporta/spese" class="text-accent hover:underline">Scarica per Excel</a></p>
            <p v-if="!uncovered.length" class="text-sm">Nessuna.</p>
            <div v-else class="overflow-x-auto">
                <table class="w-full text-sm">
                    <thead class="text-left text-muted"><tr><th class="py-1">Data</th><th class="py-1">Beneficiario</th><th class="py-1">Descrizione</th><th class="py-1 text-right">Importo</th><th class="py-1 text-right">Non attribuito</th><th v-if="canEdit" class="py-1"></th></tr></thead>
                    <tbody>
                        <tr v-for="r in uncovered" :key="r.id" class="border-t border-line">
                            <td class="py-1">{{ r.date }}</td><td class="py-1">{{ r.person }}</td><td class="py-1">{{ r.description }}</td>
                            <td class="py-1 text-right tabular-nums">{{ r.amount }}</td><td class="py-1 text-right font-semibold tabular-nums">{{ r.remaining }}</td>
                            <td v-if="canEdit" class="py-1">
                                <form v-if="candidates.length" class="flex flex-wrap gap-2" @submit.prevent="attach(r)">
                                    <select v-model="choice[r.id]" :class="field" class="w-auto" aria-label="Fondo"><option :value="undefined">— scegli il fondo —</option><option v-for="f in candidates" :key="f.id" :value="f.id">{{ f.label }}</option></select>
                                    <button type="submit" class="btn btn-secondary btn-sm" :disabled="!choice[r.id]">Attribuisci</button>
                                </form>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </section>

        <section v-if="unassigned.length" id="senza-attribuzione" class="card mb-6 p-4 sm:p-5">
            <h2 class="text-lg font-bold">Spese senza attribuzione ({{ unassigned.length }})</h2>
            <p class="mb-3 text-sm text-muted">Spese con documenti ma senza beneficiario: non si attribuiscono da sole a un fondo.</p>
            <div class="overflow-x-auto">
                <table class="w-full text-sm">
                    <thead class="text-left text-muted"><tr><th class="py-1">Data</th><th class="py-1">Descrizione</th><th class="py-1 text-right">Importo</th><th class="py-1">Motivo</th><th v-if="canEdit" class="py-1"></th></tr></thead>
                    <tbody>
                        <tr v-for="r in unassigned" :key="r.id" class="border-t border-line">
                            <td class="py-1">{{ r.date }}</td><td class="py-1">{{ r.description }}</td><td class="py-1 text-right tabular-nums">{{ r.amount }}</td><td class="py-1 text-muted">{{ r.reason }}</td>
                            <td v-if="canEdit" class="py-1">
                                <form class="flex flex-wrap gap-2" @submit.prevent="attach(r)">
                                    <select v-model="choice[r.id]" :class="field" class="w-auto" aria-label="Fondo"><option :value="undefined">— scegli —</option><option value="none">Nessun fondo</option><option v-for="f in candidates" :key="f.id" :value="f.id">{{ f.label }}</option></select>
                                    <button type="submit" class="btn btn-secondary btn-sm" :disabled="!choice[r.id]">Conferma</button>
                                </form>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </section>

        <section id="fondi" class="card mb-6 p-4 sm:p-5">
            <h2 class="text-lg font-bold">Fondi accantonati non documentati<span v-if="undocumented.length"> ({{ undocumented.length }})</span></h2>
            <p class="mb-3 text-sm text-muted">Fondi (aperti o già liquidati) per cui le spese documentate non coprono ancora quanto accantonato.
                <a href="/gestionale/fondi/spese/esporta/fondi" class="text-accent hover:underline">Scarica per Excel</a></p>
            <p v-if="!undocumented.length" class="text-sm">Nessuno.</p>
            <div v-else class="overflow-x-auto">
                <table class="w-full text-sm">
                    <thead class="text-left text-muted"><tr><th class="py-1">Fondo</th><th class="py-1">Stato</th><th class="py-1 text-right">Accantonato</th><th class="py-1 text-right">Documentato</th><th class="py-1 text-right">Da documentare</th></tr></thead>
                    <tbody>
                        <tr v-for="f in undocumented" :key="f.id" class="border-t border-line">
                            <td class="py-1">{{ f.name }}</td><td class="py-1">{{ f.state }}</td><td class="py-1 text-right tabular-nums">{{ f.accrued }}</td>
                            <td class="py-1 text-right tabular-nums">{{ f.documented }}</td><td class="py-1 text-right font-semibold tabular-nums">{{ f.missing }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </section>

        <section v-if="credits.length" id="crediti" class="card mb-6 p-4 sm:p-5">
            <h2 class="text-lg font-bold">Volontari in credito ({{ credits.length }})</h2>
            <p class="mb-3 text-sm text-muted">Questi volontari hanno anticipato spese dell'associazione oltre quanto accantonato nei loro fondi, ad esempio per eventi che incasseranno più avanti. È normale: la spesa resta attribuita a loro e per un periodo restano in credito. Il credito si chiude da solo con i prossimi incassi dei loro corsi, oppure versando una somma nel loro fondo («Accantona» nella pagina dei fondi). Per dividere la spesa su altri fondi, annulla l'attribuzione qui sotto e attribuiscila a un altro fondo.</p>
            <div class="overflow-x-auto">
                <table class="w-full text-sm">
                    <thead class="text-left text-muted"><tr><th class="py-1">Volontario</th><th class="py-1 text-right">Accantonato</th><th class="py-1 text-right">Spese documentate</th><th class="py-1 text-right">Credito</th></tr></thead>
                    <tbody>
                        <tr v-for="(c, i) in credits" :key="i" class="border-t border-line">
                            <td class="py-1">{{ c.name }}</td><td class="py-1 text-right tabular-nums">{{ c.accrued }}</td><td class="py-1 text-right tabular-nums">{{ c.documented }}</td>
                            <td class="py-1 text-right font-semibold tabular-nums">{{ c.credit }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </section>

        <section id="attribuzioni" class="card mb-6 p-4 sm:p-5">
            <h2 class="text-lg font-bold">Attribuzioni recenti</h2>
            <p class="mb-3 text-sm text-muted">Le spese attribuite ai fondi, da sole o a mano. Annullando, la spesa torna nell'elenco sopra e non viene riattribuita da sola.</p>
            <p v-if="!recent.length" class="text-sm">Nessuna.</p>
            <div v-else class="overflow-x-auto">
                <table class="w-full text-sm">
                    <thead class="text-left text-muted"><tr><th class="py-1">Data</th><th class="py-1">Descrizione</th><th class="py-1 text-right">Importo</th><th class="py-1">Attribuita a</th><th v-if="canEdit" class="py-1"></th></tr></thead>
                    <tbody>
                        <tr v-for="r in recent" :key="r.tx_id" class="border-t border-line">
                            <td class="py-1">{{ r.date }}</td><td class="py-1">{{ r.description }}</td><td class="py-1 text-right tabular-nums">{{ r.amount }}</td><td class="py-1">{{ r.parts }}</td>
                            <td v-if="canEdit" class="py-1"><button type="button" class="btn btn-secondary btn-sm" @click="undo(r)">Annulla</button></td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </section>

        <section id="quadratura" class="card mb-6 p-4 sm:p-5">
            <h2 class="text-lg font-bold">Rimborsi e spese documentate per persona</h2>
            <p class="mb-3 text-sm text-muted">Chi ha ricevuto rimborsi dai fondi deve averli coperti con spese documentate: conviene controllarlo ogni mese, a fine anno è necessario. Differenza = rimborsato − documentato: se è positiva mancano documenti (da regolarizzare); se è negativa ci sono spese documentate non ancora rimborsate.</p>
            <div class="mb-3 flex flex-wrap items-center gap-3 text-sm">
                <label class="flex items-center gap-2"><span class="font-semibold">Anno fiscale</span>
                    <select :value="recon.year" :class="field" class="w-auto" @change="goYear($event.target.value)"><option v-for="y in recon.years" :key="y" :value="y">{{ y }}</option></select></label>
                <a :href="`/gestionale/fondi/spese/esporta/quadratura?anno=${recon.year}`" class="btn btn-secondary btn-sm">Scarica per Excel</a>
                <a :href="`/gestionale/fondi/spese/esporta/quadratura-pdf?anno=${recon.year}`" class="btn btn-secondary btn-sm">Scarica PDF per il rendiconto</a>
            </div>
            <div class="overflow-x-auto">
                <table class="w-full text-sm">
                    <thead class="text-left text-muted"><tr><th class="py-1">Persona</th><th class="py-1 text-right">Rimborsato dai fondi</th><th class="py-1 text-right">Spese documentate attribuite</th><th class="py-1 text-right">Differenza</th><th class="py-1">Situazione</th></tr></thead>
                    <tbody>
                        <tr v-if="!recon.rows.length"><td colspan="5" class="py-1">Nessun rimborso né spesa documentata in questo anno fiscale.</td></tr>
                        <tr v-for="(r, i) in recon.rows" :key="i" class="border-t border-line">
                            <td class="py-1">{{ r.name }}</td><td class="py-1 text-right tabular-nums">{{ r.reimbursed }}</td><td class="py-1 text-right tabular-nums">{{ r.documented }}</td>
                            <td class="py-1 text-right font-semibold tabular-nums">{{ r.diff }}</td><td class="py-1" :class="r.status === 'ok' ? '' : 'font-semibold text-warn-ink'">{{ r.label }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </section>

        <section v-if="discrepancies.length" id="discrepanze" class="card mb-6 p-4 sm:p-5">
            <h2 class="text-lg font-bold">Discrepanze da verificare</h2>
            <p class="mb-3 text-sm text-muted">Ognuna si corregge dal link, oppure si approva a mano per portarla al nuovo anno (con una nota). Un'approvazione vale finché la discrepanza resta com'è: se cambia importo torna da verificare. Le approvate non fanno avvisi né fermano la chiusura dell'anno.</p>
            <div class="overflow-x-auto">
                <table class="w-full text-sm">
                    <thead class="text-left text-muted"><tr><th class="py-1">Tipo</th><th class="py-1">Voce</th><th class="py-1 text-right">Importo</th><th class="py-1">Situazione</th></tr></thead>
                    <tbody>
                        <tr v-for="d in discrepancies" :key="key(d)" class="border-t border-line align-top">
                            <td class="py-1">{{ d.label }}</td><td class="py-1"><a :href="d.url" class="text-accent hover:underline">{{ d.desc }}</a></td><td class="py-1 text-right tabular-nums">{{ d.amount }}</td>
                            <td class="py-1">
                                <template v-if="d.approved">
                                    approvata il {{ d.approval.date }} (anno {{ d.approval.year }})<span v-if="d.approval.note">: {{ d.approval.note }}</span>
                                    <button v-if="canEdit" type="button" class="btn btn-secondary btn-sm ml-2" @click="revoke(d)">Revoca l'approvazione</button>
                                </template>
                                <form v-else-if="canEdit" class="flex flex-wrap gap-2" @submit.prevent="approve(d)">
                                    <input v-model="notes[key(d)]" :class="field" class="w-48" maxlength="255" placeholder="Nota (facoltativa)" aria-label="Nota" />
                                    <button type="submit" class="btn btn-secondary btn-sm">Approva</button>
                                </form>
                                <span v-else class="text-muted">da verificare</span>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </section>

        <section v-if="canSettings" id="impostazioni" class="card p-4 text-sm sm:p-5">
            <h2 class="mb-3 text-lg font-bold">Impostazioni</h2>
            <form class="space-y-4" @submit.prevent="saveSettings">
                <div v-for="s in settings" :key="s.key" class="space-y-1">
                    <label v-if="s.unit === 'flag'" class="flex items-start gap-2"><input type="checkbox" class="mt-1" :checked="valuesForm[s.key] === 1" @change="valuesForm[s.key] = $event.target.checked ? 1 : 0" />
                        <span><span class="font-semibold">{{ s.label }}</span><span class="block text-muted">{{ s.what }}</span></span></label>
                    <label v-else-if="s.key === 'watch_close_mode'" class="block space-y-1"><span class="block font-semibold">{{ s.label }}</span>
                        <select v-model.number="valuesForm[s.key]" :class="field" class="w-auto"><option v-for="m in closeModes" :key="m.value" :value="m.value">{{ m.label }}</option></select>
                        <span class="block text-muted">{{ s.what }}</span></label>
                    <label v-else class="block space-y-1"><span class="block font-semibold">{{ s.label }} ({{ s.unit }}, da {{ s.min }} a {{ s.max }})</span>
                        <input v-model.number="valuesForm[s.key]" type="number" :min="s.min" :max="s.max" :class="field" class="w-32" />
                        <span class="block text-muted">{{ s.what }}</span></label>
                </div>
                <button type="submit" class="btn btn-primary">Salva le impostazioni</button>
            </form>
        </section>
    </AppLayout>
</template>
