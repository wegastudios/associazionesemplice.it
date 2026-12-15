<script setup>
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import Avatar from '../../components/ui/Avatar.vue';
import { ChevronLeft } from '../../components/ui/icons.js';
import AppLayout from '../../layouts/AppLayout.vue';
import PersonPicker from '../../components/PersonPicker.vue';

const props = defineProps({
    person: Object, firstFreeCard: String, types: Array, levels: Array, accounts: Array,
    socialYear: Object, renewal: Object, settings: Object, certificateKinds: Array, consentChannels: Array, consentSources: Array, canEdit: Boolean, canSettings: Boolean, canDelete: Boolean,
});

const p = props.person ?? {};
const form = useForm({
    type: p.type ?? 'ordinary', is_entity: p.is_entity ?? false, entity_same_section: p.entity_same_section ?? null, first_name: p.first_name ?? '', last_name: p.last_name ?? '', email: p.email ?? '',
    phone: p.phone ?? '', card_number: p.card_number ?? '', tax_code: p.tax_code ?? '', birth_date: p.birth_date ?? '',
    birth_place: p.birth_place ?? '', address: p.address ?? '', iban: p.iban ?? '', notes: p.notes ?? '',
    level_id: p.level_id ?? '', family_head_id: p.family_head_id ?? '', host_person_id: '', joined_on: p.joined_on ?? '',
});
const isGuest = computed(() => form.type === 'guest');
// Primo numero di tessera libero: arriva con la scheda nuova; per una scheda esistente si chiede quando serve.
const firstFree = ref(props.firstFreeCard ?? '');
const useFirstFree = async () => {
    if (!firstFree.value) {
        const res = await fetch('/gestionale/soci/primo-numero-libero', { credentials: 'same-origin', headers: { Accept: 'application/json' } });
        firstFree.value = res.ok ? ((await res.json().catch(() => ({}))).card ?? '') : '';
    }
    if (firstFree.value) form.card_number = firstFree.value;
};
const euro = (c) => (c / 100).toLocaleString('it-IT', { style: 'currency', currency: 'EUR' });
const tab = ref('dati');
const tabs = computed(() => {
    const p = props.person;
    if (!p) return [];
    const list = [{ key: 'dati', label: 'Dati' }];
    if (!isGuest.value && p.type !== 'guardian') list.push({ key: 'tessera', label: 'Tessera' });
    if (p.certificates) list.push({ key: 'salute', label: 'Certificato' });
    if (p.minor || p.guardians.length || p.dependents.length) list.push({ key: 'famiglia', label: 'Famiglia' });
    list.push({ key: 'storico', label: 'Storico' });
    list.push({ key: 'consensi', label: 'Consensi' });
    if ((props.canEdit && memberArea.value) || (props.canEdit && !p.left_on) || props.canDelete) list.push({ key: 'altro', label: 'Altro' });
    return list;
});

// Area soci: link d'accesso preparato dalla segreteria (per chi non ha email: si manda su WhatsApp).
const page = usePage();
// Il commercialista legge lo storico, ma non apre corsi ed eventi.
const seesActivities = computed(() => (page.props.org?.can ?? []).includes('activities.view'));
const memberArea = computed(() => (page.props.org?.packages ?? []).includes('member_area') && props.person && props.person.type !== 'guest');
const accessLink = ref('');
const accessError = ref('');
const accessDone = ref('');
const xsrf = () => decodeURIComponent(document.cookie.split('; ').find((c) => c.startsWith('XSRF-TOKEN='))?.split('=')[1] ?? '');
const memberPost = async (what) => {
    accessError.value = '';
    accessDone.value = '';
    const res = await fetch(`/gestionale/soci/${props.person.id}/area-soci/${what}`, {
        method: 'POST', credentials: 'same-origin', headers: { Accept: 'application/json', 'X-XSRF-TOKEN': xsrf() },
    });
    const json = await res.json().catch(() => ({}));
    if (!res.ok) accessError.value = json.error ?? 'Operazione non riuscita: riprova.';
    else if (what === 'link') accessLink.value = json.link;
    else if (what === 'verifica-spegni') accessDone.value = json.done ? 'Verifica in due passaggi spenta e accessi chiusi: la persona ha ricevuto un\'email di avviso.' : 'La verifica in due passaggi non era accesa.';
    else accessDone.value = `Accessi chiusi: ${json.closed}.`;
};
const copyLink = () => navigator.clipboard?.writeText(accessLink.value);
const confirmTwoFactorOff = () => window.confirm('Spegnere la verifica in due passaggi dell\'area soci di questa persona? Fallo solo se ha perso il telefono e i codici di riserva e sei sicuro che sia lei a chiederlo.') && memberPost('verifica-spegni');

// Tessera e codice QR del socio, per la segreteria.
const memberCard = ref(null);
const cardMessage = ref('');
const showCard = async () => {
    const res = await fetch(`/gestionale/soci/${props.person.id}/tessera`, { credentials: 'same-origin', headers: { Accept: 'application/json' } });
    memberCard.value = res.ok ? await res.json().catch(() => null) : null;
    cardMessage.value = memberCard.value ? '' : 'Questa persona non ha la tessera digitale.';
};
const regenerateCard = async () => {
    if (!window.confirm('Rigenerare il codice QR? Quello attuale smette subito di valere, anche sulla tessera stampata e nel telefono del socio.')) return;
    const res = await fetch(`/gestionale/soci/${props.person.id}/tessera/rigenera`, { method: 'POST', credentials: 'same-origin', headers: { Accept: 'application/json', 'X-XSRF-TOKEN': xsrf() } });
    if (!res.ok) { cardMessage.value = 'Operazione non riuscita: riprova.'; return; }
    await showCard();
    cardMessage.value = 'Codice rigenerato: quello vecchio non vale più.';
};
// Senza il permesso sui dati riservati la scheda non li riceve: non si rimandano al salvataggio, così restano come sono.
const hidden = props.person?.sensitive === false;
const save = () => (props.person ? form.transform((d) => { if (!hidden) return d; const { tax_code, iban, notes, ...rest } = d; return rest; }).put(`/gestionale/soci/${props.person.id}`, { preserveScroll: true }) : form.post('/gestionale/soci'));

const today = new Date().toISOString().slice(0, 10);
const renew = useForm({ account_id: props.accounts[0]?.id ?? '', amount: p.fee ?? '', date: today, method: '' });
const submitRenew = () => renew.post(`/gestionale/soci/${props.person.id}/tessera`, { preserveScroll: true });
const grant = useForm({ social_year: props.socialYear.current, reason: '' });
const submitGrant = () => grant.post(`/gestionale/soci/${props.person.id}/tessera-manuale`, { preserveScroll: true, onSuccess: () => grant.reset('reason') });
const revoke = (id) => window.confirm('Togliere la tessera di questo anno fiscale? Da quel momento non risulta più valida.') && router.post(`/gestionale/tessere/${id}/togli`, {}, { preserveScroll: true });
const suspend = () => window.confirm(`Sospendere ${props.person.first_name} ${props.person.last_name}? Diventa inattivo finché non lo riattivi.`)
    && router.post(`/gestionale/soci/${props.person.id}/sospendi`, {}, { preserveScroll: true });
const reactivate = () => router.post(`/gestionale/soci/${props.person.id}/riattiva`, {}, { preserveScroll: true });
const leave = useForm({ date: today, reason: '' });
const submitLeave = () => window.confirm(`Registrare l'uscita di ${props.person.first_name} ${props.person.last_name} dall'associazione? Da quel momento non risulta più tra i soci attivi; la scheda e lo storico restano.`) && leave.post(`/gestionale/soci/${props.person.id}/uscita`, { preserveScroll: true });
const settingsForm = useForm({ start_month: props.settings.start_month, fee: props.settings.fee, family_discount_pct: props.settings.family_discount_pct, warn_days: props.settings.warn_days, keep_months: props.settings.keep_months });
// «Elimina» = anonimizza (testo di conferma del plugin): i blocchi li dice il server.
const destroyForm = useForm({});
const submitDestroy = () => window.confirm('Eliminare questa persona? Nome, contatti e dati personali si cancellano e non si possono recuperare. I movimenti restano, senza il nome.') && destroyForm.post(`/gestionale/soci/${props.person.id}/elimina`);

const guardianForm = useForm({ guardian_id: '' });
const linkGuardian = () => guardianForm.post(`/gestionale/soci/${props.person.id}/tutori`, { preserveScroll: true, onSuccess: () => guardianForm.reset() });
const makeOperative = (g) => router.post(`/gestionale/soci/${props.person.id}/tutori/${g.id}/operativo`, {}, { preserveScroll: true });
const unlinkGuardian = (g) => window.confirm(`Scollegare ${g.name}? Non vedrà più la scheda del minore nell'area soci.`) && router.delete(`/gestionale/soci/${props.person.id}/tutori/${g.id}`, { preserveScroll: true });

const nextYear = (d) => { const x = new Date(d); x.setFullYear(x.getFullYear() + 1); return x.toISOString().slice(0, 10); };
const certForm = useForm({ kind: 'non_agonistic', issued_on: today, expires_on: nextYear(today), doctor: '', file: null });
const addCert = () => certForm.post(`/gestionale/soci/${props.person.id}/certificati`, { preserveScroll: true, forceFormData: true, onSuccess: () => certForm.reset() });
const deleteCert = (c) => window.confirm('Eliminare questo certificato medico? Il certificato e il file allegato vengono eliminati per sempre.') && router.delete(`/gestionale/certificati/${c.id}`, { preserveScroll: true });
const certBadge = { valid: 'bg-salvia/15', expiring: 'bg-giallo/25', expired: 'bg-danger/15 text-danger', none: 'bg-surface' };
const consentForm = useForm({ channel: '', granted: true, source: 'paper', given_by: '' });
const setConsent = (channel, granted) => {
    consentForm.channel = channel;
    consentForm.granted = granted;
    if (props.person.minor && !consentForm.given_by) consentForm.given_by = props.person.guardians.find((g) => g.operative)?.id ?? '';
    consentForm.transform((d) => ({ ...d, given_by: d.given_by || null })).post(`/gestionale/soci/${props.person.id}/consensi`, { preserveScroll: true });
};
const submitSettings = () => settingsForm.post('/gestionale/soci/impostazioni', { preserveScroll: true });
const months = ['gennaio', 'febbraio', 'marzo', 'aprile', 'maggio', 'giugno', 'luglio', 'agosto', 'settembre', 'ottobre', 'novembre', 'dicembre'];

const field = 'field';
const label = 'space-y-1 text-sm';
</script>

<template>
    <Head :title="person ? `${person.last_name} ${person.first_name}` : 'Nuova scheda'" />
    <AppLayout>
        <Link href="/gestionale/soci" class="-ml-1 mb-1 inline-flex min-h-9 items-center gap-0.5 rounded-lg pr-2 text-sm font-semibold text-accent hover:underline"><ChevronLeft class="size-4" aria-hidden="true" />Soci</Link>
        <div class="mb-4 flex items-center gap-4">
            <Avatar v-if="person" :name="`${person.first_name} ${person.last_name}`" size="lg" />
            <div class="min-w-0 flex-1">
                <h1 class="page-title">{{ person ? `${person.first_name} ${person.last_name}` : 'Nuova scheda' }}</h1>
                <p v-if="person" class="mt-1.5 flex flex-wrap gap-1.5">
                    <span v-if="person.left_on" class="badge badge-neutral">Uscito il {{ person.left_on }}</span>
                    <span v-else-if="person.suspended_on" class="badge badge-warn">Sospeso dal {{ person.suspended_on }}</span>
                    <span v-else-if="person.active" class="badge badge-ok">In regola</span>
                    <span v-else class="badge badge-warn">Da rinnovare</span>
                    <span v-if="person.minor" class="badge badge-neutral">Minorenne</span>
                </p>
            </div>
        </div>

        <!-- Sezioni della scheda: una alla volta, così sul telefono la pagina resta corta. -->
        <nav v-if="person" class="sticky top-14 z-20 -mx-4 mb-4 flex gap-2 overflow-x-auto bg-surface/95 px-4 py-2 backdrop-blur lg:top-0 lg:mx-0 lg:px-0" aria-label="Sezioni della scheda">
            <button v-for="t in tabs" :key="t.key" type="button" :aria-pressed="tab === t.key"
                :class="['inline-flex min-h-10 shrink-0 items-center rounded-full border px-4 text-sm font-semibold transition-colors', tab === t.key ? 'border-accent bg-accent text-accent-ink' : 'border-line bg-card text-ink hover:bg-surface']"
                @click="tab = t.key">{{ t.label }}</button>
        </nav>

        <form v-show="!person || tab === 'dati'" class="space-y-6 card p-4 sm:p-5" @submit.prevent="save">
            <p v-if="!canEdit" class="rounded-xl border border-line px-3.5 py-2.5 text-sm text-muted">Sola lettura: puoi consultare questi dati, ma non modificarli.</p>
            <fieldset :disabled="!canEdit" class="grid gap-4 sm:grid-cols-3">
                <legend class="mb-2 text-lg font-bold">Dati principali</legend>
                <label :class="label"><span class="font-semibold">Tipo</span>
                    <select v-model="form.type" :class="field"><option v-for="t in types" :key="t.value" :value="t.value">{{ t.label }}</option></select></label>
                <label :class="label"><span class="font-semibold">È un ente</span><span class="flex items-center gap-2 text-sm"><input v-model="form.is_entity" type="checkbox" />Associazione, società o altro ente</span></label>
                <label v-if="!form.is_entity" :class="label"><span class="font-semibold">Nome</span><input v-model="form.first_name" required :class="field" /></label>
                <label :class="label"><span class="font-semibold">{{ form.is_entity ? 'Denominazione' : 'Cognome' }}</span><input v-model="form.last_name" required :class="field" /></label>
                <label v-if="form.is_entity" :class="label"><span class="font-semibold">Stessa sezione del Registro (RUNTS)?</span><select v-model="form.entity_same_section" :class="field"><option :value="null">Non indicato</option><option :value="true">Sì, stessa sezione</option><option :value="false">No, altra sezione o non iscritto</option></select></label>
                <label :class="label"><span class="font-semibold">Email</span><input v-model="form.email" type="email" :class="field" /></label>
                <label :class="label"><span class="font-semibold">Cellulare</span><input v-model="form.phone" type="tel" :class="field" /></label>
                <label v-if="!isGuest" :class="label">
                    <span class="font-semibold">Numero di tessera</span>
                    <span class="flex gap-2"><input v-model="form.card_number" :class="field" />
                        <button v-if="canEdit" type="button" class="whitespace-nowrap text-sm font-semibold text-accent" @click="useFirstFree">Primo libero<template v-if="firstFree"> ({{ firstFree }})</template></button></span>
                </label>
                <div v-if="isGuest" class="space-y-1 text-sm sm:col-span-2">
                    <label for="host" class="font-semibold">Socio che lo ospita</label>
                    <PersonPicker id="host" v-model="form.host_person_id" />
                </div>
                <label v-if="levels.length && !isGuest" :class="label"><span class="font-semibold">Livello</span>
                    <select v-model="form.level_id" :class="field"><option value="">Nessuno</option><option v-for="l in levels" :key="l.id" :value="l.id">{{ l.name }}</option></select></label>
                <div v-if="!isGuest && form.type !== 'guardian' && !(person && person.family.length)" class="space-y-1 text-sm sm:col-span-2">
                    <span class="font-semibold">Nucleo familiare</span>
                    <p v-if="person && form.family_head_id && form.family_head_id === person.family_head_id">Capofamiglia: <strong>{{ person.family_head_name }}</strong>
                        <button v-if="canEdit" type="button" class="ml-2 font-semibold text-accent" @click="form.family_head_id = ''">Togli dal nucleo</button></p>
                    <p v-else-if="!canEdit">Nessun nucleo familiare.</p>
                    <PersonPicker v-else id="family" v-model="form.family_head_id" placeholder="Capofamiglia: cerca per nome o tessera" />
                    <span v-if="canEdit" class="block text-muted">Scegli il capofamiglia se questo socio fa parte del suo nucleo familiare: {{ settings.family_discount_pct > 0 ? `la quota è ridotta del ${settings.family_discount_pct}%.` : 'lo sconto familiare si imposta qui sotto, nelle impostazioni (ora è 0%).' }}</span>
                </div>
                <p v-if="person && person.family.length" class="text-sm sm:col-span-2"><span class="font-semibold">Capofamiglia di:</span> {{ person.family.map((f) => f.name).join(', ') }}</p>
                <label :class="label"><span class="font-semibold">Data di ingresso</span><input v-model="form.joined_on" type="date" :class="field" /></label>
            </fieldset>

            <fieldset :disabled="!canEdit" class="grid gap-4 sm:grid-cols-3">
                <legend class="mb-1 text-lg font-bold">Dati riservati</legend>
                <p class="text-sm text-muted sm:col-span-3">Codice fiscale, IBAN e note li vede solo chi può esportare l'anagrafica. Ogni lettura resta nel registro delle azioni.</p>
                <label v-if="!hidden" :class="label"><span class="font-semibold">Codice fiscale</span><input v-model="form.tax_code" autocomplete="off" class="uppercase" :class="field" /></label>
                <label v-if="!form.is_entity" :class="label"><span class="font-semibold">Data di nascita</span><input v-model="form.birth_date" type="date" :class="field" /></label>
                <label v-if="!form.is_entity" :class="label"><span class="font-semibold">Luogo di nascita</span><input v-model="form.birth_place" :class="field" /></label>
                <label :class="label" class="sm:col-span-2"><span class="font-semibold">Indirizzo</span><input v-model="form.address" placeholder="Via, CAP, comune, provincia" :class="field" /></label>
                <label v-if="!hidden" :class="label"><span class="font-semibold">IBAN</span><input v-model="form.iban" autocomplete="off" :class="field" /></label>
                <label v-if="!hidden" :class="label" class="sm:col-span-3"><span class="font-semibold">Note</span><textarea v-model="form.notes" rows="3" :class="field" /></label>
            </fieldset>

            <ul v-if="Object.keys(form.errors).length" class="space-y-1 text-sm font-semibold text-danger" role="alert">
                <li v-for="(e, k) in form.errors" :key="k">{{ e }}</li>
            </ul>
            <button v-if="canEdit" type="submit" class="btn btn-primary" :disabled="form.processing">{{ person ? 'Salva la scheda' : 'Crea la scheda' }}</button>
        </form>

        <template v-if="person">
            <section v-if="!isGuest && person.type !== 'guardian'" v-show="tab === 'tessera'" class="card p-4 sm:p-5">
                <h2 class="mb-3 text-lg font-bold">Tesseramento</h2>
                <p v-if="person.type === 'founder'" class="text-sm">Socio fondatore: la tessera è sempre rinnovata.</p>
                <ul v-if="person.memberships.length" class="list-group mb-4">
                    <li v-for="m in person.memberships" :key="m.id" class="list-row" :class="m.valid ? '' : 'opacity-60'">
                        <span class="min-w-0 flex-1">
                            <span class="block font-semibold" :class="m.valid ? '' : 'line-through'">Tessera {{ m.social_year }}</span>
                            <span class="caption block">fino al {{ m.valid_to }} · {{ { payment: 'quota incassata', manual: 'senza incasso', import: 'importata', founder: 'fondatore' }[m.source] }}</span>
                            <span v-if="m.replaced_by" class="caption block">Sostituita dalla tessera {{ m.replaced_by }}: resta registrata e i pagamenti non cambiano.</span>
                        </span>
                        <span v-if="m.valid" class="badge badge-ok">Valida</span><span v-else-if="m.replaced_by" class="badge badge-neutral">Sostituita</span><span v-else class="badge badge-neutral">Annullata</span>
                        <button v-if="canEdit && m.valid && m.source !== 'payment'" type="button" class="btn btn-ghost btn-sm" @click="revoke(m.id)">Togli</button>
                    </li>
                </ul>
                <form v-if="canEdit && person.type !== 'founder' && !person.left_on" class="grid gap-3 sm:grid-cols-4" @submit.prevent="submitRenew">
                    <p class="text-sm sm:col-span-4"><span class="font-semibold">Tessera di questo incasso: {{ renewal.year }}</span><template v-if="renewal.free"> ({{ renewal.free }} in omaggio, perché si iscrive negli ultimi giorni dell’anno fiscale)</template>. L'anno lo sceglie il programma: di norma è quello in corso; negli ultimi giorni dell’anno fiscale chi ha già la tessera prende quella dell’anno dopo.</p>
                    <label :class="label"><span class="font-semibold">Quota</span><input v-model="renew.amount" inputmode="decimal" :class="field" required /></label>
                    <label :class="label"><span class="font-semibold">Data</span><input v-model="renew.date" type="date" :class="field" required /></label>
                    <label :class="label"><span class="font-semibold">Conto</span>
                        <select v-model="renew.account_id" :class="field"><option v-for="a in accounts" :key="a.id" :value="a.id">{{ a.name }}</option></select></label>
                    <div class="flex items-end"><button type="submit" class="btn-block btn btn-primary" :disabled="renew.processing">Incassa e rinnova</button></div>
                    <p class="text-sm text-muted sm:col-span-5">L'incasso va in prima nota con la ricevuta; annullandolo la tessera non vale più.</p>
                </form>
                <form v-if="canEdit && person.type !== 'founder' && !person.left_on" class="mt-4 flex flex-wrap items-end gap-3 border-t border-line pt-4" @submit.prevent="submitGrant">
                    <label :class="label" class="min-w-64 flex-1"><span class="font-semibold">Tessera senza incasso: motivo</span><input v-model="grant.reason" required placeholder="es. socio onorario" :class="field" /></label>
                    <button type="submit" class="btn btn-secondary">Registra la tessera {{ grant.social_year }}</button>
                </form>
            </section>

            <section v-if="memberArea && !isGuest && person.type !== 'guardian'" v-show="tab === 'tessera'" class="mt-4 card p-4 sm:p-5">
                <h2 class="mb-2 text-lg font-bold">Tessera digitale e codice QR</h2>
                <div class="flex flex-wrap gap-2">
                    <button type="button" class="btn btn-secondary" @click="showCard">Mostra il codice QR</button>
                    <a class="btn btn-secondary" :href="`/gestionale/soci/${person.id}/tessera/pdf`" target="_blank" rel="noopener">Stampa la tessera (PDF)</a>
                    <button v-if="canEdit" type="button" class="btn btn-ghost" @click="regenerateCard">Rigenera il codice</button>
                    <Link v-if="(page.props.org?.can ?? []).includes('org.settings')" class="btn btn-ghost" href="/gestionale/area-soci/tessera">Cambia l'aspetto</Link>
                </div>
                <p v-if="cardMessage" class="mt-2 text-sm font-semibold" role="status">{{ cardMessage }}</p>
                <template v-if="memberCard">
                    <p class="mt-3 text-sm">{{ memberCard.active ? 'Tessera in regola' : 'Tessera non in regola' }}<template v-if="memberCard.valid_to">, fino al {{ memberCard.valid_to }}</template>.</p>
                    <!-- SVG generato dal server con QrCode::svg: nessun testo dell'utente dentro, l'etichetta è fissa. -->
                    <div class="mt-2 w-48 rounded-xl bg-white p-2" v-html="memberCard.qr" />
                </template>
            </section>

            <section v-if="person.certificates" v-show="tab === 'salute'" class="card p-4 sm:p-5">
                <div class="mb-3 flex flex-wrap items-center gap-3">
                    <h2 class="text-lg font-bold">Certificato medico</h2>
                    <span class="rounded px-2 py-0.5 text-sm font-semibold" :class="certBadge[person.certificates.status]">{{ person.certificates.label }}</span>
                </div>
                <p class="mb-3 text-sm text-muted">È un dato sanitario: resta traccia di chi lo apre.</p>
                <table v-if="person.certificates.items.length" class="mb-4 w-full text-sm">
                    <thead class="text-left text-muted"><tr><th class="py-2">Tipo</th><th class="py-2">Medico</th><th class="py-2">Rilascio</th><th class="py-2">Scadenza</th><th class="py-2"></th></tr></thead>
                    <tbody>
                        <tr v-for="c in person.certificates.items" :key="c.id" class="border-t border-line" :class="c.current ? 'font-semibold' : 'text-muted'">
                            <td class="py-2">{{ c.kind }}</td><td class="py-2">{{ c.doctor ?? '' }}</td><td class="py-2">{{ c.issued_on }}</td><td class="py-2">{{ c.expires_on }}</td>
                            <td class="space-x-3 py-2 text-right">
                                <a v-if="c.has_file" :href="`/gestionale/certificati/${c.id}/file`" class="text-accent hover:underline">Scarica</a>
                                <button v-if="canEdit" type="button" class="text-danger hover:underline" @click="deleteCert(c)">Elimina</button>
                            </td>
                        </tr>
                    </tbody>
                </table>
                <form v-if="canEdit" class="grid gap-3 sm:grid-cols-5" @submit.prevent="addCert">
                    <label :class="label"><span class="font-semibold">Tipo</span>
                        <select v-model="certForm.kind" :class="field"><option v-for="k in certificateKinds" :key="k.value" :value="k.value">{{ k.label }}</option></select></label>
                    <label :class="label"><span class="font-semibold">Rilascio</span><input v-model="certForm.issued_on" type="date" :class="field" required @change="certForm.expires_on = nextYear(certForm.issued_on)" /></label>
                    <label :class="label"><span class="font-semibold">Scadenza</span><input v-model="certForm.expires_on" type="date" :class="field" required /></label>
                    <label :class="label"><span class="font-semibold">Medico</span><input v-model="certForm.doctor" :class="field" /></label>
                    <label :class="label"><span class="font-semibold">File (PDF o foto)</span><input type="file" accept="application/pdf,image/jpeg,image/png" class="block w-full text-sm" :disabled="$page.props.demo_uploads_off" @input="certForm.file = $event.target.files[0]" /></label>
                    <p v-if="$page.props.demo_uploads_off" class="mt-1 text-sm font-semibold text-warn-ink">Nella demo il caricamento dei file è spento.</p>
                    <div class="sm:col-span-5"><button type="submit" class="btn btn-primary" :disabled="certForm.processing">Registra il certificato</button></div>
                    <p v-if="certForm.errors.file || certForm.errors.expires_on" class="text-sm text-danger sm:col-span-5">{{ certForm.errors.file || certForm.errors.expires_on }}</p>
                </form>
            </section>

            <section v-if="person.minor || person.guardians.length" v-show="tab === 'famiglia'" class="mb-4 card p-4 sm:p-5">
                <h2 class="mb-3 text-lg font-bold">Genitori o tutori</h2>
                <p v-if="!person.guardians.length" class="mb-3 text-sm text-muted">Nessun genitore o tutore collegato. Collegane uno: entrerà nell'area soci al posto del minore.</p>
                <ul class="mb-4 space-y-2 text-sm">
                    <li v-for="g in person.guardians" :key="g.id" class="flex flex-wrap items-center gap-3">
                        <Link :href="`/gestionale/soci/${g.id}`" class="font-semibold text-accent hover:underline">{{ g.name }}</Link>
                        <span class="text-muted">{{ g.email ?? 'senza email' }}</span>
                        <span v-if="g.operative" class="rounded bg-salvia/15 px-2 py-0.5">entra nell’area soci</span>
                        <template v-if="canEdit">
                            <button v-if="!g.operative" type="button" class="text-accent hover:underline" @click="makeOperative(g)">Dai a questa persona l'accesso all'area soci</button>
                            <button type="button" class="text-danger hover:underline" @click="unlinkGuardian(g)">Scollega</button>
                        </template>
                    </li>
                </ul>
                <form v-if="canEdit && person.guardians.length < 2" class="flex flex-wrap items-end gap-3" @submit.prevent="linkGuardian">
                    <div class="min-w-64 flex-1 space-y-1 text-sm"><label for="guardian" class="font-semibold">Collega un genitore o tutore</label><PersonPicker id="guardian" v-model="guardianForm.guardian_id" /></div>
                    <button type="submit" class="btn btn-secondary" :disabled="!guardianForm.guardian_id">Collega</button>
                </form>
            </section>

            <section v-show="tab === 'storico'" class="card space-y-5 p-4 sm:p-5" aria-labelledby="history-title">
                <h2 id="history-title" class="text-lg font-bold">Attività e pagamenti</h2>
                <p v-if="!person.history.courses.length" class="text-sm text-muted">Non è iscritto a nessun corso o evento. Si iscrive dalla scheda dell'attività.</p>
                <details v-for="c in person.history.courses" :key="c.activity_id" class="rounded border border-line p-3">
                    <summary class="cursor-pointer text-sm">
                        <Link v-if="seesActivities" :href="`/gestionale/attivita/${c.activity_id}`" class="font-semibold text-accent hover:underline">{{ c.name }}</Link><span v-else class="font-semibold">{{ c.name }}</span>
                        <span class="text-muted"> · {{ c.kind }} · {{ c.year }}</span>
                        <span :class="c.regular ? 'text-success' : 'font-semibold text-danger'"> — {{ c.regular ? 'in regola' : `da versare ${euro(c.due - c.paid)}` }}</span>
                    </summary>
                    <p class="mt-2 text-sm text-muted">{{ c.to ? `Disdetto (ultimo mese dovuto: ${c.to})` : `Iscritto da ${c.from}` }}<span v-if="c.archived"> · attività archiviata</span></p>
                    <table v-if="c.months.length" class="mt-2 w-full text-sm">
                        <thead><tr class="text-left text-muted"><th class="py-1">Mese</th><th>Dovuto</th><th>Versato</th><th>Stato</th></tr></thead>
                        <tbody>
                            <tr v-for="m in c.months" :key="m.month" class="border-t border-line"><td class="py-1">{{ m.month }}</td><td>{{ euro(m.due) }}</td><td>{{ euro(m.paid) }}</td><td>{{ m.state }}</td></tr>
                        </tbody>
                    </table>
                </details>

                <template v-if="person.history.bookings.length">
                    <h3 class="font-bold">Eventi e prenotazioni</h3>
                    <table class="w-full text-sm">
                        <thead><tr class="text-left text-muted"><th class="py-1">Data</th><th>Evento</th><th>Contributo</th><th>Stato</th></tr></thead>
                        <tbody>
                            <tr v-for="(b, i) in person.history.bookings" :key="i" class="border-t border-line">
                                <td class="py-1">{{ b.date }}<span v-if="b.start"> {{ b.start }}</span></td>
                                <td><Link v-if="seesActivities" :href="`/gestionale/attivita/${b.activity_id}`" class="text-accent hover:underline">{{ b.name }}</Link><template v-else>{{ b.name }}</template></td>
                                <td>{{ euro(b.fee) }}</td>
                                <td>{{ b.state }}</td>
                            </tr>
                        </tbody>
                    </table>
                </template>

                <template v-if="person.movements">
                    <h3 class="font-bold">Ultimi movimenti</h3>
                    <p v-if="!person.movements.length" class="text-sm text-muted">Nessun movimento a suo nome.</p>
                    <ul v-else class="space-y-1 text-sm">
                        <li v-for="m in person.movements" :key="m.id">{{ new Date(`${m.date}T00:00`).toLocaleDateString('it-IT') }} · <span :class="m.type === 'income' ? 'text-ok-ink' : 'text-danger'">{{ m.type === 'income' ? '+' : '−' }}{{ euro(m.cents) }}</span> · {{ m.category }}<span v-if="m.activity" class="text-muted"> · {{ m.activity }}</span></li>
                    </ul>
                    <p v-if="(page.props.org?.can ?? []).includes('accounting.funds')" class="text-sm"><a :href="`/gestionale/prima-nota?persona=${person.id}`" class="text-accent hover:underline">Tutti i suoi movimenti in prima nota</a></p>
                </template>

                <template v-if="person.statement_years && person.statement_years.length">
                    <h3 class="font-bold">Attestazione dei versamenti</h3>
                    <p class="flex flex-wrap gap-3 text-sm"><a v-for="y in person.statement_years" :key="y" :href="`/gestionale/persone/${person.id}/attestazione/${y}.pdf`" class="text-accent hover:underline">Anno {{ y }} (PDF)</a></p>
                </template>

                <template v-if="person.receipts && person.receipts.length">
                    <h3 class="font-bold">Ricevute</h3>
                    <ul class="space-y-1 text-sm">
                        <li v-for="r in person.receipts" :key="r.id">
                            <a :href="`/gestionale/ricevute/${r.id}.pdf`" class="text-accent hover:underline">Ricevuta {{ r.number }}</a>
                            <span class="text-muted"> · {{ r.date }} · {{ euro(r.total) }} · {{ r.description }}</span>
                        </li>
                    </ul>
                </template>
            </section>

            <section v-show="tab === 'consensi'" class="card p-4 sm:p-5" aria-labelledby="consents-title">
                <h2 id="consents-title" class="mb-3 text-lg font-bold">Consensi</h2>
                <p v-if="person.sensitive && (page.props.org?.can ?? []).includes('health.view')" class="mb-4 text-sm"><a :href="`/gestionale/soci/${person.id}/dati-personali.json`" class="btn btn-secondary">Scarica tutti i suoi dati (richiesta di accesso GDPR)</a> <span class="text-muted">File JSON con anagrafica, tessere, corsi, prenotazioni e il resto. Lo scarico resta nel registro delle azioni.</span></p>
                <div v-if="canEdit" class="mb-4 flex flex-wrap gap-3 text-sm">
                    <label class="space-y-1"><span class="block">Come è stato dato</span>
                        <select v-model="consentForm.source" class="field w-auto"><option v-for="s in consentSources" :key="s.value" :value="s.value">{{ s.label }}</option></select>
                    </label>
                    <label v-if="person.minor" class="space-y-1"><span class="block">Dato da</span>
                        <select v-model="consentForm.given_by" class="field w-auto">
                            <option value="">scegli il genitore o tutore</option>
                            <option v-for="g in person.guardians" :key="g.id" :value="g.id">{{ g.name }}</option>
                        </select>
                    </label>
                </div>
                <ul class="divide-y divide-line text-sm">
                    <li v-for="c in consentChannels" :key="c.value" class="flex flex-wrap items-center gap-3 py-2">
                        <span class="min-w-48 font-semibold">{{ c.label }}</span>
                        <template v-if="person.consents[c.value]">
                            <span :class="person.consents[c.value].granted ? 'rounded bg-salvia/15 px-2 py-0.5' : 'rounded bg-surface px-2 py-0.5'">{{ person.consents[c.value].granted ? 'dato' : 'revocato' }}</span>
                            <span class="text-muted">{{ person.consents[c.value].at }} · {{ person.consents[c.value].source }}<template v-if="person.consents[c.value].given_by"> · da {{ person.consents[c.value].given_by }}</template></span>
                        </template>
                        <span v-else class="text-muted">non registrato</span>
                        <span v-if="canEdit" class="ml-auto flex gap-3">
                            <button v-if="!person.consents[c.value]?.granted" type="button" class="text-accent hover:underline" :disabled="consentForm.processing" @click="setConsent(c.value, true)">Registra consenso</button>
                            <button v-else type="button" class="text-danger hover:underline" :disabled="consentForm.processing" @click="setConsent(c.value, false)">Revoca</button>
                        </span>
                    </li>
                </ul>
            </section>

            <section v-if="person.dependents.length" v-show="tab === 'famiglia'" class="card p-4 sm:p-5">
                <h2 class="mb-3 text-lg font-bold">È genitore o tutore di</h2>
                <ul class="space-y-1 text-sm"><li v-for="d in person.dependents" :key="d.id"><Link :href="`/gestionale/soci/${d.id}`" class="font-semibold text-accent hover:underline">{{ d.name }}</Link></li></ul>
            </section>

            <section v-if="canEdit && memberArea" v-show="tab === 'altro'" class="mb-4 card p-4 sm:p-5" aria-labelledby="area-title">
                <h2 id="area-title" class="mb-2 text-lg font-bold">Area soci</h2>
                <p class="mb-3 text-sm text-muted">Con l'email entra da solo: riceve un link e un codice. Senza email, prepara un link d'accesso (vale 7 giorni, una volta sola) e mandalo su WhatsApp.</p>
                <div class="flex flex-wrap gap-3 text-sm">
                    <button type="button" class="btn btn-secondary" @click="memberPost('link')">Prepara il link d'accesso</button>
                    <button type="button" class="btn btn-danger" @click="memberPost('esci')">Chiudi i suoi accessi</button>
                    <button type="button" class="btn btn-secondary" @click="confirmTwoFactorOff">Spegni la sua verifica in due passaggi</button>
                </div>
                <p class="mt-2 text-xs text-muted">Solo se ha perso il telefono e i codici di riserva, e dopo esserti accertato che sia davvero la persona: la verifica si spegne, i suoi accessi si chiudono e riceve un'email di avviso.</p>
                <div v-if="accessLink" class="mt-3 flex flex-wrap items-center gap-2">
                    <input :value="accessLink" readonly class="min-w-64 flex-1 rounded-lg border border-line bg-surface px-3 py-2 text-sm" aria-label="Link d'accesso" @focus="$event.target.select()" />
                    <button type="button" class="btn btn-primary btn-sm" @click="copyLink">Copia</button>
                </div>
                <p v-if="accessError" class="mt-2 text-sm text-danger" role="alert">{{ accessError }}</p>
                <p v-if="accessDone" class="mt-2 text-sm" role="status">{{ accessDone }}</p>
            </section>

            <section v-if="canEdit && !person.left_on && person.can_suspend" v-show="tab === 'altro'" class="mb-4 card p-4 sm:p-5">
                <h2 class="mb-2 text-lg font-bold">Sospensione</h2>
                <template v-if="person.suspended_on">
                    <p class="mb-3 text-sm">Socio sospeso dal {{ person.suspended_on }} (inattivo): non si prenota, non si iscrive e non gli si incassa la quota finché non lo riattivi.</p>
                    <button type="button" class="btn btn-secondary" @click="reactivate">Riattiva il socio</button>
                </template>
                <template v-else>
                    <p class="mb-3 text-sm text-muted">Un socio sospeso diventa inattivo finché non lo riattivi. Dopo un anno fiscale in attesa di rinnovo il gestionale lo sospende da solo.</p>
                    <button type="button" class="btn btn-secondary" @click="suspend">Sospendi</button>
                </template>
            </section>

            <section v-if="canEdit && !person.left_on" v-show="tab === 'altro'" class="card p-4 sm:p-5">
                <h2 class="mb-3 text-lg font-bold">Uscita dall'associazione</h2>
                <form class="flex flex-wrap items-end gap-3" @submit.prevent="submitLeave">
                    <label :class="label"><span class="font-semibold">Data</span><input v-model="leave.date" type="date" :class="field" required /></label>
                    <label :class="label" class="min-w-64 flex-1"><span class="font-semibold">Motivo (facoltativo)</span><input v-model="leave.reason" :class="field" /></label>
                    <button type="submit" class="btn btn-secondary">Registra l'uscita</button>
                </form>
            </section>

            <section v-if="canDelete" v-show="tab === 'altro'" class="mt-4 card p-4 sm:p-5" aria-labelledby="delete-title">
                <h2 id="delete-title" class="mb-2 text-lg font-bold">Elimina persona</h2>
                <p class="mb-3 text-sm text-muted">Nome, contatti, dati personali, accessi all'area soci e certificati medici si cancellano per sempre. Movimenti e ricevute restano, senza il nome; il libro soci degli anni fiscali già chiusi resta com'è, per legge.</p>
                <button type="button" class="btn btn-danger" :disabled="destroyForm.processing" @click="submitDestroy">Elimina</button>
            </section>
        </template>

        <section v-if="canSettings && !person" class="mt-6 card p-4 sm:p-5">
            <h2 class="mb-3 text-lg font-bold">Impostazioni di soci e attività</h2>
            <form class="flex flex-wrap items-end gap-3" @submit.prevent="submitSettings">
                <label :class="label"><span class="font-semibold">Da che mese iniziano corsi ed eventi (anno delle attività)?</span>
                    <select v-model="settingsForm.start_month" :class="field"><option v-for="(m, i) in months" :key="m" :value="i + 1">{{ m }}</option></select><span class="block text-sm text-muted">La tessera, le quote e gli incassi seguono invece l'anno fiscale.</span></label>
                <label :class="label"><span class="font-semibold">Quota associativa</span><input v-model="settingsForm.fee" inputmode="decimal" :class="field" /></label>
                <label :class="label"><span class="font-semibold">Sconto nucleo familiare (%)</span><input v-model="settingsForm.family_discount_pct" type="number" min="0" max="100" :class="field" /></label>
                <label :class="label"><span class="font-semibold">Preavviso certificati (giorni)</span><input v-model="settingsForm.warn_days" type="number" min="1" max="365" :class="field" /></label>
                <label v-if="settings.keep_months !== null" :class="label"><span class="font-semibold">Certificati scaduti (mesi)</span><input v-model="settingsForm.keep_months" type="number" min="1" max="120" :class="field" />
                    <span class="block max-w-md text-sm text-muted">Mesi dopo la scadenza in cui un certificato si cancella, con il suo file. Uno sostituito da uno più recente si cancella 30 giorni dopo l'inizio del nuovo. Trenta giorni prima compaiono in cima alla pagina dei certificati, dove puoi tenerli ancora 12 mesi.</span></label>
                <button type="submit" class="btn btn-secondary">Salva</button>
            </form>
        </section>
    </AppLayout>
</template>
