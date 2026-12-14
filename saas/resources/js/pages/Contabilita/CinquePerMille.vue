<script setup>
import { Head, router, useForm } from '@inertiajs/vue3';
import AppLayout from '../../layouts/AppLayout.vue';
import PageHeader from '../../components/ui/PageHeader.vue';

const props = defineProps({
    text: String, customText: String, reminders: Boolean, taxCodeMissing: Boolean, rows: Array, today: String, suggestedYear: Number, canEdit: Boolean, canSettings: Boolean,
});

const textForm = useForm({ text: props.customText });
const saveText = () => textForm.put('/gestionale/cinque-per-mille/messaggio', { preserveScroll: true });
const toggleReminders = (e) => router.put('/gestionale/cinque-per-mille/promemoria', { on: e.target.checked }, { preserveScroll: true });
const copyText = () => navigator.clipboard?.writeText(props.text);

const add = useForm({ tax_year: props.suggestedYear, amount: '', choices: 0, received_on: props.today });
const submitAdd = () => add.post('/gestionale/cinque-per-mille', { preserveScroll: true, onSuccess: () => add.reset('amount', 'choices') });

const reportForms = {};
const reportForm = (r) => (reportForms[r.id] ??= useForm({ reported_on: props.today, report_notes: '' }));
const markForms = {};
const markForm = (r, what) => (markForms[r.id + what] ??= useForm({ date: props.today, url: '' }));
const submitReport = (r) => reportForm(r).post(`/gestionale/cinque-per-mille/${r.id}/rendiconto`, { preserveScroll: true });
const submitMark = (r, what) => markForm(r, what).post(`/gestionale/cinque-per-mille/${r.id}/${what}`, { preserveScroll: true });
const remove = (r) => window.confirm(`Eliminare il 5 per mille ${r.tax_year}?`) && router.delete(`/gestionale/cinque-per-mille/${r.id}`, { preserveScroll: true });
const tone = (s) => ({ overdue: 'text-danger font-semibold', due_soon: 'text-warn-ink font-semibold' })[s] ?? 'text-muted';
const field = 'field';
</script>

<template>
    <Head title="5 per mille" />
    <AppLayout>
        <PageHeader title="5 per mille" subtitle="Il messaggio per chiedere la firma ai soci e i contributi ricevuti, con le scadenze del rendiconto sull’utilizzo." />

        <p v-if="taxCodeMissing" class="mb-4 rounded border border-warn-ink/30 bg-warn-soft p-3 text-sm text-warn-ink" role="note">Manca il codice fiscale dell’associazione nei Dati dell’ente: senza, non si può chiedere il 5 per mille.</p>

        <section class="card space-y-3 p-4 sm:p-5">
            <h2 class="text-lg font-bold">Chiedi il 5 per mille ai soci</h2>
            <p class="rounded bg-surface-2 p-3 text-sm">{{ text }}</p>
            <button type="button" class="btn btn-secondary btn-sm" @click="copyText">Copia il testo</button>
            <form v-if="canSettings" class="space-y-2" @submit.prevent="saveText">
                <label class="block space-y-1 text-sm"><span class="font-semibold">Il tuo messaggio</span>
                    <span class="block text-muted">Vuoto = il messaggio standard. Puoi usare {associazione} e {codice_fiscale}.</span>
                    <textarea v-model="textForm.text" rows="3" maxlength="1000" :class="field"></textarea></label>
                <button type="submit" class="btn btn-secondary btn-sm">Salva il messaggio</button>
            </form>
        </section>

        <section class="mt-4 card p-4 sm:p-5">
            <label class="flex items-start gap-2 text-sm"><input type="checkbox" :checked="reminders" :disabled="!canSettings" class="mt-1" @change="toggleReminders" />
                <span><span class="font-semibold">Promemoria delle scadenze in Bacheca</span>
                    <span class="block text-muted">Rendiconto, trasmissione e pubblicazione sul sito. Accesi di partenza; spegnili se l’associazione non aderisce al 5 per mille.</span></span></label>
        </section>

        <section class="mt-8">
            <h2 class="mb-1 text-lg font-bold">Contributi ricevuti</h2>
            <p class="mb-3 text-sm text-muted">Per ogni contributo: il rendiconto sull’utilizzo con la relazione illustrativa, la trasmissione dalla piattaforma servizi.lavoro.gov.it quando è dovuta e la pubblicazione sul sito, se il commercialista dell’associazione la ritiene necessaria. Scadenze, soglia e pubblicazione si cambiano dalle Regole fiscali. Un contributo rendicontato non si elimina: il rendiconto va conservato.</p>
            <p v-if="!rows.length" class="text-sm text-muted">Nessun contributo registrato.</p>
            <ul class="space-y-3">
                <li v-for="r in rows" :key="r.id" class="card space-y-2 p-4">
                    <div class="flex flex-wrap items-baseline justify-between gap-2">
                        <p class="font-semibold">Anno di imposta {{ r.tax_year }} · {{ r.amount }}<span v-if="r.choices" class="font-normal text-muted"> · {{ r.choices }} scelte</span></p>
                        <p class="text-sm" :class="tone(r.status)">{{ r.status_label }}</p>
                    </div>
                    <p class="text-sm text-muted">Accreditato il {{ r.received_on }} · rendiconto entro il {{ r.due }}<span v-if="r.must_send"> · trasmissione entro il {{ r.send_by }}</span><span v-if="r.must_publish"> · pubblicazione entro il {{ r.publish_by }}</span></p>
                    <template v-if="r.reported_on">
                        <details class="text-sm"><summary class="cursor-pointer">Rendiconto del {{ r.reported_on }}</summary><p class="mt-2 whitespace-pre-line">{{ r.report_notes }}</p></details>
                        <p v-if="r.must_send" class="text-sm">Trasmesso: {{ r.sent_on ?? 'non ancora' }}</p>
                        <p v-if="r.must_publish || r.published_on" class="text-sm">Pubblicato sul sito: {{ r.published_on ?? 'non ancora' }}<a v-if="r.published_url" :href="r.published_url" target="_blank" rel="noopener" class="ml-2 text-accent hover:underline">apri</a></p>
                        <form v-if="canEdit && r.must_send && !r.sent_on" class="flex flex-wrap items-end gap-2" @submit.prevent="submitMark(r, 'trasmesso')">
                            <label class="space-y-1 text-sm"><span class="font-semibold">Trasmesso il</span><input v-model="markForm(r, 'trasmesso').date" type="date" required :class="field" /></label>
                            <button type="submit" class="btn btn-secondary btn-sm">Segna come trasmesso</button>
                        </form>
                        <form v-if="canEdit && r.must_publish && !r.published_on" class="flex flex-wrap items-end gap-2" @submit.prevent="submitMark(r, 'pubblicato')">
                            <label class="space-y-1 text-sm"><span class="font-semibold">Pubblicato il</span><input v-model="markForm(r, 'pubblicato').date" type="date" required :class="field" /></label>
                            <label class="min-w-56 flex-1 space-y-1 text-sm"><span class="font-semibold">Indirizzo della pagina</span><input v-model="markForm(r, 'pubblicato').url" type="url" maxlength="500" placeholder="https://" :class="field" /></label>
                            <button type="submit" class="btn btn-secondary btn-sm">Segna come pubblicato</button>
                        </form>
                    </template>
                    <form v-else-if="canEdit" class="space-y-2" @submit.prevent="submitReport(r)">
                        <label class="block space-y-1 text-sm"><span class="font-semibold">Rendiconto del</span><input v-model="reportForm(r).reported_on" type="date" required :class="field" /></label>
                        <label class="block space-y-1 text-sm"><span class="font-semibold">Come è stato usato il contributo</span><textarea v-model="reportForm(r).report_notes" rows="3" maxlength="5000" required :class="field"></textarea></label>
                        <div class="flex gap-3">
                            <button type="submit" class="btn btn-secondary btn-sm">Registra il rendiconto</button>
                            <button type="button" class="btn btn-ghost btn-sm text-danger" @click="remove(r)">Elimina</button>
                        </div>
                    </form>
                </li>
            </ul>
        </section>

        <form v-if="canEdit" class="mt-8 card space-y-3 p-4 sm:p-5" @submit.prevent="submitAdd">
            <h2 class="text-lg font-bold">Registra un contributo</h2>
            <p class="text-sm text-muted">L’incasso va registrato anche in prima nota, come entrata.</p>
            <div class="grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
                <label class="space-y-1 text-sm"><span class="font-semibold">Anno di imposta</span><input v-model.number="add.tax_year" type="number" min="2006" required :class="field" /></label>
                <label class="space-y-1 text-sm"><span class="font-semibold">Importo €</span><input v-model="add.amount" inputmode="decimal" required :class="field" /></label>
                <label class="space-y-1 text-sm"><span class="font-semibold">Scelte</span><input v-model.number="add.choices" type="number" min="0" :class="field" /></label>
                <label class="space-y-1 text-sm"><span class="font-semibold">Accreditato il</span><input v-model="add.received_on" type="date" required :class="field" /></label>
            </div>
            <button type="submit" class="btn btn-primary" :disabled="add.processing">Registra</button>
        </form>
    </AppLayout>
</template>
