<script setup>
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import { computed } from 'vue';
import AppLayout from '../../layouts/AppLayout.vue';

defineProps({ items: Array, active: Boolean, destinationCode: String, canEdit: Boolean, hasArchive: Boolean });

const errors = computed(() => usePage().props.errors ?? {});
const statusLabel = { new: 'Da guardare', registered: 'In prima nota', ignored: 'Messa da parte' };
const euro = (v) => (v === null || v === undefined ? '—' : `${String(v).replace('.', ',')} €`);
const fetchNow = () => router.post('/gestionale/fatture-ricevute/scarica', {}, { preserveScroll: true });
</script>

<template>
    <Head title="Fatture ricevute" />
    <AppLayout>
        <div class="mb-6 flex flex-wrap items-start justify-between gap-3">
            <div>
                <h1 class="text-2xl font-bold">Fatture ricevute</h1>
                <p class="text-sm text-muted">Le fatture elettroniche che i fornitori ti mandano. Le guardi e, quando vuoi, le registri come spesa in prima nota.</p>
            </div>
            <button v-if="canEdit && active" type="button" class="btn btn-secondary" @click="fetchNow">Controlla ora</button>
        </div>

        <p v-if="!hasArchive" class="card mb-4 p-3 text-sm">
            <strong>Conservazione delle fatture:</strong> la legge chiede di conservarle per anni ed è a carico dell’associazione. Senza l’add-on «Archivio documenti» attivo e pagato
            le fatture si possono scaricare per 12 mesi dalla chiusura dell’anno fiscale a cui appartengono, poi si cancellano. Scarica per tempo la copia da <Link href="/gestionale/esportazione" class="font-semibold text-accent hover:underline">Copie di sicurezza</Link>
            (file XML, elenchi, ricevute dello SDI). Se disdici l’Archivio, quelle già più vecchie di 12 mesi si cancellano al primo controllo programmato, non dopo un anno dalla disdetta.
        </p>

        <p v-if="errors.inbox" role="alert" class="mb-4 rounded-lg bg-warn-soft px-4 py-3 text-sm font-semibold text-warn-ink">{{ errors.inbox }}</p>

        <div v-if="!active" class="card mb-6 p-4 text-sm">
            <h2 class="mb-1 text-lg font-semibold">La ricezione non è ancora attiva</h2>
            <p>
                Le fatture ricevute arriveranno qui appena la piattaforma avrà il suo codice destinatario. Non devi fare nulla adesso: quando sarà pronto
                ti diremo il codice da registrare nel Cassetto fiscale dell’Agenzia delle Entrate (sezione «Fatture e corrispettivi», registrazione
                dell’indirizzo telematico) e da comunicare ai fornitori.
            </p>
        </div>
        <div v-else class="card mb-6 p-4 text-sm">
            <p>
                Per ricevere le fatture qui, registra il codice destinatario <strong>{{ destinationCode }}</strong> nel Cassetto fiscale dell’Agenzia delle Entrate
                (sezione «Fatture e corrispettivi», registrazione dell’indirizzo telematico) e comunicalo ai fornitori. Le nuove arrivano da sole ogni mezz’ora.
            </p>
        </div>

        <div class="card overflow-x-auto">
            <table class="w-full text-sm">
                <thead>
                    <tr class="border-b border-line text-left">
                        <th class="p-2">Data</th>
                        <th class="p-2">Fornitore</th>
                        <th class="p-2">Numero</th>
                        <th class="p-2 text-right">Totale</th>
                        <th class="p-2">Stato</th>
                        <th class="p-2"></th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-if="!items.length"><td colspan="6" class="p-3 text-muted">Nessuna fattura ricevuta ancora.</td></tr>
                    <tr v-for="i in items" :key="i.id" class="border-b border-line">
                        <td class="p-2">{{ i.issue_date ?? '—' }}</td>
                        <td class="p-2">{{ i.supplier ?? 'Da aprire dal file' }}</td>
                        <td class="p-2">{{ i.number ?? '—' }}</td>
                        <td class="p-2 text-right">{{ euro(i.total) }}</td>
                        <td class="p-2">{{ statusLabel[i.status] ?? i.status }}</td>
                        <td class="p-2"><Link :href="`/gestionale/fatture-ricevute/${i.id}`" class="text-accent hover:underline">Apri</Link></td>
                    </tr>
                </tbody>
            </table>
        </div>
    </AppLayout>
</template>
