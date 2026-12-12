<script setup>
import { router } from '@inertiajs/vue3';
import { computed, reactive, ref, watch } from 'vue';

const props = defineProps({ siteId: String, modules: Object });

const STATUS = { pending: 'in attesa di approvazione', approved: 'approvato', rejected: 'rifiutato' };
const empty = () => ({ name: '', category: 'functional', code: '', sources: '', hosts: '', replaces: null });
// La conferma della password ricarica la pagina: la bozza resta in questa scheda del browser.
const key = `sito-modulo-${props.siteId}`;
const form = reactive({ ...empty(), ...JSON.parse(sessionStorage.getItem(key) ?? '{}') });
watch(form, () => sessionStorage.setItem(key, JSON.stringify(form)));
const accepted = ref(false);
const error = ref('');
const busy = ref(false);
const open = computed(() => props.modules.items.filter((m) => m.status !== 'rejected'));

const options = () => ({
    preserveScroll: true,
    onError: (e) => { error.value = e.module ?? Object.values(e)[0] ?? 'Non è stato possibile salvare.'; },
    onStart: () => { error.value = ''; busy.value = true; },
    onFinish: () => { busy.value = false; },
});
const lines = (text) => text.split('\n').map((l) => l.trim()).filter(Boolean);
const base = `/gestionale/sito/${props.siteId}/moduli`;
const submit = () => router.post(base, {
    name: form.name, category: form.category, code: form.code, sources: lines(form.sources), hosts: lines(form.hosts),
    replaces: form.replaces, accepted: accepted.value ? props.modules.version : null,
}, { ...options(), onSuccess: () => { Object.assign(form, empty()); accepted.value = false; } });
const withdraw = (m) => router.delete(`${base}/${m.id}`, options());
const toggle = (m) => router.put(`${base}/${m.id}/${m.active ? 'spegni' : 'accendi'}`, {}, options());
const change = (m) => Object.assign(form, { name: m.name, category: m.category, code: m.code, sources: m.sources.join('\n'), hosts: m.hosts.join('\n'), replaces: m.id });
</script>

<template>
    <details class="card mb-4 p-4">
        <summary class="cursor-pointer font-semibold">Script personalizzati ({{ open.filter((m) => m.active).length }} attivi)</summary>
        <p class="mt-2 text-sm text-muted">Puoi aggiungere al sito un tuo script, per esempio una chat. Va sul sito solo dopo che il nostro staff lo ha controllato e approvato; se è di statistiche o marketing parte solo col consenso di chi visita. Gli stili che lo script scrive direttamente nella pagina possono essere bloccati.</p>
        <p v-if="error" class="mt-2 text-sm font-semibold text-danger" role="alert">{{ error }}</p>
        <ul v-if="modules.items.length" class="mt-3 divide-y divide-line">
            <li v-for="m in modules.items" :key="m.id" class="space-y-2 py-3">
                <p class="font-semibold">{{ m.name }} <span class="ml-1 text-sm font-normal text-muted">{{ m.label }} · {{ STATUS[m.status] }}{{ m.status === 'approved' ? (m.active ? ', attivo' : ', spento') : '' }}{{ m.replaces && m.status === 'pending' ? ' (modifica)' : '' }}</span></p>
                <p v-if="m.reason" class="text-sm text-danger">Motivo del rifiuto: {{ m.reason }}</p>
                <p v-if="m.hosts.length" class="text-sm text-muted">Si collega a: {{ m.hosts.join(', ') }}</p>
                <div class="flex flex-wrap gap-2">
                    <button v-if="m.status === 'pending'" type="button" class="btn btn-secondary" :disabled="busy" @click="withdraw(m)">Ritira la richiesta</button>
                    <button v-if="m.status === 'approved'" type="button" class="btn btn-secondary" :disabled="busy" @click="toggle(m)">{{ m.active ? 'Spegni' : 'Riaccendi' }}</button>
                    <button v-if="m.status !== 'pending'" type="button" class="btn btn-secondary" @click="change(m)">{{ m.status === 'approved' ? 'Modifica' : 'Riparti da questo' }}</button>
                </div>
            </li>
        </ul>
        <form class="mt-4 max-w-2xl space-y-3" @submit.prevent="submit">
            <p class="font-semibold">{{ form.replaces ? 'Modifica: la versione approvata resta sul sito finché la nuova non è approvata' : 'Nuovo script' }}</p>
            <div>
                <label for="mod-name" class="block text-sm font-semibold">Nome (compare nella pagina «Cookie e servizi»)</label>
                <input id="mod-name" v-model="form.name" class="field" type="text" maxlength="80" required />
            </div>
            <div>
                <label for="mod-category" class="block text-sm font-semibold">Tipologia</label>
                <select id="mod-category" v-model="form.category" class="field">
                    <option v-for="c in modules.categories" :key="c.value" :value="c.value">{{ c.label }}</option>
                </select>
            </div>
            <div>
                <label for="mod-code" class="block text-sm font-semibold">Codice JavaScript, senza i tag &lt;script&gt;</label>
                <textarea id="mod-code" v-model="form.code" class="field font-mono text-sm" rows="8" spellcheck="false" />
            </div>
            <div>
                <label for="mod-sources" class="block text-sm font-semibold">Script esterni da caricare, un indirizzo https per riga</label>
                <textarea id="mod-sources" v-model="form.sources" class="field" rows="2" />
            </div>
            <div>
                <label for="mod-hosts" class="block text-sm font-semibold">Altri siti che lo script contatta, un nome per riga (es. api.example.org)</label>
                <textarea id="mod-hosts" v-model="form.hosts" class="field" rows="2" />
            </div>
            <label class="flex items-start gap-2 text-sm">
                <input v-model="accepted" type="checkbox" class="mt-1" />
                <span>{{ modules.text }}</span>
            </label>
            <div class="flex flex-wrap gap-2">
                <button type="submit" class="btn btn-primary" :disabled="busy || !accepted">Invia per l'approvazione</button>
                <button v-if="form.replaces" type="button" class="btn btn-secondary" @click="Object.assign(form, empty())">Annulla la modifica</button>
            </div>
        </form>
    </details>
</template>
