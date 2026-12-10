<script setup>
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import AppLayout from '../../layouts/AppLayout.vue';
import PersonPicker from '../../components/PersonPicker.vue';

const props = defineProps({ activity: Object, settings: Object, signerName: String, signers: Array, period: Object, people: Array, canEdit: Boolean, template: Object, defaults: Object, canTemplate: Boolean });

const labels = { president: 'Il presidente', staff: 'Il responsabile dell’attività', both: 'Presidente e responsabile' };
const form = useForm({
    enabled: !!props.settings.enabled, signers: props.settings.signers, signer_person_id: props.settings.signer_person_id, min_pct: props.settings.min_pct, custom_text: props.settings.custom_text,
});
const save = () => form.put(`/gestionale/attivita/${props.activity.id}/attestati`, { preserveScroll: true });
const date = (d) => (d ? d.split('-').reverse().join('/') : '');
const range = useForm({ dal: props.period.from, al: props.period.to });
const issue = (p) => router.post(`/gestionale/attivita/${props.activity.id}/attestati/rilascia`, { person_id: p.id, from: props.period.from, to: props.period.to }, { preserveScroll: true });
const send = (p) => {
    if (window.confirm(`Mandare l’attestato a ${p.name} per email?`)) {
        router.post(`/gestionale/attivita/${props.activity.id}/attestati/${p.issued.id}/invia`, {}, { preserveScroll: true });
    }
};
const tpl = useForm({ text: props.template.text, footer: props.template.footer });
const saveTpl = () => tpl.put('/gestionale/attivita/attestati/modello', { preserveScroll: true });
const apply = () => router.get(`/gestionale/attivita/${props.activity.id}/attestati`, { dal: range.dal, al: range.al }, { preserveScroll: true });
</script>

<template>
    <Head :title="`Attestati · ${activity.name}`" />
    <AppLayout>
        <p class="mb-2 text-sm"><Link :href="`/gestionale/attivita/${activity.id}`" class="text-accent hover:underline">← {{ activity.name }}</Link></p>
        <div class="mb-6">
            <h1 class="text-2xl font-bold">Attestati di partecipazione</h1>
            <p class="text-sm text-muted">Chi ha partecipato almeno alla percentuale di incontri scelta può avere l’attestato, dal giorno dopo la fine del periodo. È un attestato dell’associazione, non un titolo formativo riconosciuto.</p>
        </div>

        <form class="card mb-6 grid gap-3 p-4 sm:grid-cols-2" @submit.prevent="save">
            <label class="flex items-center gap-2 text-sm font-semibold sm:col-span-2"><input v-model="form.enabled" type="checkbox" :disabled="!canEdit" /> Attestati accesi per questa attività</label>
            <div>
                <label for="att-pct" class="mb-1 block text-sm font-semibold">Presenze minime (%)</label>
                <input id="att-pct" v-model="form.min_pct" type="number" min="0" max="100" class="field w-full" :disabled="!canEdit" />
            </div>
            <div>
                <label for="att-sign" class="mb-1 block text-sm font-semibold">Chi firma</label>
                <select id="att-sign" v-model="form.signers" class="field w-full" :disabled="!canEdit"><option v-for="s in signers" :key="s" :value="s">{{ labels[s] }}</option></select>
            </div>
            <div v-if="form.signers !== 'president'" class="sm:col-span-2">
                <label for="att-person" class="mb-1 block text-sm font-semibold">Responsabile che firma <span v-if="signerName" class="font-normal text-muted">(ora: {{ signerName }})</span></label>
                <PersonPicker id="att-person" v-model="form.signer_person_id" />
            </div>
            <div class="sm:col-span-2">
                <label for="att-text" class="mb-1 block text-sm font-semibold">Testo proprio (facoltativo)</label>
                <textarea id="att-text" v-model="form.custom_text" rows="3" maxlength="1500" class="field w-full" :disabled="!canEdit"></textarea>
                <span class="block text-xs text-muted">Puoi usare {nome}, {cognome}, {attivita}, {dal}, {al}, {presenze}, {totale}, {ore}. Vuoto = testo del modello generale.</span>
            </div>
            <p v-if="form.errors.form" class="text-sm text-danger sm:col-span-2" role="alert">{{ form.errors.form }}</p>
            <div v-if="canEdit" class="sm:col-span-2"><button type="submit" class="btn btn-primary" :disabled="form.processing">Salva</button></div>
        </form>

        <details v-if="canTemplate" class="card mb-6 p-4">
            <summary class="cursor-pointer text-sm font-semibold">Modello generale degli attestati (vale per tutte le attività)</summary>
            <form class="mt-3 grid gap-3" @submit.prevent="saveTpl">
                <div>
                    <label for="tpl-text" class="mb-1 block text-sm font-semibold">Testo di partenza</label>
                    <textarea id="tpl-text" v-model="tpl.text" rows="3" maxlength="1500" class="field w-full"></textarea>
                    <span class="block text-xs text-muted">Segnaposto: {nome}, {cognome}, {attivita}, {dal}, {al}, {presenze}, {totale}, {ore}, {associazione}. Vuoto = testo di partenza.</span>
                </div>
                <div>
                    <label for="tpl-footer" class="mb-1 block text-sm font-semibold">Riga in fondo</label>
                    <input id="tpl-footer" v-model="tpl.footer" maxlength="300" class="field w-full" />
                    <span class="block text-xs text-muted">Vuota = nessuna riga in fondo.</span>
                </div>
                <div><button type="submit" class="btn btn-primary" :disabled="tpl.processing">Salva il modello</button> <button type="button" class="ml-3 text-sm text-accent hover:underline" @click="tpl.text = defaults.text; tpl.footer = defaults.footer">Rimetti quelli di partenza</button></div>
            </form>
        </details>

        <form class="mb-3 flex flex-wrap items-end gap-3 text-sm" @submit.prevent="apply">
            <div><label for="att-from" class="mb-1 block font-semibold">Dal</label><input id="att-from" v-model="range.dal" type="date" class="field" /></div>
            <div><label for="att-to" class="mb-1 block font-semibold">Al</label><input id="att-to" v-model="range.al" type="date" class="field" /></div>
            <button type="submit" class="btn">Cambia periodo</button>
            <span class="text-muted">Periodo: {{ date(period.from) }} – {{ date(period.to) }}</span>
        </form>

        <p v-if="$page.props.errors?.form" class="mb-3 text-sm text-danger" role="alert">{{ $page.props.errors.form }}</p>
        <div class="card overflow-x-auto">
            <table class="w-full text-sm">
                <thead class="text-left text-muted"><tr><th class="px-4 py-3 font-semibold">Persona</th><th class="px-4 py-3 font-semibold">Presenze</th><th class="px-4 py-3 font-semibold">%</th><th class="px-4 py-3 font-semibold">Esito</th></tr></thead>
                <tbody>
                    <tr v-if="!people.length"><td colspan="4" class="px-4 py-6 text-center text-muted">Nessuna presenza registrata nel periodo.</td></tr>
                    <tr v-for="p in people" :key="p.id" class="border-t border-line">
                        <td class="px-4 py-3 font-semibold">{{ p.name }}</td>
                        <td class="px-4 py-3 tabular-nums">{{ p.presenze }} / {{ p.totale }}</td>
                        <td class="px-4 py-3 tabular-nums">{{ p.pct }}%</td>
                        <td class="px-4 py-3">
                            <span v-if="p.issued">Rilasciato n. {{ p.issued.numero }}/{{ p.issued.year }} · <a :href="`/gestionale/attivita/${activity.id}/attestati/${p.issued.id}.pdf`" class="text-accent hover:underline">PDF</a><button v-if="canEdit" type="button" class="ml-3 text-accent hover:underline" @click="send(p)">Invia per email</button></span>
                            <span v-else-if="p.eligible" class="font-semibold text-ok">Ne ha diritto<button v-if="canEdit && settings.enabled" type="button" class="btn ml-3" @click="issue(p)">Rilascia</button></span>
                            <span v-else-if="p.reaches">Dal {{ date(p.available_from) }}</span>
                            <span v-else class="text-muted">Mancano {{ p.needed - p.presenze }} presenze</span>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>
    </AppLayout>
</template>
