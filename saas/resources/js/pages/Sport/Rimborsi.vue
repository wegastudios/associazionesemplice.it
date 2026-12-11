<script setup>
import { Head, router, useForm } from '@inertiajs/vue3';
import AppLayout from '../../layouts/AppLayout.vue';
import PersonPicker from '../../components/PersonPicker.vue';

const props = defineProps({ year: Number, rows: Array, today: String, canEdit: Boolean });

const form = useForm({ person_id: '', paid_on: '', event_name: '', resolution: '', amount: '', notes: '' });
const add = () => form.post('/gestionale/sport/rimborsi', { preserveScroll: true, onSuccess: () => form.reset('event_name', 'resolution', 'amount', 'notes') });
const remove = (r) => window.confirm(`Togliere il rimborso di ${r.person}?`) && router.post(`/gestionale/sport/rimborsi/${r.id}/togli`, {}, { preserveScroll: true });
const goYear = (delta) => router.get('/gestionale/sport/rimborsi', { anno: props.year + delta }, { preserveScroll: true });

const date = (d) => (d ? d.split('-').reverse().join('/') : '');
const money = (cents) => `${new Intl.NumberFormat('it-IT', { minimumFractionDigits: 2, maximumFractionDigits: 2 }).format(cents / 100)} €`;
</script>

<template>
    <Head title="Rimborsi ai volontari" />
    <AppLayout>
        <div class="mb-6">
            <h1 class="text-2xl font-bold">Rimborsi forfettari ai volontari</h1>
            <p class="text-sm text-muted">Registro dei rimborsi forfettari ai volontari sportivi: data, evento, delibera e importo. Il tetto mensile è una regola dell'associazione («Regole fiscali»); se il mese lo supera ti avvisiamo, senza bloccare niente.</p>
            <p class="mt-2 rounded border border-line p-3 text-sm" role="note">Questi rimborsi non entrano nei calcoli del lavoro sportivo (soglie e ritenuta): resta da verificare con i consulenti se concorrono ai 15.000 €. Il registro serve a tenere traccia, non a certificare.</p>
        </div>

        <div class="mb-4 flex items-center gap-3">
            <button type="button" class="btn" @click="goYear(-1)">← {{ year - 1 }}</button>
            <span class="font-semibold">{{ year }}</span>
            <button type="button" class="btn" @click="goYear(1)">{{ year + 1 }} →</button>
        </div>

        <form v-if="canEdit" class="card mb-8 grid gap-3 p-4 sm:grid-cols-3" @submit.prevent="add">
            <h2 class="text-base font-bold sm:col-span-3">Registra un rimborso</h2>
            <div class="sm:col-span-3">
                <label for="rb-person" class="mb-1 block text-sm font-semibold">Volontario</label>
                <PersonPicker id="rb-person" v-model="form.person_id" />
            </div>
            <div>
                <label for="rb-date" class="mb-1 block text-sm font-semibold">Data</label>
                <input id="rb-date" v-model="form.paid_on" type="date" class="field w-full" required />
            </div>
            <div>
                <label for="rb-event" class="mb-1 block text-sm font-semibold">Evento</label>
                <input id="rb-event" v-model="form.event_name" maxlength="120" class="field w-full" required />
            </div>
            <div>
                <label for="rb-res" class="mb-1 block text-sm font-semibold">Delibera</label>
                <input id="rb-res" v-model="form.resolution" maxlength="120" class="field w-full" placeholder="es. Delibera del consiglio del 12/05" />
            </div>
            <div>
                <label for="rb-amount" class="mb-1 block text-sm font-semibold">Importo in euro</label>
                <input id="rb-amount" v-model="form.amount" inputmode="decimal" class="field w-full" required />
            </div>
            <div class="sm:col-span-2">
                <label for="rb-notes" class="mb-1 block text-sm font-semibold">Note</label>
                <input id="rb-notes" v-model="form.notes" maxlength="255" class="field w-full" />
            </div>
            <p v-if="form.errors.form" class="text-sm text-danger sm:col-span-3" role="alert">{{ form.errors.form }}</p>
            <p v-if="form.errors.person_id" class="text-sm text-danger sm:col-span-3" role="alert">{{ form.errors.person_id }}</p>
            <div class="sm:col-span-3"><button type="submit" class="btn btn-primary" :disabled="form.processing || !form.person_id">Registra</button></div>
        </form>

        <div class="card overflow-x-auto">
            <table class="w-full text-sm">
                <thead class="text-left text-muted">
                    <tr><th class="px-4 py-3 font-semibold">Data</th><th class="px-4 py-3 font-semibold">Volontario</th><th class="px-4 py-3 font-semibold">Evento</th><th class="px-4 py-3 font-semibold">Delibera</th><th class="px-4 py-3 font-semibold">Importo</th><th class="px-4 py-3 font-semibold">Totale del mese</th><th v-if="canEdit" class="px-4 py-3"><span class="sr-only">Azioni</span></th></tr>
                </thead>
                <tbody>
                    <tr v-if="!rows.length"><td colspan="7" class="px-4 py-6 text-center text-muted">Nessun rimborso in questo anno.</td></tr>
                    <tr v-for="r in rows" :key="r.id" class="border-t border-line">
                        <td class="px-4 py-3">{{ date(r.paid_on) }}</td>
                        <td class="px-4 py-3 font-semibold">{{ r.person }}</td>
                        <td class="px-4 py-3">{{ r.event_name }}</td>
                        <td class="px-4 py-3">{{ r.resolution }}</td>
                        <td class="px-4 py-3 tabular-nums">{{ money(r.amount_cents) }}</td>
                        <td class="px-4 py-3 tabular-nums" :class="r.over_cap ? 'text-warn-ink' : ''">{{ money(r.month_cents) }}<span v-if="r.over_cap" class="block text-xs">Oltre il tetto mensile di {{ money(r.cap_cents) }}</span></td>
                        <td v-if="canEdit" class="px-4 py-3 text-right"><button type="button" class="btn" @click="remove(r)">Togli</button></td>
                    </tr>
                </tbody>
            </table>
        </div>
    </AppLayout>
</template>
