<script setup>
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import AppLayout from '../../layouts/AppLayout.vue';
import GestoriEvento from '../../components/GestoriEvento.vue';
import PersonPicker from '../../components/PersonPicker.vue';
import SitoAttivita from '../../components/SitoAttivita.vue';

const props = defineProps({
    activity: Object, resources: Array, blocks: { type: Object, default: () => ({}) }, kinds: Array, billings: Array, years: Array, accounts: Array, methods: Array, canEdit: Boolean, canAccounting: Boolean, fiscal: Object, coins: { type: String, default: null }, refunds: Boolean, funds: Boolean, site: { type: Object, default: null }, shifts: Boolean, cancelDefaultLabel: { type: String, default: '48 ore prima' }, copy: { type: Object, default: null }, sports: { type: Array, default: null }, slots: { type: Object, default: null }, weekly: { type: Array, default: null }, holds: Boolean, eventStaff: { type: Array, default: null },
});

const a = props.activity ?? {};
const today = new Date().toISOString().slice(0, 10);
const form = useForm({
    name: a.name ?? '', kind: a.kind ?? 'course', social_year: a.social_year ?? props.years[0], billing: a.billing ?? 'monthly',
    fee: a.fee ?? '', guest_fee: a.guest_fee ?? '', instructor_person_id: a.instructor_person_id ?? '', fund_mode: a.fund_mode ?? '', fund_value: a.fund_value ?? '', weekdays: a.weekdays ?? [], schedule: (a.schedule ?? []).map((r) => ({ ...r })), slot_minutes: a.slot_minutes ?? 0, slot_mode: a.slot_mode || (a.kind === 'course' ? 'single' : 'seats'), slot_seats: a.slot_seats ?? 1, slot_book: a.slot_book || 'fixed',
    starts_on: a.starts_on ?? '', ends_on: a.ends_on ?? '', location: a.location ?? '', sport: a.sport ?? '', discipline: a.discipline ?? '', notes: a.notes ?? '', price_lists: a.price_lists ?? '', hold_hours: a.hold_hours ?? '',
    with_vat: a.with_vat ?? false, vat_rate: a.vat_rate ?? 0,
    resource: a.resource ?? '', occupy_on_booking: a.occupy_on_booking ?? false, cancellable: a.cancellable ?? false, ticket_qr: a.ticket_qr ?? false, cancel_policy: a.cancel_policy ?? '', move_conflicts: false,
    block_on: a.block_on ?? false, block_with: a.block_with ?? '', block_name: a.block_name ?? '',
    trial_days: a.trial_days ?? 0, credit_price: a.credit_price ?? '', red_days: a.red_days ?? true, first_month: a.first_month ?? 'share',
});
// Cambio di risorsa con sovrapposizioni: o si lascia tutto com'è, o si spostano gli slot occupati sulla risorsa che si libera.
const keepResource = () => { form.resource = a.resource ?? ''; form.clearErrors(); };
const saveMoving = () => { form.move_conflicts = true; save(); form.move_conflicts = false; };
// Il blocco della risorsa per una manifestazione: solo per eventi con prenotazioni, con una risorsa, senza «occupa solo se prenotata».
const canBlock = computed(() => form.kind === 'recurring' && form.resource !== '' && form.resource !== 'none' && !form.occupy_on_booking);
const resourceBlocks = computed(() => props.blocks[form.resource] ?? []);
const pickBlock = () => { form.block_name = resourceBlocks.value.find((b) => b.key === form.block_with)?.label ?? ''; };
const clean = (d) => ({ ...d, ticket_qr: d.kind !== 'course' && d.ticket_qr, cancellable: d.kind === 'recurring' && d.cancellable, cancel_policy: d.kind === 'recurring' && d.cancellable ? d.cancel_policy || null : null, block_on: d.block_on && canBlock.value, block_with: d.block_on && canBlock.value ? d.block_with || null : null, block_name: d.block_on && canBlock.value ? d.block_name || null : null, vat_rate: d.with_vat ? d.vat_rate : null, instructor_person_id: d.instructor_person_id || null, starts_on: d.starts_on || null, ends_on: d.ends_on || null, schedule: props.shifts && d.kind === 'course' ? d.schedule.filter((r) => d.weekdays.includes(r.day)) : undefined, slot_minutes: props.shifts && ['recurring', 'course'].includes(d.kind) ? Number(d.slot_minutes) || 0 : undefined, slot_mode: props.shifts && ['recurring', 'course'].includes(d.kind) && Number(d.slot_minutes) > 0 ? d.slot_mode : undefined, slot_seats: props.shifts && d.kind === 'course' && d.slot_mode === 'seats' ? Number(d.slot_seats) || 1 : undefined, slot_book: props.shifts && d.kind === 'course' && Number(d.slot_minutes) > 0 ? d.slot_book : undefined });
const save = () => (props.activity
    ? form.transform(clean).put(`/gestionale/attivita/${props.activity.id}`, { preserveScroll: true })
    : form.transform(clean).post('/gestionale/attivita'));
const days = ['lun', 'mar', 'mer', 'gio', 'ven', 'sab', 'dom'];
const isCourse = computed(() => form.kind === 'course');
// Orario settimanale (funzione «Orari e turni»): una o più fasce per ogni giorno delle lezioni.
const dayNames = ['lunedì', 'martedì', 'mercoledì', 'giovedì', 'venerdì', 'sabato', 'domenica'];
const checkedDays = computed(() => [...form.weekdays].sort((x, y) => x - y));
const rowsOf = (day) => form.schedule.filter((r) => r.day === day);
const addRow = (day) => { form.schedule.push({ day, start: '', end: '', from: null, until: null }); };
const removeRow = (row) => { form.schedule.splice(form.schedule.indexOf(row), 1); };
// Cambio d'orario da un giorno in poi (piano turni, PR 3): per una fascia del corso, o per le date dell'evento con prenotazioni.
const change = useForm({ index: 0, from: today, start: '', end: '' });
const submitChange = () => change.post(`/gestionale/attivita/${props.activity.id}/orario/cambia`, { preserveScroll: true, onSuccess: () => { change.reset('start', 'end'); form.schedule = (props.activity.schedule ?? []).map((r) => ({ ...r })); } });
const times = useForm({ from: today, weekday: 0, only_start: '', start: '', end: '' });
const submitTimes = () => times.transform((d) => ({ ...d, only_start: d.only_start || null, end: d.end || null }))
    .post(`/gestionale/attivita/${props.activity.id}/date/orario`, { preserveScroll: true, onSuccess: () => times.reset('only_start', 'start', 'end') });
const isBookable = computed(() => form.kind === 'recurring');
// «Dividi in turni le date future» (decisione del 7/12/2026): accendere i turni non divide da sole le date già fatte.
const splitSlots = () => confirm(`Dividere in turni da ${props.activity.slot_minutes} minuti le date future senza prenotazioni?`)
    && router.post(`/gestionale/attivita/${props.activity.id}/date/dividi-in-turni`, {}, { preserveScroll: true });

const dates = useForm({ from: today, to: '', weekly: false, start: '', end: '', end_date: '', confirm_long: false, location: a.location ?? '', capacity: '' });
const submitDates = () => dates.transform((d) => ({ ...d, to: d.weekly ? d.to || null : null, capacity: d.capacity || null, start: d.start || null, end: d.end || null, end_date: d.end_date || null }))
    .post(`/gestionale/attivita/${props.activity.id}/date`, { preserveScroll: true, onSuccess: () => dates.reset('to', 'weekly', 'end_date', 'confirm_long') });
// Elenco date raggruppato per giorno (piano turni, PR 7): gli orari o i turni dello stesso giorno sotto un'unica intestazione.
const dayGroups = computed(() => (props.activity?.sessions ?? []).reduce((out, d) => {
    const last = out[out.length - 1];
    if (last && !d.end_date && !last.items[0].end_date && last.date === d.date) last.items.push(d);
    else out.push({ date: d.date, key: d.id, items: [d] });
    return out;
}, []));
const longDays = computed(() => {
    if (!dates.end_date || dates.end_date <= dates.from) return 0;
    const n = Math.round((Date.parse(dates.end_date) - Date.parse(dates.from)) / 86400000) + 1;
    return n > 7 ? n : 0;
});

const enroll = useForm({ person_id: '', start_month: '', slot: '' });
const submitEnroll = () => enroll.transform((d) => ({ ...d, start_month: d.start_month || null, slot: d.slot || null }))
    .post(`/gestionale/attivita/${props.activity.id}/iscrizioni`, { preserveScroll: true, onSuccess: () => enroll.reset() });
// Prova gratuita: la registra la segreteria a prova fatta; per chi non è socio serve la presa visione dell'avviso sull'assicurazione.
const trial = useForm({ person_id: '', date: today, insurance_ack: false });
const submitTrial = () => trial.post(`/gestionale/attivita/${props.activity.id}/prove`, { preserveScroll: true, onSuccess: () => trial.reset() });
const removeTrial = (t) => window.confirm(`Togliere la prova del ${t.label} di ${t.name}?`) && router.delete(`/gestionale/attivita/${props.activity.id}/prove/${t.id}`, { preserveScroll: true });
const approveRequest = (r) => router.post(`/gestionale/attivita/${props.activity.id}/richieste/${r.id}/approva`, {}, { preserveScroll: true });
const approveGroup = (g) => router.post(`/gestionale/attivita/${props.activity.id}/richieste/gruppo/${g}/approva`, {}, { preserveScroll: true });
const rejectRequest = (r) => window.confirm(`Rifiutare la richiesta di ${r.name}? Chi l'ha fatta riceve un'email.`) && router.post(`/gestionale/attivita/${props.activity.id}/richieste/${r.id}/rifiuta`, {}, { preserveScroll: true });
const payCoins = (e, c) => window.confirm(c.confirm) && router.post('/gestionale/crediti/mese', { activity_id: props.activity.id, person_id: e.person_id, payer_id: e.person_id, month: c.month }, { preserveScroll: true });
// Date delle lezioni: una lezione aperta alla volta, con motivo e avviso agli iscritti.
const lessonOpen = ref(null);
const lessonForm = useForm({ date: '', note: '', notify: true, following: false, new_date: '', new_start: '', new_end: '' });
const openLesson = (d) => { lessonOpen.value = d; lessonForm.reset(); lessonForm.date = d; };
const cancelLesson = (following) => { lessonForm.following = following; lessonForm.post(`/gestionale/attivita/${props.activity.id}/lezioni/annulla`, { preserveScroll: true, onSuccess: () => { lessonOpen.value = null; } }); };
const moveLesson = () => lessonForm.post(`/gestionale/attivita/${props.activity.id}/lezioni/sposta`, { preserveScroll: true, onSuccess: () => { lessonOpen.value = null; } });
const keepLesson = (r) => router.post(`/gestionale/attivita/${props.activity.id}/lezioni/tieni`, { date: r.date }, { preserveScroll: true });
const makeupDate = ref({});
const setMakeup = (c) => router.post(`/gestionale/attivita/${props.activity.id}/a-favore/${c.id}/recupero`, { date: makeupDate.value[c.id] }, { preserveScroll: true });
const clearMakeup = (c) => router.delete(`/gestionale/attivita/${props.activity.id}/a-favore/${c.id}/recupero`, { preserveScroll: true });
const refund = useForm({ account_id: props.accounts?.[0]?.id ?? '', date: new Date().toISOString().slice(0, 10), method: '' });
const refundCredit = (c) => confirm('Registrare la restituzione in prima nota?') && refund.post(`/gestionale/attivita/${props.activity.id}/a-favore/${c.id}/restituisci`, { preserveScroll: true });
const recalcMonth = (m) => confirm('Rifare le lezioni di questo mese con il calendario di adesso? Cambia il dovuto degli iscritti.') && router.post(`/gestionale/attivita/${props.activity.id}/mesi/${m.month}/ricalcola`, {}, { preserveScroll: true });
const restoreLesson = (c) => router.delete(`/gestionale/attivita/${props.activity.id}/lezioni/${c.id}`, { preserveScroll: true });
const dayLabel = (d) => new Date(`${d}T00:00`).toLocaleDateString('it-IT', { weekday: 'long', day: 'numeric', month: 'long' });
const shortDay = (d) => new Date(`${d}T00:00`).toLocaleDateString('it-IT');
// Corsi a turno fisso (PR 5): il turno di un iscritto da un giorno in poi.
const slotFor = ref(null);
const slotForm = useForm({ slot: '', from: today });
const startSlot = (e) => { slotFor.value = e.person_id; slotForm.reset(); slotForm.clearErrors(); };
const submitSlot = () => slotForm.post(`/gestionale/attivita/${props.activity.id}/iscrizioni/${slotFor.value}/turno`, { preserveScroll: true, onSuccess: () => { slotFor.value = null; } });
// Variante del contributo e nota di un iscritto (corsi con varianti, come il plugin).
const priceFor = ref(null);
const priceForm = useForm({ price_list: '', fee_note: '' });
const startPrice = (e) => { priceFor.value = e.person_id; priceForm.price_list = e.price_list ?? ''; priceForm.fee_note = e.fee_note ?? ''; priceForm.clearErrors(); };
const submitPrice = () => priceForm.post(`/gestionale/attivita/${props.activity.id}/iscrizioni/${priceFor.value}/contributo`, { preserveScroll: true, onSuccess: () => { priceFor.value = null; } });
// Corsi con il turno da prenotare (PR 6): la segreteria prenota, cambia o toglie il turno di una lezione per un iscritto.
const weeklyForm = useForm({ person: '', date: '', start: '' });
const weeklyPeople = computed(() => (props.activity?.enrollments ?? []).filter((e) => e.active));
const submitWeekly = (l) => { weeklyForm.date = l.date; weeklyForm.transform((d) => ({ date: d.date, start: d.start })).post(`/gestionale/attivita/${props.activity.id}/iscrizioni/${weeklyForm.person}/turno/lezione`, { preserveScroll: true, onSuccess: () => weeklyForm.reset() }); };
const unbookWeekly = (l, b) => confirm(`Togliere il turno di ${b.name} del ${l.label}?`) && router.post(`/gestionale/attivita/${props.activity.id}/iscrizioni/${b.person_id}/turno/lezione`, { date: l.date, start: '' }, { preserveScroll: true });
const weeklyFor = ref(null);
const unenroll = (e) => window.confirm(`Chiudere l'iscrizione di ${e.name ?? 'questa persona'}? I pagamenti già registrati restano in prima nota.`) && router.post(`/gestionale/attivita/${props.activity.id}/iscrizioni/${e.person_id}/chiudi`, {}, { preserveScroll: true });

const paying = ref(null);
const pay = useForm({ person_id: '', account_id: props.accounts[0]?.id ?? '', date: today, months: [], amount: '', method: '' });
const startPay = (e) => {
    paying.value = e.person_id;
    pay.person_id = e.person_id;
    pay.months = props.activity.monthly ? e.unpaid.slice(0, 1) : [];
    pay.amount = '';
};
const submitPay = () => pay.transform((d) => ({ ...d, amount: d.amount || null, method: d.method || null }))
    .post(`/gestionale/attivita/${props.activity.id}/incassi`, { preserveScroll: true, onSuccess: () => { paying.value = null; } });

const spend = useForm({ account_id: props.accounts[0]?.id ?? '', date: today, amount: '', description: '', method: '', document_ref: '' });
const submitSpend = () => spend.transform((d) => ({ ...d, method: d.method || null }))
    .post(`/gestionale/attivita/${props.activity.id}/spese`, { preserveScroll: true, onSuccess: () => spend.reset('amount', 'description', 'document_ref') });
const archive = (archived) => router.post(`/gestionale/attivita/${props.activity.id}/archivia`, { archived }, { preserveScroll: true });
// «Riproponi»: nuova edizione con gli stessi dati (corsi: nuovo anno delle attività; eventi: nuova data).
const copyForm = useForm({ name: a.name ?? '', social_year: props.copy?.year ?? '', starts_on: '', ends_on: '', date: props.copy?.date ?? '' });
const submitCopy = () => copyForm.transform((d) => (a.kind === 'course'
    ? { name: d.name, social_year: d.social_year, starts_on: d.starts_on || null, ends_on: d.ends_on || null }
    : { name: d.name, date: d.date })).post(`/gestionale/attivita/${props.activity.id}/riproponi`);
const monthLabel = (m) => props.activity.months.find((x) => x.value === m)?.label ?? m;

const field = 'field';
const label = 'space-y-1 text-sm';
</script>

<template>
    <Head :title="activity ? activity.name : 'Nuovo corso o evento'" />
    <AppLayout>
        <p class="mb-2 text-sm"><Link href="/gestionale/attivita" class="text-accent hover:underline">← Corsi ed eventi</Link></p>
        <div class="mb-4 flex flex-wrap items-center gap-3">
            <h1 class="text-2xl font-bold">{{ activity ? activity.name : 'Nuovo corso o evento' }}</h1>
            <span v-if="activity?.archived" class="rounded bg-surface px-2 py-0.5 text-sm">archiviata</span>
        </div>

        <section v-if="activity" class="mb-6 grid gap-3 sm:grid-cols-3" aria-label="Rendiconto del corso o evento">
            <div class="card p-4"><p class="text-sm text-muted">Entrate</p><p class="text-xl font-bold tabular-nums">{{ activity.totals.income }}</p></div>
            <div class="card p-4"><p class="text-sm text-muted">Uscite</p><p class="text-xl font-bold tabular-nums">{{ activity.totals.expense }}</p></div>
            <div class="card p-4"><p class="text-sm text-muted">Risultato</p><p class="text-xl font-bold tabular-nums" :class="activity.totals.negative ? 'text-danger' : ''">{{ activity.totals.balance }}</p></div>
        </section>

        <form class="card p-4 sm:p-5" @submit.prevent="save">
            <fieldset :disabled="!canEdit" class="grid gap-4 sm:grid-cols-3">
                <label :class="[label, 'sm:col-span-2']"><span class="font-semibold">Nome</span><input v-model="form.name" :class="field" required maxlength="160" /></label>
                <label :class="label"><span class="font-semibold">Anno delle attività</span><select v-model="form.social_year" :class="field"><option v-for="y in years" :key="y" :value="y">{{ y }}</option></select></label>
                <label :class="label"><span class="font-semibold">Tipo</span><select v-model="form.kind" :class="field"><option v-for="k in kinds" :key="k.value" :value="k.value">{{ k.label }}</option></select></label>
                <label v-if="isCourse" :class="label"><span class="font-semibold">Contributo</span><select v-model="form.billing" :class="field"><option v-for="b in billings" :key="b.value" :value="b.value">{{ b.label }}</option></select></label>
                <label :class="label"><span class="font-semibold">Importo per i soci</span><input v-model="form.fee" inputmode="decimal" placeholder="0 = gratuita" :class="field" /></label>
                <label :class="label"><span class="font-semibold">Importo per gli ospiti</span><input v-model="form.guest_fee" inputmode="decimal" placeholder="vuoto = come i soci" :class="field" /></label>
                <label v-if="coins" :class="label"><span class="font-semibold">{{ coins }}</span><input v-model.number="form.credit_price" type="number" min="0" max="100000" :class="field" />
                    <span class="block text-xs text-muted">Vuoto o 0 = non si paga in {{ coins }}. Con un valore l'attività compare nell'incasso dal vivo dello staff e l'importo si compila da solo.<template v-if="form.billing === 'lessons'"> Nei corsi a lezioni è il prezzo di una lezione: il mese costa questo per le lezioni del mese.</template></span></label>
                <label v-if="isCourse" :class="[label, 'sm:col-span-2']"><span class="flex items-center gap-2 font-semibold"><input v-model="form.red_days" type="checkbox" /> Nessuna lezione nei giorni festivi e di chiusura</span>
                    <span class="block text-xs text-muted">Festività nazionali, patrono e chiusure (Corsi ed eventi, Giorni senza lezioni). Vale per le lezioni settimanali: le lezioni con le presenze già segnate restano. La scelta vale da oggi in poi: le lezioni già passate non cambiano.</span></label>
                <label v-if="isCourse" :class="label"><span class="font-semibold">Giorni di prova gratuiti</span><input v-model.number="form.trial_days" type="number" min="0" max="30" :class="field" /><span class="block text-xs text-muted">0 = nessuna prova</span></label>
                <p v-if="isCourse && form.billing === 'lessons'" class="text-xs text-muted sm:col-span-2">A lezioni effettive: il contributo indicato (anche per ospiti e varianti) è quello di una lezione; ogni mese si paga in anticipo per le lezioni previste, quindi i mesi con più lezioni costano di più. Le lezioni del mese si fissano al primo incasso o il giorno 1.</p>
                <label v-if="isCourse && form.billing === 'monthly'" :class="[label, 'sm:col-span-2']"><span class="font-semibold">Chi si iscrive a mese iniziato</span>
                    <select v-model="form.first_month" :class="field"><option value="share">paga in proporzione alle lezioni che restano</option><option value="full">paga il mese intero</option></select></label>
                <p v-if="activity?.vat_warning" class="font-semibold text-danger sm:col-span-3" role="alert">{{ activity.vat_warning }}</p>
                <div v-if="fiscal?.hasVat" :class="[label, 'sm:col-span-3']">
                    <label class="flex items-center gap-2"><input v-model="form.with_vat" type="checkbox" /> <span class="font-semibold">Con IVA</span></label>
                    <span v-if="!form.with_vat" class="text-muted">Senza la spunta, gli incassi di questa attività si registrano come «Fuori campo IVA».</span>
                    <select v-if="form.with_vat" v-model.number="form.vat_rate" :class="field">
                        <option :value="0">IVA esente</option>
                        <option v-for="r in fiscal.rates" :key="r" :value="r">IVA {{ r }}%</option>
                    </select>
                    <span v-if="form.errors.vat_rate || form.errors.with_vat" class="block font-semibold text-danger" role="alert">{{ form.errors.vat_rate || form.errors.with_vat }}</span>
                    <span v-if="form.with_vat && !fiscal.includesVat && form.vat_rate > 0" class="text-muted">Gli importi che scrivi sono senza IVA: chi paga vede l'importo con l'IVA aggiunta.</span>
                    <span v-else-if="form.with_vat" class="text-muted">Gli importi che scrivi sono finali, con l'IVA compresa.</span>
                </div>
                <label v-if="!isBookable" :class="label"><span class="font-semibold">{{ isCourse ? 'Inizio' : 'Data' }}</span><input v-model="form.starts_on" type="date" :class="field" :required="!isCourse" /></label>
                <label v-if="isCourse" :class="label"><span class="font-semibold">Fine</span><input v-model="form.ends_on" type="date" :class="field" /></label>
                <div v-if="isCourse" :class="[label, 'sm:col-span-2']">
                    <span class="font-semibold">Giorni delle lezioni</span>
                    <div class="flex flex-wrap gap-3 pt-1"><label v-for="(d, i) in days" :key="d" class="flex items-center gap-1"><input v-model="form.weekdays" type="checkbox" :value="i + 1" /> {{ d }}</label></div>
                    <span class="text-muted">La mensilità di un mese è dovuta dalla sua prima lezione.</span>
                </div>
                <div v-if="isCourse && shifts" :class="[label, 'sm:col-span-2']">
                    <span class="font-semibold">Orario delle lezioni</span>
                    <span v-if="!checkedDays.length" class="text-muted">Scegli prima i giorni delle lezioni.</span>
                    <div v-for="day in checkedDays" :key="day" class="flex flex-wrap items-center gap-2 pt-1">
                        <span class="w-24">{{ dayNames[day - 1] }}</span>
                        <span v-for="(row, i) in rowsOf(day)" :key="i" class="flex items-center gap-1">
                            <input v-model="row.start" type="time" :class="field" :aria-label="`Inizio ${dayNames[day - 1]}`" />
                            <span>–</span>
                            <input v-model="row.end" type="time" :class="field" :aria-label="`Fine ${dayNames[day - 1]}`" />
                            <span v-if="row.from || row.until" class="text-muted">{{ row.from ? `dal ${row.from.split('-').reverse().join('/')}` : '' }} {{ row.until ? `al ${row.until.split('-').reverse().join('/')}` : '' }}</span>
                            <button type="button" class="text-muted underline" @click="removeRow(row)">togli</button>
                        </span>
                        <button type="button" class="underline" @click="addRow(day)">{{ rowsOf(day).length ? '+ altra fascia' : '+ orario' }}</button>
                    </div>
                    <span v-if="form.errors.schedule" class="text-danger">{{ form.errors.schedule }}</span>
                    <span v-else-if="activity?.schedule_label" class="text-muted">Ora: {{ activity.schedule_label }}.</span>
                    <div v-if="activity && (activity.schedule ?? []).length && canEdit" class="mt-2 flex flex-wrap items-end gap-2 rounded-lg border border-line p-3">
                        <span class="w-full font-semibold">Cambia l'orario da un giorno in poi</span>
                        <select v-model="change.index" :class="field" aria-label="Fascia da cambiare"><option v-for="(r, i) in activity.schedule" :key="i" :value="i">{{ dayNames[r.day - 1] }} {{ r.start }}–{{ r.end }}{{ r.from ? ` dal ${r.from.split('-').reverse().join('/')}` : '' }}{{ r.until ? ` al ${r.until.split('-').reverse().join('/')}` : '' }}</option></select>
                        <label class="flex flex-col gap-1"><span>Dal</span><input v-model="change.from" type="date" :class="field" /></label>
                        <input v-model="change.start" type="time" :class="field" aria-label="Nuovo inizio" /><span>–</span><input v-model="change.end" type="time" :class="field" aria-label="Nuova fine" />
                        <button type="button" class="btn btn-secondary" :disabled="change.processing" @click="submitChange">Cambia</button>
                        <span v-if="change.errors.ledger" class="w-full text-danger">{{ change.errors.ledger }}</span>
                        <span class="w-full text-xs text-muted">Fino al giorno prima resta l'orario di prima. Le lezioni spostate o annullate a mano restano come sono.</span>
                    </div>
                </div>
                <label :class="label"><span class="font-semibold">Luogo</span><input v-model="form.location" :class="field" maxlength="190" /></label>
                <template v-if="sports">
                    <label :class="label"><span class="font-semibold">Sport</span>
                        <select v-model="form.sport" :class="field">
                            <option value="">Nessuno</option>
                            <option v-if="form.sport && !sports.includes(form.sport)" :value="form.sport">{{ form.sport }}</option>
                            <option v-for="s in sports" :key="s" :value="s">{{ s }}</option>
                        </select>
                    </label>
                    <label :class="label"><span class="font-semibold">Disciplina</span><input v-model="form.discipline" :class="field" maxlength="120" /></label>
                </template>
                <div :class="[label, 'sm:col-span-2']">
                    <label class="flex flex-col gap-1"><span class="font-semibold">Risorsa occupata</span>
                        <select v-model="form.resource" :class="field" required>
                            <option value="" disabled>Scegli…</option>
                            <option value="none">Nessuna (fuori sede)</option>
                            <option v-for="r in resources" :key="r.id" :value="r.id">{{ r.name }}</option>
                        </select></label>
                    <span class="text-muted">Serve a sapere quando la risorsa è libera: più attività sulla stessa risorsa ne condividono il calendario.</span>
                    <span v-if="form.errors.resource" class="text-danger">{{ form.errors.resource }}</span>
                    <div v-if="form.errors.resource && form.errors.resource_movable !== undefined" class="flex flex-wrap gap-3 pt-1">
                        <button type="button" class="btn" @click="keepResource">Lascia tutto invariato</button>
                        <button v-if="form.errors.resource_movable === '1'" type="button" class="btn btn-primary" @click="saveMoving">Sposta le fasce occupate sulla risorsa che si libera</button>
                        <span v-if="form.errors.resource_movable === '1'" class="text-muted basis-full">Si spostano solo le prenotazioni e le attività future; i blocchi della risorsa restano dove sono. Un'attività che si sovrappone passa per intero sulla risorsa di prima.</span>
                        <span v-else class="text-muted basis-full">Con un blocco della risorsa in mezzo non si può spostare: togli il blocco o lascia tutto invariato.</span>
                    </div>
                </div>
                <label :class="label"><span class="flex items-center gap-2"><input v-model="form.occupy_on_booking" type="checkbox" /> <span class="font-semibold">Occupa la risorsa solo se prenotata</span></span>
                    <span class="text-muted">Le date senza prenotazioni lasciano libera la risorsa; una prenotazione su una fascia occupata altrove viene rifiutata.</span></label>
                <div v-if="canBlock" :class="[label, 'sm:col-span-2']">
                    <label class="flex items-center gap-2"><input v-model="form.block_on" type="checkbox" /> <span class="font-semibold">Tieni la risorsa occupata dal primo all'ultimo giorno, senza interruzioni</span></label>
                    <span class="block text-muted">Nessuno potrà prenotarla in quel periodo, nemmeno tra un evento e l'altro. Se sposti, accorci o annulli le date, il blocco si adegua da solo. Dura al massimo 31 giorni e non si usa con gli eventi ricorrenti.</span>
                    <div v-if="form.block_on" class="grid gap-3 pt-2 sm:grid-cols-2">
                        <label class="flex flex-col gap-1"><span class="font-semibold">Condividi il blocco con</span>
                            <select v-model="form.block_with" :class="field" @change="pickBlock">
                                <option value="">Nessuno: blocco nuovo</option>
                                <option v-for="b in resourceBlocks" :key="b.key" :value="b.key">{{ b.label }}</option>
                            </select></label>
                        <label class="flex flex-col gap-1"><span class="font-semibold">Nome del blocco</span>
                            <input v-model="form.block_name" :class="field" maxlength="120" placeholder="Regata di giugno" /></label>
                    </div>
                </div>
                <div :class="[label, 'sm:col-span-2']"><label for="instructor" class="font-semibold">Referente (socio volontario)</label>
                    <p v-if="activity?.instructor_name && form.instructor_person_id === activity.instructor_person_id" class="text-muted">{{ activity.instructor_name }} <button v-if="canEdit" type="button" class="ml-2 text-danger hover:underline" @click="form.instructor_person_id = ''">togli</button></p>
                    <PersonPicker v-else id="instructor" v-model="form.instructor_person_id" />
                </div>
                <div v-if="funds" :class="[label, 'sm:col-span-3']"><span class="font-semibold">Parte per il rimborso</span>
                    <div class="flex flex-wrap items-center gap-2">
                        <select v-model="form.fund_mode" :class="field" class="w-auto" aria-label="Parte per il rimborso">
                            <option value="">Nessun accantonamento</option><option value="fixed">Importo fisso per ogni pagamento</option><option value="percent">Percentuale di ogni pagamento</option>
                        </select>
                        <template v-if="form.fund_mode"><input v-model="form.fund_value" :class="field" class="w-28" inputmode="decimal" aria-label="Valore della parte per il rimborso" /><span>{{ form.fund_mode === 'percent' ? '%' : '€' }}</span></template>
                    </div>
                    <span class="block text-xs text-muted">Una parte di ogni pagamento ricevuto va nel fondo «Rimborso (volontario) — (attività)». Il pagamento entra comunque nella cassa o nel conto usato: la parte accantonata si sottrae dalla disponibilità reale, finché non chiudi il fondo registrando il rimborso. Serve indicare il referente.</span>
                </div>
                <div v-if="(isBookable || isCourse) && shifts" :class="[label, 'sm:col-span-3']">
                    <span class="font-semibold">Turni</span>
                    <div class="flex flex-wrap items-end gap-2">
                        <label class="flex flex-col gap-1"><span>Durata di un turno (minuti)</span><input v-model.number="form.slot_minutes" type="number" min="0" max="720" step="5" :class="field" /></label>
                        <label v-if="form.slot_minutes > 0" class="flex flex-col gap-1"><span>{{ isCourse ? 'Chi sta in un turno' : 'Prenotazione' }}</span>
                            <select v-model="form.slot_mode" :class="field"><option value="seats">posti per turno</option><option value="single">{{ isCourse ? 'un turno, una iscrizione' : 'un turno, una prenotazione' }}</option></select></label>
                        <label v-if="isCourse && form.slot_minutes > 0 && form.slot_mode === 'seats'" class="flex flex-col gap-1"><span>Posti per turno</span><input v-model.number="form.slot_seats" type="number" min="1" max="500" :class="field" /></label>
                        <label v-if="isCourse && form.slot_minutes > 0" class="flex flex-col gap-1"><span>Come si sceglie il turno</span>
                            <select v-model="form.slot_book" :class="field"><option value="fixed">fisso, ogni settimana</option><option value="weekly">da prenotare a ogni lezione</option></select></label>
                    </div>
                    <span v-if="isCourse && form.slot_book === 'weekly'" class="text-muted">0 = senza turni. Con i turni ogni lezione dell'orario si divide in turni e gli iscritti prenotano il turno di ogni lezione (dall'area soci o in segreteria), fino al giorno della lezione. «Un turno, una iscrizione»: il turno è di una persona sola. Il contributo resta quello del corso.</span>
                    <span v-else-if="isCourse" class="text-muted">0 = senza turni. Con i turni ogni lezione dell'orario si divide in turni e ogni iscritto ha lo stesso turno ogni settimana: lo sceglie all'iscrizione (anche dall'area soci) e si cambia da un giorno in poi. «Un turno, una iscrizione»: il turno è di una persona o delle persone iscritte insieme. Il contributo resta quello del corso.</span>
                    <span v-else class="text-muted">0 = senza turni. Con i turni, aggiungendo le date l'orario di ogni giorno si divide in turni da prenotare uno per uno. «Un turno, una prenotazione»: il turno è di chi lo prenota (con le persone che prenota insieme).</span>
                    <span v-if="form.errors.slot_minutes" class="text-danger">{{ form.errors.slot_minutes }}</span>
                </div>
                <label v-if="isBookable || isCourse" :class="[label, 'sm:col-span-3']"><span class="font-semibold">{{ isCourse ? 'Varianti del contributo' : 'Listini' }}</span>
                    <textarea v-model="form.price_lists" rows="2" :class="field" :placeholder="isCourse ? 'Secondo corso 45,00\nFamiglia 40,00' : 'Ingresso singolo 10,00\nPacchetto da 5 ingressi 40 x5'" />
                    <span v-if="isCourse" class="text-muted">Facoltative, una per riga: nome e importo per ogni periodo di pagamento (per esempio «Secondo corso», «Famiglia»). La variante la assegna la segreteria al singolo iscritto, dall'elenco degli iscritti; senza variante vale la quota base.</span>
                    <span v-else class="text-muted">Facoltativi, uno per riga: nome e prezzo. Per un pacchetto di ingressi aggiungi «x» e il numero di ingressi. Senza listino vale l'importo per i soci o per gli ospiti.</span>
                    <span v-if="form.errors.price_lists" class="text-danger">{{ form.errors.price_lists }}</span></label>
                <div v-if="isBookable" :class="[label, 'sm:col-span-3']">
                    <label class="flex items-center gap-2"><input v-model="form.ticket_qr" type="checkbox" /> <span class="font-semibold">Biglietto QR per ogni prenotazione</span></label>
                    <span class="block text-muted">Il socio vede il QR nella sua area; la segreteria lo legge da «Ingresso con il biglietto» e registra l'ingresso come presenza.</span>
                </div>
                <label v-if="holds && isBookable" :class="[label, 'sm:col-span-3']"><span class="font-semibold">Ore per pagare, poi il posto si libera</span>
                    <input v-model="form.hold_hours" type="number" min="0" max="720" :class="field" placeholder="mai" />
                    <span class="text-muted">Per le date con i posti limitati e un contributo: chi prenota e non versa nulla entro queste ore perde il posto, che passa al primo della lista d'attesa (gli scrive un'email). Non si libera mai un posto già pagato anche in parte, con un pagamento online in corso, con l'ingresso registrato o per una data passata. Vuoto o 0 = mai.</span>
                    <span v-if="form.errors.hold_hours" class="text-danger">{{ form.errors.hold_hours }}</span></label>
                <div v-if="isBookable" :class="[label, 'sm:col-span-3']">
                    <label class="flex items-center gap-2"><input v-model="form.cancellable" type="checkbox" /> <span class="font-semibold">Il socio può annullare o cambiare data da solo anche se è a pagamento</span></label>
                    <span class="block text-muted">Le prenotazioni gratuite si annullano sempre fino all'inizio. Senza questa scelta, per quelle a pagamento il socio scrive alla segreteria.</span>
                    <label v-if="form.cancellable" class="mt-2 flex flex-col gap-1 sm:w-64"><span class="font-semibold">Fino a</span>
                        <select v-model="form.cancel_policy" :class="field"><option value="">Predefinito dell'associazione ({{ cancelDefaultLabel.toLowerCase() }})</option><option value="24h">24 ore prima</option><option value="48h">48 ore prima</option><option value="7d">Una settimana prima</option></select></label>
                </div>
                <label :class="[label, 'sm:col-span-3']"><span class="font-semibold">Note</span><textarea v-model="form.notes" rows="2" :class="field" maxlength="2000" /></label>
            </fieldset>
            <div v-if="canEdit" class="mt-4 flex flex-wrap gap-3">
                <button type="submit" class="btn btn-primary" :disabled="form.processing">{{ activity ? 'Salva' : 'Crea il corso o evento' }}</button>
                <button v-if="activity" type="button" class="btn btn-secondary" @click="archive(!activity.archived)">{{ activity.archived ? 'Riattiva' : 'Archivia' }}</button>
                <Link v-if="activity && !activity.archived && refunds && canEdit" :href="`/gestionale/attivita/${activity.id}/annulla-attivita`" class="btn btn-danger">Annulla l'attività</Link>
            </div>
        </form>

        <section v-if="activity && copy && canEdit" class="mt-6 card p-4 sm:p-5" aria-labelledby="copy-title">
            <h2 id="copy-title" class="mb-1 text-lg font-bold">Riproponi</h2>
            <p class="mb-3 text-sm text-muted">Crea una nuova edizione con gli stessi dati (contributi, listini, referente, regole, luogo, risorsa e orario). Iscrizioni, prenotazioni e incassi non si copiano: la nuova attività parte vuota.</p>
            <form class="grid gap-3 sm:grid-cols-3" @submit.prevent="submitCopy">
                <label :class="label"><span class="font-semibold">Nome</span><input v-model="copyForm.name" :class="field" maxlength="160" /></label>
                <template v-if="activity.kind === 'course'">
                    <label :class="label"><span class="font-semibold">Anno delle attività</span>
                        <select v-model="copyForm.social_year" :class="field" required><option v-for="y in props.copy.years" :key="y" :value="y">{{ y }}{{ y === activity.social_year ? ' (stesso anno)' : '' }}</option></select></label>
                    <div :class="label"><span class="font-semibold">Dal / al</span>
                        <div class="flex gap-2"><input v-model="copyForm.starts_on" type="date" :class="field" aria-label="Dal" /><input v-model="copyForm.ends_on" type="date" :class="field" aria-label="Al" /></div>
                        <span class="text-muted">Vuoti: le date di prima, spostate di settimane intere (stessi giorni della settimana).</span></div>
                </template>
                <label v-else :class="label"><span class="font-semibold">{{ activity.kind === 'event' ? 'Nuova data' : 'Nuova prima data' }}</span><input v-model="copyForm.date" type="date" :class="field" required />
                    <span v-if="activity.kind === 'recurring'" class="text-muted">Le altre date si spostano dello stesso numero di giorni.</span></label>
                <div class="sm:col-span-3">
                    <span v-if="copyForm.errors.ledger" class="mb-2 block text-danger">{{ copyForm.errors.ledger }}</span>
                    <button type="submit" class="btn btn-primary" :disabled="copyForm.processing">Riproponi</button>
                </div>
            </form>
        </section>

        <SitoAttivita v-if="activity && site" :activity-id="activity.id" :site="site" />

        <p v-if="activity" class="mt-4 flex flex-wrap gap-4 text-sm">
            <Link :href="`/gestionale/attivita/${activity.id}/presenze`" class="font-semibold text-accent hover:underline">Registro presenze</Link>
            <Link :href="`/gestionale/attivita/${activity.id}/attestati`" class="font-semibold text-accent hover:underline">Attestati</Link>
            <Link href="/gestionale/calendario" class="font-semibold text-accent hover:underline">Calendario</Link>
        </p>

        <section v-if="activity && activity.bookable && activity.packages.length" class="mt-6 card p-4 sm:p-5" aria-labelledby="packs-title">
            <h2 id="packs-title" class="mb-1 text-lg font-bold">Pacchetti di ingressi da usare</h2>
            <p class="mb-3 text-sm text-muted">Per scalare un ingresso, prenota la persona a una data scegliendo «Un ingresso dal pacchetto già pagato».</p>
            <ul class="divide-y divide-line text-sm">
                <li v-for="p in activity.packages" :key="p.id" class="flex flex-wrap items-center gap-3 py-2">
                    <Link :href="`/gestionale/soci/${p.person_id}`" class="font-semibold text-accent hover:underline">{{ p.name }}</Link>
                    <span class="text-muted">{{ p.label }}</span>
                    <span class="rounded bg-surface px-2 py-0.5">{{ p.left }} {{ p.left === 1 ? 'ingresso rimasto' : 'ingressi rimasti' }} su {{ p.entries }}</span>
                </li>
            </ul>
        </section>

        <section v-if="activity && activity.bookable" class="mt-6 card p-4 sm:p-5" aria-labelledby="dates-title">
            <h2 id="dates-title" class="mb-3 text-lg font-bold">Date</h2>
            <p v-if="!activity.sessions.length" class="mb-3 text-sm text-muted">Nessuna data: aggiungi la prima.</p>
            <ul class="divide-y divide-line text-sm">
                <template v-for="g in dayGroups" :key="g.key">
                <li v-if="g.items.length > 1" class="pb-1 pt-3 font-semibold first-letter:uppercase">{{ g.items[0].label }} <span class="font-normal text-muted">· {{ g.items.length }} {{ activity.slot_minutes ? 'turni' : 'orari' }}</span></li>
                <li v-for="d in g.items" :key="d.id" class="flex flex-wrap items-center gap-3 py-2" :class="[d.cancelled ? 'text-muted line-through' : '', g.items.length > 1 ? 'border-t-0 pl-4' : '']">
                    <Link :href="`/gestionale/attivita/date/${d.id}`" class="font-semibold text-accent hover:underline"><template v-if="g.items.length === 1">{{ d.label }}<template v-if="d.start"> · </template></template><template v-if="d.start">{{ d.start }}<template v-if="d.end">–{{ d.end }}</template></template><template v-else-if="g.items.length > 1">senza orario</template></Link>
                    <span v-if="d.location" class="text-muted">{{ d.location }}</span>
                    <span v-if="!d.cancelled" :class="['rounded px-2 py-0.5', d.free === 0 ? 'bg-danger/15 text-danger' : 'bg-surface']">{{ d.taken }} {{ d.taken === 1 ? 'prenotato' : 'prenotati' }}<template v-if="d.capacity"> su {{ d.capacity }}</template></span>
                    <span v-if="d.waiting" class="text-muted">{{ d.waiting }} in attesa</span>
                    <span v-if="d.cancelled">annullata</span>
                    <span v-else-if="d.ongoing" class="rounded bg-salvia/15 px-2 py-0.5 font-semibold">In corso</span>
                </li>
                </template>
            </ul>
            <form v-if="canEdit && !activity.archived" class="mt-4 grid gap-3 rounded-lg border border-line p-3 sm:grid-cols-4" @submit.prevent="submitDates">
                <label :class="label"><span class="font-semibold">Data</span><input v-model="dates.from" type="date" :class="field" required /></label>
                <label class="flex items-center gap-2 self-end pb-2 text-sm"><input v-model="dates.weekly" type="checkbox" /> ogni settimana</label>
                <label v-if="dates.weekly" :class="label"><span class="font-semibold">Fino al</span><input v-model="dates.to" type="date" :class="field" required /></label>
                <label :class="label"><span class="font-semibold">Ultimo giorno, se dura più giorni</span><input v-model="dates.end_date" type="date" :min="dates.from" :class="field" />
                    <span class="block text-xs text-muted">Vuoto = un giorno solo.</span></label>
                <label v-if="longDays" class="flex items-center gap-2 self-end pb-2 text-sm sm:col-span-2"><input v-model="dates.confirm_long" type="checkbox" /> Confermo: questa data dura {{ longDays }} giorni.</label>
                <label :class="label"><span class="font-semibold">Dalle</span><input v-model="dates.start" type="time" :class="field" /></label>
                <label :class="label"><span class="font-semibold">Alle</span><input v-model="dates.end" type="time" :class="field" /></label>
                <label :class="label"><span class="font-semibold">Posti</span><input v-model="dates.capacity" type="number" min="1" :class="field" placeholder="senza limite" /></label>
                <label :class="[label, 'sm:col-span-2']"><span class="font-semibold">Luogo</span><input v-model="dates.location" :class="field" maxlength="190" /></label>
                <div class="sm:col-span-4"><button type="submit" class="btn btn-primary" :disabled="dates.processing">Aggiungi {{ dates.weekly ? 'le date' : 'la data' }}</button></div>
            </form>
            <form v-if="shifts && canEdit && !activity.archived && activity.sessions.length" class="mt-4 grid gap-3 rounded-lg border border-line p-3 sm:grid-cols-4" @submit.prevent="submitTimes">
                <p class="text-sm font-semibold sm:col-span-4">Cambia l'orario da un giorno in poi</p>
                <label :class="label"><span class="font-semibold">Dal</span><input v-model="times.from" type="date" :class="field" required /></label>
                <label :class="label"><span class="font-semibold">Giorno</span><select v-model="times.weekday" :class="field"><option :value="0">tutti</option><option v-for="(d, i) in dayNames" :key="d" :value="i + 1">{{ d }}</option></select></label>
                <label v-if="!activity.slot_minutes" :class="label"><span class="font-semibold">Solo le date delle ore</span><input v-model="times.only_start" type="time" :class="field" /><span class="block text-xs text-muted">Vuoto = tutte.</span></label>
                <div :class="label"><span class="font-semibold">Nuovo orario</span><div class="flex gap-2"><input v-model="times.start" type="time" :class="field" required aria-label="Dalle" /><input v-model="times.end" type="time" :class="field" aria-label="Alle" /></div></div>
                <div class="sm:col-span-4">
                    <span v-if="times.errors.ledger" class="mb-2 block text-danger">{{ times.errors.ledger }}</span>
                    <span v-if="activity.slot_minutes" class="mb-2 block text-xs text-muted">Evento a turni da {{ activity.slot_minutes }} minuti: ogni giorno restano i turni dentro il nuovo orario, gli altri si tolgono (non se sono prenotati) e si aggiungono quelli che mancano.</span>
                    <span v-else class="mb-2 block text-xs text-muted">Le prenotazioni restano sulla data: dopo il cambio trovi l'elenco di chi avvisare.</span>
                    <button type="submit" class="btn btn-secondary" :disabled="times.processing">Cambia l'orario</button>
                </div>
            </form>
            <div v-if="shifts && canEdit && !activity.archived && isBookable && activity.slot_minutes && activity.sessions.length" class="mt-4 rounded-lg border border-line p-3 text-sm">
                <p class="font-semibold">Dividi in turni le date future</p>
                <p class="mb-2 text-xs text-muted">Le date già create non si dividono da sole. Le date future senza prenotazioni si dividono in turni da {{ activity.slot_minutes }} minuti; quelle con prenotazioni restano come sono.</p>
                <button type="button" class="btn btn-secondary" @click="splitSlots">Dividi in turni</button>
            </div>
        </section>

        <GestoriEvento v-if="activity && activity.bookable && eventStaff" :activity-id="activity.id" :people="eventStaff" :can-edit="canEdit" :archived="activity.archived" />

        <template v-if="activity">
            <section v-if="!activity.bookable" class="mt-6 card p-4 sm:p-5" aria-labelledby="enrolled-title">
                <h2 id="enrolled-title" class="mb-3 text-lg font-bold">Iscritti</h2>
                <p v-if="!activity.enrollments.length" class="mb-3 text-sm text-muted">Nessun iscritto.</p>
                <ul class="divide-y divide-line text-sm">
                    <li v-for="e in activity.enrollments" :key="e.person_id" class="py-3" :class="e.active ? '' : 'text-muted'">
                        <div class="flex flex-wrap items-center gap-3">
                            <Link :href="`/gestionale/soci/${e.person_id}`" class="font-semibold text-accent hover:underline">{{ e.name }}</Link>
                            <span class="text-muted">{{ e.type }} · dal {{ e.from }}<template v-if="e.to"> al {{ e.to }}</template></span>
                            <span :class="['rounded px-2 py-0.5', e.regular ? 'bg-salvia/15' : 'bg-danger/15 text-danger']">{{ e.regular ? 'in regola' : 'da versare ' + e.balance_label.replace('-', '') }}</span>
                            <span class="text-muted">dovuto {{ e.due }} · versato {{ e.paid }}</span>
                            <span v-if="e.paid_by" class="text-muted">· iscritto da un altro socio: {{ e.paid_by }}</span>
                            <span v-if="e.variant || e.fee_note" class="text-muted">· contributo: {{ [e.variant, e.fee_note].filter(Boolean).join(' — ') }}</span>
                            <button v-if="activity.variants.length && canEdit && !activity.archived" type="button" class="text-accent hover:underline" @click="startPrice(e)">Variante del contributo</button>
                            <span v-if="slots && e.active" class="text-muted">· turno: {{ slots.people[e.person_id] ?? 'non assegnato' }}</span>
                            <button v-if="slots && e.active && canEdit && !activity.archived" type="button" class="text-accent hover:underline" @click="startSlot(e)">{{ slots.people[e.person_id] ? 'Cambia turno' : 'Assegna il turno' }}</button>
                            <button v-for="c in e.coin_months ?? []" :key="c.month" type="button" class="text-accent hover:underline disabled:cursor-not-allowed disabled:text-muted disabled:no-underline" :disabled="c.short" :title="c.short ? 'Saldo insufficiente' : undefined" @click="payCoins(e, c)">{{ c.label }}</button>
                            <span class="ml-auto flex gap-3">
                                <button v-if="canEdit && canAccounting && !activity.archived" type="button" class="font-semibold text-accent hover:underline" @click="startPay(e)">Incassa</button>
                                <button v-if="canEdit && e.active" type="button" class="text-danger hover:underline" @click="unenroll(e)">Chiudi l'iscrizione</button>
                                <Link v-if="canEdit && refunds" :href="`/gestionale/attivita/${activity.id}/iscrizioni/${e.person_id}/cancella`" class="text-danger hover:underline">Cancella l'iscrizione</Link>
                            </span>
                        </div>
                        <p v-if="activity.monthly && (e.unpaid.length || e.paid_months.length)" class="mt-1 text-xs text-muted">
                            <template v-if="e.paid_months.length">Pagati: {{ e.paid_months.map(monthLabel).join(', ') }}. </template>
                            <template v-if="e.unpaid.length">Da pagare: {{ e.unpaid.map(monthLabel).join(', ') }}.</template>
                        </p>
                        <form v-if="priceFor === e.person_id" class="mt-3 flex flex-wrap items-end gap-3 rounded-lg border border-line p-3" @submit.prevent="submitPrice">
                            <label :class="label"><span class="font-semibold">Contributo</span>
                                <select v-model="priceForm.price_list" :class="field"><option value="">Quota base</option><option v-for="v in activity.variants" :key="v.key" :value="v.key">{{ v.label }}</option></select></label>
                            <label :class="label"><span class="font-semibold">Nota (facoltativa)</span><input v-model="priceForm.fee_note" maxlength="190" :class="field" /></label>
                            <button type="submit" class="btn btn-primary" :disabled="priceForm.processing">Salva</button>
                            <button type="button" class="btn btn-secondary" @click="priceFor = null">Chiudi</button>
                            <span v-if="priceForm.errors.ledger" class="w-full text-danger">{{ priceForm.errors.ledger }}</span>
                        </form>
                        <form v-if="slots && slotFor === e.person_id" class="mt-3 flex flex-wrap items-end gap-3 rounded-lg border border-line p-3" @submit.prevent="submitSlot">
                            <label :class="label"><span class="font-semibold">Turno</span>
                                <select v-model="slotForm.slot" :class="field" required><option value="" disabled>Scegli…</option><option v-for="s in slots.options" :key="s.key" :value="s.key">{{ s.label }}{{ s.left < 1 ? ' (occupato)' : '' }}</option></select></label>
                            <label :class="label"><span class="font-semibold">Dal</span><input v-model="slotForm.from" type="date" :class="field" required /></label>
                            <button type="submit" class="btn btn-primary" :disabled="slotForm.processing">Salva il turno</button>
                            <button type="button" class="btn btn-secondary" @click="slotFor = null">Chiudi</button>
                            <span v-if="slotForm.errors.ledger" class="w-full text-danger">{{ slotForm.errors.ledger }}</span>
                            <span class="w-full text-xs text-muted">Fino al giorno prima resta il turno di prima.</span>
                        </form>
                        <form v-if="paying === e.person_id" class="mt-3 grid gap-3 rounded-lg border border-line p-3 sm:grid-cols-4" @submit.prevent="submitPay">
                            <div v-if="activity.monthly" class="sm:col-span-4"><span class="font-semibold">Mesi</span>
                                <div class="flex flex-wrap gap-3 pt-1"><label v-for="m in activity.months" :key="m.value" class="flex items-center gap-1"><input v-model="pay.months" type="checkbox" :value="m.value" /> {{ m.label }}</label></div>
                            </div>
                            <label :class="label"><span class="font-semibold">{{ activity.monthly ? 'Importo per mese' : 'Importo' }}</span><input v-model="pay.amount" inputmode="decimal" :placeholder="activity.monthly ? (form.billing === 'lessons' ? 'vuoto = quanto manca nel mese' : e.fee) : 'quanto manca'" :class="field" /></label>
                            <label :class="label"><span class="font-semibold">Data</span><input v-model="pay.date" type="date" :class="field" required /></label>
                            <label :class="label"><span class="font-semibold">Conto</span><select v-model="pay.account_id" :class="field"><option v-for="ac in accounts" :key="ac.id" :value="ac.id">{{ ac.name }}</option></select></label>
                            <label :class="label"><span class="font-semibold">Modalità</span><select v-model="pay.method" :class="field"><option value="">Quella del conto</option><option v-for="m in methods" :key="m.value" :value="m.value">{{ m.label }}</option></select></label>
                            <div class="flex gap-3 sm:col-span-4">
                                <button type="submit" class="btn btn-primary" :disabled="pay.processing">Incassa con ricevuta</button>
                                <button type="button" class="btn btn-secondary" @click="paying = null">Chiudi</button>
                            </div>
                        </form>
                    </li>
                </ul>
                <form v-if="canEdit && !activity.archived" class="mt-4 flex flex-wrap items-end gap-3" @submit.prevent="submitEnroll">
                    <div class="min-w-64 flex-1 space-y-1 text-sm"><label for="enroll-person" class="font-semibold">Iscrivi una persona</label><PersonPicker id="enroll-person" v-model="enroll.person_id" /></div>
                    <label v-if="activity.monthly" class="space-y-1 text-sm"><span class="block font-semibold">Dal mese</span>
                        <select v-model="enroll.start_month" :class="field"><option value="">questo mese</option><option v-for="m in activity.months" :key="m.value" :value="m.value">{{ m.label }}</option></select></label>
                    <label v-if="slots" class="space-y-1 text-sm"><span class="block font-semibold">Turno</span>
                        <select v-model="enroll.slot" :class="field"><option value="">da assegnare</option><option v-for="s in slots.options" :key="s.key" :value="s.key" :disabled="s.left < 1">{{ s.label }}{{ s.left < 1 ? ' (occupato)' : '' }}</option></select></label>
                    <button type="submit" class="btn btn-secondary" :disabled="!enroll.person_id || enroll.processing">Iscrivi</button>
                </form>
            </section>

            <section v-if="weekly" class="mt-6 card p-4 sm:p-5" aria-labelledby="weekly-title">
                <h2 id="weekly-title" class="mb-1 text-lg font-bold">Turni delle prossime lezioni</h2>
                <p class="mb-3 text-sm text-muted">Gli iscritti prenotano il turno di ogni lezione dall'area soci; da qui lo prenoti, lo cambi o lo togli per loro.</p>
                <p v-if="!weekly.length" class="text-sm text-muted">Nessuna lezione in programma.</p>
                <ul class="divide-y divide-line text-sm">
                    <li v-for="l in weekly" :key="l.date" class="py-3">
                        <div class="flex flex-wrap items-center gap-3">
                            <span class="font-semibold">{{ l.label }}</span>
                            <span v-for="s in l.slots" :key="s.start" class="text-muted">{{ s.start }}–{{ s.end }}: {{ s.left < 1 ? 'pieno' : s.left + (s.left === 1 ? ' posto' : ' posti') }}</span>
                            <button v-if="canEdit && !activity.archived && weeklyPeople.length" type="button" class="ml-auto text-accent hover:underline" @click="weeklyFor = weeklyFor === l.date ? null : l.date; weeklyForm.reset(); weeklyForm.clearErrors()">Prenota un turno</button>
                        </div>
                        <ul v-if="l.booked.length" class="mt-1 space-y-0.5">
                            <li v-for="b in l.booked" :key="b.person_id" class="flex flex-wrap gap-3">
                                <span>{{ b.start }} · {{ b.name }}</span>
                                <button v-if="canEdit && !activity.archived" type="button" class="text-danger hover:underline" @click="unbookWeekly(l, b)">Togli</button>
                            </li>
                        </ul>
                        <form v-if="weeklyFor === l.date" class="mt-3 flex flex-wrap items-end gap-3 rounded-lg border border-line p-3" @submit.prevent="submitWeekly(l)">
                            <label :class="label"><span class="font-semibold">Iscritto</span>
                                <select v-model="weeklyForm.person" :class="field" required><option value="" disabled>Scegli…</option><option v-for="e in weeklyPeople" :key="e.person_id" :value="e.person_id">{{ e.name }}</option></select></label>
                            <label :class="label"><span class="font-semibold">Turno</span>
                                <select v-model="weeklyForm.start" :class="field" required><option value="" disabled>Scegli…</option><option v-for="s in l.slots" :key="s.start" :value="s.start">{{ s.start }}–{{ s.end }}{{ s.left < 1 ? ' (pieno)' : '' }}</option></select></label>
                            <button type="submit" class="btn btn-primary" :disabled="weeklyForm.processing">Prenota</button>
                            <span v-if="weeklyForm.errors.ledger" class="w-full text-danger">{{ weeklyForm.errors.ledger }}</span>
                            <span class="w-full text-xs text-muted">Se la persona aveva già un turno in questa lezione, si cambia.</span>
                        </form>
                    </li>
                </ul>
            </section>

            <section v-if="activity.kind === 'course' && activity.requests.length" class="mt-6 card p-4 sm:p-5" aria-labelledby="requests-title">
                <h2 id="requests-title" class="mb-1 text-lg font-bold">Richieste di iscrizione</h2>
                <p class="mb-3 text-sm text-muted">Richieste arrivate dall'area soci, in ordine di arrivo. Approvando, la persona è iscritta dal mese corrente. Se un socio ha iscritto un altro socio adulto, il primo mese lo paga chi l'ha iscritto.</p>
                <ul class="divide-y divide-line text-sm">
                    <template v-for="(r, i) in activity.requests" :key="r.id">
                        <li v-if="r.group && (i === 0 || activity.requests[i - 1].group !== r.group)" class="flex flex-wrap items-center gap-3 py-2">
                            <span class="font-semibold">Inviate insieme<template v-if="r.asked_by"> da {{ r.asked_by }}</template> ({{ r.group_size }} persone)</span>
                            <button v-if="canEdit" type="button" class="btn btn-primary" @click="approveGroup(r.group)">Approva tutte</button>
                        </li>
                        <li class="flex flex-wrap items-center gap-3 py-2">
                            <span class="font-semibold">{{ r.name }}</span>
                            <span class="text-muted">({{ r.type }}<template v-if="r.asked_by">, chiesta da {{ r.asked_by }}</template>, {{ r.asked_on }})</span>
                            <span v-if="canEdit" class="ml-auto flex gap-3">
                                <button type="button" class="font-semibold text-accent hover:underline" @click="approveRequest(r)">Approva</button>
                                <button type="button" class="text-danger hover:underline" @click="rejectRequest(r)">Rifiuta</button>
                            </span>
                        </li>
                    </template>
                </ul>
            </section>

            <section v-if="activity.months_card && activity.months_card.length" class="mt-6 card p-4 sm:p-5" aria-labelledby="months-title">
                <h2 id="months-title" class="mb-1 text-lg font-bold">Lezioni del mese</h2>
                <p class="mb-3 text-sm text-muted">Importi per chi paga il contributo base per tutto il mese. Si può ricalcolare finché nessuno ha versato per quel mese.</p>
                <ul class="divide-y divide-line text-sm">
                    <li v-for="m in activity.months_card" :key="m.month" class="flex flex-wrap items-center gap-3 py-2">
                        <span class="font-semibold">{{ m.label }}</span><span>{{ m.lessons }} · {{ m.amount }}</span>
                        <span class="text-muted">{{ m.fixed ? 'fissato' : 'previsto, può cambiare' }}</span>
                        <button v-if="canEdit && m.recalc" type="button" class="ml-auto text-accent hover:underline" @click="recalcMonth(m)">Ricalcola {{ m.label }}</button>
                    </li>
                </ul>
            </section>

            <section v-if="activity.credits_card && activity.credits_card.length" class="mt-6 card p-4 sm:p-5" aria-labelledby="credits-title">
                <h2 id="credits-title" class="mb-1 text-lg font-bold">Lezioni annullate</h2>
                <p class="mb-3 text-sm text-muted">La lezione esce dal dovuto del mese. Chi aveva già pagato ha l'importo a favore: si scala dal rinnovo, oppure si restituisce o si concorda un recupero (allora la lezione resta dovuta). Per un socio vale fino alla fine del primo mese dell'anno fiscale dopo; per chi non è socio fino all'ultimo giorno dell'anno fiscale della lezione.</p>
                <ul class="divide-y divide-line text-sm">
                    <li v-for="c in activity.credits_card" :key="c.id" class="py-2">
                        <div class="flex flex-wrap items-center gap-3"><span>{{ c.label }}</span><span class="text-muted">{{ c.state }}</span></div>
                        <div v-if="canEdit && !c.closed" class="mt-1 flex flex-wrap items-end gap-2">
                            <button v-if="c.makeup" type="button" class="text-accent hover:underline" @click="clearMakeup(c)">Togli il recupero</button>
                            <template v-else>
                                <input v-model="makeupDate[c.id]" type="date" aria-label="Data del recupero" :class="field" class="w-auto" />
                                <button type="button" class="btn btn-secondary" :disabled="!makeupDate[c.id]" @click="setMakeup(c)">Segna il recupero</button>
                            </template>
                            <template v-if="canAccounting && c.refundable > 0">
                                <span> · Restituisci {{ c.refundable_label }} da</span>
                                <select v-model="refund.account_id" :class="field" class="w-auto" aria-label="Conto"><option v-for="ac in accounts" :key="ac.id" :value="ac.id">{{ ac.name }}</option></select>
                                <span>il</span><input v-model="refund.date" type="date" aria-label="Data" :class="field" class="w-auto" />
                                <button type="button" class="btn btn-secondary" :disabled="refund.processing" @click="refundCredit(c)">Restituisci</button>
                            </template>
                        </div>
                    </li>
                </ul>
            </section>

            <section v-if="activity.kind === 'course' && activity.lessons_card" class="mt-6 card p-4 sm:p-5" aria-labelledby="lessons-title">
                <h2 id="lessons-title" class="mb-1 text-lg font-bold">Date delle lezioni</h2>
                <p v-if="activity.months_card" class="mb-3 text-sm text-muted">Annulla una lezione (festività, maltempo) o spostala a un altro giorno: il calendario e le presenze seguono. Nei mesi non ancora fissati il dovuto segue le lezioni; in un mese già fissato chi aveva già pagato ha a favore l'importo della lezione.</p>
                <p v-else class="mb-3 text-sm text-muted">Annulla una lezione (festività, maltempo) o spostala a un altro giorno: il calendario, le presenze e i promemoria seguono. I contributi non cambiano.</p>
                <p v-if="!activity.lessons_card.lessons.length" class="text-sm text-muted">Nessuna lezione nei prossimi 60 giorni.</p>
                <ul class="divide-y divide-line text-sm">
                    <li v-for="d in activity.lessons_card.lessons" :key="d" class="py-2">
                        <div class="flex flex-wrap items-center gap-3"><span class="font-semibold first-letter:uppercase">{{ dayLabel(d) }}</span>
                            <button v-if="canEdit && lessonOpen !== d" type="button" class="ml-auto text-accent hover:underline" @click="openLesson(d)">Annulla o sposta</button></div>
                        <div v-if="lessonOpen === d" class="mt-2 grid gap-2 rounded-lg border border-line p-3 sm:grid-cols-2">
                            <label :class="label"><span class="font-semibold">Motivo (facoltativo)</span><input v-model="lessonForm.note" maxlength="190" :class="field" /></label>
                            <label class="flex items-center gap-2 self-end"><input v-model="lessonForm.notify" type="checkbox" /> avvisa gli iscritti</label>
                            <div class="flex flex-wrap gap-2 sm:col-span-2">
                                <button type="button" class="btn btn-secondary" :disabled="lessonForm.processing" @click="cancelLesson(false)">Annulla solo questa lezione</button>
                                <button type="button" class="btn btn-secondary" :disabled="lessonForm.processing" @click="cancelLesson(true)">Annulla questa lezione e le successive</button>
                            </div>
                            <div class="flex flex-wrap items-end gap-2 sm:col-span-2">
                                <label :class="label"><span class="font-semibold">Sposta a</span><input v-model="lessonForm.new_date" type="date" :class="field" /></label>
                                <label :class="label"><span class="font-semibold">dalle</span><input v-model="lessonForm.new_start" type="time" :class="field" /></label>
                                <label :class="label"><span class="font-semibold">alle</span><input v-model="lessonForm.new_end" type="time" :class="field" /></label>
                                <button type="button" class="btn btn-secondary" :disabled="!lessonForm.new_date || lessonForm.processing" @click="moveLesson">Sposta</button>
                                <button type="button" class="btn btn-ghost" @click="lessonOpen = null">Chiudi</button>
                            </div>
                        </div>
                    </li>
                </ul>
                <template v-if="activity.lessons_card.red.length">
                    <h3 class="mt-4 mb-1 font-bold">Giorni festivi e di chiusura, senza lezione</h3>
                    <ul class="divide-y divide-line text-sm">
                        <li v-for="r in activity.lessons_card.red" :key="r.date" class="flex flex-wrap items-center gap-3 py-2"><span>{{ shortDay(r.date) }} — {{ r.reason }}</span>
                            <button v-if="canEdit" type="button" class="ml-auto text-accent hover:underline" @click="keepLesson(r)">Tieni la lezione</button></li>
                    </ul>
                </template>
                <template v-if="activity.lessons_card.changed.length">
                    <h3 class="mt-4 mb-1 font-bold">Lezioni cambiate</h3>
                    <ul class="divide-y divide-line text-sm">
                        <li v-for="c in activity.lessons_card.changed" :key="c.id" class="flex flex-wrap items-center gap-3 py-2">
                            <span>{{ shortDay(c.date) }}<template v-if="c.action === 'move'"> → spostata al {{ shortDay(c.new_date) }}</template><template v-else-if="c.action === 'keep'"> — si tiene anche se è un giorno festivo o di chiusura</template><template v-else> — annullata</template><template v-if="c.note"> ({{ c.note }})</template></span>
                            <button v-if="canEdit" type="button" class="ml-auto text-accent hover:underline" @click="restoreLesson(c)">Ripristina</button>
                        </li>
                    </ul>
                </template>
            </section>

            <section v-if="activity.kind === 'course' && (activity.trial_days > 0 || activity.trials.length)" class="mt-6 card p-4 sm:p-5" aria-labelledby="trials-title">
                <h2 id="trials-title" class="mb-1 text-lg font-bold">Prove gratuite</h2>
                <p class="mb-3 text-sm text-muted">Il corso prevede {{ activity.trial_days === 1 ? '1 giorno' : `${activity.trial_days} giorni` }} di prova. La prova non è un'iscrizione e non crea debiti: si registra a prova fatta.<template v-if="activity.first_month === 'share' && activity.monthly"> Chi poi si iscrive nello stesso mese paga dal giorno della prova.</template></p>
                <ul v-if="activity.trials.length" class="mb-3 divide-y divide-line text-sm">
                    <li v-for="t in activity.trials" :key="t.id" class="flex flex-wrap items-center gap-3 py-2">
                        <span>{{ t.label }}</span>
                        <Link :href="`/gestionale/soci/${t.person_id}`" class="font-semibold text-accent hover:underline">{{ t.name }}</Link>
                        <span v-if="t.insurance_ack" class="text-muted">non socio: presa visione dell'avviso sull'assicurazione</span>
                        <span v-if="t.enrolled" class="text-muted">· iscritto</span>
                        <button v-if="canEdit" type="button" class="ml-auto text-danger hover:underline" @click="removeTrial(t)">Togli</button>
                    </li>
                </ul>
                <form v-if="canEdit && !activity.archived && activity.trial_days > 0" class="grid gap-3 text-sm sm:grid-cols-[2fr_1fr_auto]" @submit.prevent="submitTrial">
                    <div class="space-y-1"><label for="trial-person" class="font-semibold">Chi ha fatto la prova</label><PersonPicker id="trial-person" v-model="trial.person_id" /></div>
                    <label class="space-y-1"><span class="block font-semibold">Giorno</span><input v-model="trial.date" type="date" :max="today" :class="field" required /></label>
                    <button type="submit" class="self-end btn btn-secondary" :disabled="!trial.person_id || trial.processing">Registra la prova</button>
                    <div class="rounded-lg border border-giallo bg-giallo/15 p-3 sm:col-span-3">
                        <p class="font-semibold">Chi non è socio non è coperto dall'assicurazione dell'associazione.</p>
                        <label class="mt-1 flex items-start gap-2"><input v-model="trial.insurance_ack" type="checkbox" class="mt-1" /> <span>Se la persona non è socia: lei, o chi ne è responsabile, ne ha preso visione.</span></label>
                    </div>
                </form>
            </section>

            <section v-if="canAccounting" class="mt-6 card p-4 sm:p-5" aria-labelledby="spend-title">
                <h2 id="spend-title" class="mb-3 text-lg font-bold">Registra una spesa dell'attività</h2>
                <form class="grid gap-3 sm:grid-cols-3" @submit.prevent="submitSpend">
                    <label :class="label"><span class="font-semibold">Importo</span><input v-model="spend.amount" inputmode="decimal" :class="field" required /></label>
                    <label :class="label"><span class="font-semibold">Data</span><input v-model="spend.date" type="date" :class="field" required /></label>
                    <label :class="label"><span class="font-semibold">Conto</span><select v-model="spend.account_id" :class="field"><option v-for="ac in accounts" :key="ac.id" :value="ac.id">{{ ac.name }}</option></select></label>
                    <label :class="[label, 'sm:col-span-2']"><span class="font-semibold">Descrizione</span><input v-model="spend.description" :class="field" placeholder="es. affitto palestra ottobre" /></label>
                    <label :class="label"><span class="font-semibold">Documento</span><input v-model="spend.document_ref" :class="field" placeholder="n. fattura o scontrino" /></label>
                    <div class="sm:col-span-3"><button type="submit" class="btn btn-primary" :disabled="spend.processing">Registra la spesa</button>
                        <span class="ml-3 text-sm text-muted">Va in prima nota come «Costo attività». Altri movimenti si collegano all'attività dalla prima nota.</span></div>
                </form>
            </section>

            <section class="mt-6 card p-4 sm:p-5" aria-labelledby="moves-title">
                <div class="mb-3 flex flex-wrap items-center justify-between gap-3">
                    <h2 id="moves-title" class="text-lg font-bold">Movimenti</h2>
                    <Link v-if="($page.props.org?.can ?? []).includes('accounting.funds')" :href="`/gestionale/prima-nota?attivita=${activity.id}`" class="text-sm font-semibold text-accent hover:underline">Apri in prima nota</Link>
                </div>
                <p v-if="!activity.movements.length" class="text-sm text-muted">Nessun movimento collegato.</p>
                <table v-else class="w-full text-sm">
                    <tbody>
                        <tr v-for="m in activity.movements" :key="m.id" class="border-t border-line" :class="m.voided ? 'text-muted line-through' : ''">
                            <td class="whitespace-nowrap py-2 pr-3 tabular-nums">{{ m.date }}</td>
                            <td class="py-2 pr-3">{{ m.description || m.category }}<span v-if="m.person" class="text-muted"> · {{ m.person }}</span><a v-if="m.receipt && !m.voided" :href="`/gestionale/ricevute/${m.receipt_id}.pdf`" target="_blank" class="ml-1 rounded bg-surface px-1.5 py-0.5 text-xs font-semibold text-accent hover:underline">ricevuta {{ m.receipt }}</a><span v-else-if="m.receipt" class="ml-1 rounded bg-surface px-1.5 py-0.5 text-xs">ricevuta {{ m.receipt }}</span></td>
                            <td class="py-2 pr-3 text-muted">{{ m.category }}<template v-if="m.reversal"> (storno)</template></td>
                            <td class="whitespace-nowrap py-2 text-right font-semibold tabular-nums">{{ m.amount }}</td>
                        </tr>
                    </tbody>
                </table>
            </section>
        </template>
    </AppLayout>
</template>
