<script setup>
import { Head, router, useForm } from '@inertiajs/vue3';
import { ref } from 'vue';
import AppLayout from '../../layouts/AppLayout.vue';

// Le pagine ufficiali dei gestori: nessuna cifra nostra, ogni gestore dice le sue condizioni.
const links = {
    stripeNonprofit: 'https://stripe.com/it/industries/nonprofits',
    stripeKeys: 'https://dashboard.stripe.com/apikeys',
    paypalNonprofit: 'https://www.paypal.com/it/cshelp/article/come-faccio-a-richiedere-la-tariffa-per-enti-benefici-help221',
    paypalKeys: 'https://developer.paypal.com/dashboard/applications/live',
};
const props = defineProps({ wallet: Object, app: Object, donations: Object, settings: Object, webhookUrl: String, accounts: Array, payments: Array, canSettings: Boolean, canAccounting: Boolean, canRefund: Boolean });
const s = props.settings;
const form = useForm({
    stripe_enabled: s.stripe_enabled, stripe_secret: '', stripe_webhook: '', paypal_enabled: s.paypal_enabled, paypal_client_id: s.paypal_client_id,
    paypal_secret: '', paypal_live: s.paypal_live, satispay_enabled: s.satispay_enabled, satispay_live: s.satispay_live, sumup_enabled: s.sumup_enabled, sumup_merchant_code: s.sumup_merchant_code, sumup_api_key: '', account_id: s.account_id || '', forget: [],
});
const satispayToken = ref('');
const connectSatispay = () => router.post('/gestionale/pagamenti-online/satispay/collega', { token: satispayToken.value, live: form.satispay_live }, { preserveScroll: true, onSuccess: () => { satispayToken.value = ''; } });
const give = useForm({ checkout: props.donations.checkout, deductible: props.donations.deductible, invite_event: props.donations.invite_event, invite_confirm: props.donations.invite_confirm, invite_area: props.donations.invite_area, invite_email: props.donations.invite_email, amount: props.donations.amount });
const appForm = useForm({ enabled: props.app.enabled, push: props.app.push, name: props.app.name, short_name: props.app.short_name });
const resetPushKeys = () => window.confirm('Rifare le chiavi? I dispositivi dei soci smettono di ricevere le notifiche finché non le riattivano.')
    && router.delete('/gestionale/area-soci/app/chiavi', { preserveScroll: true });
const saveApp = () => appForm.put('/gestionale/area-soci/app', { preserveScroll: true });
const walletForm = useForm({ enabled: props.wallet.enabled });
const saveWallet = () => walletForm.put('/gestionale/area-soci/wallet', { preserveScroll: true });
const appleForm = useForm({ p12: null, p12_password: '', wwdr: null });
const saveApple = () => appleForm.post('/gestionale/area-soci/wallet/apple', { forceFormData: true, preserveScroll: true, onSuccess: () => appleForm.reset() });
const googleForm = useForm({ issuer: '', json: null });
const saveGoogle = () => googleForm.post('/gestionale/area-soci/wallet/google', { forceFormData: true, preserveScroll: true, onSuccess: () => googleForm.reset() });
const clearWallet = () => window.confirm('Togliere certificati e chiavi? La tessera nel telefono si spegne e i soci non possono più aggiungerla.') && router.delete('/gestionale/area-soci/wallet', { preserveScroll: true });
const saveGive = () => give.put('/gestionale/pagamenti-online/donazioni', { preserveScroll: true });
const save = () => form.transform((d) => ({ ...d, account_id: d.account_id || null })).put('/gestionale/pagamenti-online', { preserveScroll: true, onSuccess: () => form.reset('stripe_secret', 'stripe_webhook', 'paypal_secret', 'sumup_api_key', 'forget') });
const test = (p) => router.post(`/gestionale/pagamenti-online/prova/${p}`, {}, { preserveScroll: true });
const reviewed = (p) => router.post(`/gestionale/pagamenti-online/${p.id}/controllato`, {}, { preserveScroll: true });
const comma = (c) => (c / 100).toFixed(2).replace('.', ',');
const askReason = () => window.prompt('Motivo del rimborso (lo leggerà il socio nell’email):');
const refund = (p) => {
    const amount = window.prompt(`Quanto restituire al socio (massimo ${comma(p.refundable)} €)? I soldi tornano sul suo metodo di pagamento e non si può annullare.${p.has_receipts ? ' Le voci già registrate in prima nota vanno annullate a parte, oppure usa «rimborsa e annulla».' : ''}`, p.has_receipts ? '' : comma(p.refundable));
    const reason = amount ? askReason() : null;
    if (amount && reason) { router.post(`/gestionale/pagamenti-online/${p.id}/rimborso`, { amount, reason }, { preserveScroll: true }); }
};
const refundVoid = (p) => {    if (!window.confirm(`Restituire al socio tutto il pagamento e annullare in prima nota le sue ricevute? Le tessere collegate vengono annullate e i soldi tornano sul suo metodo di pagamento: non si può annullare. Se l’anno fiscale dell’incasso è chiuso l’operazione non parte: né rimborso né annullamento.${p.stays_note ? " " + p.stays_note : ""}`)) { return; }
    const reason = askReason();
    if (reason) { router.post(`/gestionale/pagamenti-online/${p.id}/rimborso`, { reason }, { preserveScroll: true }); }
};
const field = 'field';
const states = { created: 'avviato', pending: 'in attesa', settled: 'registrato', review: 'da controllare', failed: 'non riuscito', cancelled: 'annullato' };
</script>

<template>
    <Head title="Pagamenti online" />
    <AppLayout>
        <h1 class="mb-1 text-2xl font-bold">Pagamenti online</h1>
        <p class="mb-2 text-sm text-muted">I soci pagano dall'area soci con il conto Stripe o PayPal dell'associazione: i soldi arrivano direttamente all'associazione. Ogni pagamento va da solo in prima nota con la ricevuta.</p>
        <p class="mb-6 text-sm text-muted">Associazione senza scopo di lucro? Stripe e PayPal possono avere condizioni particolari: le pagine dei gestori sono nei passi qui sotto. Le condizioni le decide il gestore e possono cambiare: chiedi sempre a lui.</p>

        <form v-if="canSettings" class="mb-6 card p-4 sm:p-5" @submit.prevent="save">
            <h2 class="mb-3 text-lg font-bold">Conti</h2>
            <label class="mb-4 block max-w-sm space-y-1 text-sm"><span class="font-semibold">Conto della prima nota per gli incassi online</span>
                <select v-model="form.account_id" :class="field"><option value="">scegli</option><option v-for="a in accounts" :key="a.id" :value="a.id">{{ a.name }}</option></select>
                <span class="text-muted">Di solito un conto «Stripe» o «PayPal» di tipo banca: quando arriva il bonifico, registra un giroconto verso la banca.</span></label>
            <div class="grid gap-6 lg:grid-cols-2">
                <fieldset class="space-y-3 rounded-lg border border-line p-4 text-sm">
                    <legend class="px-1 font-bold">Stripe (carte)</legend>
                    <label class="flex items-center gap-2"><input v-model="form.stripe_enabled" type="checkbox" /> Attivo</label>
                    <ol class="list-decimal space-y-2 pl-5 text-muted">
                        <li>Ti serve un conto Stripe dell'associazione. Se è un ente non profit, guarda le condizioni che Stripe riserva agli enti: <a :href="links.stripeNonprofit" class="text-accent hover:underline" target="_blank" rel="noopener">Stripe per i non profit</a>.</li>
                        <li><a :href="links.stripeKeys" class="text-accent hover:underline" target="_blank" rel="noopener">Apri la pagina delle chiavi di Stripe</a> e crea una chiave segreta. Se scegli una chiave limitata, deve poter scrivere su «Checkout Sessions», «Refunds» e «Webhook Endpoints».</li>
                        <li>Incolla la chiave qui sotto e premi «Salva»: la connessione viene verificata subito e il webhook, cioè l'avviso con cui Stripe comunica che il pagamento è arrivato, si crea da solo.</li>
                    </ol>
                    <label class="block space-y-1"><span class="font-semibold">Chiave segreta</span><input v-model="form.stripe_secret" type="password" autocomplete="off" :class="field" :placeholder="s.stripe_secret_set ? 'impostata: scrivi per cambiarla' : 'sk_live_…'" /></label>
                    <p v-if="s.stripe_webhook_set" class="text-muted">Il webhook è impostato.</p>
                    <details class="text-muted"><summary class="cursor-pointer font-semibold">Se il webhook non si crea da solo</summary>
                        <p class="mt-2">Nel pannello di Stripe aggiungi il webhook <code class="break-all rounded bg-surface px-1">{{ webhookUrl }}</code> per l'evento «checkout.session.completed», poi copia qui il suo segreto di firma.</p>
                        <label class="mt-2 block space-y-1"><span class="font-semibold">Segreto del webhook</span><input v-model="form.stripe_webhook" type="password" autocomplete="off" :class="field" :placeholder="s.stripe_webhook_set ? 'impostato: scrivi per cambiarlo' : 'whsec_…'" /></label>
                    </details>
                    <div class="flex flex-wrap gap-3">
                        <button type="button" class="rounded-lg border border-line px-3 py-1.5 font-semibold" @click="test('stripe')">Prova di nuovo la connessione</button>
                        <label v-if="s.stripe_secret_set" class="flex items-center gap-1 text-danger"><input v-model="form.forget" type="checkbox" value="stripe_secret" /> togli la chiave</label>
                    </div>
                </fieldset>
                <fieldset class="space-y-3 rounded-lg border border-line p-4 text-sm">
                    <legend class="px-1 font-bold">PayPal</legend>
                    <label class="flex items-center gap-2"><input v-model="form.paypal_enabled" type="checkbox" /> Attivo</label>
                    <ol class="list-decimal space-y-2 pl-5 text-muted">
                        <li>Ti serve un conto PayPal Business dell'associazione. Se è un ente non profit, guarda la tariffa che PayPal riserva agli enti benefici: <a :href="links.paypalNonprofit" class="text-accent hover:underline" target="_blank" rel="noopener">PayPal: tariffa per gli enti benefici</a>.</li>
                        <li><a :href="links.paypalKeys" class="text-accent hover:underline" target="_blank" rel="noopener">Apri la pagina delle credenziali di PayPal</a>, crea un'app e copia il «Client ID» e il «Client Secret». Per la prova apri la scheda «Sandbox» della stessa pagina.</li>
                        <li>Incollali qui sotto e premi «Salva»: la connessione viene verificata subito.</li>
                    </ol>
                    <label class="block space-y-1"><span class="font-semibold">Client ID</span><input v-model="form.paypal_client_id" autocomplete="off" :class="field" /></label>
                    <label class="block space-y-1"><span class="font-semibold">Client Secret</span><input v-model="form.paypal_secret" type="password" autocomplete="off" :class="field" :placeholder="s.paypal_secret_set ? 'impostato: scrivi per cambiarlo' : ''" /></label>
                    <label class="flex items-center gap-2"><input v-model="form.paypal_live" type="checkbox" /> Conto reale (togli la spunta per fare prove)</label>
                    <div class="flex flex-wrap gap-3">
                        <button type="button" class="rounded-lg border border-line px-3 py-1.5 font-semibold" @click="test('paypal')">Prova di nuovo la connessione</button>
                        <label v-if="s.paypal_secret_set" class="flex items-center gap-1 text-danger"><input v-model="form.forget" type="checkbox" value="paypal_secret" /> togli il segreto</label>
                    </div>
                </fieldset>
                <fieldset class="space-y-3 rounded-lg border border-line p-4 text-sm">
                    <legend class="px-1 font-bold">Satispay</legend>
                    <label class="flex items-center gap-2"><input v-model="form.satispay_enabled" type="checkbox" /> Attivo</label>
                    <ol class="list-decimal space-y-1 pl-5 text-muted">
                        <li>Ti serve un conto Satispay Business dell'associazione. Il collegamento funziona solo se il sito inizia con https.</li>
                        <li>Nell'area Satispay Business genera un «codice di attivazione» (vale una volta sola), scrivilo qui sotto e premi «Collega Satispay»: la chiave di firma si crea e si salva da sola, non la vedrai mai.</li>
                    </ol>
                    <label class="flex items-center gap-2"><input v-model="form.satispay_live" type="checkbox" /> Conto reale (togli la spunta per fare prove)</label>
                    <p v-if="s.satispay_connected" class="text-muted">Satispay è collegato. Per cambiare conto, ricollegalo con un nuovo codice.</p>
                    <label class="block space-y-1"><span class="font-semibold">Codice di attivazione</span><input v-model="satispayToken" autocomplete="off" :class="field" /></label>
                    <div class="flex flex-wrap gap-3">
                        <button type="button" class="rounded-lg border border-line px-3 py-1.5 font-semibold" :disabled="!satispayToken" @click="connectSatispay">Collega Satispay</button>
                        <button v-if="s.satispay_connected" type="button" class="rounded-lg border border-line px-3 py-1.5 font-semibold" @click="test('satispay')">Prova la firma</button>
                        <label v-if="s.satispay_connected" class="flex items-center gap-1 text-danger"><input v-model="form.forget" type="checkbox" value="satispay_private_key" /> scollega</label>
                    </div>
                    <p class="text-muted">I rimborsi dei pagamenti Satispay si fanno dall'app Satispay Business.</p>
                </fieldset>
                <fieldset class="space-y-3 rounded-lg border border-line p-4 text-sm">
                    <legend class="px-1 font-bold">SumUp</legend>
                    <label class="flex items-center gap-2"><input v-model="form.sumup_enabled" type="checkbox" /> Attivo</label>
                    <ol class="list-decimal space-y-1 pl-5 text-muted">
                        <li>Ti serve un conto SumUp dell'associazione. Il socio paga sulla pagina sicura di SumUp: i dati della carta non passano da qui.</li>
                        <li>Dal pannello SumUp per sviluppatori crea una chiave API e copia anche il tuo codice commerciante (merchant code): scrivili qui sotto e premi «Salva».</li>
                    </ol>
                    <label class="block space-y-1"><span class="font-semibold">Codice commerciante</span><input v-model="form.sumup_merchant_code" autocomplete="off" :class="field" /></label>
                    <label class="block space-y-1"><span class="font-semibold">Chiave API</span><input v-model="form.sumup_api_key" type="password" autocomplete="off" :class="field" :placeholder="s.sumup_api_key_set ? 'Già salvata: scrivila solo per cambiarla' : ''" /></label>
                    <div v-if="s.sumup_api_key_set" class="flex flex-wrap gap-3">
                        <button type="button" class="rounded-lg border border-line px-3 py-1.5 font-semibold" @click="test('sumup')">Prova di nuovo la connessione</button>
                        <label class="flex items-center gap-1 text-danger"><input v-model="form.forget" type="checkbox" value="sumup_api_key" /> togli la chiave</label>
                    </div>
                    <p class="text-muted">I rimborsi dei pagamenti SumUp si fanno dal pannello o dall'app SumUp.</p>
                </fieldset>
            </div>
            <p v-for="(e, k) in form.errors" :key="k" class="mt-2 text-sm text-danger" role="alert">{{ e }}</p>
            <div class="mt-4 flex flex-wrap items-center gap-3">
                <button type="submit" class="btn btn-primary" :disabled="form.processing">Salva</button>
                <span class="text-sm text-muted">Pronti per i soci: {{ s.ready.length ? s.ready.join(', ') : 'nessuno' }}. Le chiavi salvate non si possono rileggere: per cambiarle, scrivile di nuovo.</span>
            </div>
        </form>

        <form v-if="canSettings" class="mb-6 card space-y-3 p-4 text-sm sm:p-5" novalidate @submit.prevent="saveGive">
            <h2 class="text-lg font-bold">Donazioni</h2>
            <label class="flex items-start gap-2"><input v-model="give.checkout" type="checkbox" class="mt-1" />
                <span>Al pagamento online proponi «Aggiungi X € per una donazione a {{ '{associazione}' }}»</span></label>
            <label class="block max-w-xs space-y-1"><span class="font-semibold">Importo proposto (€)</span>
                <input v-model="give.amount" class="field" inputmode="decimal" />
                <span class="block text-muted">Chi paga può cambiarlo. La donazione va in prima nota come «Erogazione liberale» e ha una ricevuta a parte, con la stessa numerazione delle altre. Non paga commissioni in più.</span>
                <span v-if="give.errors.amount" class="block font-semibold text-danger" role="alert">{{ give.errors.amount }}</span></label>
            <label class="flex items-start gap-2"><input v-model="give.deductible" type="checkbox" class="mt-1" />
                <span>Donazioni detraibili: a chi dona mostra «È anche detraibile.»
                    <span class="block text-muted">Verifica con il tuo commercialista se la tua associazione ne ha diritto.</span></span></label>
            <fieldset class="space-y-2"><legend class="font-semibold">Invito a donare</legend>
                <p class="text-muted">L'invito compare solo se la spunta qui sopra è accesa e un metodo di pagamento è attivo. Ogni posto ha il suo interruttore.</p>
                <label class="flex items-center gap-2"><input v-model="give.invite_event" type="checkbox" /> Pagina di eventi e corsi: «Non puoi partecipare? Sostienici con una donazione.»</label>
                <label class="flex items-center gap-2"><input v-model="give.invite_confirm" type="checkbox" /> Conferma dopo l'iscrizione: «Vuoi sostenere {{ '{associazione}' }}? Fai una donazione.»</label>
                <label class="flex items-center gap-2"><input v-model="give.invite_area" type="checkbox" /> Area soci: «Vuoi sostenere {{ '{associazione}' }}? Fai una donazione.»</label>
                <label class="flex items-center gap-2"><input v-model="give.invite_email" type="checkbox" /> Piede delle email ai soci: «Vuoi sostenere {{ '{associazione}' }}? Fai una donazione.»</label>
            </fieldset>
            <button type="submit" class="btn btn-primary" :disabled="give.processing">Salva</button>
        </form>

        <form v-if="canSettings" class="mb-6 card space-y-3 p-4 text-sm sm:p-5" novalidate @submit.prevent="saveApp">
            <h2 class="text-lg font-bold">App dei soci</h2>
            <label class="flex items-start gap-2"><input v-model="appForm.enabled" type="checkbox" class="mt-1" />
                <span>I soci possono installare l'area soci come app sul telefono
                    <span class="block text-muted">Spenta, non cambia nulla. Accesa, l'area soci propone l'installazione e mostra una pagina «Sei offline» senza connessione; le pagine con i dati personali non si salvano mai sul telefono.</span></span></label>
            <label class="flex items-start gap-2"><input v-model="appForm.push" type="checkbox" class="mt-1" :disabled="!appForm.enabled" />
                <span>Notifiche sul telefono dei soci
                    <span class="block text-muted">Ogni socio le attiva dal suo profilo, su ogni dispositivo. Le email continuano a partire come sempre. Le chiavi si creano da sole e restano cifrate.</span></span></label>
            <label class="block max-w-sm space-y-1"><span class="font-semibold">Nome dell'app</span><input v-model="appForm.name" class="field" maxlength="45" placeholder="Il nome dell'associazione" /></label>
            <label class="block max-w-xs space-y-1"><span class="font-semibold">Nome corto (sotto l'icona)</span><input v-model="appForm.short_name" class="field" maxlength="12" /></label>
            <div class="flex flex-wrap items-center gap-3">
                <button type="submit" class="btn btn-primary" :disabled="appForm.processing">Salva</button>
                <button v-if="app.push" type="button" class="btn btn-ghost text-danger" @click="resetPushKeys">Rifai le chiavi delle notifiche</button>
            </div>
        </form>

        <section v-if="canSettings" class="mb-6 card space-y-4 p-4 text-sm sm:p-5" aria-labelledby="wlt">
            <h2 id="wlt" class="text-lg font-bold">Tessera nel telefono</h2>
            <p class="text-muted">I soci in regola aggiungono la tessera ad Apple Wallet o a Google Wallet. Servono i tuoi certificati (account Apple Developer, account Google Cloud): restano cifrati e non tornano mai nel browser. Per caricarli o toglierli ti chiediamo la password.</p>
            <p v-if="!wallet.supported" class="rounded-lg bg-warn-soft p-3 text-warn-ink">Questo server non può ancora creare le tessere per il telefono.</p>
            <form class="space-y-3 border-t border-line pt-3" novalidate @submit.prevent="saveApple">
                <h3 class="font-semibold">Apple Wallet <span v-if="wallet.apple" class="font-normal text-muted">— caricato: {{ wallet.apple.pass_type }}<template v-if="wallet.apple.expires">, scade il {{ wallet.apple.expires }}</template><template v-if="!wallet.apple.ok"> (scaduto)</template></span></h3>
                <label class="block space-y-1"><span class="font-semibold">Certificato «Pass Type ID» con chiave (.p12)</span><input type="file" accept=".p12,.pfx" class="field" @input="appleForm.p12 = $event.target.files[0]" /></label>
                <label class="block max-w-xs space-y-1"><span class="font-semibold">Password del file .p12</span><input v-model="appleForm.p12_password" type="password" autocomplete="off" class="field" /></label>
                <label class="block space-y-1"><span class="font-semibold">Certificato intermedio Apple WWDR (.cer o .pem)</span><input type="file" accept=".cer,.pem,.crt" class="field" @input="appleForm.wwdr = $event.target.files[0]" /></label>
                <p v-if="appleForm.errors.p12 || appleForm.errors.wwdr" class="text-danger">{{ appleForm.errors.p12 || appleForm.errors.wwdr }}</p>
                <button type="submit" class="btn btn-ghost" :disabled="appleForm.processing || !appleForm.p12 || !appleForm.wwdr">Carica Apple</button>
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

        <section class="card overflow-x-auto p-5" aria-labelledby="l">
            <h2 id="l" class="mb-3 text-lg font-bold">Pagamenti dei soci</h2>
            <p v-if="!payments.length" class="text-sm text-muted">Nessun pagamento online.</p>
            <table v-else class="w-full text-sm">
                <thead class="text-left text-muted"><tr><th class="py-2 pr-3">Data</th><th class="pr-3">Socio</th><th class="pr-3">Cosa ha pagato</th><th class="pr-3">Importo</th><th class="pr-3">Stato</th><th>Ricevute</th></tr></thead>
                <tbody>
                    <tr v-for="p in payments" :key="p.id" class="border-t border-line align-top">
                        <td class="whitespace-nowrap py-2 pr-3 tabular-nums">{{ p.date }}</td>
                        <td class="pr-3">{{ p.person }}</td>
                        <td class="pr-3">{{ p.items }}<p v-if="p.error" class="text-xs text-danger">{{ p.error }}</p></td>
                        <td class="whitespace-nowrap pr-3 tabular-nums">{{ p.amount }} <span class="text-muted">{{ p.provider }}</span></td>
                        <td class="whitespace-nowrap pr-3"><span :class="p.status === 'review' ? 'font-semibold text-danger' : ''">{{ states[p.status] ?? p.status }}</span>
                            <button v-if="p.status === 'review' && canAccounting" type="button" class="ml-2 text-accent hover:underline" @click="reviewed(p)">Segna come controllato</button>
                            <button v-if="p.status === 'review' && canRefund && p.refundable > 0" type="button" class="ml-2 text-accent hover:underline" @click="refund(p)">rimborsa</button>
                            <button v-if="canRefund && p.voidable" type="button" class="ml-2 text-accent hover:underline" @click="refundVoid(p)">rimborsa e annulla</button>
                            <p v-if="p.refunded !== '0,00 €' && p.refunded !== '0,00'" class="text-xs text-muted">restituiti {{ p.refunded }}</p></td>
                        <td>{{ p.receipts }}</td>
                    </tr>
                </tbody>
            </table>
        </section>
    </AppLayout>
</template>
