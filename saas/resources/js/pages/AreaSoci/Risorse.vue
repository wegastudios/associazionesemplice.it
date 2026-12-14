<script setup>
import { Head, router, useForm } from '@inertiajs/vue3';
import { computed } from 'vue';
import MemberLayout from '../../layouts/MemberLayout.vue';

const props = defineProps({ member: Object, resources: Array, chosen: String, date: String, today: String, slots: Array, dayFree: Boolean, mine: Array, online: Boolean, coins: { type: Object, default: null }, seasonal: { type: Array, default: () => [] } });
const res = computed(() => props.resources.find((r) => r.id === props.chosen));
const go = (q) => router.get('/area/risorse', { risorsa: props.chosen, giorno: props.date, ...q }, { preserveScroll: true });
const form = useForm({ date: props.date, start: '', units: 1, guests: '', pay_credits: false });
const payable = computed(() => !!props.coins && (res.value?.credit_cost ?? 0) > 0);
const book = (start) => {
    // Con il pagamento in moneta la conferma dice quanto si spende (Audit, 30/11/2026), con il nome scelto dall'ente.
    const cost = form.pay_credits && payable.value ? (res.value?.credit_cost ?? 0) * (Number(form.units) || 1) : 0;
    const paying = cost > 0 ? ` pagando ${cost} ${cost === 1 && props.coins.singular ? props.coins.singular : props.coins.plural}` : '';
    if (start && !window.confirm(`Prenotare ${res.value?.name ?? 'la risorsa'} il ${new Date(`${props.date}T00:00`).toLocaleDateString('it-IT')} dalle ${start}${paying}?`)) return;
    form.date = props.date;
    form.start = start ?? '';
    form.post(`/area/risorse/${props.chosen}/prenota`, { preserveScroll: true, onSuccess: () => form.reset('guests') });
};
const cancel = (x) => confirm(`Annullare la prenotazione di ${x.resource} (${x.when})?`) && router.post(`/area/risorse/prenotazioni/${x.id}/annulla`, {}, { preserveScroll: true });
const wait = (s) => confirm(`Chiedere «${s.name}»? Entri in lista d'attesa: l'assegnazione la fa la segreteria.`) && router.post(`/area/risorse/${s.id}/lista-attesa`, {}, { preserveScroll: true });
const unwait = (s) => confirm(`Uscire dalla lista d'attesa di «${s.name}»?`) && router.post(`/area/risorse/${s.id}/lista-attesa/esci`, {}, { preserveScroll: true });
const field = 'field w-auto';
</script>

<template>
    <Head title="Prenota" />
    <MemberLayout>
        <h1 class="mb-4 text-2xl font-bold">Prenota</h1>
        <div class="mb-4 flex flex-wrap gap-2 text-sm">
            <button v-for="r in resources" :key="r.id" type="button" class="rounded-full border px-3 py-1"
                :class="r.id === chosen ? 'border-accent bg-accent text-accent-ink' : 'border-line bg-card'" :aria-pressed="r.id === chosen" @click="go({ risorsa: r.id })">{{ r.name }}</button>
        </div>
        <section v-if="res" class="mb-6 card p-4">
            <div class="mb-3 flex flex-wrap items-end justify-between gap-3">
                <div>
                    <h2 class="text-lg font-bold">{{ res.name }}</h2>
                    <p class="text-sm text-muted">{{ res.typology_label }} · {{ res.fee_label }}<template v-if="res.typology === 'hourly'"> a fascia</template><template v-else> al giorno</template></p>
                    <p v-if="res.description" class="mt-1 text-sm">{{ res.description }}</p>
                </div>
                <label class="text-sm"><span class="sr-only">Giorno</span><input type="date" :value="date" :min="today" :class="field" @change="go({ giorno: $event.target.value })" /></label>
            </div>
            <label v-if="res.guests_max > 0" class="mb-3 block space-y-1 text-sm"><span class="font-semibold">Ospiti (massimo {{ res.guests_max }})</span>
                <input v-model="form.guests" :class="[field, 'block w-full']" placeholder="nomi separati da virgola" /></label>
            <div v-if="res.typology === 'hourly'">
                <p v-if="!slots.length" class="text-sm text-muted">Nessuna fascia in questo giorno.</p>
                <div class="grid grid-cols-2 gap-2 sm:grid-cols-4">
                    <button v-for="s in slots" :key="s.start" type="button" :disabled="!s.free || form.processing"
                        class="rounded-lg border px-3 py-2 text-left text-sm" :class="s.free ? 'border-salvia/40 bg-salvia/10 hover:border-accent' : 'border-line bg-surface text-muted'"
                        @click="book(s.start)">
                        <span class="font-semibold tabular-nums">{{ s.start }}–{{ s.end }}</span>
                        <span class="block">{{ s.free ? s.price_label : (s.past ? 'passata' : 'occupata') }}</span>
                    </button>
                </div>
            </div>
            <div v-else class="flex flex-wrap items-center gap-3 text-sm">
                <span :class="dayFree ? '' : 'text-danger'">{{ dayFree ? 'Libera in questo giorno' : 'Occupata in questo giorno' }}</span>
                <button v-if="dayFree" type="button" class="btn btn-primary" :disabled="form.processing" @click="book(null)">Prenota il giorno</button>
            </div>
            <label v-if="payable" class="mt-3 flex items-center gap-2 text-sm"><input v-model="form.pay_credits" type="checkbox" />
                <span>Prenota e paga in {{ coins.plural }}: {{ res.credit_cost }} {{ res.typology === 'hourly' ? 'per fascia' : 'per periodo' }} (saldo: {{ coins.balance }})</span></label>
            <p class="mt-3 text-xs text-muted"><template v-if="res.typology === 'hourly'">Tocca una fascia libera per prenotarla. </template>Il prezzo è quello dei soci con la tessera valida.</p>
        </section>
        <section v-if="seasonal.length" class="mb-6 card p-4" aria-labelledby="st">
            <h2 id="st" class="mb-1 text-lg font-bold">Assegnazioni per la stagione</h2>
            <p class="mb-3 text-sm text-muted">Posti e spazi assegnati per un periodo: chiedili qui, l'assegnazione la fa la segreteria nell'ordine della lista d'attesa.</p>
            <ul class="divide-y divide-line text-sm">
                <li v-for="s in seasonal" :key="s.id" class="flex flex-wrap items-center gap-3 py-2">
                    <div><span class="font-semibold">{{ s.name }}</span> <span class="text-muted">· {{ s.fee_label }} a periodo</span>
                        <p v-if="s.description" class="text-xs text-muted">{{ s.description }}</p></div>
                    <span v-if="s.holds" class="ml-auto rounded-full bg-accent px-2 py-0.5 text-xs text-accent-ink">È tua</span>
                    <template v-else-if="s.position"><span class="ml-auto text-xs">In lista d'attesa: {{ s.position }}° posto</span>
                        <button type="button" class="text-danger hover:underline" @click="unwait(s)">Esci dalla lista</button></template>
                    <button v-else type="button" class="btn btn-primary ml-auto" @click="wait(s)">{{ s.free ? 'Chiedila' : 'Mettimi in lista d\'attesa' }}</button>
                </li>
            </ul>
        </section>
        <section class="card p-4" aria-labelledby="m">
            <h2 id="m" class="mb-2 text-lg font-bold">Le tue prenotazioni</h2>
            <p v-if="!mine.length" class="text-sm text-muted">Nessuna prenotazione.</p>
            <ul class="divide-y divide-line text-sm">
                <li v-for="x in mine" :key="x.id" class="flex flex-wrap items-center gap-3 py-2">
                    <span class="font-semibold">{{ x.resource }}</span><span>{{ x.when }}</span><span class="text-muted">{{ x.fee_label }}</span>
                    <span v-if="x.credits_label" class="text-xs text-muted">{{ x.credits_label }}</span>
                    <span v-else-if="x.due > 0" class="text-xs text-danger">da pagare</span>
                    <a v-if="x.ticket" :href="`/area/risorse/prenotazioni/${x.id}/qr`" class="font-semibold text-accent hover:underline">Mostra il QR</a>
                    <button v-if="x.cancellable" type="button" class="ml-auto text-danger hover:underline" @click="cancel(x)">Annulla prenotazione</button>
                </li>
            </ul>
        </section>
    </MemberLayout>
</template>
