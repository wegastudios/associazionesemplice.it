<script setup>
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import AppLayout from '../../layouts/AppLayout.vue';
import PersonPicker from '../../components/PersonPicker.vue';

const props = defineProps({
    status: String, statuses: Array, rows: Array, kinds: Array, kmRate: { type: String, default: null }, settings: Object, selfcertLimits: Object,
    detail: { type: Object, default: null }, accounts: { type: Array, default: () => [] }, today: String, canManage: Boolean, canPay: Boolean,
});
const page = usePage();
const errors = computed(() => page.props.errors ?? {});
const field = 'field';
const badge = { requested: 'bg-giallo/25', approved: 'bg-giallo/25', paid: 'bg-salvia/15', rejected: 'bg-danger/15 text-danger', cancelled: 'bg-surface' };
const filter = (stato) => router.get('/gestionale/rimborsi', stato ? { stato } : {}, { preserveScroll: true });
const exportUrl = computed(() => `/gestionale/rimborsi/esporta${props.status ? `?stato=${props.status}` : ''}`);

const create = useForm({ person_id: '', kind: 'documented', expense_date: props.today, description: '', amount: '', km: '', file: null });
const fileInput = ref(null);
const submit = () => create
    .transform((d) => ({ ...d, km: d.kind === 'km' ? d.km : null, amount: d.kind === 'km' ? null : d.amount }))
    .post('/gestionale/rimborsi', { forceFormData: true, preserveScroll: true, onSuccess: () => { create.reset(); if (fileInput.value) fileInput.value.value = ''; } });

const reason = ref('');
const pay = useForm({ account_id: props.accounts[0]?.id ?? '', paid_on: props.today });
const act = (path, question, data = {}) => (!question || window.confirm(question))
    && router.post(`/gestionale/rimborsi/${props.detail.id}/${path}`, data, { preserveScroll: true, onSuccess: () => { reason.value = ''; } });
const submitPay = () => pay.post(`/gestionale/rimborsi/${props.detail.id}/paga`, { preserveScroll: true });

const conf = useForm({ km_rate: props.settings.km_rate, self_approve: props.settings.self_approve });
const saveSettings = () => conf.post('/gestionale/rimborsi/impostazioni', { preserveScroll: true });
</script>

<template>
    <Head :title="detail ? `Rimborso n. ${detail.number}` : 'Rimborsi ai volontari'" />
    <AppLayout>
        <template v-if="detail">
            <p class="mb-2 text-sm"><Link href="/gestionale/rimborsi" class="font-semibold text-accent hover:underline">← Tutti i rimborsi</Link></p>
            <h1 class="mb-4 text-2xl font-bold">Rimborso n. {{ detail.number }}</h1>
            <section class="card mb-6 p-4 sm:p-5">
                <dl class="grid gap-x-6 gap-y-2 text-sm sm:grid-cols-[12rem_1fr]">
                    <dt class="font-semibold">Volontario</dt><dd>{{ detail.person }}</dd>
                    <dt class="font-semibold">Tipo</dt><dd>{{ detail.kind }}</dd>
                    <dt class="font-semibold">Data della spesa</dt><dd>{{ detail.date }}</dd>
                    <dt class="font-semibold">Descrizione</dt><dd>{{ detail.description }}</dd>
                    <dt class="font-semibold">Importo</dt><dd class="font-bold tabular-nums">{{ detail.amount }}</dd>
                    <template v-if="detail.has_file"><dt class="font-semibold">Giustificativo</dt><dd><a :href="`/gestionale/rimborsi/${detail.id}/file`" target="_blank" class="text-accent hover:underline">Apri il file</a></dd></template>
                    <dt class="font-semibold">Stato</dt>
                    <dd><span class="rounded px-2 py-0.5 font-semibold" :class="badge[detail.status]">{{ detail.status_label }}</span>
                        <span v-if="detail.status === 'rejected'"> — {{ detail.reject_reason }}</span>
                        <span v-if="detail.status === 'paid'"> il {{ detail.paid_on }}<template v-if="(page.props.org?.can ?? []).includes('accounting.funds')"> — <Link href="/gestionale/prima-nota" class="text-accent hover:underline">movimento in prima nota</Link></template></span>
                    </dd>
                </dl>
            </section>

            <p v-if="errors.refund" class="mb-4 font-semibold text-danger" role="alert">{{ errors.refund }}</p>

            <section v-if="canManage && (detail.status === 'requested' || detail.status === 'approved')" class="card mb-6 space-y-4 p-4 text-sm sm:p-5">
                <div v-if="detail.status === 'requested'" class="flex flex-wrap gap-2">
                    <button type="button" class="btn btn-primary" @click="act('approva', 'Approvare questo rimborso?')">Approva</button>
                    <button type="button" class="btn btn-secondary" @click="act('annulla', 'Annullare la richiesta?')">Annulla la richiesta</button>
                </div>
                <form class="flex flex-wrap items-center gap-2" @submit.prevent="act('rifiuta', null, { reason })">
                    <input v-model="reason" :class="field" class="w-auto min-w-64 flex-1" maxlength="255" placeholder="Motivo del rifiuto" aria-label="Motivo del rifiuto" required />
                    <button type="submit" class="btn btn-secondary">Rifiuta</button>
                </form>
            </section>

            <section v-if="canPay && detail.status === 'approved'" class="card mb-6 space-y-2 p-4 text-sm sm:p-5" aria-labelledby="pay-title">
                <h2 id="pay-title" class="text-lg font-bold">Pagamento</h2>
                <form class="flex flex-wrap items-center gap-2" @submit.prevent="submitPay">
                    <span>Pagato dal conto</span>
                    <select v-model="pay.account_id" :class="field" class="w-auto" aria-label="Conto"><option v-for="a in accounts" :key="a.id" :value="a.id">{{ a.name }}</option></select>
                    <span>il</span>
                    <input v-model="pay.paid_on" type="date" :max="today" :class="field" class="w-auto" aria-label="Data del pagamento" required />
                    <button type="submit" class="btn btn-primary" :disabled="pay.processing">Segna come pagato e registra in prima nota</button>
                </form>
                <p class="text-muted">Registra un'uscita nella voce «Rimborso spese socio/volontario» e la collega a questa richiesta.</p>
                <p v-if="pay.errors.account_id || pay.errors.paid_on" class="font-semibold text-danger" role="alert">{{ pay.errors.account_id || pay.errors.paid_on }}</p>
            </section>
        </template>

        <template v-else>
            <h1 class="mb-1 text-2xl font-bold">Rimborsi ai volontari</h1>
            <p class="mb-6 text-sm text-muted">I volontari chiedono il rimborso dall'area soci, oppure lo registri tu per loro. Qui approvi e paghi: il pagamento registra la spesa in prima nota e la collega alla richiesta. Per le spese documentate serve lo scontrino o la fattura; l'autocertificazione vale fino a {{ selfcertLimits.dayLimit }} al giorno e {{ selfcertLimits.monthLimit }} al mese per volontario, solo se l'assemblea ha deliberato i tipi di spesa.</p>

            <div class="mb-4 flex flex-wrap gap-2 text-sm font-semibold">
                <button v-for="s in statuses" :key="s.value" type="button" class="rounded-lg border border-line px-3 py-1.5"
                    :class="status === s.value ? 'bg-accent text-accent-ink' : 'bg-card'" @click="filter(s.value)">{{ s.label }} · {{ s.count }}</button>
                <button type="button" class="rounded-lg border border-line px-3 py-1.5" :class="status === '' ? 'bg-accent text-accent-ink' : 'bg-card'" @click="filter('')">Tutti</button>
                <a v-if="(page.props.org?.can ?? []).includes('accounting.refund.view')" :href="exportUrl" class="rounded-lg border border-line bg-card px-3 py-1.5">Esporta (CSV)</a>
            </div>

            <div class="card mb-6 overflow-x-auto">
                <table class="w-full text-sm">
                    <thead class="text-left text-muted">
                        <tr><th class="px-4 py-3">N.</th><th class="px-4 py-3">Volontario</th><th class="px-4 py-3">Data spesa</th><th class="px-4 py-3">Descrizione</th><th class="px-4 py-3">Tipo</th><th class="px-4 py-3 text-right">Importo</th><th class="px-4 py-3">Stato</th></tr>
                    </thead>
                    <tbody>
                        <tr v-if="!rows.length"><td colspan="7" class="px-4 py-6 text-center text-muted">Nessuna richiesta.</td></tr>
                        <tr v-for="r in rows" :key="r.id" class="border-t border-line">
                            <td class="px-4 py-3 tabular-nums"><Link :href="`/gestionale/rimborsi/${r.id}`" class="font-semibold text-accent hover:underline">{{ r.number }}</Link></td>
                            <td class="px-4 py-3">{{ r.person }}</td>
                            <td class="px-4 py-3">{{ r.date }}</td>
                            <td class="px-4 py-3">{{ r.description }}</td>
                            <td class="px-4 py-3">{{ r.kind }}</td>
                            <td class="px-4 py-3 text-right tabular-nums">{{ r.amount }}</td>
                            <td class="px-4 py-3"><span class="rounded px-2 py-0.5 font-semibold" :class="badge[r.status]">{{ r.status_label }}</span></td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <section v-if="canManage" class="card mb-6 p-4 sm:p-5" aria-labelledby="new-title">
                <h2 id="new-title" class="mb-3 text-lg font-bold">Registra una richiesta per un volontario</h2>
                <form class="grid gap-3 text-sm sm:grid-cols-2" @submit.prevent="submit">
                    <div class="space-y-1"><label for="refund-person" class="block font-semibold">Volontario *</label><PersonPicker id="refund-person" v-model="create.person_id" /></div>
                    <label class="space-y-1"><span class="block font-semibold">Tipo *</span>
                        <select v-model="create.kind" :class="field"><option v-for="k in kinds" :key="k.value" :value="k.value">{{ k.label }}</option></select></label>
                    <label class="space-y-1"><span class="block font-semibold">Data della spesa *</span><input v-model="create.expense_date" type="date" :max="today" :class="field" required /></label>
                    <label class="space-y-1"><span class="block font-semibold">Descrizione *</span><input v-model="create.description" :class="field" maxlength="255" required /></label>
                    <label v-if="create.kind !== 'km'" class="space-y-1"><span class="block font-semibold">Importo (€)</span><input v-model="create.amount" inputmode="decimal" :class="field" class="w-32" /></label>
                    <label v-else class="space-y-1"><span class="block font-semibold">Chilometri</span><input v-model="create.km" type="number" min="1" :class="field" class="w-28" />
                        <span class="block text-xs text-muted">Solo per il rimborso chilometrico: {{ kmRate }} al chilometro, l'importo si calcola da solo.</span></label>
                    <label class="space-y-1"><span class="block font-semibold">Giustificativo</span>
                        <input ref="fileInput" type="file" accept="image/*,application/pdf" :disabled="$page.props.demo_uploads_off" @input="create.file = $event.target.files[0] ?? null" />
                        <span class="block text-xs text-muted">Obbligatorio per le spese documentate.</span>
                        <span v-if="$page.props.demo_uploads_off" class="block text-xs font-semibold text-warn-ink">Nella demo il caricamento dei file è spento.</span></label>
                    <p v-if="Object.keys(create.errors).length" class="font-semibold text-danger sm:col-span-2" role="alert">{{ Object.values(create.errors)[0] }}</p>
                    <div class="sm:col-span-2"><button type="submit" class="btn btn-primary" :disabled="create.processing">Registra la richiesta</button></div>
                </form>
            </section>

            <section v-if="canManage" class="card p-4 sm:p-5" aria-labelledby="settings-title">
                <h2 id="settings-title" class="mb-3 text-lg font-bold">Impostazioni</h2>
                <form class="space-y-3 text-sm" @submit.prevent="saveSettings">
                    <label class="block space-y-1"><span class="block font-semibold">Tariffa al chilometro</span>
                        <span class="flex items-center gap-2"><input v-model="conf.km_rate" inputmode="decimal" :class="field" class="w-24" /> €</span>
                        <span class="block text-xs text-muted">Lascia vuoto per non offrire il rimborso chilometrico. Usa la tariffa deliberata dall'assemblea (per esempio le tabelle ACI).</span></label>
                    <div class="space-y-1"><span class="block font-semibold">Approvazione del proprio rimborso</span>
                        <label class="flex items-start gap-2"><input v-model="conf.self_approve" type="checkbox" class="mt-1" /> <span>Chi ha chiesto il rimborso può anche approvarlo e pagarlo</span></label>
                        <span class="block text-xs text-muted">Spento: serve un'altra persona della segreteria o del direttivo. Accendilo solo se l'ente ha una sola persona che gestisce la cassa.</span></div>
                    <p v-if="conf.errors.settings" class="font-semibold text-danger" role="alert">{{ conf.errors.settings }}</p>
                    <button type="submit" class="btn btn-secondary" :disabled="conf.processing">Salva le impostazioni</button>
                </form>
            </section>
        </template>
    </AppLayout>
</template>
