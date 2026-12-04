<script setup>
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import MemberLayout from '../../layouts/MemberLayout.vue';

const props = defineProps({ courses: Array, calendar: Boolean, byOthers: Array, forOthers: Array, member: Object });
const page = usePage();
const courseError = computed(() => page.props.errors?.course ?? null);

// Un solo modulo aperto alla volta. Non c'è riepilogo: le richieste le esamina la segreteria.
const openFor = ref(null);
const blankGuest = () => ({ first: '', last: '', phone: '', email: '' });
const blankOther = () => ({ last: '', card: '' });
const form = useForm({ me: false, people: [], new_guests: [blankGuest(), blankGuest()], others: [blankOther(), blankOther()], slot: '' });
const open = (c) => {
    openFor.value = c.id;
    form.reset();
    form.me = c.people.some((p) => p.me && !p.state);
};
const toggle = (p, on) => {
    if (p.me) { form.me = on; return; }
    form.people = on ? [...form.people, p.id] : form.people.filter((x) => x !== p.id);
};
const send = (c) => form.post(`/area/corsi/${c.id}/richiesta`, { preserveScroll: true, onSuccess: () => { openFor.value = null; } });
// Corsi con il turno da prenotare: il turno di ogni lezione si sceglie, si cambia o si toglie da qui.
const slotBusy = ref(false);
const bookSlot = (c, p, l, el) => {
    const start = el.value;
    if (start === "" && !confirm(`Togliere il turno di ${l.label}?`)) { el.value = l.mine ?? ""; return; }
    slotBusy.value = true;
    router.post(`/area/corsi/${c.id}/turno`, { person: p.id, date: l.date, start }, { preserveScroll: true, onError: () => { el.value = l.mine ?? ""; }, onFinish: () => { slotBusy.value = false; } });
};
const slotText = (s) => `${s.start}–${s.end}`;
const withdraw = (b) => confirm('Ritirarti dal corso? Dal mese prossimo non sei più iscritto e non devi più nulla.') && router.post(`/area/corsi/${b.activity_id}/ritirati`, {}, { preserveScroll: true });
</script>

<template>
    <Head title="Corsi" />
    <MemberLayout>
        <h1 class="mb-1 text-2xl font-bold">Corsi</h1>
        <p class="mb-4 text-sm text-muted">Chiedi l'iscrizione per te e per altre persone: la segreteria esamina le richieste in ordine di arrivo e ti scrive. <Link href="/area/eventi" class="font-semibold text-accent hover:underline">Vai agli eventi</Link><template v-if="calendar"> · <a href="/area/calendario.ics" class="font-semibold text-accent hover:underline" download>Aggiungi al calendario</a> <span class="text-xs">(i tuoi turni e le date prenotate dei prossimi 60 giorni)</span></template></p>
        <p v-if="courseError" class="mb-4 rounded-lg border border-danger/40 bg-danger/10 px-3 py-2 text-sm font-semibold text-danger" role="alert">{{ courseError }}</p>

        <section v-if="byOthers.length" class="mb-4 card p-4 sm:p-5 text-sm" aria-labelledby="by-others">
            <h2 id="by-others" class="mb-2 text-lg font-bold">Corsi a cui ti ha iscritto un altro socio</h2>
            <ul class="divide-y divide-line">
                <li v-for="b in byOthers" :key="b.activity_id" class="flex flex-wrap items-center gap-3 py-2">
                    <div class="min-w-0 flex-1"><p class="font-semibold">{{ b.activity }}</p>
                        <p class="text-muted">Ti ha iscritto un altro socio: {{ b.month }} lo paga lui, dal mese dopo il contributo è a tuo carico.</p></div>
                    <button v-if="b.open" type="button" class="text-danger hover:underline" @click="withdraw(b)">Ritirati dal corso</button>
                </li>
            </ul>
        </section>

        <p v-if="!courses.length" class="card p-5 sm:p-6 text-center text-muted">Nessun corso aperto alle iscrizioni.</p>
        <ul class="space-y-3">
            <li v-for="c in courses" :key="c.id" class="card p-4">
                <div class="flex flex-wrap items-start gap-3">
                    <div class="min-w-0 flex-1">
                        <p class="font-bold">{{ c.name }}</p>
                        <p class="text-sm text-muted">Soci {{ c.fee }}<template v-if="c.guest_fee !== c.fee"> · ospiti {{ c.guest_fee }}</template></p>
                        <p v-if="c.schedule" class="text-sm text-muted">Orario: {{ c.schedule }}</p>
                        <p v-if="c.lessons_text" class="text-sm text-muted">{{ c.lessons_text }}</p>
                        <ul class="mt-1 text-sm">
                            <li v-for="p in c.people.filter((x) => x.state)" :key="p.id">
                                <template v-if="p.state === 'enrolled'">✓ {{ p.name }}: iscritto<template v-if="p.slot">, turno {{ p.slot }}</template></template>
                                <template v-else>{{ p.name }}: richiesta inviata, in attesa della segreteria</template>
                            </li>
                        </ul>
                        <template v-for="p in c.people.filter((x) => x.lessons)" :key="'l' + p.id">
                            <div class="mt-3 text-sm">
                                <p class="font-semibold">{{ p.me ? 'I tuoi turni' : `Turni di ${p.name}` }} nelle prossime lezioni</p>
                                <p v-if="!p.lessons.length" class="text-muted">Nessuna lezione in programma.</p>
                                <ul v-else class="mt-1 divide-y divide-line">
                                    <li v-for="l in p.lessons" :key="l.date" class="flex flex-wrap items-center gap-2 py-1.5">
                                        <span class="w-32 font-medium">{{ l.label }}</span>
                                        <select class="field" :aria-label="`Turno di ${l.label}`" :value="l.mine ?? ''" :disabled="slotBusy" @change="bookSlot(c, p, l, $event.target)">
                                            <option value="">nessun turno</option>
                                            <option v-for="s in l.slots" :key="s.start" :value="s.start" :disabled="s.left < 1 && s.start !== l.mine">{{ slotText(s) }}{{ s.start === l.mine ? '' : (s.left < 1 ? ' (occupato)' : ` (${s.left} ${s.left === 1 ? 'posto' : 'posti'})`) }}</option>
                                        </select>
                                    </li>
                                </ul>
                            </div>
                        </template>
                    </div>
                    <button v-if="openFor !== c.id" type="button" class="btn btn-secondary" @click="open(c)">Chiedi l'iscrizione</button>
                </div>

                <form v-if="openFor === c.id" class="mt-4 space-y-3 border-t border-line pt-4 text-sm" @submit.prevent="send(c)">
                    <p class="text-muted">Dopo la conferma della segreteria l'iscrizione parte da questo mese; il contributo è quello indicato per il corso.<template v-if="c.share"> Il primo mese si paga in proporzione alle lezioni che restano dal giorno della conferma.</template> Il contributo delle persone che iscrivi è a tuo carico (per un altro socio solo il primo mese). Al massimo 10 persone per volta.</p>
                    <fieldset><legend class="mb-1 font-semibold">Chi iscrivi</legend>
                        <label v-for="p in c.people.filter((x) => !x.state)" :key="p.id" class="mr-4 inline-flex items-center gap-2">
                            <input type="checkbox" :checked="p.me ? form.me : form.people.includes(p.id)" @change="toggle(p, $event.target.checked)" /> {{ p.name }}</label>
                    </fieldset>
                    <label v-if="c.slots" class="block"><span class="mb-1 block font-semibold">Il turno, ogni settimana</span>
                        <select v-model="form.slot" class="field">
                            <option value="">lo sceglie la segreteria</option>
                            <option v-for="s in c.slots" :key="s.key" :value="s.key" :disabled="s.left < 1">{{ s.label }}{{ s.left < 1 ? " (occupato)" : "" }}</option>
                        </select>
                        <span class="block text-muted">Vale per tutte le persone che iscrivi adesso. La segreteria lo assegna all'approvazione, se è ancora libero.</span></label>
                    <fieldset><legend class="mb-1 font-semibold">Iscrivi ospiti nuovi · {{ c.guest_fee }}</legend>
                        <p class="mb-1 text-muted">Gli ospiti nuovi restano tra i tuoi ospiti anche se la segreteria non accoglie la richiesta.</p>
                        <div v-for="(g, i) in form.new_guests" :key="'g' + i" class="mb-2 grid gap-2 sm:grid-cols-4">
                            <input v-model="g.first" :aria-label="`Nome (ospite ${i + 1})`" placeholder="Nome" class="field" maxlength="80" />
                            <input v-model="g.last" aria-label="Cognome" placeholder="Cognome" class="field" maxlength="80" />
                            <input v-model="g.phone" aria-label="Cellulare" placeholder="Cellulare" type="tel" class="field" maxlength="40" />
                            <input v-model="g.email" aria-label="Email (facoltativa)" placeholder="Email (facoltativa)" type="email" class="field" maxlength="190" />
                        </div>
                    </fieldset>
                    <fieldset><legend class="mb-1 font-semibold">Iscrivi altri soci · {{ c.fee }}</legend>
                        <p class="mb-1 text-muted">Servono cognome e numero di tessera. Paghi tu il primo mese, poi paga la persona iscritta: riceve un'email e può ritirarsi.</p>
                        <div v-for="(o, i) in form.others" :key="'o' + i" class="mb-2 grid gap-2 sm:grid-cols-2">
                            <input v-model="o.last" :aria-label="`Cognome (socio ${i + 1})`" placeholder="Cognome" class="field" maxlength="80" autocomplete="off" />
                            <input v-model="o.card" aria-label="Numero di tessera" placeholder="Numero di tessera" class="field" maxlength="40" autocomplete="off" />
                        </div>
                    </fieldset>
                    <div class="flex gap-3"><button type="submit" class="btn btn-primary" :disabled="form.processing">Chiedi l'iscrizione</button>
                        <button type="button" class="btn btn-secondary" @click="openFor = null">Chiudi</button></div>
                </form>
            </li>
        </ul>

        <section v-if="forOthers.length" class="mt-6 card p-4 sm:p-5 text-sm" aria-labelledby="for-others">
            <h2 id="for-others" class="mb-2 text-lg font-bold">Iscrizioni ai corsi fatte per altri soci</h2>
            <ul class="divide-y divide-line">
                <li v-for="(f, i) in forOthers" :key="i" class="py-2"><p class="font-semibold">{{ f.activity }}</p>
                    <p class="text-muted">{{ f.who }} · a tuo carico {{ f.month }}, poi paga la persona iscritta</p></li>
            </ul>
        </section>
    </MemberLayout>
</template>
