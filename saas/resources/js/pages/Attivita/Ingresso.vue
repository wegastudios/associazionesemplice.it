<script setup>
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { onBeforeUnmount, ref } from 'vue';
import AppLayout from '../../layouts/AppLayout.vue';
import PersonPicker from '../../components/PersonPicker.vue';

const props = defineProps({ code: String, ticket: Object, error: String, canEdit: Boolean, canCollect: Boolean, walkIn: Object });

const form = useForm({ codice: props.code ?? '' });
const look = () => router.get('/gestionale/attivita/ingresso', { codice: form.codice }, { preserveScroll: true });
const register = (togli) => router.post('/gestionale/attivita/ingresso', { codice: props.code, togli: togli ? 1 : 0 }, { preserveScroll: true });
const sul = useForm({ session_id: '', person_id: '', account_id: '' });
const submitSul = () => sul.post('/gestionale/attivita/ingresso/sul-posto', { preserveScroll: true, onSuccess: () => sul.reset('person_id') });
const date = (d) => (d ? d.split('-').reverse().join('/') : '');

// Lettura con la fotocamera, dove il browser sa leggere i QR; altrimenti si incolla il codice o si usa un lettore.
const canScan = typeof window !== 'undefined' && 'BarcodeDetector' in window;
const video = ref(null);
const scanning = ref(false);
let stream = null;
let timer = null;
const stop = () => {
    clearInterval(timer);
    stream?.getTracks().forEach((t) => t.stop());
    stream = null;
    scanning.value = false;
};
const scan = async () => {
    try {
        stream = await navigator.mediaDevices.getUserMedia({ video: { facingMode: 'environment' } });
        scanning.value = true;
        await new Promise((r) => setTimeout(r, 50));
        video.value.srcObject = stream;
        await video.value.play();
        const detector = new window.BarcodeDetector({ formats: ['qr_code'] });
        timer = setInterval(async () => {
            const found = await detector.detect(video.value).catch(() => []);
            if (found.length) {
                const text = found[0].rawValue;
                stop();
                form.codice = text;
                look();
            }
        }, 400);
    } catch {
        stop();
    }
};
onBeforeUnmount(stop);
</script>

<template>
    <Head title="Ingresso con il biglietto" />
    <AppLayout>
        <div class="mb-6">
            <h1 class="text-2xl font-bold">Ingresso con il biglietto</h1>
            <p class="text-sm text-muted">Leggi il QR del biglietto (o incolla il codice) e registra l’ingresso: vale come presenza. L’ingresso è aperto dalla mezz’ora prima dell’inizio alla fine della data.</p>
        </div>

        <form class="card mb-6 flex flex-wrap items-end gap-3 p-4" @submit.prevent="look">
            <div class="min-w-64 flex-1">
                <label for="ing-code" class="mb-1 block text-sm font-semibold">Codice del biglietto</label>
                <input id="ing-code" v-model="form.codice" class="field w-full" autocomplete="off" autofocus />
            </div>
            <button type="submit" class="btn btn-primary">Controlla</button>
            <button v-if="canScan && !scanning" type="button" class="btn" @click="scan">Scansiona con la fotocamera</button>
            <button v-if="scanning" type="button" class="btn" @click="stop">Ferma</button>
            <video v-show="scanning" ref="video" class="w-full max-w-sm rounded-lg" playsinline muted></video>
        </form>

        <p v-if="error" class="card p-4 text-danger" role="alert">{{ error }}</p>
        <p v-if="$page.props.errors?.form" class="mb-3 text-sm text-danger" role="alert">{{ $page.props.errors.form }}</p>

        <div v-if="ticket" class="card p-5">
            <h2 class="text-xl font-bold">{{ ticket.person }}</h2>
            <p class="text-sm">
                <Link :href="`/gestionale/attivita/${ticket.activity_id}`" class="font-semibold text-accent hover:underline">{{ ticket.activity }}</Link>
                · {{ date(ticket.date) }}<span v-if="ticket.start"> · {{ ticket.start }}<span v-if="ticket.end">–{{ ticket.end }}</span></span><span v-if="ticket.location"> · {{ ticket.location }}</span>
            </p>
            <p v-if="!ticket.valid" class="mt-3 font-semibold text-danger">{{ ticket.reason }}</p>
            <p v-else-if="ticket.entered" class="mt-3 font-semibold text-ok">Ingresso già registrato.</p>
            <p v-else class="mt-3 font-semibold text-ok">Biglietto valido.</p>
            <div v-if="canEdit" class="mt-4 flex gap-3">
                <button v-if="ticket.valid && !ticket.entered" type="button" class="btn btn-primary" @click="register(false)">Registra l’ingresso</button>
                <button v-if="ticket.entered" type="button" class="btn" @click="register(true)">Togli l’ingresso</button>
            </div>
        </div>

        <section v-if="canCollect && walkIn" class="card mt-6 p-5">
            <h2 class="text-lg font-bold">Ingresso sul posto</h2>
            <p class="mb-3 text-sm text-muted">Per chi si presenta senza aver prenotato: viene prenotato solo se c’è posto, paga quanto dovuto sul conto scelto e il suo ingresso è registrato subito. Se qualcosa non va non resta scritto nulla. Solo per le date di oggi.</p>
            <p v-if="!walkIn.sessions.length" class="text-sm text-muted">Oggi non ci sono date di eventi con prenotazioni.</p>
            <form v-else class="flex flex-wrap items-end gap-3" @submit.prevent="submitSul">
                <div class="space-y-1 text-sm"><label for="sul-session" class="font-semibold">Data</label>
                    <select id="sul-session" v-model="sul.session_id" class="field">
                        <option value="" disabled>Scegli la data</option>
                        <option v-for="s in walkIn.sessions" :key="s.id" :value="s.id">{{ s.label }}<template v-if="s.free !== null"> ({{ s.free === 0 ? 'posti esauriti' : `${s.free} liberi` }})</template></option>
                    </select></div>
                <div class="min-w-64 flex-1 space-y-1 text-sm"><label for="sul-person" class="font-semibold">Persona</label><PersonPicker id="sul-person" v-model="sul.person_id" /></div>
                <div class="space-y-1 text-sm"><label for="sul-account" class="font-semibold">Incassa sul conto</label>
                    <select id="sul-account" v-model="sul.account_id" class="field">
                        <option value="" disabled>Scegli il conto</option>
                        <option v-for="a in walkIn.accounts" :key="a.id" :value="a.id">{{ a.name }}</option>
                    </select></div>
                <button type="submit" class="btn btn-primary" :disabled="!sul.session_id || !sul.person_id || !sul.account_id || sul.processing">Registra ingresso</button>
            </form>
        </section>
    </AppLayout>
</template>
