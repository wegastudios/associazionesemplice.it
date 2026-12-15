<script setup>
import { computed } from 'vue';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import AppLayout from '../../layouts/AppLayout.vue';

const props = defineProps({ reminders: Boolean, settings: Object, providers: Array, broadcasts: Array, audiences: Object, activities: Array, partsThisMonth: Number, usage: Object, contactsOk: Boolean, canEdit: Boolean });

const conf = useForm({ provider: props.settings.provider ?? props.providers[0]?.id ?? '', sender: props.settings.sender, keys: {} });
const fields = computed(() => props.providers.find((p) => p.id === conf.provider)?.fields ?? {});
const save = () => conf.post('/gestionale/comunicazioni/sms/impostazioni', { preserveScroll: true, onSuccess: () => { conf.keys = {}; } });
const check = () => router.post('/gestionale/comunicazioni/sms/collegamento', {}, { preserveScroll: true });
const clearKeys = () => { if (window.confirm("Togliere fornitore e chiavi degli SMS? Da noi non resterà nulla; lo storico degli invii resta.")) { router.delete("/gestionale/comunicazioni/sms/impostazioni", { preserveScroll: true }); } };

const form = useForm({ body: '', audience: 'active', ref: '', date: '' });
const needsActivity = computed(() => form.audience === 'enrolled' || form.audience === 'booked');
const payload = () => ({ ...form.data(), ref: needsActivity.value ? form.ref : '', date: form.audience === 'booked' ? form.date : '' });
const send = () => {
    if (window.confirm('Mandare l’SMS a tutto il gruppo scelto? Ogni SMS consuma crediti del tuo fornitore.')) {
        form.transform(payload).post('/gestionale/comunicazioni/sms');
    }
};
const when = (iso) => new Date(iso).toLocaleString('it-IT', { dateStyle: 'short', timeStyle: 'short' });
</script>

<template>
    <Head title="SMS ai soci" />
    <AppLayout>
        <div class="mb-6">
            <h1 class="text-2xl font-bold">SMS ai soci</h1>
            <p class="text-sm text-muted">
                Un SMS a un gruppo di persone. Partono solo a chi ha dato il consenso agli SMS e ha un cellulare valido. Gli SMS si pagano al tuo fornitore: qui vedi quanti pezzi hai usato.
                Nel testo puoi scrivere {nome} e {associazione}.
            </p>
            <p class="mt-1 text-sm">Pezzi di SMS partiti questo mese: <strong>{{ partsThisMonth }}</strong> su un tetto di <strong>{{ usage.cap }}</strong>.</p>
            <p v-if="usage.full" role="alert" class="mt-2 rounded-lg bg-warn-soft px-4 py-3 text-sm font-semibold text-warn-ink">
                Hai raggiunto il tetto di SMS di questo mese: non se ne possono mandare altri fino al primo del mese. Per un tetto più alto scrivici.
            </p>
            <p v-else-if="usage.warn" role="status" class="mt-2 rounded-lg bg-warn-soft px-4 py-3 text-sm font-semibold text-warn-ink">
                Sei al {{ usage.percent }}% del tetto mensile di SMS ({{ usage.used + usage.queued }} pezzi su {{ usage.cap }}): ne restano pochi.
            </p>
        </div>

        <p v-if="!contactsOk" role="alert" class="mb-4 rounded-lg bg-warn-soft px-4 py-3 text-sm font-semibold text-warn-ink">
            Manca l’email o il telefono della segreteria nei Dati dell’ente: finché non li inserisci non puoi mandare SMS. Gli avvisi automatici continuano a partire.
        </p>

        <form v-if="canEdit" class="card mb-8 grid gap-4 p-4" @submit.prevent="save">
            <h2 class="text-lg font-semibold">Il tuo fornitore di SMS</h2>
            <p v-if="conf.errors.sms" role="alert" class="text-sm text-danger">{{ conf.errors.sms }}</p>
            <div class="grid gap-4 sm:grid-cols-2">
                <div>
                    <label for="prov" class="mb-1 block text-sm font-semibold">Fornitore</label>
                    <select id="prov" v-model="conf.provider" class="field">
                        <option v-for="p in providers" :key="p.id" :value="p.id">{{ p.label }}</option>
                    </select>
                </div>
                <div>
                    <label for="sender" class="mb-1 block text-sm font-semibold">Mittente (fino a 11 lettere o cifre, oppure un numero)</label>
                    <input id="sender" v-model="conf.sender" class="field" maxlength="40" />
                </div>
            </div>
            <div v-for="(label, key) in fields" :key="key">
                <label :for="key" class="mb-1 block text-sm font-semibold">{{ label }}</label>
                <input :id="key" v-model="conf.keys[key]" type="password" autocomplete="off" class="field" :placeholder="settings.keys[key] ? 'Già inserita: lascia vuoto per tenerla' : ''" />
            </div>
            <p class="text-sm text-muted">Le chiavi si salvano cifrate e non tornano mai sullo schermo.</p>
            <div class="flex flex-wrap gap-3">
                <button type="submit" class="btn btn-primary" :disabled="conf.processing">Salva</button>
                <button type="button" class="btn btn-secondary" :disabled="!settings.ready" @click="check">Prova il collegamento</button>
                <button v-if="settings.provider" type="button" class="btn btn-secondary text-danger" @click="clearKeys">Togli le chiavi</button>
            </div>
        </form>

        <section v-if="canEdit" class="card mb-8 p-4 text-sm">
            <label class="flex items-start gap-2"><input type="checkbox" class="mt-1" :checked="reminders" @change="router.post('/gestionale/comunicazioni/sms/promemoria', { reminders: $event.target.checked }, { preserveScroll: true })" />
                <span><span class="font-semibold">Manda per SMS anche i promemoria della tessera</span><span class="block text-muted">Solo a chi ha dato il consenso agli SMS, con il tuo fornitore e dentro il tetto del mese. Servono i promemoria accesi in «Domande».</span></span></label>
        </section>
        <form v-if="canEdit" class="card mb-8 grid gap-4 p-4" @submit.prevent="send">
            <h2 class="text-lg font-semibold">Nuovo SMS</h2>
            <p v-if="!settings.ready" class="text-sm text-muted">Prima scegli il fornitore e inserisci le sue chiavi.</p>
            <p v-if="form.errors.sms" role="alert" class="text-sm text-danger">{{ form.errors.sms }}</p>
            <div>
                <label for="aud" class="mb-1 block text-sm font-semibold">A chi</label>
                <select id="aud" v-model="form.audience" class="field">
                    <option v-for="(label, key) in audiences" :key="key" :value="key">{{ label }}</option>
                </select>
            </div>
            <div v-if="needsActivity" class="grid gap-4 sm:grid-cols-2">
                <div>
                    <label for="act" class="mb-1 block text-sm font-semibold">{{ form.audience === 'enrolled' ? 'Corso' : 'Evento o lezione' }}</label>
                    <select id="act" v-model="form.ref" class="field">
                        <option value="">Scegli…</option>
                        <option v-for="a in activities" :key="a.id" :value="a.id">{{ a.name }}</option>
                    </select>
                </div>
                <div v-if="form.audience === 'booked'">
                    <label for="day" class="mb-1 block text-sm font-semibold">Giorno (facoltativo)</label>
                    <input id="day" v-model="form.date" type="date" class="field" />
                </div>
            </div>
            <div>
                <label for="body" class="mb-1 block text-sm font-semibold">Testo</label>
                <textarea id="body" v-model="form.body" rows="4" class="field" maxlength="480"></textarea>
                <p class="mt-1 text-xs text-muted">{{ form.body.length }} / 480 caratteri. Oltre 160 caratteri (70 con accenti speciali o emoji) l’SMS conta come più pezzi.</p>
                <p v-if="form.errors.body" class="mt-1 text-sm text-danger">{{ form.errors.body }}</p>
            </div>
            <div>
                <button type="submit" class="btn btn-primary" :disabled="form.processing || !contactsOk || !settings.ready || !form.body.trim()">Manda al gruppo</button>
            </div>
        </form>

        <h2 class="mb-2 text-lg font-semibold">Storico</h2>
        <div class="card overflow-x-auto">
            <table class="w-full text-sm">
                <thead>
                    <tr class="border-b border-line text-left">
                        <th class="p-2">Data</th>
                        <th class="p-2">Gruppo</th>
                        <th class="p-2 text-right">Partiti</th>
                        <th class="p-2 text-right">Non partiti</th>
                        <th class="p-2 text-right">Pezzi</th>
                        <th class="p-2"></th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-if="!broadcasts.length"><td colspan="6" class="p-3 text-muted">Nessun SMS ancora.</td></tr>
                    <tr v-for="b in broadcasts" :key="b.id" class="border-b border-line">
                        <td class="p-2">{{ when(b.created_at) }}</td>
                        <td class="p-2">{{ b.audience }}</td>
                        <td class="p-2 text-right">{{ b.sent }} / {{ b.total }}<span v-if="b.status === 'sending'"> · in invio</span></td>
                        <td class="p-2 text-right">{{ b.failed }}</td>
                        <td class="p-2 text-right">{{ b.parts }}</td>
                        <td class="p-2"><Link :href="`/gestionale/comunicazioni/${b.id}`" class="text-accent hover:underline">Apri</Link></td>
                    </tr>
                </tbody>
            </table>
        </div>
    </AppLayout>
</template>
