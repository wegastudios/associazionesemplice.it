<script setup>
import { Head, router, useForm } from '@inertiajs/vue3';
import AppLayout from '../../layouts/AppLayout.vue';

const props = defineProps({ app: Object, wallet: Object });
const appForm = useForm({ enabled: props.app.enabled, push: props.app.push, name: props.app.name, short_name: props.app.short_name });
const resetPushKeys = () => window.confirm('Rifare le chiavi? I dispositivi dei soci smettono di ricevere le notifiche finché non le riattivano.')
    && router.delete('/gestionale/area-soci/app/chiavi', { preserveScroll: true });
const saveApp = () => appForm.put('/gestionale/area-soci/app', { preserveScroll: true });
const walletForm = useForm({ enabled: props.wallet.enabled });
const saveWallet = () => walletForm.put('/gestionale/area-soci/wallet', { preserveScroll: true });
const appleForm = useForm({ p12: null, p12_password: '', cert: null, key: null, wwdr: null });
const saveApple = () => appleForm.post('/gestionale/area-soci/wallet/apple', { forceFormData: true, preserveScroll: true, onSuccess: () => appleForm.reset() });
const googleForm = useForm({ issuer: '', json: null });
const saveGoogle = () => googleForm.post('/gestionale/area-soci/wallet/google', { forceFormData: true, preserveScroll: true, onSuccess: () => googleForm.reset() });
const clearWallet = () => window.confirm('Togliere certificati e chiavi? La tessera nel telefono si spegne e i soci non possono più aggiungerla.') && router.delete('/gestionale/area-soci/wallet', { preserveScroll: true });
</script>

<template>
    <Head title="App dei soci" />
    <AppLayout>
        <h1 class="mb-1 text-2xl font-bold">App dei soci</h1>
        <p class="mb-6 text-sm text-muted">L'area soci diventa un'app che i soci installano sul telefono, con le notifiche. Spenta di partenza: resta com'è finché non la accendi.</p>
        <form class="card space-y-3 p-4 text-sm sm:p-5" novalidate @submit.prevent="saveApp">
            <h2 class="text-lg font-bold">App dei soci</h2>
            <label class="flex items-start gap-2"><input v-model="appForm.enabled" type="checkbox" class="mt-1" />
                <span>I soci possono installare l'area soci come app sul telefono
                    <span class="block text-muted">Spenta, non cambia nulla. Accesa, l'area soci propone l'installazione e mostra una pagina «Sei offline» senza connessione; le pagine con i dati personali non si salvano mai sul telefono.</span></span></label>
            <label class="flex items-start gap-2"><input v-model="appForm.push" type="checkbox" class="mt-1" :disabled="!appForm.enabled || !app.push_supported" />
                <span>Notifiche sul telefono dei soci
                    <span class="block text-muted">Ogni socio le attiva dal suo profilo, su ogni dispositivo. Le email continuano a partire come sempre. Le chiavi si creano da sole e restano cifrate.</span></span></label>
            <label class="block max-w-sm space-y-1"><span class="font-semibold">Nome dell'app</span><input v-model="appForm.name" class="field" maxlength="45" placeholder="Il nome dell'associazione" /></label>
            <label class="block max-w-xs space-y-1"><span class="font-semibold">Nome corto (sotto l'icona)</span><input v-model="appForm.short_name" class="field" maxlength="12" /></label>
            <div class="flex flex-wrap items-center gap-3">
                <button type="submit" class="btn btn-primary" :disabled="appForm.processing">Salva</button>
                <button v-if="app.push" type="button" class="btn btn-ghost text-danger" @click="resetPushKeys">Rifai le chiavi delle notifiche</button>
            </div>
        </form>
        <section class="mt-6 card space-y-4 p-4 text-sm sm:p-5" aria-labelledby="wlt">
            <h2 id="wlt" class="text-lg font-bold">Tessera nel telefono</h2>
            <p class="text-muted">I soci in regola aggiungono la tessera ad Apple Wallet o a Google Wallet. Servono i tuoi certificati (account Apple Developer, account Google Cloud): restano cifrati e non tornano mai nel browser. Per caricarli o toglierli ti chiediamo la password.</p>
            <p v-if="!wallet.supported" class="rounded-lg bg-warn-soft p-3 text-warn-ink">Questo server non può ancora creare le tessere per il telefono.</p>
            <p v-if="wallet.apple && !wallet.apple.ok" role="alert" class="rounded-lg bg-warn-soft p-3 font-semibold text-warn-ink">
                Il certificato di Apple Wallet è scaduto: i soci non possono più aggiungere la tessera ad Apple Wallet. Scarica un certificato nuovo dal tuo account Apple Developer e caricalo qui sotto. Le tessere già nei telefoni restano.
            </p>
            <p v-else-if="wallet.apple && wallet.apple.warn" role="status" class="rounded-lg bg-warn-soft p-3 font-semibold text-warn-ink">
                Il certificato di Apple Wallet scade tra {{ wallet.apple.days_left }} {{ wallet.apple.days_left === 1 ? 'giorno' : 'giorni' }} ({{ wallet.apple.expires }}). Scarica un certificato nuovo dal tuo account Apple Developer e caricalo qui sotto prima della scadenza: dopo, i soci non potranno più aggiungere la tessera ad Apple Wallet.
            </p>
            <form class="space-y-3 border-t border-line pt-3" novalidate @submit.prevent="saveApple">
                <h3 class="font-semibold">Apple Wallet <span v-if="wallet.apple" class="font-normal text-muted">— caricato: {{ wallet.apple.pass_type }}<template v-if="wallet.apple.expires">, scade il {{ wallet.apple.expires }}</template><template v-if="!wallet.apple.ok"> (scaduto)</template></span></h3>
                <label class="block space-y-1"><span class="font-semibold">Certificato «Pass Type ID» con chiave (.p12)</span><input type="file" accept=".p12,.pfx" class="field" @input="appleForm.p12 = $event.target.files[0]" /></label>
                <label class="block max-w-xs space-y-1"><span class="font-semibold">Password del file .p12</span><input v-model="appleForm.p12_password" type="password" autocomplete="off" class="field" /></label>
                <p class="text-muted">Se il file .p12 non si apre (succede con quelli esportati da «Accesso Portachiavi»), carica invece il certificato e la chiave privata in formato PEM, senza password.</p>
                <label class="block space-y-1"><span class="font-semibold">Oppure: certificato (.pem o .cer)</span><input type="file" accept=".pem,.cer,.crt" class="field" @input="appleForm.cert = $event.target.files[0]" /></label>
                <label class="block space-y-1"><span class="font-semibold">Oppure: chiave privata (.pem)</span><input type="file" accept=".pem,.key" class="field" @input="appleForm.key = $event.target.files[0]" /></label>
                <label class="block space-y-1"><span class="font-semibold">Certificato intermedio Apple WWDR (.cer o .pem)</span><input type="file" accept=".cer,.pem,.crt" class="field" @input="appleForm.wwdr = $event.target.files[0]" /></label>
                <p v-if="appleForm.errors.p12 || appleForm.errors.cert || appleForm.errors.key || appleForm.errors.wwdr" class="text-danger">{{ appleForm.errors.p12 || appleForm.errors.cert || appleForm.errors.key || appleForm.errors.wwdr }}</p>
                <button type="submit" class="btn btn-ghost" :disabled="appleForm.processing || !(appleForm.p12 || (appleForm.cert && appleForm.key)) || !appleForm.wwdr">Carica Apple</button>
            </form>
            <form class="space-y-3 border-t border-line pt-3" novalidate @submit.prevent="saveGoogle">
                <h3 class="font-semibold">Google Wallet <span v-if="wallet.google" class="font-normal text-muted">— caricato: {{ wallet.google.email }}</span></h3>
                <label class="block max-w-xs space-y-1"><span class="font-semibold">ID emittente (numero)</span><input v-model="googleForm.issuer" class="field" inputmode="numeric" maxlength="40" /></label>
                <label class="block space-y-1"><span class="font-semibold">Chiave dell'account di servizio (file .json)</span><input type="file" accept=".json,application/json" class="field" @input="googleForm.json = $event.target.files[0]" /></label>
                <p v-if="googleForm.errors.issuer || googleForm.errors.json" class="text-danger">{{ googleForm.errors.issuer || googleForm.errors.json }}</p>
                <button type="submit" class="btn btn-ghost" :disabled="googleForm.processing || !googleForm.json || !googleForm.issuer">Carica Google</button>
            </form>
            <p v-if="$page.props.errors?.wallet" class="text-danger" role="alert">{{ $page.props.errors.wallet }}</p>
            <form class="space-y-3 border-t border-line pt-3" novalidate @submit.prevent="saveWallet">
                <label class="flex items-start gap-2"><input v-model="walletForm.enabled" type="checkbox" class="mt-1" :disabled="!wallet.apple && !wallet.google" />
                    <span>I soci possono aggiungere la tessera al telefono
                        <span class="block text-muted">Spenta, nulla cambia. Accesa, nella tessera compaiono i pulsanti per i wallet che hai configurato.</span></span></label>
                <div class="flex flex-wrap items-center gap-3">
                    <button type="submit" class="btn btn-primary" :disabled="walletForm.processing">Salva</button>
                    <button v-if="wallet.apple || wallet.google" type="button" class="btn btn-ghost text-danger" @click="clearWallet">Togli certificati e chiavi</button>
                </div>
            </form>
        </section>
    </AppLayout>
</template>
