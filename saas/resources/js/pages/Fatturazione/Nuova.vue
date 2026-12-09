<script setup>
import { computed } from 'vue';
import { Head, Link, useForm } from '@inertiajs/vue3';
import AppLayout from '../../layouts/AppLayout.vue';

const props = defineProps({ today: String, regimes: Array, defaultRegime: String, natures: Array, paymentModes: Object, issued: Array, seller: Object, type: String });

const emptyLine = () => ({ description: '', quantity: '1', price: '', vat_rate: 22, nature: '', reference: '' });
const form = useForm({
    type: props.type,
    date: props.today,
    related_id: '',
    regime: props.defaultRegime || 'RF01',
    buyer_kind: 'company',
    buyer_name: '',
    buyer_first_name: '',
    buyer_last_name: '',
    buyer_vat: '',
    buyer_tax_code: '',
    buyer_street: '',
    buyer_zip: '',
    buyer_city: '',
    buyer_province: '',
    buyer_country: 'IT',
    recipient_code: '0000000',
    recipient_pec: '',
    lines: [emptyLine()],
    payment_mode: 'MP05',
    iban: '',
    due_date: '',
    note: '',
});
const isNote = computed(() => form.type === 'TD04');
const addLine = () => form.lines.push(emptyLine());
const removeLine = (i) => form.lines.splice(i, 1);
const err = (key) => form.errors[key];
const submit = () => form.post('/gestionale/fatture');
</script>

<template>
    <Head :title="isNote ? 'Nuova nota di credito' : 'Nuova fattura'" />
    <AppLayout>
        <Link href="/gestionale/fatture" class="text-sm text-accent hover:underline">← Fatture</Link>
        <h1 class="mb-1 mt-2 text-2xl font-bold">{{ isNote ? 'Nuova nota di credito' : 'Nuova fattura' }}</h1>
        <p class="mb-6 text-sm text-muted">
            Emetti per conto di {{ seller.name }}<span v-if="seller.vat"> (P. IVA {{ seller.vat }})</span>. Nome, partita IVA e sede vengono dai Dati dell’ente.
            Questo è un salvataggio come bozza: i controlli e il numero arrivano quando la emetti.
        </p>

        <form class="grid gap-6" @submit.prevent="submit">
            <section class="card grid gap-4 p-4 sm:grid-cols-3">
                <div>
                    <label for="date" class="mb-1 block text-sm font-semibold">Data</label>
                    <input id="date" v-model="form.date" type="date" class="input w-full" required />
                    <p v-if="err('date')" class="mt-1 text-sm text-danger">{{ err('date') }}</p>
                </div>
                <div>
                    <label for="regime" class="mb-1 block text-sm font-semibold">Regime fiscale dell’ente</label>
                    <select id="regime" v-model="form.regime" class="input w-full">
                        <option v-for="r in regimes" :key="r" :value="r">{{ r }}{{ r === 'RF01' ? ' (ordinario)' : r === 'RF19' ? ' (forfettario)' : '' }}</option>
                    </select>
                </div>
                <div v-if="isNote">
                    <label for="rel" class="mb-1 block text-sm font-semibold">Fattura che corregge</label>
                    <select id="rel" v-model="form.related_id" class="input w-full" required>
                        <option value="">Scegli…</option>
                        <option v-for="o in issued" :key="o.id" :value="o.id">{{ o.label }}</option>
                    </select>
                    <p v-if="err('related_id')" class="mt-1 text-sm text-danger">{{ err('related_id') }}</p>
                </div>
            </section>

            <section class="card grid gap-4 p-4 sm:grid-cols-2">
                <h2 class="text-lg font-semibold sm:col-span-2">Cliente</h2>
                <div class="sm:col-span-2">
                    <label class="mr-4 text-sm"><input v-model="form.buyer_kind" type="radio" value="company" /> Ente, impresa o professionista</label>
                    <label class="text-sm"><input v-model="form.buyer_kind" type="radio" value="person" /> Persona fisica</label>
                </div>
                <div v-if="form.buyer_kind === 'company'" class="sm:col-span-2">
                    <label for="bn" class="mb-1 block text-sm font-semibold">Denominazione</label>
                    <input id="bn" v-model="form.buyer_name" class="input w-full" maxlength="80" />
                </div>
                <template v-else>
                    <div>
                        <label for="bf" class="mb-1 block text-sm font-semibold">Nome</label>
                        <input id="bf" v-model="form.buyer_first_name" class="input w-full" maxlength="60" />
                    </div>
                    <div>
                        <label for="bl" class="mb-1 block text-sm font-semibold">Cognome</label>
                        <input id="bl" v-model="form.buyer_last_name" class="input w-full" maxlength="60" />
                    </div>
                </template>
                <div>
                    <label for="bv" class="mb-1 block text-sm font-semibold">Partita IVA</label>
                    <input id="bv" v-model="form.buyer_vat" class="input w-full" maxlength="28" />
                </div>
                <div>
                    <label for="bt" class="mb-1 block text-sm font-semibold">Codice fiscale</label>
                    <input id="bt" v-model="form.buyer_tax_code" class="input w-full" maxlength="16" />
                </div>
                <div class="sm:col-span-2">
                    <label for="bs" class="mb-1 block text-sm font-semibold">Indirizzo</label>
                    <input id="bs" v-model="form.buyer_street" class="input w-full" maxlength="60" required />
                    <p v-if="err('buyer_street')" class="mt-1 text-sm text-danger">{{ err('buyer_street') }}</p>
                </div>
                <div class="grid gap-4 sm:col-span-2 sm:grid-cols-4">
                    <div>
                        <label for="bz" class="mb-1 block text-sm font-semibold">CAP</label>
                        <input id="bz" v-model="form.buyer_zip" class="input w-full" maxlength="5" required />
                    </div>
                    <div class="sm:col-span-2">
                        <label for="bc" class="mb-1 block text-sm font-semibold">Comune</label>
                        <input id="bc" v-model="form.buyer_city" class="input w-full" maxlength="60" required />
                    </div>
                    <div>
                        <label for="bp" class="mb-1 block text-sm font-semibold">Provincia (sigla)</label>
                        <input id="bp" v-model="form.buyer_province" class="input w-full" maxlength="2" />
                    </div>
                </div>
                <div>
                    <label for="rc" class="mb-1 block text-sm font-semibold">Codice destinatario (7 caratteri)</label>
                    <input id="rc" v-model="form.recipient_code" class="input w-full" maxlength="7" />
                    <p class="mt-1 text-xs text-muted">«0000000» se il cliente usa la PEC o il cassetto fiscale; «XXXXXXX» per l’estero.</p>
                    <p v-if="err('recipient_code')" class="mt-1 text-sm text-danger">{{ err('recipient_code') }}</p>
                </div>
                <div>
                    <label for="rp" class="mb-1 block text-sm font-semibold">PEC del cliente (se c’è)</label>
                    <input id="rp" v-model="form.recipient_pec" type="email" class="input w-full" maxlength="200" />
                </div>
                <div>
                    <label for="bco" class="mb-1 block text-sm font-semibold">Nazione (sigla di 2 lettere)</label>
                    <input id="bco" v-model="form.buyer_country" class="input w-full" maxlength="2" />
                </div>
            </section>

            <section class="card grid gap-4 p-4">
                <h2 class="text-lg font-semibold">Righe</h2>
                <p v-if="err('lines')" class="text-sm text-danger">{{ err('lines') }}</p>
                <div v-for="(line, i) in form.lines" :key="i" class="grid gap-3 rounded-lg border border-line p-3 sm:grid-cols-6">
                    <div class="sm:col-span-6">
                        <label :for="`d${i}`" class="mb-1 block text-sm font-semibold">Descrizione</label>
                        <input :id="`d${i}`" v-model="line.description" class="input w-full" maxlength="1000" required />
                    </div>
                    <div>
                        <label :for="`q${i}`" class="mb-1 block text-sm font-semibold">Quantità</label>
                        <input :id="`q${i}`" v-model="line.quantity" class="input w-full" inputmode="decimal" required />
                    </div>
                    <div>
                        <label :for="`p${i}`" class="mb-1 block text-sm font-semibold">Prezzo (€)</label>
                        <input :id="`p${i}`" v-model="line.price" class="input w-full" inputmode="decimal" required />
                    </div>
                    <div>
                        <label :for="`v${i}`" class="mb-1 block text-sm font-semibold">IVA %</label>
                        <select :id="`v${i}`" v-model.number="line.vat_rate" class="input w-full">
                            <option :value="22">22</option>
                            <option :value="10">10</option>
                            <option :value="5">5</option>
                            <option :value="4">4</option>
                            <option :value="0">0 (esente, non imponibile…)</option>
                        </select>
                    </div>
                    <div v-if="line.vat_rate === 0" class="sm:col-span-2">
                        <label :for="`n${i}`" class="mb-1 block text-sm font-semibold">Natura</label>
                        <select :id="`n${i}`" v-model="line.nature" class="input w-full" required>
                            <option value="">Scegli…</option>
                            <option v-for="n in natures" :key="n" :value="n">{{ n }}</option>
                        </select>
                    </div>
                    <div v-if="line.vat_rate === 0" class="sm:col-span-6">
                        <label :for="`r${i}`" class="mb-1 block text-sm font-semibold">Riferimento normativo (consigliato)</label>
                        <input :id="`r${i}`" v-model="line.reference" class="input w-full" maxlength="100" />
                    </div>
                    <div class="sm:col-span-6">
                        <button v-if="form.lines.length > 1" type="button" class="text-sm text-danger hover:underline" @click="removeLine(i)">Togli la riga</button>
                    </div>
                </div>
                <div><button type="button" class="btn btn-secondary" @click="addLine">Aggiungi una riga</button></div>
                <p class="text-sm text-muted">Se le righe senza IVA superano 77,47 € la marca da bollo da 2 € viene indicata da sola.</p>
            </section>

            <section class="card grid gap-4 p-4 sm:grid-cols-3">
                <h2 class="text-lg font-semibold sm:col-span-3">Pagamento e note</h2>
                <div>
                    <label for="pm" class="mb-1 block text-sm font-semibold">Modalità</label>
                    <select id="pm" v-model="form.payment_mode" class="input w-full">
                        <option value="">Non indicare</option>
                        <option v-for="(label, code) in paymentModes" :key="code" :value="code">{{ label }}</option>
                    </select>
                </div>
                <div>
                    <label for="ib" class="mb-1 block text-sm font-semibold">IBAN dell’associazione</label>
                    <input id="ib" v-model="form.iban" class="input w-full" maxlength="34" />
                </div>
                <div>
                    <label for="dd" class="mb-1 block text-sm font-semibold">Scadenza</label>
                    <input id="dd" v-model="form.due_date" type="date" class="input w-full" />
                </div>
                <div class="sm:col-span-3">
                    <label for="nt" class="mb-1 block text-sm font-semibold">Causale (facoltativa)</label>
                    <input id="nt" v-model="form.note" class="input w-full" maxlength="200" />
                </div>
            </section>

            <div>
                <button type="submit" class="btn btn-primary" :disabled="form.processing">Salva la bozza</button>
            </div>
        </form>
    </AppLayout>
</template>
