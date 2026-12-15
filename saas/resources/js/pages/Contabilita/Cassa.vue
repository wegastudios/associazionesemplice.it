<script setup>
// Cassa dal dovuto (dal plugin: incasso partendo dal dovuto e cassa per più persone). Si aggiungono le persone, si
// spuntano le voci che pagano (anche in parte, con sconto e motivo) e si registra un incasso solo, con una ricevuta.
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';
import { computed, reactive, ref, watch } from 'vue';
import AppLayout from '../../layouts/AppLayout.vue';
import CashChange from '../../components/CashChange.vue';
import PersonPicker from '../../components/PersonPicker.vue';
import EmptyState from '../../components/ui/EmptyState.vue';
import PageHeader from '../../components/ui/PageHeader.vue';

const props = defineProps({
    people: { type: Array, default: () => [] },
    dues: { type: Array, default: () => [] },
    accounts: { type: Array, default: () => [] },
    methods: { type: Array, default: () => [] },
    today: { type: String, required: true },
});

const newToken = () => (globalThis.crypto?.randomUUID?.() ?? '10000000-1000-4000-8000-100000000000'.replace(/[018]/g, (c) => (Number(c) ^ (Math.random() * 16) >> Number(c) / 4).toString(16)));
const eur = (c) => new Intl.NumberFormat('it-IT', { style: 'currency', currency: 'EUR' }).format(c / 100);
const plain = (c) => (c / 100).toFixed(2).replace('.', ',');
const parse = (v) => {
    const s = String(v ?? '').trim().replace(/\./g, '').replace(',', '.');
    if (s === '' || !/^\d+(\.\d{0,2})?$/.test(s)) return null;
    return Math.round(Number(s) * 100);
};

// Persone: aggiungerne una ricarica solo persone e voci.
const adding = ref('');
const reload = (ids) => router.get('/gestionale/prima-nota/cassa', { persone: ids }, { preserveState: true, preserveScroll: true, replace: true, only: ['people', 'dues'] });
watch(adding, (id) => {
    if (!id) return;
    const ids = props.people.map((p) => p.id);
    if (!ids.includes(id)) reload([...ids, id]);
    adding.value = '';
});
const remove = (id) => reload(props.people.map((p) => p.id).filter((x) => x !== id));

// Voci: spuntate o no, con importo (di partenza quanto resta), sconto e motivo.
const picked = reactive({});
watch(() => props.dues, (dues) => {
    const keys = new Set(dues.map((d) => d.key));
    Object.keys(picked).forEach((k) => { if (!keys.has(k)) delete picked[k]; });
}, { immediate: true });
const toggle = (d) => {
    if (picked[d.key]) delete picked[d.key];
    else picked[d.key] = { amount: plain(d.amount_cents), discount: '', discount_note: '' };
};
const makeFree = (d) => { picked[d.key].discount = plain(d.amount_cents); picked[d.key].amount = '0'; };
const total = computed(() => Object.values(picked).reduce((s, p) => s + (parse(p.amount) ?? 0), 0));
const groups = computed(() => props.people.map((p) => ({ ...p, dues: props.dues.filter((d) => d.person_id === p.id) })));

const form = useForm({
    submission: newToken(),
    date: props.today,
    account_id: props.accounts[0]?.id ?? '',
    method: '',
    payer_id: props.people[0]?.id ?? '',
    receipt: true,
    items: [],
});
watch(() => props.people, (people) => { if (!people.some((p) => p.id === form.payer_id)) form.payer_id = people[0]?.id ?? ''; });
const cash = computed(() => props.accounts.find((a) => a.id === form.account_id)?.cash === true);
const error = computed(() => usePage().props.errors?.ledger ?? Object.values(form.errors)[0] ?? null);

const submit = () => {
    form.transform((d) => ({
        ...d,
        method: d.method || null,
        payer_id: d.payer_id || null,
        items: Object.entries(picked).map(([key, p]) => ({ key, amount: p.amount, discount: p.discount || null, discount_note: p.discount_note || null })),
    })).post('/gestionale/prima-nota/cassa', {
        preserveScroll: true,
        onSuccess: () => {
            Object.keys(picked).forEach((k) => delete picked[k]);
            form.submission = newToken();
            reload(props.people.map((p) => p.id));
        },
    });
};
</script>

<template>
    <Head title="Cassa" />
    <AppLayout>
        <PageHeader title="Cassa" subtitle="Incassa quello che resta da pagare: una o più persone, un incasso e una ricevuta">
            <template #actions>
                <Link v-if="($page.props.org?.can ?? []).includes('accounting.funds')" href="/gestionale/prima-nota" class="btn btn-secondary">Prima nota</Link>
            </template>
        </PageHeader>

        <section class="mb-6 space-y-2" aria-labelledby="chi-paga">
            <h2 id="chi-paga" class="font-semibold">Persone</h2>
            <div class="max-w-md"><PersonPicker id="cassa-persona" v-model="adding" placeholder="Aggiungi una persona: nome o tessera" /></div>
            <p class="text-sm text-muted">Puoi aggiungere più persone, per esempio un genitore e i figli: le voci finiscono nella stessa ricevuta.</p>
        </section>

        <EmptyState v-if="!people.length" title="Nessuna persona scelta" text="Cerca una persona per vedere quello che deve pagare." />

        <form v-else class="space-y-6" @submit.prevent="submit">
            <section v-for="p in groups" :key="p.id" class="rounded-xl border border-line bg-card p-4" :aria-label="`Voci di ${p.name}`">
                <div class="mb-3 flex items-center justify-between gap-2">
                    <h2 class="font-semibold">{{ p.name }}</h2>
                    <button type="button" class="text-sm font-semibold text-accent" @click="remove(p.id)">Togli</button>
                </div>
                <p v-if="!p.dues.length" class="text-sm text-muted">Niente da pagare.</p>
                <ul v-else class="space-y-3">
                    <li v-for="d in p.dues" :key="d.key" class="space-y-2">
                        <label class="flex items-center gap-3">
                            <input type="checkbox" :checked="!!picked[d.key]" @change="toggle(d)" />
                            <span class="flex-1"><span class="text-xs text-muted">{{ d.group }}</span><br />{{ d.label }}</span>
                            <span class="font-semibold tabular-nums">{{ d.amount }}</span>
                        </label>
                        <div v-if="picked[d.key]" class="ml-7 grid gap-2 sm:grid-cols-3">
                            <label class="space-y-1 text-sm"><span class="font-semibold">Incassi ora</span>
                                <input v-model="picked[d.key].amount" inputmode="decimal" class="field" /></label>
                            <label class="space-y-1 text-sm"><span class="font-semibold">Sconto <span class="font-medium text-muted">(facoltativo)</span></span>
                                <input v-model="picked[d.key].discount" inputmode="decimal" class="field" placeholder="0,00" /></label>
                            <label class="space-y-1 text-sm"><span class="font-semibold">Motivo dello sconto</span>
                                <input v-model="picked[d.key].discount_note" maxlength="80" class="field" placeholder="Es. fratelli" /></label>
                            <button type="button" class="btn btn-secondary btn-sm justify-self-start" @click="makeFree(d)">Gratis</button>
                        </div>
                    </li>
                </ul>
            </section>

            <section class="space-y-3 rounded-xl border border-line bg-card p-4" aria-labelledby="incasso">
                <h2 id="incasso" class="font-semibold">Incasso</h2>
                <div class="grid gap-3 sm:grid-cols-2">
                    <label class="space-y-1 text-sm"><span class="font-semibold">Data</span>
                        <input v-model="form.date" type="date" :max="today" class="field" required /></label>
                    <label class="space-y-1 text-sm"><span class="font-semibold">Conto</span>
                        <select v-model="form.account_id" class="field" required>
                            <option v-for="a in accounts" :key="a.id" :value="a.id">{{ a.name }}</option>
                        </select></label>
                    <label class="space-y-1 text-sm"><span class="font-semibold">Metodo <span class="font-medium text-muted">(facoltativo)</span></span>
                        <select v-model="form.method" class="field">
                            <option value="">Quello del conto</option>
                            <option v-for="m in methods" :key="m.value" :value="m.value">{{ m.label }}</option>
                        </select></label>
                    <label class="space-y-1 text-sm"><span class="font-semibold">Chi paga</span>
                        <select v-model="form.payer_id" class="field">
                            <option v-for="p in people" :key="p.id" :value="p.id">{{ p.name }}</option>
                        </select></label>
                </div>
                <label class="flex items-center gap-2 text-sm"><input v-model="form.receipt" type="checkbox" /> Emetti la ricevuta</label>
                <p class="text-lg font-semibold">Totale: <span class="tabular-nums">{{ eur(total) }}</span></p>
                <CashChange v-if="cash" :total="total" />
                <p v-if="error" role="alert" class="text-sm font-semibold text-danger">{{ error }}</p>
                <button type="submit" class="btn btn-primary" :disabled="form.processing || !Object.keys(picked).length">Registra l'incasso</button>
            </section>
        </form>
    </AppLayout>
</template>
