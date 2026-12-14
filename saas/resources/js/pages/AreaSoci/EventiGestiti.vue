<script setup>
import { Head, router, useForm, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import MemberLayout from '../../layouts/MemberLayout.vue';

// Testi e regole del plugin (area volontari, «Ingressi agli eventi»): prenotati, ingressi e ingresso sul posto.
const props = defineProps({ member: Object, desk: Object });
const page = usePage();
const staffError = computed(() => page.props.errors?.staff ?? null);

const dayLabel = computed(() => (props.desk.day
    ? new Date(`${props.desk.day}T12:00:00`).toLocaleDateString('it-IT', { weekday: 'long', day: 'numeric', month: 'long' })
    : ''));
const search = ref('');
const filter = ref('all');
const norm = (s) => s.normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase();
const shown = (list) => list.filter((b) => (filter.value === 'all' || (filter.value === 'in') === b.entered) && (!search.value.trim() || norm(b.name).includes(norm(search.value.trim()))));

const entry = (b, undo) => {
    if (undo && !window.confirm('Annullare l\'ingresso?')) {
        return;
    }
    router.post(`/area/eventi-gestiti/prenotazioni/${b.booking_id}/ingresso`, { togli: undo ? 1 : 0 }, { preserveScroll: true });
};

// Cassa all'ingresso (come il plugin): un conto di cassa o POS, il primo proposto; vuoto = non incassare.
const account = ref(props.desk.accounts?.[0]?.id ?? '');
const collect = (b) => account.value && window.confirm(`Incassare da ${b.name} quanto resta da pagare?`) && router.post(`/area/eventi-gestiti/prenotazioni/${b.booking_id}/incassa`, { account_id: account.value }, { preserveScroll: true });
const walkInForm = useForm({ session_id: '', person_id: '', account_id: null });
const walkInFor = ref('');
const openWalkIn = (s) => { walkInFor.value = walkInFor.value === s.session_id ? '' : s.session_id; walkInForm.session_id = s.session_id; walkInForm.person_id = ''; };
const sendWalkIn = () => window.confirm('Registrare l\'ingresso?') && walkInForm.transform((d) => ({ ...d, account_id: account.value || null })).post('/area/eventi-gestiti/sul-posto', { preserveScroll: true, onSuccess: () => { walkInForm.reset(); walkInFor.value = ''; } });
const pay = { free: 'text-muted', due: 'text-danger', paid: 'text-ok' };
</script>

<template>
    <Head title="Eventi che gestisci" />
    <MemberLayout>
        <h1 class="mb-1 text-2xl font-bold">Eventi che gestisci</h1>
        <p class="mb-4 text-sm text-muted">Gli eventi di cui sei referente o nello staff: vedi i prenotati e registri gli ingressi nel giorno della data.</p>
        <p v-if="staffError" class="mb-4 rounded-lg border border-danger/40 bg-danger/10 px-3 py-2 text-sm font-semibold text-danger" role="alert">{{ staffError }}</p>

        <label v-if="desk.today && desk.accounts && desk.accounts.length" class="card mb-4 flex flex-wrap items-center gap-3 p-4 text-sm"><span class="font-semibold">Incassi sul posto su</span>
            <select v-model="account" class="field"><option value="">non incassare</option><option v-for="a in desk.accounts" :key="a.id" :value="a.id">{{ a.name }}{{ a.kind === 'pos' ? ' (POS)' : '' }}</option></select></label>
        <p v-if="!desk.day" class="card p-5 text-center text-muted sm:p-6">Nessuna data in programma per i tuoi eventi.</p>
        <template v-else>
            <p class="mb-4 font-semibold first-letter:uppercase">{{ desk.today ? 'Oggi, ' : 'Prossime date: ' }}{{ dayLabel }}</p>
            <p v-if="!desk.today" class="mb-4 text-sm text-muted">Oggi non ci sono date dei tuoi eventi. Gli ingressi si registrano nel giorno dell'evento.</p>

            <div class="mb-4 flex flex-wrap items-center gap-2 text-sm">
                <input v-model="search" type="search" class="field min-w-48 flex-1" placeholder="Cerca per nome" aria-label="Cerca per nome" />
                <button v-for="f in [['all', 'Tutti'], ['out', 'Non entrati'], ['in', 'Presenti']]" :key="f[0]" type="button" class="btn btn-sm" :class="filter === f[0] ? 'btn-primary' : 'btn-ghost'" :aria-pressed="filter === f[0]" @click="filter = f[0]">{{ f[1] }}</button>
            </div>

            <section v-for="s in desk.sessions" :key="s.session_id" class="mb-6 card p-4 sm:p-5" :aria-labelledby="`sess-${s.session_id}`">
                <h2 :id="`sess-${s.session_id}`" class="text-lg font-bold">{{ s.activity }}</h2>
                <p class="text-sm"><span v-if="s.start">ore {{ s.start }}<template v-if="s.end">–{{ s.end }}</template></span><span v-if="s.location"><template v-if="s.start"> · </template>{{ s.location }}</span></p>
                <dl class="my-3 grid grid-cols-2 gap-2 text-sm sm:grid-cols-4">
                    <div class="rounded-lg bg-surface p-2"><dt class="text-muted">Prenotati</dt><dd class="font-bold tabular-nums">{{ s.counts.booked }}<template v-if="s.capacity"> / {{ s.capacity }}</template></dd></div>
                    <div class="rounded-lg bg-surface p-2"><dt class="text-muted">Presenti</dt><dd class="font-bold tabular-nums">{{ s.counts.present }}</dd></div>
                    <div class="rounded-lg bg-surface p-2"><dt class="text-muted">Non entrati</dt><dd class="font-bold tabular-nums">{{ s.counts.booked - s.counts.present }}</dd></div>
                    <div class="rounded-lg bg-surface p-2"><dt class="text-muted">Devono ancora pagare</dt><dd class="font-bold tabular-nums">{{ s.counts.unpaid }}</dd></div>
                </dl>

                <p v-if="!s.bookings.length" class="text-sm text-muted">Nessuna prenotazione.</p>
                <ul v-else class="divide-y divide-line text-sm">
                    <li v-for="b in shown(s.bookings)" :key="b.booking_id" class="flex flex-wrap items-center gap-3 py-2">
                        <div class="min-w-0 flex-1">
                            <p class="font-semibold">{{ b.name }}</p>
                            <p class="text-muted">{{ b.type }} · <span :class="pay[b.pay_state]">{{ b.pay }}</span></p>
                        </div>
                        <template v-if="desk.today">
                            <span v-if="b.entered" class="font-semibold text-ok">Entrato</span>
                            <button v-if="b.entered" type="button" class="btn btn-ghost btn-sm" @click="entry(b, true)">Annulla l'ingresso</button>
                            <button v-else type="button" class="btn btn-primary btn-sm" @click="entry(b, false)">Registra ingresso</button>
                            <button v-if="s.can_walk_in && account && b.pay_state === 'due'" type="button" class="btn btn-ghost btn-sm" @click="collect(b)">Incassa</button>
                        </template>
                    </li>
                </ul>
                <p v-if="s.counts.cancelled" class="mt-2 text-xs text-muted">{{ s.counts.cancelled }} {{ s.counts.cancelled === 1 ? 'prenotazione annullata non è in elenco.' : 'prenotazioni annullate non sono in elenco.' }}</p>

                <div v-if="desk.today && s.can_walk_in" class="mt-4 rounded-lg border border-line p-3 text-sm">
                    <p v-if="s.free === 0" class="text-muted">Posti esauriti: non puoi aggiungere ingressi sul posto.</p>
                    <template v-else>
                        <button type="button" class="font-semibold text-accent hover:underline" :aria-expanded="walkInFor === s.session_id" @click="openWalkIn(s)">＋ Ingresso sul posto</button>
                        <span class="text-muted"> socio non prenotato: {{ account ? 'il contributo si incassa sul conto scelto sopra' : 'il contributo resta da incassare in segreteria' }}</span>
                        <form v-if="walkInFor === s.session_id" class="mt-3 flex flex-wrap items-end gap-3" @submit.prevent="sendWalkIn">
                            <label class="min-w-64 flex-1 space-y-1"><span class="block font-semibold">Socio</span>
                                <select v-model="walkInForm.person_id" class="field w-full" required>
                                    <option value="" disabled>— scegli il socio —</option>
                                    <option v-for="p in desk.walk_in_people" :key="p.id" :value="p.id">{{ p.name }}</option>
                                </select></label>
                            <button type="submit" class="btn btn-primary" :disabled="!walkInForm.person_id || walkInForm.processing">Prenota e registra l'ingresso</button>
                        </form>
                    </template>
                </div>
            </section>
        </template>
    </MemberLayout>
</template>
