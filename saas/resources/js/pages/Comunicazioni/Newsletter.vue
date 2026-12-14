<script setup>
import { computed } from 'vue';
import { Head, router, useForm } from '@inertiajs/vue3';
import AppLayout from '../../layouts/AppLayout.vue';

const props = defineProps({ settings: Object, providers: Array, lists: Array, listsError: String, canEdit: Boolean, brevo: Object });

const conf = useForm({ provider: props.settings.provider ?? props.providers[0]?.id ?? '', keys: {} });
const fields = computed(() => props.providers.find((p) => p.id === conf.provider)?.fields ?? {});
const save = () => conf.post('/gestionale/comunicazioni/newsletter/impostazioni', { onSuccess: () => { conf.keys = {}; } });
const check = () => router.post('/gestionale/comunicazioni/newsletter/collegamento', {}, { preserveScroll: true });
const clearKeys = () => { if (window.confirm("Togliere fornitore, lista e chiavi della newsletter? Da noi non resterà nulla: le persone restano nella lista del fornitore.")) { router.delete("/gestionale/comunicazioni/newsletter/impostazioni", { preserveScroll: true }); } };
const loadLists = () => router.get('/gestionale/comunicazioni/newsletter', { liste: 1 }, { preserveScroll: true });

const pick = useForm({ list: props.settings.list ?? '' });
const choose = () => pick.post('/gestionale/comunicazioni/newsletter/lista');
</script>

<template>
    <Head title="Newsletter" />
    <AppLayout>
        <div class="mb-6">
            <h1 class="text-2xl font-bold">Newsletter</h1>
            <p class="text-sm text-muted">
                Ogni notte la tua lista (Brevo o Mailchimp) viene allineata con i consensi: entrano le persone che hanno accettato la newsletter e hanno un’email valida;
                escono quelle che revocano il consenso, cambiano indirizzo o vengono eliminate. La newsletter vera e propria la scrivi e la mandi dal tuo fornitore.
            </p>
            <p class="mt-1 text-sm">
                <template v-if="settings.ready">Persone nella lista: <strong>{{ settings.subscribed }}</strong><span v-if="settings.errors"> · con errore: <strong>{{ settings.errors }}</strong> (si riprova ogni notte)</span></template>
                <template v-else>Non ancora collegata: scegli il fornitore, inserisci le chiavi e scegli la lista.</template>
            </p>
        </div>

        <form v-if="canEdit" class="card mb-8 grid gap-4 p-4" @submit.prevent="save">
            <h2 class="text-lg font-semibold">Il tuo fornitore</h2>
            <p v-if="conf.errors.newsletter" role="alert" class="text-sm text-danger">{{ conf.errors.newsletter }}</p>
            <div>
                <label for="prov" class="mb-1 block text-sm font-semibold">Fornitore</label>
                <select id="prov" v-model="conf.provider" class="field sm:w-1/2">
                    <option v-for="p in providers" :key="p.id" :value="p.id">{{ p.label }}</option>
                </select>
                <p v-if="settings.provider && conf.provider !== settings.provider" class="mt-1 text-sm text-warn-ink">Cambiando fornitore ripartirai da una lista vuota: le persone entreranno nella nuova lista.</p>
                <p v-if="conf.provider === 'brevo'" class="mt-2 text-sm text-muted">
                    Non hai ancora un account?
                    <a :href="brevo.url" class="font-semibold underline" target="_blank" :rel="brevo.affiliate ? 'sponsored noopener noreferrer' : 'noopener noreferrer'">Aprilo su Brevo</a>.
                    L’account è tuo e paghi Brevo direttamente.
                    <span v-if="brevo.affiliate">È un link affiliato: se apri l’account da qui, Brevo può riconoscerci una commissione.</span>
                </p>
            </div>
            <div v-for="(label, key) in fields" :key="key">
                <label :for="key" class="mb-1 block text-sm font-semibold">{{ label }}</label>
                <input :id="key" v-model="conf.keys[key]" type="password" autocomplete="off" class="field" :placeholder="settings.keys[key] ? 'Già inserita: lascia vuoto per tenerla' : ''" />
            </div>
            <p class="text-sm text-muted">Le chiavi si salvano cifrate e non tornano mai sullo schermo.</p>
            <div class="flex flex-wrap gap-3">
                <button type="submit" class="btn btn-primary" :disabled="conf.processing">Salva</button>
                <button type="button" class="btn btn-secondary" :disabled="!settings.provider" @click="check">Prova il collegamento</button>
                <button v-if="settings.provider" type="button" class="btn btn-secondary text-danger" @click="clearKeys">Togli le chiavi</button>
            </div>
        </form>

        <form v-if="canEdit && settings.provider" class="card grid gap-4 p-4" @submit.prevent="choose">
            <h2 class="text-lg font-semibold">La lista</h2>
            <p v-if="settings.list" class="text-sm">Lista scelta: <strong>{{ settings.list }}</strong></p>
            <p v-if="listsError" role="alert" class="text-sm text-danger">{{ listsError }}</p>
            <p v-if="pick.errors.newsletter" role="alert" class="text-sm text-danger">{{ pick.errors.newsletter }}</p>
            <div v-if="lists.length">
                <label for="list" class="mb-1 block text-sm font-semibold">Scegli la lista a cui iscrivere</label>
                <select id="list" v-model="pick.list" class="field sm:w-1/2">
                    <option value="">Scegli…</option>
                    <option v-for="l in lists" :key="l.id" :value="l.id">{{ l.name }}</option>
                </select>
            </div>
            <div class="flex flex-wrap gap-3">
                <button type="button" class="btn btn-secondary" @click="loadLists">Mostra le mie liste</button>
                <button v-if="lists.length" type="submit" class="btn btn-primary" :disabled="pick.processing || !pick.list">Usa questa lista</button>
            </div>
        </form>
    </AppLayout>
</template>
