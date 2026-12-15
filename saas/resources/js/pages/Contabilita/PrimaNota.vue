<script setup>
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import AppLayout from '../../layouts/AppLayout.vue';
import CashChange from '../../components/CashChange.vue';
import PersonPicker from '../../components/PersonPicker.vue';
import EmptyState from '../../components/ui/EmptyState.vue';
import PageHeader from '../../components/ui/PageHeader.vue';
import Sheet from '../../components/ui/Sheet.vue';
import { ArrowDownLeft, ArrowLeftRight, ArrowUpRight, Download, Ellipsis, FileText, ListFilter, Paperclip, Upload, Wallet } from '../../components/ui/icons.js';

const props = defineProps({
    fiscal: Object,
    year: Number,
    years: Array,
    account: String,
    activity: String,
    category: { type: String, default: '' },
    person: { type: String, default: '' },
    personName: { type: String, default: '' },
    activities: Array,
    accounts: Array,
    categories: Array,
    methods: Array,
    rows: Array,
    next: String,
    prev: String,
    balances: { type: Object, default: null },
    // Il registro chiede «Vedere fondi e conti»: senza, la pagina offre solo i moduli per registrare.
    register: { type: Boolean, default: true },
    canEdit: Boolean,
    canIncome: Boolean,
    canExpense: Boolean,
    attachmentsOn: Boolean,
    attachAccept: String,
    fundWatch: { type: Object, default: null },
});

const today = new Date().toISOString().slice(0, 10);
const openAccounts = computed(() => props.accounts.filter((a) => a.open));
// Calcolo del resto: solo per un conto di cassa, sul totale da pagare (con l'IVA se i prezzi sono senza).
const incomeCash = computed(() => props.accounts.find((a) => a.id === income.account_id)?.cash === true);
const incomeTotal = computed(() => income.lines.reduce((sum, line) => {
    const n = Number(String(line.amount ?? '').replace(/\./g, '').replace(',', '.'));
    if (!Number.isFinite(n) || n <= 0) return sum;
    const cents = Math.round(n * 100);
    const r = Number(line.vat_rate);
    const vat = props.fiscal?.hasVat && !props.fiscal.includesVat && Number.isFinite(r) && r > 0 && line.vat_rate !== '' ? Math.round(cents * r / 100) : 0;
    return sum + cents + vat;
}, 0));
const incomeCategories = computed(() => props.categories.filter((c) => c.income && !c.adjustment));
const expenseCategories = computed(() => props.categories.filter((c) => c.expense && !c.adjustment));

// «Registra un incasso» dal menu Nuovo arriva con ?nuovo=incasso|spesa|giroconto.
const wanted = new URLSearchParams(usePage().url.split('?')[1] ?? '').get('nuovo');
const mode = ref(({ incasso: props.canIncome && 'income', spesa: props.canExpense && 'expense', giroconto: props.canEdit && 'transfer' })[wanted] || null);
const open = (m) => computed({ get: () => mode.value === m, set: (v) => { mode.value = v ? m : null; } });
const showIncome = open('income');
const showExpense = open('expense');
const showTransfer = open('transfer');
const showFilters = ref(false);
const showTools = ref(false);
// Il dettaglio segue la riga per id: dopo un'azione (allegato aggiunto o tolto) mostra i dati appena ricaricati.
const detailId = ref(null);
const detail = computed(() => props.rows.find((r) => r.id === detailId.value) ?? null);

const filtersActive = computed(() => (props.account ? 1 : 0) + (props.activity ? 1 : 0) + (props.category ? 1 : 0) + (props.person ? 1 : 0));
// I filtri chiedono al server solo i movimenti: conti, categorie, attività, saldi e impostazioni restano quelli della pagina.
const filter = (changes) => router.get('/gestionale/prima-nota', { anno: props.year, conto: props.account, attivita: props.activity, voce: props.category, persona: props.person, ...changes }, {
    preserveState: true, replace: true, only: ['year', 'account', 'activity', 'category', 'person', 'personName', 'rows', 'next', 'prev'],
});
const sendReceipt = (r) => router.post(`/gestionale/ricevute/${r.receipt_id}/invia`, {}, { preserveScroll: true });
const setActivity = (r, id) => router.post(`/gestionale/prima-nota/${r.id}/attivita`, { activity_id: id || null }, { preserveScroll: true });

// Con la partita IVA ogni incasso e spesa ha la sua aliquota: si propone il 22%. Senza partita IVA nessuna scelta e nessuna dicitura IVA.
const defaultRate = props.fiscal?.hasVat ? (props.fiscal.rates.includes(22) ? 22 : (props.fiscal.rates[0] ?? 0)) : '';
// Prezzi «senza IVA»: sotto l'importo si vede subito quanto pagherà chi paga.
const grossText = (amount, rate) => {
    const n = Number(String(amount ?? '').replace(/\./g, '').replace(',', '.'));
    const r = Number(rate);
    if (!props.fiscal?.hasVat || props.fiscal.includesVat || !Number.isFinite(n) || n <= 0 || !Number.isFinite(r) || r <= 0 || rate === '' || rate === 'none') return null;
    const cents = Math.round(n * 100);
    return new Intl.NumberFormat('it-IT', { style: 'currency', currency: 'EUR' }).format((cents + Math.round(cents * r / 100)) / 100);
};
const rateOptions = computed(() => [...(props.fiscal?.rates ?? []).map((r) => ({ value: r, label: `IVA ${r}%` })), { value: 0, label: 'IVA esente' }, { value: 'none', label: 'Fuori campo IVA' }]);
const expenseRateOptions = computed(() => [...rateOptions.value, { value: 'reverse_charge', label: 'Reverse charge' }]);
// Gettone monouso del modulo: un secondo invio con lo stesso gettone non registra un secondo movimento.
const newToken = () => (globalThis.crypto?.randomUUID?.() ?? '10000000-1000-4000-8000-100000000000'.replace(/[018]/g, (c) => (Number(c) ^ (Math.random() * 16) >> Number(c) / 4).toString(16)));
const income = useForm({
    submission: newToken(),
    date: today,
    account_id: openAccounts.value[0]?.id ?? '',
    method: '',
    receipt: true,
    person_id: '',
    document_ref: '',
    activity_id: '',
    lines: [{ category_id: incomeCategories.value[0]?.id ?? '', amount: '', description: '', competence_month: '', vat_rate: defaultRate, discount: '', discount_note: '' }],
});
const addLine = () => income.lines.push({ category_id: incomeCategories.value[0]?.id ?? '', amount: '', description: '', competence_month: '', vat_rate: defaultRate, discount: '', discount_note: '' });
const removeLine = (i) => income.lines.splice(i, 1);
// «Gratis» (come il plugin): tutto il prezzo diventa sconto e si incassa 0.
const makeFree = (line) => { if (line.amount && line.amount !== '0') { line.discount = line.amount; } line.amount = '0'; };

const expense = useForm({
    submission: newToken(),
    date: today,
    account_id: openAccounts.value[0]?.id ?? '',
    category_id: expenseCategories.value[0]?.id ?? '',
    amount: '',
    method: '',
    description: '',
    document_ref: '',
    vat_rate: defaultRate,
    // Spesa in uso promiscuo (attività istituzionale e commerciale): la percentuale dell'IVA che si detrae; vuota = tutta.
    vat_deductible: '',
    activity_id: '',
    files: [],
    // Spese ai fondi: con la spunta accesa il gestionale sceglie da solo; spenta, si scelgono chi ha anticipato e il fondo.
    fund_auto: props.fundWatch ? props.fundWatch.autoDefault : true,
    person_id: '',
    fund_choice: '',
});
const transfer = useForm({
    submission: newToken(),
    date: today,
    from_account_id: openAccounts.value[0]?.id ?? '',
    to_account_id: openAccounts.value[1]?.id ?? '',
    amount: '',
    description: '',
});

const done = (form) => ({ preserveScroll: true, onSuccess: () => { form.reset(); form.submission = newToken(); mode.value = null; } });
// Un errore del server (anno fiscale chiuso, conto chiuso, dati non validi) si legge dentro al foglio, non sotto il velo.
const sheetError = (form) => usePage().props.errors?.ledger ?? Object.values(form.errors)[0] ?? null;
const noEmpty = (d) => ({ ...d, activity_id: d.activity_id || null });
const submitIncome = () => income.transform(noEmpty).post('/gestionale/prima-nota/incassi', done(income));
// Il campo file si ricrea dopo l'invio (un campo file non si svuota da codice).
const fileKey = ref(0);
const expenseData = (d) => {
    const out = { ...noEmpty(d), person_id: d.person_id || null, fund_choice: d.fund_choice || null };
    if (!props.fundWatch) {
        delete out.fund_auto;
        delete out.person_id;
        delete out.fund_choice;
    }
    return out;
};
const submitExpense = () => expense.transform(expenseData).post('/gestionale/prima-nota/spese', {
    ...done(expense),
    onSuccess: () => { expense.reset(); expense.submission = newToken(); fileKey.value++; mode.value = null; },
});
const submitTransfer = () => transfer.post('/gestionale/prima-nota/giroconti', done(transfer));

// Allegati di un movimento (scontrini e fatture): aggiunta e «Togli», solo con la funzione accesa.
const attach = useForm({ files: [] });
const attachable = (r) => props.attachmentsOn && (r.type === 'income' || r.type === 'expense');
const submitAttach = (id) => attach.post(`/gestionale/prima-nota/${id}/allegati`, {
    preserveScroll: true, forceFormData: true,
    onSuccess: () => { attach.reset(); fileKey.value++; },
});
const removeAttachment = (a) => window.confirm(`Togliere «${a.name}» dall'elenco? Resta nel registro delle azioni.`)
    && router.post(`/gestionale/prima-nota/allegati/${a.id}/togli`, {}, { preserveScroll: true });

const replaceReceipt = (r) => window.confirm("Emettere la ricevuta sostitutiva della " + r.receipt + " annullata?")
    && router.post("/gestionale/ricevute/" + r.receipt_id + "/sostitutiva", {}, { preserveScroll: true, onSuccess: () => { detailId.value = null; } });
const voidReason = ref('');
const confirmVoid = ref(false);
const submitVoid = (id) =>
    router.post(`/gestionale/prima-nota/${id}/storno`, { reason: voidReason.value }, {
        preserveScroll: true,
        onSuccess: () => { detailId.value = null; confirmVoid.value = false; voidReason.value = ''; },
    });
const showDetail = computed({ get: () => detail.value !== null, set: (v) => { if (!v) { detailId.value = null; confirmVoid.value = false; voidReason.value = ''; attach.reset(); attach.clearErrors(); } } });

// I movimenti, raggruppati per giorno (arrivano già dal più recente).
const days = computed(() => {
    const out = [];
    for (const r of props.rows) {
        if (!out.length || out[out.length - 1].date !== r.date) out.push({ date: r.date, rows: [] });
        out[out.length - 1].rows.push(r);
    }
    return out;
});
const kind = (r) => (r.type === 'income' || r.type === 'transfer_in' ? 'in' : (r.type === 'transfer_out' ? 'swap' : 'out'));
const icons = { in: ArrowDownLeft, out: ArrowUpRight, swap: ArrowLeftRight };
const tints = { in: 'bg-ok-soft text-ok-ink', out: 'bg-surface text-muted', swap: 'bg-info-soft text-info-ink' };
const label = 'block space-y-1.5 text-sm';
</script>

<template>
    <Head title="Prima nota" />
    <AppLayout>
        <PageHeader title="Prima nota" :subtitle="register ? `Anno fiscale ${year} · incassi (entrate) e spese (uscite) dell’anno` : 'Registra incassi e spese'">
            <template #actions>
                <template v-if="register">
                    <button v-if="canIncome" type="button" class="btn btn-primary hidden lg:inline-flex" @click="mode = 'income'">Registra un incasso</button>
                    <button v-if="canExpense" type="button" class="btn btn-secondary hidden lg:inline-flex" @click="mode = 'expense'">Registra una spesa</button>
                    <button v-if="canEdit" type="button" class="btn btn-secondary hidden lg:inline-flex" @click="mode = 'transfer'">Giroconto</button>
                    <Link v-if="canIncome" :href="person ? `/gestionale/prima-nota/cassa?persone[]=${person}` : '/gestionale/prima-nota/cassa'" class="btn btn-secondary hidden lg:inline-flex">Cassa</Link>
                </template>
            </template>
        </PageHeader>

        <ul v-if="balances" class="-mx-4 mb-4 flex gap-3 overflow-x-auto px-4 pb-1 lg:mx-0 lg:grid lg:grid-cols-3 lg:overflow-visible lg:px-0" aria-label="Saldi dei conti">
            <li v-for="a in accounts" :key="a.id" class="card min-w-40 flex-1 p-4">
                <p class="caption truncate">{{ a.name }}</p>
                <p class="mt-0.5 text-xl font-bold tabular-nums">{{ balances[a.id] ?? '0,00 €' }}</p>
            </li>
        </ul>

        <div v-if="register" class="mb-4 flex gap-2">
            <button type="button" class="btn btn-secondary flex-1 justify-start sm:flex-none" @click="showFilters = true">
                <ListFilter class="size-5 text-muted" aria-hidden="true" />Filtri
                <span v-if="filtersActive" class="badge badge-info">{{ filtersActive }}</span>
            </button>
            <button type="button" class="btn btn-secondary shrink-0 px-3.5" aria-label="Altri strumenti" @click="showTools = true"><Ellipsis class="size-5" aria-hidden="true" /></button>
        </div>

        <template v-if="rows.length">
            <section v-for="d in days" :key="d.date" class="mb-4">
                <h2 class="caption mb-1.5 px-1 font-semibold">{{ d.date }}</h2>
                <ul class="list-group">
                    <li v-for="r in d.rows" :key="r.id">
                        <button type="button" class="list-row" :class="r.voided ? 'opacity-60' : ''" @click="detailId = r.id">
                            <span :class="['grid size-10 shrink-0 place-items-center rounded-full', tints[kind(r)]]"><component :is="icons[kind(r)]" class="size-5" aria-hidden="true" /></span>
                            <span class="min-w-0 flex-1">
                                <span class="line-clamp-2 font-semibold" :class="r.voided ? 'line-through' : ''">{{ r.description || r.type_label }}</span>
                                <span class="caption block truncate">{{ r.category }}<template v-if="r.reversal"> (storno)</template> · {{ r.account }}<template v-if="r.activity"> · {{ r.activity }}</template><template v-if="r.vat"> · {{ r.vat }}</template></span>
                            </span>
                            <span class="shrink-0 text-right">
                                <span class="block font-bold tabular-nums" :class="[kind(r) === 'in' ? 'text-ok-ink' : '', r.voided ? 'line-through' : '']">{{ r.amount }}</span>
                                <span v-if="r.voided" class="badge badge-neutral">Annullato</span>
                                <span v-else-if="r.receipt" class="caption block">ricevuta {{ r.receipt }}</span>
                                <span v-if="attachmentsOn && r.attachments?.length" class="caption inline-flex items-center gap-0.5" :aria-label="`${r.attachments.length} allegati`"><Paperclip class="size-3.5" aria-hidden="true" />{{ r.attachments.length }}</span>
                            </span>
                        </button>
                    </li>
                </ul>
            </section>
        </template>
        <div v-else-if="!register" class="card">
            <EmptyState title="Cosa vuoi registrare?" text="L’elenco dei movimenti lo vede chi ha il permesso «Vedere fondi e conti».">
                <template #icon><Wallet class="size-6" /></template>
                <button v-if="canIncome" type="button" class="btn btn-primary" @click="mode = 'income'">Registra un incasso</button>
                <button v-if="canExpense" type="button" class="btn btn-secondary" @click="mode = 'expense'">Registra una spesa</button>
                <Link v-if="canIncome" href="/gestionale/prima-nota/cassa" class="btn btn-secondary">Cassa</Link>
            </EmptyState>
        </div>
        <div v-else class="card">
            <EmptyState title="Nessun movimento" :text="filtersActive ? 'Con questi filtri non c\'è niente: prova a toglierne qualcuno.' : `Nell'anno fiscale ${year} non c'è ancora nessun movimento.`">
                <template #icon><Wallet class="size-6" /></template>
                <button v-if="canIncome && !filtersActive" type="button" class="btn btn-primary" @click="mode = 'income'">Registra un incasso</button>
                <button v-if="canExpense && !filtersActive" type="button" class="btn btn-secondary" @click="mode = 'expense'">Registra una spesa</button>
            </EmptyState>
        </div>

        <nav v-if="prev || next" class="mt-4 flex justify-between gap-3" aria-label="Pagine">
            <Link v-if="prev" :href="prev" class="btn btn-secondary">Più recenti</Link><span v-else />
            <Link v-if="next" :href="next" class="btn btn-secondary">Meno recenti</Link>
        </nav>

        <!-- Filtri -->
        <Sheet v-model="showFilters" title="Filtri">
            <div class="space-y-4">
                <label :class="label"><span class="font-semibold">Anno fiscale</span>
                    <select class="field" :value="year" @change="filter({ anno: $event.target.value })">
                        <option v-for="y in years" :key="y.year" :value="y.year">{{ y.year }}{{ y.status === 'closed' ? ' (chiuso)' : '' }}</option>
                    </select></label>
                <label :class="label"><span class="font-semibold">Conto</span>
                    <select class="field" :value="account" @change="filter({ conto: $event.target.value })">
                        <option value="">Tutti i conti</option>
                        <option v-for="a in accounts" :key="a.id" :value="a.id">{{ a.name }}</option>
                    </select></label>
                <label v-if="activities.length" :class="label"><span class="font-semibold">Corso o evento</span>
                    <select class="field" :value="activity" @change="filter({ attivita: $event.target.value })">
                        <option value="">Tutti i corsi ed eventi</option>
                        <option v-for="a in activities" :key="a.id" :value="a.id">{{ a.name }}</option>
                    </select></label>
                <label :class="label"><span class="font-semibold">Voce</span>
                    <select class="field" :value="category" @change="filter({ voce: $event.target.value })">
                        <option value="">Tutte le voci</option>
                        <option v-for="c in categories" :key="c.id" :value="c.id">{{ c.name }}</option>
                    </select>
                    <span class="caption">Su una voce d’entrata compaiono anche i suoi storni (restituzioni), con il segno meno.</span></label>
                <p v-if="person" class="text-sm"><span class="font-semibold">Persona:</span> {{ personName }}
                    <button type="button" class="ml-2 text-xs underline" @click="filter({ persona: '' })">togli</button>
                    <span class="caption block">I movimenti a suo nome e quelli che ha pagato, anche per altri.</span></p>
                <button type="button" class="btn btn-primary btn-block" @click="showFilters = false">Mostra i movimenti</button>
            </div>
        </Sheet>

        <Sheet v-model="showTools" title="Altri strumenti">
            <ul class="list-group">
                <li><a :href="`/gestionale/prima-nota/esporta?anno=${year}`" class="list-row" @click="showTools = false"><Download class="size-5 shrink-0 text-muted" aria-hidden="true" /><span class="flex-1 font-semibold">Esporta l'anno fiscale (CSV)</span></a></li>
                <li v-if="canEdit"><Link href="/gestionale/prima-nota/importa" class="list-row"><Upload class="size-5 shrink-0 text-muted" aria-hidden="true" /><span class="flex-1 font-semibold">Importa da Excel o CSV</span></Link></li>
                <li v-if="canEdit"><button type="button" class="list-row" @click="showTools = false; mode = 'transfer'"><ArrowLeftRight class="size-5 shrink-0 text-muted" aria-hidden="true" /><span class="flex-1 font-semibold">Giroconto tra conti</span></button></li>
            </ul>
        </Sheet>

        <!-- Dettaglio di un movimento -->
        <Sheet v-model="showDetail" :title="detail?.description || detail?.type_label || 'Movimento'" :description="detail ? `${detail.date} · ${detail.category}${detail.reversal ? ' (storno)' : ''}` : null">
            <template v-if="detail">
                <p class="mb-4 text-3xl font-bold tabular-nums" :class="[kind(detail) === 'in' ? 'text-ok-ink' : '', detail.voided ? 'line-through' : '']">{{ detail.amount }}</p>
                <dl class="mb-4 grid grid-cols-[auto_1fr] gap-x-4 gap-y-1.5 text-sm">
                    <dt class="text-muted">Conto</dt><dd class="font-semibold">{{ detail.account }}</dd>
                    <dt class="text-muted">Modalità</dt><dd class="font-semibold">{{ detail.method }}</dd>
                    <template v-if="detail.vat"><dt class="text-muted">IVA</dt><dd class="font-semibold">{{ detail.vat }}</dd></template>
                    <template v-if="detail.activity"><dt class="text-muted">Corso o evento</dt><dd class="font-semibold">{{ detail.activity }}</dd></template>
                    <template v-if="detail.voided"><dt class="text-muted">Motivo dell'annullamento</dt><dd class="font-semibold">{{ detail.void_reason }}</dd></template>
                </dl>
                <div v-if="detail.receipt_replaceable" class="mb-4 space-y-2 rounded-xl border border-line p-3 text-sm">
                    <p>La ricevuta {{ detail.receipt }} è annullata perché un'altra voce dello stesso incasso è stata annullata. Per le voci rimaste puoi emettere la ricevuta sostitutiva: numero nuovo, data di oggi, con il riferimento a quella annullata.</p>
                    <button v-if="canEdit" type="button" class="btn btn-secondary" @click="replaceReceipt(detail)">Emetti la ricevuta sostitutiva</button>
                </div>
                <div v-if="detail.receipt && !detail.voided && !detail.receipt_voided" class="mb-4 flex flex-wrap gap-2">
                    <a :href="`/gestionale/ricevute/${detail.receipt_id}.pdf`" target="_blank" class="btn btn-secondary flex-1"><FileText class="size-5" aria-hidden="true" />Ricevuta {{ detail.receipt }}</a>
                    <button v-if="canEdit" type="button" class="btn btn-secondary flex-1" @click="sendReceipt(detail)">Invia per email</button>
                </div>
                <p v-if="detail.refund" class="mb-4 text-sm">
                    <Link :href="`/gestionale/rimborsi/${detail.refund.id}`" class="font-semibold underline underline-offset-2">Rimborso n. {{ detail.refund.number }}</Link>
                    <span class="text-muted">{{ detail.refund.has_file ? ': lo scontrino è nella scheda del rimborso.' : ': la scheda del rimborso.' }}</span>
                </p>
                <section v-if="attachable(detail)" class="mb-4 space-y-2" aria-labelledby="allegati-titolo">
                    <h3 id="allegati-titolo" class="text-sm font-semibold">Allegati</h3>
                    <ul v-if="detail.attachments.length" class="list-group">
                        <li v-for="a in detail.attachments" :key="a.id" class="flex items-center gap-3 px-4 py-2.5">
                            <Paperclip class="size-4 shrink-0 text-muted" aria-hidden="true" />
                            <span class="min-w-0 flex-1">
                                <a :href="`/gestionale/prima-nota/allegati/${a.id}`" class="block truncate font-semibold underline-offset-2 hover:underline">{{ a.name }}</a>
                                <span class="caption">{{ a.size }} · aggiunto il {{ a.date }}</span>
                            </span>
                            <button v-if="canEdit" type="button" class="text-sm font-semibold text-danger" @click="removeAttachment(a)">Togli</button>
                        </li>
                    </ul>
                    <p v-else class="caption">Nessun allegato.</p>
                    <form v-if="canEdit && !detail.voided" class="space-y-2" @submit.prevent="submitAttach(detail.id)">
                        <input :key="fileKey" type="file" multiple :accept="attachAccept" class="block w-full text-sm" aria-label="File da allegare (PDF o foto)" :disabled="$page.props.demo_uploads_off" @input="attach.files = Array.from($event.target.files ?? [])" />
                        <p v-if="$page.props.demo_uploads_off" class="text-sm font-semibold text-warn-ink">Nella demo il caricamento dei file è spento.</p>
                        <p class="caption">PDF e foto (JPG, PNG, WebP, HEIC), fino a 10 MB ciascuno, al massimo 10 per movimento.</p>
                        <p v-if="sheetError(attach)" class="text-sm font-semibold text-danger" role="alert">{{ sheetError(attach) }}</p>
                        <button type="submit" class="btn btn-secondary btn-block" :disabled="attach.processing || !attach.files.length">Allega</button>
                    </form>
                </section>
                <label v-if="canEdit && !detail.voided && (detail.type === 'income' || detail.type === 'expense') && activities.length" :class="[label, 'mb-4']"><span class="font-semibold">Corso o evento del movimento</span>
                    <select class="field" :value="detail.activity_id ?? ''" @change="setActivity(detail, $event.target.value)">
                        <option value="">Nessun corso o evento</option><option v-for="a in activities" :key="a.id" :value="a.id">{{ a.name }}</option>
                    </select></label>
                <template v-if="canEdit && !detail.voided">
                    <button v-if="!confirmVoid" type="button" class="btn btn-danger btn-block" @click="confirmVoid = true">Annulla il movimento</button>
                    <form v-else class="space-y-3 rounded-xl border border-danger/30 bg-danger-soft p-4" @submit.prevent="submitVoid(detail.id)">
                        <p class="text-sm font-semibold text-danger">Il movimento resta in elenco ma non conta più. Scrivi perché lo annulli.</p>
                        <input v-model="voidReason" required maxlength="190" class="field" placeholder="Motivo dell'annullamento" aria-label="Motivo dell'annullamento" data-autofocus />
                        <div class="flex gap-2"><button type="button" class="btn btn-secondary flex-1" @click="confirmVoid = false">Lascia com'è</button><button type="submit" class="btn btn-danger flex-1">Annulla</button></div>
                    </form>
                </template>
            </template>
        </Sheet>

        <!-- Nuovo incasso -->
        <Sheet v-model="showIncome" title="Registra un incasso" description="Quote, contributi, donazioni">
            <form class="space-y-4" @submit.prevent="submitIncome">
                <div class="grid gap-4 sm:grid-cols-2">
                    <label :class="label"><span class="font-semibold">Data</span><input v-model="income.date" type="date" class="field" required /></label>
                    <label :class="label"><span class="font-semibold">Conto</span>
                        <select v-model="income.account_id" class="field"><option v-for="a in openAccounts" :key="a.id" :value="a.id">{{ a.name }}</option></select></label>
                </div>
                <div :class="label">
                    <label for="payer" class="font-semibold">Chi paga <span class="font-medium text-muted">(facoltativo)</span></label>
                    <PersonPicker id="payer" v-model="income.person_id" />
                </div>
                <fieldset v-for="(line, i) in income.lines" :key="i" class="space-y-3 rounded-xl border border-line p-3">
                    <legend class="px-1 text-sm font-semibold">{{ income.lines.length > 1 ? `Riga ${i + 1}` : 'Cosa incassi' }}</legend>
                    <select v-model="line.category_id" class="field" aria-label="Voce"><option v-for="c in incomeCategories" :key="c.id" :value="c.id">{{ c.name }}</option></select>
                    <input v-model="line.amount" inputmode="decimal" :placeholder="fiscal?.hasVat && !fiscal.includesVat ? 'Importo senza IVA, es. 30,00' : 'Importo, es. 30,00'" class="field" aria-label="Importo" required />
                    <select v-if="fiscal?.hasVat" v-model="line.vat_rate" class="field" aria-label="Aliquota IVA"><option v-for="o in rateOptions" :key="o.value" :value="o.value">{{ o.label }}</option></select>
                    <p v-if="grossText(line.amount, line.vat_rate)" class="text-sm font-semibold">Totale con IVA: {{ grossText(line.amount, line.vat_rate) }}</p>
                    <input v-model="line.description" placeholder="Descrizione (facoltativa)" class="field" aria-label="Descrizione" />
                    <details class="text-sm" :open="!!line.discount">
                        <summary class="cursor-pointer font-semibold">Sconto (facoltativo)</summary>
                        <p class="caption mt-1">L'importo sopra è quanto incassi. Lo sconto è quanto hai tolto dal prezzo: la voce conta come pagata per intero.</p>
                        <div class="mt-2 grid gap-2 sm:grid-cols-2">
                            <input v-model="line.discount" inputmode="decimal" placeholder="Sconto, es. 10,00" class="field" aria-label="Sconto" />
                            <input v-model="line.discount_note" maxlength="80" placeholder="Motivo (es. open day)" class="field" aria-label="Motivo dello sconto" />
                        </div>
                        <button type="button" class="btn btn-ghost btn-sm mt-2" @click="makeFree(line)">Gratis</button>
                        <p v-if="income.errors['lines.' + i + '.discount']" class="text-sm font-semibold text-danger">{{ income.errors['lines.' + i + '.discount'] }}</p>
                    </details>
                    <label :class="label"><span class="caption">Mese di competenza (facoltativo)</span><input v-model="line.competence_month" type="month" class="field" /></label>
                    <button v-if="income.lines.length > 1" type="button" class="text-sm font-semibold text-danger" @click="removeLine(i)">Togli questa riga</button>
                    <p v-if="income.errors[`lines.${i}.amount`]" class="text-sm font-semibold text-danger">{{ income.errors[`lines.${i}.amount`] }}</p>
                </fieldset>
                <button type="button" class="btn btn-ghost btn-sm" @click="addLine">Aggiungi un'altra riga</button>
                <CashChange v-if="incomeCash" :total="incomeTotal" />
                <details class="rounded-xl border border-line px-4 py-3 text-sm">
                    <summary class="cursor-pointer font-semibold">Altre opzioni</summary>
                    <div class="mt-3 space-y-4">
                        <label :class="label"><span class="font-semibold">Modalità di pagamento</span>
                            <select v-model="income.method" class="field"><option value="">Quella del conto</option><option v-for="m in methods" :key="m.value" :value="m.value">{{ m.label }}</option></select></label>
                        <label v-if="activities.length" :class="label"><span class="font-semibold">Corso o evento</span>
                            <select v-model="income.activity_id" class="field"><option value="">Nessuna</option><option v-for="a in activities" :key="a.id" :value="a.id">{{ a.name }}</option></select></label>
                        <label class="flex items-center gap-3"><input v-model="income.receipt" type="checkbox" />Emetti la ricevuta</label>
                    </div>
                </details>
                <p v-if="sheetError(income)" class="text-sm font-semibold text-danger" role="alert">{{ sheetError(income) }}</p>
                <button type="submit" class="btn btn-primary btn-block" :disabled="income.processing">Registra l'incasso</button>
            </form>
        </Sheet>

        <!-- Nuova spesa -->
        <Sheet v-model="showExpense" title="Registra una spesa" description="Affitto, materiali, utenze">
            <form class="space-y-4" @submit.prevent="submitExpense">
                <div class="grid gap-4 sm:grid-cols-2">
                    <label :class="label"><span class="font-semibold">Data</span><input v-model="expense.date" type="date" class="field" required /></label>
                    <label :class="label"><span class="font-semibold">Importo</span><input v-model="expense.amount" inputmode="decimal" placeholder="es. 120,00" class="field" required /></label>
                </div>
                <p v-if="expense.errors.amount" class="text-sm font-semibold text-danger">{{ expense.errors.amount }}</p>
                <label v-if="fiscal?.hasVat" :class="label"><span class="font-semibold">Aliquota IVA della spesa</span>
                    <select v-model="expense.vat_rate" class="field"><option v-for="o in expenseRateOptions" :key="o.value" :value="o.value">{{ o.label }}</option></select></label>
                <p v-if="grossText(expense.amount, expense.vat_rate)" class="text-sm font-semibold">Totale con IVA: {{ grossText(expense.amount, expense.vat_rate) }}</p>
                <label v-if="fiscal?.hasVat && Number(expense.vat_rate) > 0" :class="label"><span class="font-semibold">IVA detraibile (%)</span>
                    <input v-model="expense.vat_deductible" type="text" inputmode="decimal" class="field max-w-24" placeholder="100" />
                    <span class="text-xs text-muted">Solo per una spesa che serve sia all’attività istituzionale sia a quella commerciale: scrivi la parte commerciale, che si detrae. Vuoto = tutta detraibile. La parte non detraibile diventa costo. Da far controllare al commercialista.</span></label>
                <p v-if="expense.errors.vat_deductible" class="text-sm font-semibold text-danger">{{ expense.errors.vat_deductible }}</p>
                <label :class="label"><span class="font-semibold">Voce</span>
                    <select v-model="expense.category_id" class="field"><option v-for="c in expenseCategories" :key="c.id" :value="c.id">{{ c.name }}</option></select></label>
                <label :class="label"><span class="font-semibold">Da quale conto</span>
                    <select v-model="expense.account_id" class="field"><option v-for="a in openAccounts" :key="a.id" :value="a.id">{{ a.name }}</option></select></label>
                <label :class="label"><span class="font-semibold">Descrizione <span class="font-medium text-muted">(facoltativa)</span></span><input v-model="expense.description" class="field" /></label>
                <label v-if="attachmentsOn" :class="label"><span class="font-semibold">Scontrino o fattura <span class="font-medium text-muted">(facoltativo, PDF o foto)</span></span>
                    <input :key="fileKey" type="file" multiple :accept="attachAccept" class="block w-full text-sm" :disabled="$page.props.demo_uploads_off" @input="expense.files = Array.from($event.target.files ?? [])" />
                    <span v-if="$page.props.demo_uploads_off" class="block text-sm font-semibold text-warn-ink">Nella demo il caricamento dei file è spento.</span></label>
                <div v-if="fundWatch" class="space-y-3 rounded-xl border border-line px-4 py-3 text-sm">
                    <label class="flex items-start gap-2"><input v-model="expense.fund_auto" type="checkbox" class="mt-1" />
                        <span><span class="font-semibold">Attribuzione automatica:</span> il gestionale sceglie da solo a quali fondi va la spesa
                            <span class="block text-muted">Acceso: la spesa si distribuisce tra i fondi con più documentazione da coprire. Spento: scegli tu chi ha anticipato la spesa (anche un socio non volontario) e il fondo: automatico, uno in particolare o «Nessun fondo» per un semplice rimborso. Un volontario resta sempre sui propri fondi.</span></span></label>
                    <template v-if="!expense.fund_auto">
                        <div :class="label"><label for="expense-person" class="block font-semibold">Chi ha anticipato la spesa <span class="font-medium text-muted">(facoltativo)</span></label>
                            <PersonPicker id="expense-person" v-model="expense.person_id" /></div>
                        <label :class="label"><span class="font-semibold">Fondo da coprire</span>
                            <select v-model="expense.fund_choice" class="field">
                                <option value="">Automatico (dai documenti allegati)</option>
                                <option value="none">Nessun fondo</option>
                                <option v-for="f in fundWatch.funds" :key="f.id" :value="f.id">{{ f.label }}</option>
                            </select>
                            <span class="block text-muted">I fondi accantonano i pagamenti dei corsi per rimborsare il volontario. Una spesa documentata di norma si attribuisce da sola, anche ai fondi già liquidati. Qui puoi scegliere il fondo a mano o escludere la spesa.</span></label>
                    </template>
                </div>
                <details class="rounded-xl border border-line px-4 py-3 text-sm">
                    <summary class="cursor-pointer font-semibold">Altre opzioni</summary>
                    <div class="mt-3 space-y-4">
                        <label :class="label"><span class="font-semibold">Documento</span><input v-model="expense.document_ref" placeholder="n. fattura o scontrino" class="field" /></label>
                        <label :class="label"><span class="font-semibold">Modalità di pagamento</span>
                            <select v-model="expense.method" class="field"><option value="">Quella del conto</option><option v-for="m in methods" :key="m.value" :value="m.value">{{ m.label }}</option></select></label>
                        <label v-if="activities.length" :class="label"><span class="font-semibold">Corso o evento</span>
                            <select v-model="expense.activity_id" class="field"><option value="">Nessuna</option><option v-for="a in activities" :key="a.id" :value="a.id">{{ a.name }}</option></select></label>
                    </div>
                </details>
                <p v-if="sheetError(expense)" class="text-sm font-semibold text-danger" role="alert">{{ sheetError(expense) }}</p>
                <button type="submit" class="btn btn-primary btn-block" :disabled="expense.processing">Registra la spesa</button>
            </form>
        </Sheet>

        <!-- Giroconto -->
        <Sheet v-model="showTransfer" title="Giroconto" description="Sposta soldi da un conto all'altro">
            <form class="space-y-4" @submit.prevent="submitTransfer">
                <div class="grid gap-4 sm:grid-cols-2">
                    <label :class="label"><span class="font-semibold">Data</span><input v-model="transfer.date" type="date" class="field" required /></label>
                    <label :class="label"><span class="font-semibold">Importo</span><input v-model="transfer.amount" inputmode="decimal" placeholder="es. 200,00" class="field" required /></label>
                </div>
                <label :class="label"><span class="font-semibold">Da</span>
                    <select v-model="transfer.from_account_id" class="field"><option v-for="a in openAccounts" :key="a.id" :value="a.id">{{ a.name }}</option></select></label>
                <label :class="label"><span class="font-semibold">A</span>
                    <select v-model="transfer.to_account_id" class="field"><option v-for="a in openAccounts" :key="a.id" :value="a.id">{{ a.name }}</option></select></label>
                <label :class="label"><span class="font-semibold">Descrizione <span class="font-medium text-muted">(facoltativa)</span></span><input v-model="transfer.description" class="field" /></label>
                <p v-if="sheetError(transfer)" class="text-sm font-semibold text-danger" role="alert">{{ sheetError(transfer) }}</p>
                <button type="submit" class="btn btn-primary btn-block" :disabled="transfer.processing">Registra il giroconto</button>
            </form>
        </Sheet>
    </AppLayout>
</template>
