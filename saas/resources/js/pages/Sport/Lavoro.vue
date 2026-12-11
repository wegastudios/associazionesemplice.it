<script setup>
import { Head, router, useForm } from '@inertiajs/vue3';
import AppLayout from '../../layouts/AppLayout.vue';
import PersonPicker from '../../components/PersonPicker.vue';

const props = defineProps({ year: Number, contracts: Array, payments: Array, summary: Array, kinds: Object, roles: Object, kindLabels: Object, roleLabels: Object, today: String, canEdit: Boolean });

const contract = useForm({ person_id: '', kind: 'cococo', role: 'coach', role_detail: '', starts_on: '', ends_on: '', fee_note: '' });
const addContract = () => contract.post('/gestionale/sport/lavoro/rapporti', { preserveScroll: true, onSuccess: () => contract.reset('person_id', 'role_detail', 'starts_on', 'ends_on', 'fee_note') });

const pay = useForm({ contract_id: '', paid_on: '', amount: '', notes: '' });
const addPayment = () => pay.post('/gestionale/sport/lavoro/compensi', { preserveScroll: true, onSuccess: () => pay.reset('amount', 'notes') });

const other = useForm({ person_id: '', year: props.year, amount: '', signed_on: '' });
const declare = () => other.post('/gestionale/sport/lavoro/altri-compensi', { preserveScroll: true, onSuccess: () => other.reset('amount', 'signed_on') });

const post = (url, data = {}) => router.post(url, data, { preserveScroll: true });
const removeContract = (c) => window.confirm(`Togliere il rapporto di ${c.person}?`) && post(`/gestionale/sport/lavoro/rapporti/${c.id}/togli`);
const removePayment = (p) => window.confirm(`Togliere il compenso di ${p.person}?`) && post(`/gestionale/sport/lavoro/compensi/${p.id}/togli`);
const communicated = (c) => post(`/gestionale/sport/lavoro/rapporti/${c.id}/comunicazione`, { on: props.today });
const uncommunicated = (c) => post(`/gestionale/sport/lavoro/rapporti/${c.id}/comunicazione`, { on: '' });
const goYear = (delta) => router.get('/gestionale/sport/lavoro', { anno: props.year + delta }, { preserveScroll: true });

const date = (d) => (d ? d.split('-').reverse().join('/') : '');
const money = (cents) => `${new Intl.NumberFormat('it-IT', { minimumFractionDigits: 2, maximumFractionDigits: 2 }).format(cents / 100)} €`;
const bands = { free: 'Sotto i 5.000 €', contributions: 'Oltre i 5.000 €: contributi', taxable: 'Oltre i 15.000 €: ritenuta' };
const commLabel = { done: 'Comunicato', pending: 'Da comunicare', overdue: 'Scaduta' };
const commTone = { done: 'text-ok', pending: 'text-warn-ink', overdue: 'text-danger' };
</script>

<template>
    <Head title="Lavoro sportivo" />
    <AppLayout>
        <div class="mb-6">
            <h1 class="text-2xl font-bold">Lavoro sportivo</h1>
            <p class="text-sm text-muted">Rapporti, compensi e riepilogo dell'anno per ogni percipiente. Le soglie (5.000 € e 15.000 €) valgono sul totale dei compensi sportivi dell'anno, anche presso altri soggetti.</p>
            <p class="mt-2 rounded border border-line p-3 text-sm" role="note">Le regole di questa pagina sono in corso di verifica con i consulenti: usa il riepilogo come base di lavoro, non come certificazione. La CU e il 730 restano al consulente.</p>
        </div>

        <div class="mb-4 flex items-center gap-3">
            <button type="button" class="btn" @click="goYear(-1)">‹ {{ year - 1 }}</button>
            <p class="text-lg font-bold">Anno {{ year }}</p>
            <button type="button" class="btn" @click="goYear(1)">{{ year + 1 }} ›</button>
            <a class="btn ml-auto" :href="`/gestionale/sport/lavoro/riepilogo.csv?anno=${year}`">Scarica il riepilogo (CSV)</a>
        </div>

        <h2 class="mb-2 text-lg font-bold">Riepilogo {{ year }}</h2>
        <div class="card mb-8 overflow-x-auto">
            <table class="w-full text-sm">
                <thead class="text-left text-muted">
                    <tr><th class="px-4 py-3 font-semibold">Percipiente</th><th class="px-4 py-3 font-semibold">Altri compensi</th><th class="px-4 py-3 font-semibold">Pagati da noi</th><th class="px-4 py-3 font-semibold">Totale</th><th class="px-4 py-3 font-semibold">Imponibile</th><th class="px-4 py-3 font-semibold">Base contributi</th><th class="px-4 py-3 font-semibold">Ritenuta</th><th class="px-4 py-3 font-semibold">Netto</th><th class="px-4 py-3 font-semibold">Fascia</th></tr>
                </thead>
                <tbody>
                    <tr v-if="!summary.length"><td colspan="9" class="px-4 py-6 text-center text-muted">Nessun compenso in questo anno.</td></tr>
                    <tr v-for="r in summary" :key="r.person_id" class="border-t border-line">
                        <td class="px-4 py-3 font-semibold">{{ r.name }}</td>
                        <td class="px-4 py-3 tabular-nums">{{ money(r.other_cents) }}<span v-if="r.signed_on" class="block text-xs text-muted">firmata il {{ r.signed_on }}</span></td>
                        <td class="px-4 py-3 tabular-nums">{{ money(r.gross_cents) }}</td>
                        <td class="px-4 py-3 tabular-nums">{{ money(r.cumulative_cents) }}</td>
                        <td class="px-4 py-3 tabular-nums">{{ money(r.taxable_cents) }}</td>
                        <td class="px-4 py-3 tabular-nums">{{ money(r.contribution_base_cents) }}</td>
                        <td class="px-4 py-3 tabular-nums">{{ money(r.withholding_cents) }}</td>
                        <td class="px-4 py-3 tabular-nums">{{ money(r.net_cents) }}</td>
                        <td class="px-4 py-3" :class="r.band === 'taxable' ? 'text-danger' : r.band === 'contributions' ? 'text-warn-ink' : 'text-ok'">{{ bands[r.band] }}</td>
                    </tr>
                </tbody>
            </table>
        </div>

        <form v-if="canEdit" class="card mb-8 grid gap-3 p-4 sm:grid-cols-3" @submit.prevent="declare">
            <h2 class="text-base font-bold sm:col-span-3">Compensi sportivi percepiti altrove</h2>
            <p class="text-sm text-muted sm:col-span-3">Quanto la persona dichiara, con autodichiarazione firmata, di aver già percepito nell'anno da altri soggetti sportivi: serve per calcolare le soglie. Si conservano importo, data della firma e data di registrazione. La verifica degli obblighi spetta all'associazione e al suo consulente.</p>
            <div class="sm:col-span-3">
                <label for="oth-person" class="mb-1 block text-sm font-semibold">Persona</label>
                <PersonPicker id="oth-person" v-model="other.person_id" />
            </div>
            <div>
                <label for="oth-year" class="mb-1 block text-sm font-semibold">Anno</label>
                <input id="oth-year" v-model="other.year" type="number" min="2000" max="2100" class="field w-full" required />
            </div>
            <div>
                <label for="oth-amount" class="mb-1 block text-sm font-semibold">Importo in euro</label>
                <input id="oth-amount" v-model="other.amount" inputmode="decimal" class="field w-full" required />
            </div>
            <div>
                <label for="oth-signed" class="mb-1 block text-sm font-semibold">Data della firma</label>
                <input id="oth-signed" v-model="other.signed_on" type="date" class="field w-full" :max="today" required />
            </div>
            <p v-if="other.errors.form" class="text-sm text-danger sm:col-span-3" role="alert">{{ other.errors.form }}</p>
            <div class="sm:col-span-3"><button type="submit" class="btn btn-primary" :disabled="other.processing || !other.person_id">Registra</button></div>
        </form>

        <h2 class="mb-2 text-lg font-bold">Compensi {{ year }}</h2>
        <form v-if="canEdit" class="card mb-3 grid gap-3 p-4 sm:grid-cols-4" @submit.prevent="addPayment">
            <div class="sm:col-span-2">
                <label for="pay-contract" class="mb-1 block text-sm font-semibold">Rapporto</label>
                <select id="pay-contract" v-model="pay.contract_id" class="field w-full" required>
                    <option value="" disabled>Scegli</option>
                    <option v-for="c in contracts" :key="c.id" :value="c.id">{{ c.person }} · {{ roleLabels[c.role] ?? c.role }} dal {{ date(c.starts_on) }}</option>
                </select>
            </div>
            <div>
                <label for="pay-date" class="mb-1 block text-sm font-semibold">Pagato il</label>
                <input id="pay-date" v-model="pay.paid_on" type="date" class="field w-full" required />
            </div>
            <div>
                <label for="pay-amount" class="mb-1 block text-sm font-semibold">Importo lordo in euro</label>
                <input id="pay-amount" v-model="pay.amount" inputmode="decimal" class="field w-full" required />
            </div>
            <div class="sm:col-span-4">
                <label for="pay-notes" class="mb-1 block text-sm font-semibold">Note</label>
                <input id="pay-notes" v-model="pay.notes" class="field w-full" maxlength="255" />
            </div>
            <p v-if="pay.errors.form" class="text-sm text-danger sm:col-span-4" role="alert">{{ pay.errors.form }}</p>
            <div class="sm:col-span-4"><button type="submit" class="btn btn-primary" :disabled="pay.processing || !pay.contract_id">Registra compenso</button></div>
        </form>
        <div class="card mb-8 overflow-x-auto">
            <table class="w-full text-sm">
                <thead class="text-left text-muted">
                    <tr><th class="px-4 py-3 font-semibold">Data</th><th class="px-4 py-3 font-semibold">Persona</th><th class="px-4 py-3 font-semibold">Figura</th><th class="px-4 py-3 font-semibold">Lordo</th><th class="px-4 py-3 font-semibold">Imponibile</th><th class="px-4 py-3 font-semibold">Ritenuta</th><th class="px-4 py-3 font-semibold">Netto</th><th v-if="canEdit" class="px-4 py-3"></th></tr>
                </thead>
                <tbody>
                    <tr v-if="!payments.length"><td colspan="8" class="px-4 py-6 text-center text-muted">Nessun compenso.</td></tr>
                    <tr v-for="p in payments" :key="p.id" class="border-t border-line">
                        <td class="whitespace-nowrap px-4 py-3">{{ date(p.paid_on) }}</td>
                        <td class="px-4 py-3 font-semibold">{{ p.person }}</td>
                        <td class="px-4 py-3">{{ p.role }}</td>
                        <td class="px-4 py-3 tabular-nums">{{ money(p.gross_cents) }}</td>
                        <td class="px-4 py-3 tabular-nums">{{ money(p.taxable_cents) }}</td>
                        <td class="px-4 py-3 tabular-nums">{{ money(p.withholding_cents) }}</td>
                        <td class="px-4 py-3 tabular-nums">{{ money(p.net_cents) }}</td>
                        <td v-if="canEdit" class="px-4 py-3 text-right"><button type="button" class="text-accent hover:underline" @click="removePayment(p)">Togli</button></td>
                    </tr>
                </tbody>
            </table>
        </div>

        <h2 class="mb-2 text-lg font-bold">Rapporti</h2>
        <form v-if="canEdit" class="card mb-3 grid gap-3 p-4 sm:grid-cols-2 lg:grid-cols-3" @submit.prevent="addContract">
            <div class="sm:col-span-2 lg:col-span-3">
                <label for="ct-person" class="mb-1 block text-sm font-semibold">Persona</label>
                <PersonPicker id="ct-person" v-model="contract.person_id" />
            </div>
            <div>
                <label for="ct-kind" class="mb-1 block text-sm font-semibold">Tipo di rapporto</label>
                <select id="ct-kind" v-model="contract.kind" class="field w-full"><option v-for="(label, key) in kinds" :key="key" :value="key">{{ label }}</option></select>
            </div>
            <div>
                <label for="ct-role" class="mb-1 block text-sm font-semibold">Figura</label>
                <select id="ct-role" v-model="contract.role" class="field w-full"><option v-for="(label, key) in roles" :key="key" :value="key">{{ label }}</option></select>
            </div>
            <div>
                <label for="ct-detail" class="mb-1 block text-sm font-semibold">Dettaglio (squadra, corso)</label>
                <input id="ct-detail" v-model="contract.role_detail" class="field w-full" maxlength="120" />
            </div>
            <div>
                <label for="ct-start" class="mb-1 block text-sm font-semibold">Dal</label>
                <input id="ct-start" v-model="contract.starts_on" type="date" class="field w-full" required />
            </div>
            <div>
                <label for="ct-end" class="mb-1 block text-sm font-semibold">Al (se noto)</label>
                <input id="ct-end" v-model="contract.ends_on" type="date" class="field w-full" />
            </div>
            <div>
                <label for="ct-fee" class="mb-1 block text-sm font-semibold">Note sul compenso</label>
                <input id="ct-fee" v-model="contract.fee_note" class="field w-full" maxlength="255" />
            </div>
            <p v-if="contract.errors.form" class="text-sm text-danger sm:col-span-2 lg:col-span-3" role="alert">{{ contract.errors.form }}</p>
            <div class="sm:col-span-2 lg:col-span-3"><button type="submit" class="btn btn-primary" :disabled="contract.processing || !contract.person_id">Registra rapporto</button></div>
        </form>
        <div class="card overflow-x-auto">
            <table class="w-full text-sm">
                <thead class="text-left text-muted">
                    <tr><th class="px-4 py-3 font-semibold">Persona</th><th class="px-4 py-3 font-semibold">Rapporto</th><th class="px-4 py-3 font-semibold">Periodo</th><th class="px-4 py-3 font-semibold">Comunicazione entro il</th><th class="px-4 py-3 font-semibold">Stato</th><th v-if="canEdit" class="px-4 py-3"></th></tr>
                </thead>
                <tbody>
                    <tr v-if="!contracts.length"><td colspan="6" class="px-4 py-6 text-center text-muted">Nessun rapporto.</td></tr>
                    <tr v-for="c in contracts" :key="c.id" class="border-t border-line">
                        <td class="px-4 py-3 font-semibold">{{ c.person }}</td>
                        <td class="px-4 py-3">{{ kindLabels[c.kind] ?? c.kind }} · {{ roleLabels[c.role] ?? c.role }}<span v-if="c.role_detail"> ({{ c.role_detail }})</span></td>
                        <td class="whitespace-nowrap px-4 py-3">{{ date(c.starts_on) }}{{ c.ends_on ? ` – ${date(c.ends_on)}` : '' }}</td>
                        <td class="whitespace-nowrap px-4 py-3">{{ date(c.due_on) }}</td>
                        <td class="px-4 py-3 font-semibold" :class="commTone[c.comm_status]">{{ commLabel[c.comm_status] }}<span v-if="c.communicated_on"> il {{ date(c.communicated_on) }}</span></td>
                        <td v-if="canEdit" class="whitespace-nowrap px-4 py-3 text-right">
                            <button v-if="c.comm_status !== 'done'" type="button" class="mr-3 text-accent hover:underline" @click="communicated(c)">Segna comunicato</button>
                            <button v-else type="button" class="mr-3 text-accent hover:underline" @click="uncommunicated(c)">Annulla</button>
                            <button type="button" class="text-accent hover:underline" @click="removeContract(c)">Togli</button>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>
    </AppLayout>
</template>
