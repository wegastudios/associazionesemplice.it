<script setup>
import { computed } from 'vue';
import { Head, Link, router } from '@inertiajs/vue3';
import AppLayout from '../../layouts/AppLayout.vue';

const props = defineProps({ view: String, from: String, previous: String, next: String, days: Array, feed: { type: Object, default: null } });
const setFeed = (enabled) => router.post('/gestionale/calendario/collegamento', { enabled }, { preserveScroll: true });
const regenerateFeed = () => { if (confirm('Rigenerare l\'indirizzo? Chi ha già collegato il calendario dovrà collegarlo di nuovo.')) router.post('/gestionale/calendario/collegamento/rigenera', {}, { preserveScroll: true }); };
const views = [['giorno', 'Giorno'], ['settimana', 'Settimana'], ['mese', 'Mese']];
const go = (d, view = props.view) => router.get('/gestionale/calendario', { dal: d, vista: view }, { preserveScroll: true });
const period = computed(() => ({ giorno: 'del giorno', settimana: 'della settimana', mese: 'del mese' })[props.view]);
const prev = computed(() => ({ giorno: 'Giorno prima', settimana: 'Settimana prima', mese: 'Mese prima' })[props.view]);
const nextLabel = computed(() => ({ giorno: 'Giorno dopo', settimana: 'Settimana dopo', mese: 'Mese dopo' })[props.view]);
</script>

<template>
    <Head title="Calendario di corsi ed eventi" />
    <AppLayout>
        <p class="mb-2 text-sm"><Link href="/gestionale/attivita" class="text-accent hover:underline">← Corsi ed eventi</Link></p>
        <div class="mb-6 flex flex-wrap items-end justify-between gap-4">
            <div>
                <h1 class="text-2xl font-bold">Calendario</h1>
                <p class="text-sm text-muted">Lezioni dei corsi, eventi e date con prenotazione {{ period }}.</p>
            </div>
            <div class="flex flex-wrap items-center gap-2 text-sm">
                <div class="flex overflow-hidden rounded-lg border border-line" role="group" aria-label="Vista">
                    <button v-for="v in views" :key="v[0]" type="button" class="px-3 py-2" :class="view === v[0] ? 'bg-accent font-semibold text-accent-ink' : 'bg-card'" :aria-pressed="view === v[0]" @click="go(from, v[0])">{{ v[1] }}</button>
                </div>
                <button type="button" class="field w-auto" :aria-label="prev" @click="go(previous)">←</button>
                <input type="date" :value="from" class="field w-auto" aria-label="Dal giorno" @change="go($event.target.value)" />
                <button type="button" class="field w-auto" :aria-label="nextLabel" @click="go(next)">→</button>
            </div>
        </div>
        <div class="space-y-3">
            <section v-for="d in days" :key="d.date" class="card p-4" :aria-label="d.label">
                <h2 class="mb-2 font-bold first-letter:uppercase">{{ d.label }}</h2>
                <p v-if="!d.items.length" class="text-sm text-muted">Niente in programma.</p>
                <ul class="space-y-1 text-sm">
                    <li v-for="(x, i) in d.items" :key="i" class="flex flex-wrap items-center gap-3">
                        <span class="w-24 font-semibold tabular-nums">{{ x.start ?? '' }}<template v-if="x.end">–{{ x.end }}</template></span>
                        <Link :href="x.session_id ? `/gestionale/attivita/date/${x.session_id}` : `/gestionale/attivita/${x.activity_id}`" class="font-semibold text-accent hover:underline">{{ x.title }}</Link>
                        <span v-if="x.span" class="text-xs text-muted">{{ x.span }}</span>
                        <span class="text-muted">{{ x.kind }}<template v-if="x.location"> · {{ x.location }}</template></span>
                        <span v-if="x.taken !== null" class="rounded bg-surface px-2 py-0.5 text-xs">{{ x.taken }} {{ x.taken === 1 ? 'prenotato' : 'prenotati' }}<template v-if="x.capacity"> su {{ x.capacity }}</template></span>
                        <Link :href="`/gestionale/attivita/${x.activity_id}/presenze?mese=${d.date.slice(0, 7)}&giorno=${d.date}`" class="text-xs text-accent hover:underline">presenze</Link>
                    </li>
                </ul>
            </section>
        </div>
        <section v-if="feed" class="card mt-6 p-4 text-sm sm:p-5" aria-labelledby="feed-title">
            <h2 id="feed-title" class="mb-2 text-lg font-bold">Collega a Google, Apple o Outlook</h2>
            <p class="mb-3 text-muted">Un indirizzo segreto con le lezioni dei corsi e le date degli eventi, da 30 giorni fa a 13 mesi avanti: si aggiunge al calendario del telefono o del computer e si aggiorna da solo. Chi ha l'indirizzo vede il calendario: condividilo solo con chi serve.</p>
            <template v-if="feed.enabled">
                <p v-if="feed.url" class="mb-3 break-all"><code>{{ feed.url }}</code></p>
                <p class="flex flex-wrap gap-3">
                    <a v-if="feed.google" :href="feed.google" target="_blank" rel="noopener noreferrer" class="btn btn-secondary">Aggiungi a Google Calendar</a>
                    <a v-if="feed.webcal" :href="feed.webcal" class="btn btn-secondary">Apri in Apple Calendar o Outlook</a>
                    <button type="button" class="btn btn-secondary" @click="regenerateFeed">Rigenera l'indirizzo</button>
                    <button type="button" class="btn btn-secondary" @click="setFeed(false)">Disattiva</button>
                </p>
            </template>
            <button v-else type="button" class="btn btn-primary" @click="setFeed(true)">Attiva il collegamento</button>
        </section>
    </AppLayout>
</template>
