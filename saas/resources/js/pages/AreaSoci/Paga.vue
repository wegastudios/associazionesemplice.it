<script setup>
import { Head, router, useForm } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import MemberLayout from '../../layouts/MemberLayout.vue';

const props = defineProps({ member: Object, providers: Array, feeNotes: { type: Object, default: () => ({}) }, dues: Array, choices: { type: Array, default: () => [] }, coins: { type: Object, default: null }, history: Array, donation: Object, bank: { type: Object, default: null } });
const copied = ref('');
const copy = async (text) => {
    await navigator.clipboard?.writeText(text);
    copied.value = text;
};
const mailBank = () => router.post('/area/bonifico/email', {}, { preserveScroll: true });
const payCoins = (m) => router.post('/area/crediti/mese', { activity_id: m.activity_id, person_id: m.person_id, month: m.month }, { preserveScroll: true });
const form = useForm({ keys: props.dues.map((d) => d.key), provider: '', donation_cents: 0 });
const give = ref(false);
const giveEuro = ref(String(props.donation.amount_cents / 100).replace('.', ','));
const giveCents = computed(() => {
    const n = Number(String(giveEuro.value).replace(',', '.'));
    return give.value && Number.isFinite(n) ? Math.round(n * 100) : 0;
});
const giveValid = computed(() => !give.value || (giveCents.value >= 100 && giveCents.value <= 100000));
const canPay = computed(() => (form.keys.length > 0 || giveCents.value > 0) && giveValid.value && !form.processing);
const groups = computed(() => {
    const out = {};
    for (const d of props.dues) (out[d.group] ??= []).push(d);
    // Voci da scegliere (pacchetti della moneta interna): solo con i pagamenti online attivi, non spuntate.
    if (props.providers.length) for (const d of props.choices) (out[d.group] ??= []).push(d);
    return out;
});
const total = computed(() => [...props.dues, ...props.choices].filter((d) => form.keys.includes(d.key)).reduce((s, d) => s + d.amount_cents, 0) + giveCents.value);
const euro = (c) => (c / 100).toLocaleString('it-IT', { style: 'currency', currency: 'EUR' });
const pay = (provider) => {
    form.provider = provider;
    form.donation_cents = giveCents.value;
    form.post('/area/paga');
};
</script>

<template>
    <Head title="Paga online" />
    <MemberLayout>
        <h1 class="mb-4 text-2xl font-bold">Paga online</h1>
        <p v-if="!dues.length && !choices.length && !donation.enabled" class="mb-6 card p-5 sm:p-6 text-center text-muted">Non hai niente da pagare.</p>
        <template v-else>
            <p v-if="!providers.length" class="mb-4 field w-auto text-sm">L'associazione non ha ancora attivato i pagamenti online: puoi pagare in segreteria{{ bank ? ' o con un bonifico' : '' }}.</p>
            <form class="mb-6 space-y-4" @submit.prevent>
                <section v-for="(items, g) in groups" :key="g" class="card p-4">
                    <h2 class="mb-2 font-bold">{{ g }}</h2>
                    <label v-for="d in items" :key="d.key" class="flex items-center gap-3 border-t border-line py-2 text-sm first:border-t-0">
                        <input v-model="form.keys" type="checkbox" :value="d.key" :disabled="!providers.length" />
                        <span class="min-w-0 flex-1">{{ d.label }}</span>
                        <span class="font-semibold tabular-nums">{{ d.amount_label }}</span>
                    </label>
                </section>
                <section v-if="donation.enabled && providers.length" class="card p-4 text-sm">
                    <label class="flex items-center gap-3"><input v-model="give" type="checkbox" />
                        <span>Aggiungi <strong>{{ euro(donation.amount_cents) }}</strong> per una donazione a {{ donation.org }}</span></label>
                    <p v-if="donation.deductible" class="mt-1 pl-7 text-xs text-muted">È anche detraibile.</p>
                    <label v-if="give" class="mt-3 block space-y-1"><span class="font-semibold">Importo della donazione (€)</span>
                        <input v-model="giveEuro" class="field w-40" inputmode="decimal" aria-describedby="give-hint" />
                        <span id="give-hint" class="block text-xs" :class="giveValid ? 'text-muted' : 'text-danger'">Da 1 € a 1.000 €. Non paghi commissioni in più: la donazione ha una ricevuta a parte.</span></label>
                </section>
                <div v-if="providers.length" class="sticky bottom-16 card p-4 shadow-sm sm:bottom-2">
                    <p class="mb-3 flex justify-between text-lg font-bold"><span>Totale</span><span class="tabular-nums">{{ euro(total) }}</span></p>
                    <div class="flex flex-wrap gap-3">
                        <div v-if="providers.includes('stripe')" class="flex-1"><button type="button" class="btn btn-primary w-full" :disabled="!canPay" @click="pay('stripe')">Paga con carta</button><p v-if="feeNotes.stripe" class="mt-1 text-xs text-muted">{{ feeNotes.stripe }}</p></div>
                        <div v-if="providers.includes('paypal')" class="flex-1"><button type="button" class="btn btn-secondary w-full" :disabled="!canPay" @click="pay('paypal')">Paga con PayPal</button><p v-if="feeNotes.paypal" class="mt-1 text-xs text-muted">{{ feeNotes.paypal }}</p></div>
                        <div v-if="providers.includes('satispay')" class="flex-1"><button type="button" class="btn btn-secondary w-full" :disabled="!canPay" @click="pay('satispay')">Paga con Satispay</button><p v-if="feeNotes.satispay" class="mt-1 text-xs text-muted">{{ feeNotes.satispay }}</p></div>
                        <div v-if="providers.includes('sumup')" class="flex-1"><button type="button" class="btn btn-secondary w-full" :disabled="!canPay" @click="pay('sumup')">Paga con SumUp</button><p v-if="feeNotes.sumup" class="mt-1 text-xs text-muted">{{ feeNotes.sumup }}</p></div>
                    </div>
                    <p class="mt-2 text-xs text-muted">Paghi sulla pagina sicura del servizio scelto: l'associazione non vede i dati della carta. La ricevuta la trovi in «Quote».</p>
                </div>
            </form>
        </template>
        <section v-if="bank" class="mb-6 card p-4 text-sm sm:p-5" aria-labelledby="bank">
            <h2 id="bank" class="mb-2 text-lg font-bold">{{ bank.title }}</h2>
            <div v-for="a in bank.accounts" :key="a.iban" class="mb-3 border-t border-line pt-2">
                <p v-if="a.label" class="font-semibold">{{ a.label }}</p>
                <p v-if="a.holder">Intestato a: {{ a.holder }}</p>
                <p class="flex flex-wrap items-center gap-2">IBAN: <code class="break-all">{{ a.iban_text }}</code>
                    <button type="button" class="btn btn-secondary btn-sm" @click="copy(a.iban)">{{ copied === a.iban ? 'Copiato' : 'Copia' }}</button></p>
                <p v-if="a.bic">BIC/SWIFT: {{ a.bic }}</p>
                <p v-if="a.bank">Banca: {{ a.bank }}</p>
                <p v-if="a.note" class="text-muted">{{ a.note }}</p>
            </div>
            <p class="mb-3 text-muted">{{ bank.note }}</p>
            <button type="button" class="btn btn-secondary" @click="mailBank">Mandami le coordinate e la causale per email</button>
        </section>
        <section v-if="coins" class="mb-6 card p-4 sm:p-5" aria-labelledby="coins-pay">
            <h2 id="coins-pay" class="mb-1 text-lg font-bold">Oppure paga in {{ coins.plural }}</h2>
            <p class="mb-2 text-sm text-muted">Saldo: {{ coins.balance_label }}. Si paga il mese per intero, o in euro o in {{ coins.plural }}.</p>
            <ul class="divide-y divide-line text-sm">
                <li v-for="m in coins.months" :key="m.activity_id + m.person_id + m.month" class="flex flex-wrap items-center gap-3 py-2">
                    <div class="min-w-0 flex-1"><p class="font-semibold">{{ m.label }}</p><p class="text-muted">{{ m.person }} · {{ m.due_label }}</p></div>
                    <button v-if="coins.balance >= m.credits" type="button" class="btn btn-secondary" @click="payCoins(m)">Paga {{ m.credits_label }}</button>
                    <span v-else class="text-xs text-muted">Servono {{ m.credits_label }}, saldo {{ coins.balance }}</span>
                </li>
            </ul>
        </section>
        <section v-if="history.length" class="card p-4 sm:p-5" aria-labelledby="h">
            <h2 id="h" class="mb-3 text-lg font-bold">Pagamenti online</h2>
            <ul class="divide-y divide-line text-sm">
                <li v-for="p in history" :key="p.id" class="py-2">
                    <div class="flex flex-wrap gap-2"><span class="font-semibold">{{ p.date }}</span><span>{{ p.amount }}</span><span class="text-muted">{{ p.provider }} · {{ p.status }}</span>
                        <span v-if="p.receipts.length" class="text-muted">· {{ p.receipts.length === 1 ? 'ricevuta' : 'ricevute' }} {{ p.receipts.join(', ') }}</span></div>
                    <p class="truncate text-xs text-muted">{{ p.items }}</p>
                </li>
            </ul>
        </section>
    </MemberLayout>
</template>
