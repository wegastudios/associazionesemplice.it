<script setup>
import { Head, router, useForm } from '@inertiajs/vue3';
import { computed } from 'vue';
import AppLayout from '../../layouts/AppLayout.vue';

const props = defineProps({ connection: { type: Object, default: null }, providers: { type: Array, required: true } });
const form = useForm({
    provider: props.providers.find((p) => p.id === props.connection?.provider)?.id ?? props.providers[0]?.id ?? '',
    org_account: false,
    eu_data: false,
    own_deletions: false,
});
// Il testo di queste dichiarazioni è registrato con una versione: se cambia, si alza CloudConnector::DECLARATIONS_VERSION.
const declarations = [
    { id: 'org_account', text: 'L\'account è intestato all\'associazione, non è quello personale di un volontario.' },
    { id: 'eu_data', text: 'Dichiaro che i dati nel nostro account Google o Microsoft saranno conservati nell\'Unione europea. Ne risponde l\'associazione.' },
    { id: 'own_deletions', text: 'Ho capito che le copie non seguono le cancellazioni del gestionale: quando un file scade o viene cancellato qui, la copia resta nel nostro account e cancellarla spetta a noi, anche se lo chiede un socio. L\'associazione garantisce i tempi di conservazione previsti dalla legge.' },
];
const ready = computed(() => form.provider !== '' && declarations.every((d) => form[d.id]));
const connect = () => form.post('/gestionale/copia-nel-cloud/collega', { preserveScroll: true });
const disconnect = () => {
    if (window.confirm('Scollegare il cloud? Le copie si fermano. I file già copiati restano nel tuo account.')) {
        router.delete('/gestionale/copia-nel-cloud', { preserveScroll: true });
    }
};
</script>

<template>
    <Head title="Copia nel cloud" />
    <AppLayout>
        <div class="mb-6">
            <h1 class="text-2xl font-bold">Copia nel cloud</h1>
            <p class="max-w-2xl text-sm text-muted">Una copia di sicurezza in più dei tuoi documenti, nel Google Drive o nel OneDrive dell'associazione. I documenti restano comunque nel gestionale.</p>
        </div>
        <p v-if="$page.props.errors?.cloud" class="mb-4 text-sm font-semibold text-danger" role="alert">{{ $page.props.errors.cloud }}</p>

        <section v-if="connection" class="card mb-5 max-w-2xl space-y-3 p-5 text-sm">
            <h2 class="text-lg font-bold">{{ connection.label }}</h2>
            <p v-if="connection.state === 'reconnect'" class="font-semibold text-danger">Copia ferma: il permesso è scaduto o è stato tolto. Ricollega l'account qui sotto.</p>
            <p v-else-if="connection.state === 'full'" class="font-semibold text-danger">Copia ferma: lo spazio nel tuo account è finito. Liberane un po': riproviamo una volta al giorno.</p>
            <p v-else class="font-semibold">Collegato. I documenti nuovi si copiano ogni ora.</p>
            <ul class="space-y-1 text-muted">
                <li>Documenti copiati: {{ connection.copied }}</li>
                <li v-if="connection.waiting">Da riprovare: {{ connection.waiting }}</li>
                <li>Ultimo controllo: {{ connection.last_run ?? 'non ancora fatto' }}</li>
            </ul>
            <button type="button" class="btn btn-secondary" @click="disconnect">Scollega</button>
            <p class="text-muted">Scollegando cancelliamo il permesso. Puoi toglierlo anche dalle impostazioni del tuo account Google o Microsoft.</p>
        </section>

        <p v-if="!providers.length" class="card max-w-2xl p-5 text-sm">Al momento non c'è nessun servizio da collegare.</p>
        <form v-else class="card max-w-2xl space-y-4 p-5 text-sm" novalidate @submit.prevent="connect">
            <h2 class="text-lg font-bold">{{ connection ? 'Ricollega o cambia account' : 'Collega il tuo account' }}</h2>
            <p>Copiamo gli allegati della prima nota, i giustificativi dei rimborsi, i PDF delle ricevute e gli archivi ZIP degli anni chiusi. Contengono dati personali: nomi, codici fiscali, indirizzi, IBAN e importi.</p>
            <p>Le copie vanno solo nel tuo account e sono tue. Noi conserviamo soltanto il permesso, cifrato, e vediamo solo i file creati dal gestionale.</p>
            <fieldset class="space-y-2">
                <legend class="mb-1 font-semibold">Dove vuoi la copia</legend>
                <label v-for="p in providers" :key="p.id" class="flex items-center gap-2"><input v-model="form.provider" type="radio" name="provider" :value="p.id" /> {{ p.label }}</label>
                <p v-if="form.errors.provider" class="text-danger" role="alert">{{ form.errors.provider }}</p>
            </fieldset>
            <fieldset class="space-y-3">
                <legend class="mb-1 font-semibold">Prima di collegare, conferma tutte e tre</legend>
                <div v-for="d in declarations" :key="d.id">
                    <label class="flex items-start gap-2"><input v-model="form[d.id]" type="checkbox" class="mt-1" /> <span>{{ d.text }}</span></label>
                    <p v-if="form.errors[d.id]" class="text-danger" role="alert">{{ form.errors[d.id] }}</p>
                </div>
                <p class="text-muted">Le conferme restano nel registro azioni, con la data e il tuo nome utente.</p>
            </fieldset>
            <button type="submit" class="btn btn-primary" :disabled="!ready || form.processing">Continua</button>
            <p class="text-muted">Ti portiamo sul sito di Google o Microsoft per dare il permesso, poi torni qui.</p>
        </form>
    </AppLayout>
</template>
