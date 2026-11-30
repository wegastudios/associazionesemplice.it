<script setup>
import { Head, router, useForm, usePage } from '@inertiajs/vue3';
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import AppLayout from '../../layouts/AppLayout.vue';

const props = defineProps({ coin: Object, activities: Array, charge: { type: Object, default: null } });
const page = usePage();
const error = computed(() => page.props.errors?.credits ?? null);
const form = useForm({ credits: '', activity_id: '', label: '' });
watch(() => form.activity_id, (id) => {
    const a = props.activities.find((x) => x.id === id);
    if (a) form.credits = a.credits;
});
const create = () => form.post('/gestionale/crediti/incasso');

// Lo stato dell'addebito si aggiorna da solo ogni 2 secondi finché il socio non paga (o il QR scade).
const state = ref(props.charge?.state ?? null);
const payer = ref(props.charge?.payer ?? '');
let timer = null;
const poll = async () => {
    if (!props.charge || state.value !== 'ok') return;
    try {
        const r = await fetch(`/gestionale/crediti/incasso/${props.charge.id}/stato`, { headers: { Accept: 'application/json' } });
        if (r.ok) {
            const d = await r.json();
            state.value = d.state;
            payer.value = d.payer;
        }
    } catch {
        // rete assente: si riprova al giro dopo
    }
};
onMounted(() => { timer = setInterval(poll, 2000); });
onBeforeUnmount(() => clearInterval(timer));
const cancel = () => confirm('Annullare l\'addebito? Il QR non varrà più.') && router.post(`/gestionale/crediti/incasso/${props.charge.id}/annulla`);
const fresh = () => router.get('/gestionale/crediti/incasso');
const field = 'field';
</script>

<template>
    <Head :title="`Incasso in ${coin.plural}`" />
    <AppLayout>
        <h1 class="mb-1 text-2xl font-bold">Incasso in {{ coin.plural }}</h1>
        <p v-if="error" class="mb-4 rounded-lg border border-danger/40 bg-danger/10 px-3 py-2 text-sm font-semibold text-danger" role="alert">{{ error }}</p>

        <section v-if="charge" class="card p-5 text-center" aria-live="polite">
            <p class="text-3xl font-bold tabular-nums">{{ charge.amount }}</p>
            <p class="mb-3 text-muted">{{ charge.label }}</p>
            <div v-if="state === 'ok' && charge.qr" class="mx-auto mb-3 w-64 max-w-full" v-html="charge.qr"></div>
            <p v-if="state === 'ok'" class="font-semibold">In attesa del socio…</p>
            <p v-else-if="state === 'paid'" class="text-xl font-bold text-salvia">Incassato<template v-if="payer"> da {{ payer }}</template></p>
            <p v-else-if="state === 'cancelled'" class="font-semibold">Addebito annullato.</p>
            <p v-else class="font-semibold">Il QR è scaduto.</p>
            <p v-if="state === 'ok'" class="mt-2 text-sm text-muted">Il socio inquadra il QR con la fotocamera e conferma. Il QR vale 5 minuti.</p>
            <div class="mt-4 flex justify-center gap-3">
                <button v-if="state === 'ok'" type="button" class="btn btn-secondary" @click="cancel">Annulla addebito</button>
                <button type="button" class="btn btn-primary" @click="fresh">Nuovo addebito</button>
            </div>
        </section>

        <section v-else class="card p-4 sm:p-5">
            <p class="mb-3 text-sm text-muted">Indica la quantità in {{ coin.plural }} (oppure scegli un'attività: l'importo si compila da solo) e mostra il QR al socio. L'addebito dal vivo non chiude le mensilità dei corsi: quelle si pagano dalla sezione Quote.</p>
            <form class="grid gap-3 text-sm sm:grid-cols-3" @submit.prevent="create">
                <label class="space-y-1"><span class="block font-semibold">Attività</span>
                    <select v-model="form.activity_id" :class="field"><option value="">— importo libero —</option><option v-for="a in activities" :key="a.id" :value="a.id">{{ a.label }}</option></select></label>
                <label class="space-y-1"><span class="block font-semibold">{{ coin.plural }}</span><input v-model.number="form.credits" type="number" min="1" max="100000" :disabled="!!form.activity_id" :class="field" /></label>
                <label class="space-y-1"><span class="block font-semibold">Per cosa</span><input v-model="form.label" maxlength="190" placeholder="Ad esempio: ingresso serata" :class="field" /></label>
                <div class="sm:col-span-3"><button type="submit" class="btn btn-primary" :disabled="form.processing">Mostra il QR</button></div>
            </form>
        </section>
    </AppLayout>
</template>
