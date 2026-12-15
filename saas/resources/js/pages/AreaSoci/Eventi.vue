<script setup>
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import MemberLayout from '../../layouts/MemberLayout.vue';

const props = defineProps({ events: Array, calendar: Boolean, member: Object, online: Boolean, justBooked: Boolean, group: { type: Object, default: () => ({ people: [], draft: null, forOthers: [] }) } });
const post = (url) => router.post(url, {}, { preserveScroll: true });
const cancel = (e) => confirm(`Annullare la prenotazione a ${e.activity} di ${e.label}?`) && post(`/area/prenotazioni/${e.booking_id}/annulla`);
const decline = (e) => confirm('Togliersi da questa prenotazione? Per questa data nessun altro socio potrà prenotare per te.') && post(`/area/prenotazioni/${e.booking_id}/non-partecipo`);
// Cambia data o turno (dal plugin 1.4.2): entro il giorno prima, verso le date prenotabili con posto.
const moving = ref(null);
const moveTo = ref('');
const submitMove = (e) => router.post(`/area/prenotazioni/${e.booking_id}/sposta`, { to_session_id: moveTo.value }, { preserveScroll: true, onSuccess: () => { moving.value = null; } });
// Cedi il posto (dal plugin): a una delle proprie persone, a un ospite nuovo o a un altro socio, una sola.
const giving = ref(null);
const giveForm = useForm({ who: '', first: '', last: '', phone: '', email: '', surname: '', card: '' });
const openGive = (e) => { giving.value = giving.value === e.booking_id ? null : e.booking_id; giveForm.reset(); };
const givePeople = computed(() => props.group.people.filter((p) => p.id !== props.member.active));
const submitGive = (e) => giveForm.transform((d) => ({
    people: d.who && d.who !== '_guest' && d.who !== '_member' ? [d.who] : [],
    new_guests: d.who === '_guest' ? [{ first: d.first, last: d.last, phone: d.phone, email: d.email }] : [],
    others: d.who === '_member' ? [{ last: d.surname, card: d.card }] : [],
})).post(`/area/prenotazioni/${e.booking_id}/cedi`, { preserveScroll: true, onSuccess: () => { giving.value = null; giveForm.reset(); } });
const cancelOther = (b) => confirm('Annullare la prenotazione?') && post(`/area/prenotazioni/${b.booking_id}/annulla-per-altri`);

// Prenotare per più persone: un solo modulo aperto alla volta; prima il riepilogo, poi la conferma.
const page = usePage();
const groupError = computed(() => page.props.errors?.group ?? null);
const openFor = ref(props.group.draft?.session ?? null);
const blankGuest = () => ({ first: '', last: '', phone: '', email: '' });
const blankOther = () => ({ last: '', card: '' });
const form = useForm({ me: false, people: [], new_guests: [blankGuest(), blankGuest(), blankGuest()], others: [blankOther(), blankOther(), blankOther()] });
const openGroup = (e) => { openFor.value = e.session_id; form.reset(); };
const preview = (e) => form.post(`/area/eventi/${e.session_id}/gruppo`, { preserveScroll: true });
const confirmGroup = () => router.post(`/area/eventi/${props.group.draft.session}/gruppo/conferma`, { token: props.group.draft.token }, { preserveScroll: true });
const changeGroup = () => post('/area/eventi/gruppo/annulla');
// Le date dello stesso evento nello stesso giorno (i turni) in un'unica scheda (piano turni, PR 7).
const dayGroups = computed(() => props.events.reduce((out, e) => {
    const same = e.end_date ? null : out.find((g) => !g.items[0].end_date && g.activity_id === e.activity_id && g.date === e.date);
    if (same) same.items.push(e);
    else out.push({ activity_id: e.activity_id, date: e.date, key: e.session_id, items: [e] });
    return out;
}, []));
const togglePerson = (p, on) => {
    if (p.me) { form.me = on; return; }
    form.people = on ? [...form.people, p.id] : form.people.filter((x) => x !== p.id);
};
</script>

<template>
    <Head title="Eventi" />
    <MemberLayout>
        <h1 class="mb-1 text-2xl font-bold">Eventi</h1>
        <p class="mb-4 text-sm text-muted">Le date dei prossimi due mesi. {{ online ? 'Il contributo si paga in segreteria o online da «Quote».' : 'Il contributo si paga in segreteria.' }} <Link href="/area/corsi" class="font-semibold text-accent hover:underline">Iscriviti ai corsi</Link><template v-if="calendar"> · <a href="/area/calendario.ics" class="font-semibold text-accent hover:underline" download>Aggiungi al calendario</a> <span class="text-xs">(le date prenotate e i turni dei prossimi 60 giorni)</span></template></p>
        <p v-if="groupError" class="mb-4 rounded-lg border border-danger/40 bg-danger/10 px-3 py-2 text-sm font-semibold text-danger" role="alert">{{ groupError }}</p>
        <p v-if="!events.length" class="card p-5 sm:p-6 text-center text-muted">Nessun evento in programma.</p>
        <ul class="space-y-3">
            <li v-for="g in dayGroups" :key="g.key" class="card p-4">
                <div v-if="g.items.length > 1" class="mb-3">
                    <p class="font-bold">{{ g.items[0].activity }}</p>
                    <p class="text-sm first-letter:uppercase">{{ g.items[0].label }} · {{ g.items.length }} {{ g.items[0].slotted ? 'turni' : 'orari' }}</p>
                    <p v-if="g.items[0].location" class="text-sm text-muted">{{ g.items[0].location }}</p>
                </div>
                <div v-for="(e, k) in g.items" :key="e.session_id" :class="k ? 'mt-3 border-t border-line pt-3' : ''">
                <div class="flex flex-wrap items-start gap-3">
                    <div class="min-w-0 flex-1">
                        <template v-if="g.items.length > 1">
                            <p class="font-semibold">{{ e.start ? `${e.start}${e.end ? '–' + e.end : ''}` : 'senza orario' }} <span v-if="e.ongoing" class="ml-2 rounded-full bg-salvia/15 px-2 py-0.5 text-xs font-semibold">In corso</span></p>
                            <p v-if="e.location && e.location !== g.items[0].location" class="text-sm text-muted">{{ e.location }}</p>
                        </template>
                        <template v-else>
                            <p class="font-bold">{{ e.activity }} <span v-if="e.ongoing" class="ml-2 rounded-full bg-salvia/15 px-2 py-0.5 text-xs font-semibold">In corso</span></p>
                            <p class="text-sm first-letter:uppercase">{{ e.label }}<template v-if="e.start"> · {{ e.start }}<template v-if="e.end">–{{ e.end }}</template></template></p>
                            <p v-if="e.location" class="text-sm text-muted">{{ e.location }}</p>
                        </template>
                        <p class="text-sm text-muted">{{ e.fee_label }}<template v-if="e.capacity !== null"> · {{ e.free === 0 ? 'posti esauriti' : e.free + (e.free === 1 ? ' posto libero' : ' posti liberi') }}</template></p>
                    </div>
                    <div class="flex flex-col items-end gap-2 text-sm">
                        <template v-if="e.booking_id">
                            <span class="rounded-full bg-salvia/15 px-3 py-1 font-semibold">Prenotato</span>
                            <template v-if="e.by_other">
                                <span class="max-w-64 text-right text-xs text-muted">Un altro socio ha prenotato per te: il contributo è a suo carico. Se confermi, la prenotazione diventa tua e chi l'ha fatta non può più annullarla.</span>
                                <span class="flex gap-3"><button type="button" class="font-semibold text-accent hover:underline" @click="post(`/area/prenotazioni/${e.booking_id}/conferma`)">Conferma</button>
                                    <button type="button" class="text-danger hover:underline" @click="decline(e)">Non partecipo</button></span>
                            </template>
                            <template v-else>
                                <span v-if="e.owed_by_another" class="text-xs text-muted">a carico di chi ha prenotato</span>
                                <span v-else-if="e.due > 0" class="text-xs text-muted">{{ online ? 'da pagare in segreteria o da «Quote»' : 'da pagare in segreteria' }}</span>
                                <button v-if="e.cancellable" type="button" class="text-danger hover:underline" @click="cancel(e)">Annulla prenotazione</button>
                                <a v-if="e.ticket" :href="`/area/prenotazioni/${e.booking_id}/biglietto`" class="font-semibold text-accent hover:underline">Mostra il biglietto</a>
                                <span v-if="e.cancel_note" class="max-w-64 text-right text-xs text-muted">{{ e.cancel_note }}</span>
                                <span v-else-if="!e.cancellable" class="text-xs text-muted">per annullare o cambiare data scrivi alla segreteria</span>
                                <button v-if="e.moves.length && moving !== e.booking_id" type="button" class="text-accent hover:underline" @click="moving = e.booking_id; moveTo = ''">Cambia data o turno</button>
                                <form v-if="moving === e.booking_id" class="flex flex-col items-end gap-2" @submit.prevent="submitMove(e)">
                                    <label class="text-right text-xs"><span class="sr-only">Nuova data o turno</span>
                                        <select v-model="moveTo" class="field" required><option value="" disabled>Scegli la nuova data…</option><option v-for="t in e.moves" :key="t.id" :value="t.id">{{ t.label }}</option></select></label>
                                    <span class="flex gap-3"><button type="submit" class="font-semibold text-accent hover:underline" :disabled="!moveTo">Sposta</button>
                                        <button type="button" class="hover:underline" @click="moving = null">Chiudi</button></span>
                                </form>
                                <button v-if="e.transferable" type="button" class="text-accent hover:underline" :aria-expanded="giving === e.booking_id" @click="openGive(e)">Cedi il posto a un'altra persona</button>
                            </template>
                        </template>
                        <span v-else-if="e.closed_label" class="max-w-56 text-right text-xs text-muted">{{ e.closed_label }}</span>
                        <span v-else-if="e.waiting" class="rounded-full bg-surface px-3 py-1">In lista d'attesa</span>
                        <button v-else-if="e.free === 0" type="button" class="btn btn-secondary" @click="post(`/area/eventi/${e.session_id}/attesa`)">Mettiti in lista d'attesa</button>
                        <button v-else type="button" class="btn btn-primary" @click="post(`/area/eventi/${e.session_id}/prenota`)">Prenota</button>
                        <button v-if="!e.closed_label && (e.free === null || e.free >= 2) && openFor !== e.session_id" type="button" class="text-accent hover:underline" @click="openGroup(e)">Prenota per più persone</button>
                    </div>
                </div>

                <form v-if="e.transferable && giving === e.booking_id" class="mt-4 space-y-3 border-t border-line pt-4 text-sm" @submit.prevent="submitGive(e)">
                    <h3 class="font-bold">Cedi il posto</h3>
                    <p class="text-muted">Quanto hai già pagato resta valido. Se chi prende il posto ha un contributo più alto (per esempio un ospite) resta da pagare la differenza, a carico tuo se lo cedi a un'altra persona.</p>
                    <label class="block space-y-1"><span class="font-semibold">A chi</span>
                        <select v-model="giveForm.who" class="field" required><option value="" disabled>Scegli…</option>
                            <option v-for="p in givePeople" :key="p.id" :value="p.id">{{ p.name }}</option>
                            <option value="_guest">Un ospite nuovo</option><option value="_member">Un altro socio</option></select></label>
                    <div v-if="giveForm.who === '_guest'" class="grid gap-2 sm:grid-cols-4">
                        <input v-model="giveForm.first" aria-label="Nome" placeholder="Nome" class="field" maxlength="80" required />
                        <input v-model="giveForm.last" aria-label="Cognome" placeholder="Cognome" class="field" maxlength="80" required />
                        <input v-model="giveForm.phone" aria-label="Cellulare" placeholder="Cellulare" type="tel" class="field" maxlength="40" required />
                        <input v-model="giveForm.email" aria-label="Email (facoltativa)" placeholder="Email (facoltativa)" type="email" class="field" maxlength="190" />
                    </div>
                    <template v-if="giveForm.who === '_member'">
                        <div class="grid gap-2 sm:grid-cols-2">
                            <input v-model="giveForm.surname" aria-label="Cognome" placeholder="Cognome" class="field" maxlength="80" autocomplete="off" required />
                            <input v-model="giveForm.card" aria-label="Numero di tessera" placeholder="Numero di tessera" class="field" maxlength="40" autocomplete="off" required />
                        </div>
                        <p class="text-muted">La persona riceve un'email e può togliersi. Il contributo resta a carico tuo, come quando prenoti per altri.</p>
                    </template>
                    <div class="flex gap-3"><button type="submit" class="btn btn-primary" :disabled="giveForm.processing || !giveForm.who">Cedi il posto</button>
                        <button type="button" class="btn btn-secondary" @click="giving = null">Chiudi</button></div>
                </form>

                <div v-if="openFor === e.session_id" class="mt-4 border-t border-line pt-4 text-sm">
                    <template v-if="group.draft && group.draft.session === e.session_id">
                        <h3 class="mb-2 font-bold">Riepilogo della prenotazione</h3>
                        <ul class="mb-2 divide-y divide-line">
                            <li v-for="(l, i) in group.draft.lines" :key="i" class="flex justify-between py-1"><span>{{ l.label }}</span><span>{{ l.amount }}</span></li>
                        </ul>
                        <p class="mb-1 font-semibold">Totale a tuo carico: {{ group.draft.total }}</p>
                        <p class="mb-3 text-muted">Si prenotano tutti o nessuno. Il riepilogo vale 10 minuti.</p>
                        <div class="flex gap-3"><button type="button" class="btn btn-primary" @click="confirmGroup">Conferma e prenota</button>
                            <button type="button" class="btn btn-secondary" @click="changeGroup">Cambia le persone</button></div>
                    </template>
                    <form v-else class="space-y-3" @submit.prevent="preview(e)">
                        <p class="text-muted">Al massimo {{ e.free === null ? 10 : Math.min(10, e.free) }} persone. Il contributo di tutte è a tuo carico: prima di confermare vedi il totale.</p>
                        <fieldset><legend class="mb-1 font-semibold">Chi prenoti</legend>
                            <label v-for="p in group.people" :key="p.id" class="mr-4 inline-flex items-center gap-2"><input type="checkbox" @change="togglePerson(p, $event.target.checked)" /> {{ p.name }}</label>
                        </fieldset>
                        <fieldset><legend class="mb-1 font-semibold">Ospiti nuovi</legend>
                            <div v-for="(g, i) in form.new_guests" :key="'g' + i" class="mb-2 grid gap-2 sm:grid-cols-4">
                                <input v-model="g.first" :aria-label="`Nome (ospite ${i + 1})`" placeholder="Nome" class="field" maxlength="80" />
                                <input v-model="g.last" aria-label="Cognome" placeholder="Cognome" class="field" maxlength="80" />
                                <input v-model="g.phone" aria-label="Cellulare" placeholder="Cellulare" type="tel" class="field" maxlength="40" />
                                <input v-model="g.email" aria-label="Email (facoltativa)" placeholder="Email (facoltativa)" type="email" class="field" maxlength="190" />
                            </div>
                        </fieldset>
                        <fieldset><legend class="mb-1 font-semibold">Altri soci</legend>
                            <p class="mb-1 text-muted">Servono cognome e numero di tessera. La persona riceve un'email e può togliersi.</p>
                            <div v-for="(o, i) in form.others" :key="'o' + i" class="mb-2 grid gap-2 sm:grid-cols-2">
                                <input v-model="o.last" :aria-label="`Cognome (socio ${i + 1})`" placeholder="Cognome" class="field" maxlength="80" autocomplete="off" />
                                <input v-model="o.card" aria-label="Numero di tessera" placeholder="Numero di tessera" class="field" maxlength="40" autocomplete="off" />
                            </div>
                        </fieldset>
                        <div class="flex gap-3"><button type="submit" class="btn btn-primary" :disabled="form.processing">Vedi il totale</button>
                            <button type="button" class="btn btn-secondary" @click="openFor = null">Chiudi</button></div>
                    </form>
                </div>
                </div>
            </li>
        </ul>

        <section v-if="group.forOthers.length" class="mt-6 card p-4 sm:p-5 text-sm" aria-labelledby="for-others">
            <h2 id="for-others" class="mb-2 text-lg font-bold">Prenotazioni fatte per altri soci</h2>
            <ul class="divide-y divide-line">
                <li v-for="b in group.forOthers" :key="b.booking_id" class="flex flex-wrap items-center gap-3 py-2">
                    <div class="min-w-0 flex-1"><p class="font-semibold">{{ b.activity }}</p>
                        <p class="text-muted first-letter:uppercase">{{ b.label }}<template v-if="b.start"> · ore {{ b.start }}</template> · {{ b.who }}</p>
                        <p class="text-muted">Contributo a tuo carico: {{ b.fee_label }}</p></div>
                    <button type="button" class="text-danger hover:underline" @click="cancelOther(b)">Annulla prenotazione</button>
                </li>
            </ul>
        </section>

        <p v-if="justBooked" class="mt-4 text-sm">Vuoi sostenere {{ member.org }}? <Link href="/area/paga" class="font-semibold text-accent hover:underline">Fai una donazione</Link>.</p>
        <p v-else-if="member.invite.event" class="mt-4 text-sm">Non puoi partecipare? <Link href="/area/paga" class="font-semibold text-accent hover:underline">Sostienici con una donazione</Link>.</p>
    </MemberLayout>
</template>
