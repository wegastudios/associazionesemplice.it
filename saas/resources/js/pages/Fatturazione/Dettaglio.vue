<script setup>
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import { computed, reactive } from 'vue';
import AppLayout from '../../layouts/AppLayout.vue';

const props = defineProps({ invoice: Object, problems: Array, events: Array, quota: Object, canEdit: Boolean, ledger: Object, simulated: Boolean });

const errors = computed(() => usePage().props.errors ?? {});
const statusLabel = {
    draft: 'Bozza',
    issued: 'Emessa, da inviare',
    queued: 'In coda al ponte',
    sent: 'Inviata allo SDI',
    delivered: 'Consegnata al cliente',
    undelivered: 'Mancata consegna: è valida, il cliente la trova nel suo cassetto fiscale',
    accepted: 'Accettata dal cliente',
    refused: 'Rifiutata dal cliente',
    rejected: 'Scartata dallo SDI: non è stata emessa, va corretta e rifatta',
    impossible: 'Recapito impossibile',
};
const typeLabel = { TD01: 'Fattura', TD04: 'Nota di credito' };
const euro = (cents) => `${(cents / 100).toFixed(2).replace('.', ',')} €`;
const when = (iso) => new Date(iso).toLocaleString('it-IT', { dateStyle: 'short', timeStyle: 'short' });
const post = (path, confirm) => {
    if (!confirm || window.confirm(confirm)) {
        router.post(`/gestionale/fatture/${props.invoice.id}/${path}`, {}, { preserveScroll: true });
    }
};
const remove = () => {
    if (window.confirm('Eliminare la bozza?')) {
        router.delete(`/gestionale/fatture/${props.invoice.id}`);
    }
};
const ledgerForm = reactive({ account_id: props.ledger.accounts[0]?.id ?? '', date: props.ledger.today, method: '', category_id: '' });
const registerLedger = () => {
    router.post(`/gestionale/fatture/${props.invoice.id}/prima-nota`, { ...ledgerForm }, { preserveScroll: true });
};
const buyer = computed(() => props.invoice.data.buyer ?? {});
const lines = computed(() => props.invoice.data.lines ?? []);
const waiting = computed(() => ['queued', 'sent', 'delivered'].includes(props.invoice.status));
</script>

<template>
    <Head :title="`${typeLabel[invoice.type]} ${invoice.number ?? '(bozza)'}`" />
    <AppLayout>
        <Link href="/gestionale/fatture" class="text-sm text-accent hover:underline">← Fatture</Link>
        <h1 class="mb-1 mt-2 text-2xl font-bold">{{ typeLabel[invoice.type] }} {{ invoice.number ?? '(bozza)' }}</h1>
        <p class="mb-4 text-sm text-muted">Del {{ invoice.issue_date }} · {{ statusLabel[invoice.status] }}</p>

        <p v-if="simulated" class="mb-4 rounded-lg bg-warn-soft px-4 py-3 text-sm font-semibold text-warn-ink">
            Simulazione: per ora le fatture non vengono inviate davvero allo SDI né all’Agenzia delle Entrate. Il file XML che scarichi è quello vero, ma non è stato trasmesso a nessuno.
        </p>
        <p v-if="errors.invoice" role="alert" class="mb-4 rounded-lg bg-warn-soft px-4 py-3 text-sm font-semibold text-warn-ink">{{ errors.invoice }}</p>
        <p v-if="invoice.last_error" role="alert" class="mb-4 rounded-lg bg-warn-soft px-4 py-3 text-sm text-warn-ink">Ultimo messaggio: {{ invoice.last_error }}</p>
        <div v-if="problems.length" role="alert" class="mb-4 rounded-lg bg-warn-soft px-4 py-3 text-sm text-warn-ink">
            <p class="font-semibold">Prima di emettere va sistemato:</p>
            <ul class="list-disc pl-5"><li v-for="p in problems" :key="p">{{ p }}</li></ul>
        </div>

        <div class="card mb-6 grid gap-4 p-4 sm:grid-cols-2">
            <div>
                <h2 class="mb-1 font-semibold">Cliente</h2>
                <p>{{ buyer.name ?? `${buyer.first_name ?? ''} ${buyer.last_name ?? ''}` }}</p>
                <p class="text-sm text-muted">
                    {{ buyer.vat_id ? `P. IVA ${buyer.vat_id}` : '' }} {{ buyer.fiscal_code ? `C.F. ${buyer.fiscal_code}` : '' }}<br />
                    {{ buyer.street }}, {{ buyer.zip }} {{ buyer.city }} {{ buyer.province }}
                </p>
            </div>
            <div>
                <h2 class="mb-1 font-semibold">Totale</h2>
                <p class="text-2xl font-bold">{{ euro(Math.round(Number(invoice.total) * 100)) }}</p>
                <p v-if="invoice.data.stamp_duty" class="text-sm text-muted">Con marca da bollo da 2 € a carico dell’associazione.</p>
            </div>
        </div>

        <div class="card mb-6 overflow-x-auto">
            <table class="w-full text-sm">
                <thead><tr class="border-b border-line text-left"><th class="p-2">Descrizione</th><th class="p-2 text-right">Quantità</th><th class="p-2 text-right">Prezzo</th><th class="p-2 text-right">IVA</th></tr></thead>
                <tbody>
                    <tr v-for="(l, i) in lines" :key="i" class="border-b border-line">
                        <td class="p-2">{{ l.description }}</td>
                        <td class="p-2 text-right">{{ l.quantity_milli / 1000 }}</td>
                        <td class="p-2 text-right">{{ euro(l.unit_price_cents) }}</td>
                        <td class="p-2 text-right">{{ l.vat_rate }}%<span v-if="l.nature"> ({{ l.nature }})</span></td>
                    </tr>
                </tbody>
            </table>
        </div>

        <div v-if="canEdit" class="mb-6 flex flex-wrap gap-3">
            <template v-if="invoice.status === 'draft'">
                <button type="button" class="btn btn-primary" @click="post('emetti', 'Emettere la fattura? Dopo non si potrà più modificare.')">Emetti</button>
                <button type="button" class="btn btn-secondary" @click="remove">Elimina la bozza</button>
            </template>
            <template v-if="invoice.status === 'issued'">
                <button type="button" class="btn btn-primary" :disabled="!invoice.has_xml || !quota.active || quota.remaining < 1" @click="post('invia', 'Inviare la fattura allo SDI? Consuma una fattura dalla quota.')">Invia allo SDI</button>
                <span v-if="!quota.active" class="self-center text-sm text-muted">Invio non disponibile: la fatturazione elettronica non è attiva.</span>
                <span v-if="quota.active && quota.remaining < 1" class="self-center text-sm text-danger">Quota esaurita: acquista una ricarica.</span>
            </template>
            <p v-if="invoice.file_expired" class="self-center text-sm text-muted">Il file XML è stato cancellato a fine conservazione: restano i dati della fattura.</p>
            <button v-if="waiting" type="button" class="btn btn-secondary" @click="post('stato')">Aggiorna lo stato</button>
            <a v-if="invoice.has_xml" :href="`/gestionale/fatture/${invoice.id}/xml`" class="btn btn-secondary">Scarica il file XML</a>
            <a v-if="invoice.has_xml" :href="`/gestionale/fatture/${invoice.id}/pdf`" class="btn btn-secondary" title="Copia di cortesia: il documento valido è il file XML">Copia di cortesia (PDF)</a>
        </div>

        <section v-if="invoice.status !== 'draft'" class="card mb-6 p-4">
            <h2 class="mb-1 text-lg font-semibold">Prima nota</h2>
            <template v-if="ledger.registered">
                <p class="text-sm">Registrata nella prima nota il {{ when(ledger.at) }}. Il documento fiscale è questa fattura: non si emette una ricevuta in più.</p>
                <button v-if="canEdit" type="button" class="btn btn-secondary mt-3" @click="post('prima-nota/togli', 'Togliere la fattura dalla prima nota? I movimenti vengono stornati.')">Togli dalla prima nota</button>
            </template>
            <template v-else-if="ledger.can && canEdit">
                <p class="mb-3 text-sm text-muted">
                    {{ invoice.type === 'TD04' ? 'Registra la restituzione: è lo storno dell’entrata della fattura che corregge.' : 'Registra l’incasso quando i soldi sono arrivati: scegli il conto, la data e la voce d’entrata.' }}
                </p>
                <form class="grid gap-3 sm:grid-cols-2 xl:grid-cols-4" @submit.prevent="registerLedger">
                    <div>
                        <label for="la" class="mb-1 block text-sm font-semibold">Conto</label>
                        <select id="la" v-model="ledgerForm.account_id" class="field" required>
                            <option value="">Scegli…</option>
                            <option v-for="a in ledger.accounts" :key="a.id" :value="a.id">{{ a.name }}</option>
                        </select>
                    </div>
                    <div>
                        <label for="ld" class="mb-1 block text-sm font-semibold">Data</label>
                        <input id="ld" v-model="ledgerForm.date" type="date" class="field" required />
                    </div>
                    <div>
                        <label for="lm" class="mb-1 block text-sm font-semibold">Modalità</label>
                        <select id="lm" v-model="ledgerForm.method" class="field">
                            <option value="">Non indicare</option>
                            <option v-for="m in ledger.methods" :key="m.value" :value="m.value">{{ m.label }}</option>
                        </select>
                    </div>
                    <div v-if="invoice.type === 'TD01'">
                        <label for="lc" class="mb-1 block text-sm font-semibold">Voce d’entrata</label>
                        <select id="lc" v-model="ledgerForm.category_id" class="field" required>
                            <option value="">Scegli…</option>
                            <option v-for="c in ledger.categories" :key="c.id" :value="c.id">{{ c.name }}</option>
                        </select>
                    </div>
                    <div class="sm:col-span-2 xl:col-span-4"><button type="submit" class="btn btn-primary">Registra nella prima nota</button></div>
                </form>
            </template>
            <p v-else class="text-sm text-muted">Una fattura scartata dallo SDI non si registra: va corretta e rifatta.</p>
        </section>

        <h2 class="mb-2 text-lg font-semibold">Passaggi</h2>
        <ul class="card divide-y divide-line text-sm">
            <li v-if="!events.length" class="p-3 text-muted">Ancora nessuno.</li>
            <li v-for="(e, i) in events" :key="i" class="p-3"><span class="text-muted">{{ when(e.at) }}</span> · {{ statusLabel[e.kind] ?? e.kind }}<span v-if="e.detail" class="text-muted"> — {{ e.detail }}</span></li>
        </ul>
    </AppLayout>
</template>
