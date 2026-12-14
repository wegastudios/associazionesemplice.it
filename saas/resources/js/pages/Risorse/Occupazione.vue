<script setup>
import { Head, Link, router } from '@inertiajs/vue3';
import { reactive } from 'vue';
import AppLayout from '../../layouts/AppLayout.vue';

const props = defineProps({ from: String, to: String, rows: Array, money: Boolean });
const period = reactive({ dal: props.from, al: props.to });
const apply = () => router.get('/gestionale/risorse/occupazione', { ...period }, { preserveScroll: true });
const field = 'field w-auto';
</script>

<template>
    <Head title="Occupazione delle risorse" />
    <AppLayout>
        <div class="mb-4 flex flex-wrap items-end justify-between gap-3">
            <div>
                <Link href="/gestionale/risorse" class="text-sm text-muted hover:underline">← Risorse</Link>
                <h1 class="text-2xl font-bold">Occupazione delle risorse</h1>
                <p class="text-sm text-muted">Per le risorse a ore: ore di apertura nel periodo, ore prenotate dai soci, occupate dalle attività e bloccate. La percentuale conta prenotazioni e attività.</p>
            </div>
            <form class="flex flex-wrap items-end gap-2 text-sm" @submit.prevent="apply">
                <label class="space-y-1"><span class="block font-semibold">Dal</span><input v-model="period.dal" type="date" :class="field" required /></label>
                <label class="space-y-1"><span class="block font-semibold">Al</span><input v-model="period.al" type="date" :class="field" required /></label>
                <button class="btn btn-secondary">Mostra</button>
            </form>
        </div>
        <p v-if="!rows.length" class="card p-4 text-sm text-muted">Nessuna risorsa.</p>
        <div v-else class="card overflow-x-auto">
            <table class="w-full text-sm">
                <thead class="text-left text-muted">
                    <tr><th class="p-2">Risorsa</th><th class="p-2">Aperta</th><th class="p-2">Prenotata</th><th class="p-2">Attività</th><th class="p-2">Bloccata</th><th class="p-2">Occupazione</th><th class="p-2">Prenotazioni</th><th v-if="money" class="p-2">Incassato</th></tr>
                </thead>
                <tbody class="divide-y divide-line">
                    <tr v-for="r in rows" :key="r.id">
                        <td class="p-2"><Link :href="`/gestionale/risorse/${r.id}`" class="font-semibold hover:underline">{{ r.name }}</Link>
                            <span class="block text-xs text-muted">{{ r.typology_label }}<template v-if="r.archived"> · archiviata</template></span></td>
                        <template v-if="r.typology === 'hourly'">
                            <td class="p-2">{{ r.hours_label }}</td><td class="p-2">{{ r.booked_label }}</td><td class="p-2">{{ r.activities_label }}</td><td class="p-2">{{ r.blocked_label }}</td>
                            <td class="p-2"><span class="font-semibold">{{ r.occupancy }}%</span>
                                <span class="mt-1 block h-1.5 w-24 rounded bg-line" aria-hidden="true"><span class="block h-1.5 rounded bg-accent" :style="{ width: `${r.occupancy}%` }"></span></span></td>
                        </template>
                        <td v-else colspan="5" class="p-2 text-muted"><template v-if="r.typology === 'seasonal'">Assegnata oggi a {{ r.holders }} {{ r.holders === 1 ? 'persona' : 'persone' }}</template><template v-else>A giornata</template></td>
                        <td class="p-2">{{ r.bookings }}</td>
                        <td v-if="money" class="p-2">{{ r.cents_label }}<span v-if="r.credits" class="block text-xs text-muted">+ {{ r.credits }} in moneta interna</span></td>
                    </tr>
                </tbody>
            </table>
        </div>
        <p class="mt-3 text-xs text-muted">L'incassato è quello delle prenotazioni che iniziano nel periodo (movimenti non stornati). Periodo massimo un anno.</p>
    </AppLayout>
</template>
