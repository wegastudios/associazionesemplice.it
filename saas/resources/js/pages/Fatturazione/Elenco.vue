<script setup>
import { Head, Link } from '@inertiajs/vue3';
import AppLayout from '../../layouts/AppLayout.vue';

defineProps({ invoices: Array, quota: Object, canEdit: Boolean, hasArchive: Boolean, simulated: Boolean });

const statusLabel = {
    draft: 'Bozza',
    issued: 'Emessa, da inviare',
    queued: 'In coda',
    sent: 'Inviata allo SDI',
    delivered: 'Consegnata',
    undelivered: 'Mancata consegna (valida)',
    accepted: 'Accettata dal cliente',
    refused: 'Rifiutata dal cliente',
    rejected: 'Scartata dallo SDI',
    impossible: 'Recapito impossibile',
};
const typeLabel = { TD01: 'Fattura', TD04: 'Nota di credito' };
const euro = (v) => `${String(v).replace('.', ',')} €`;
</script>

<template>
    <Head title="Fatture elettroniche" />
    <AppLayout>
        <div class="mb-6 flex flex-wrap items-start justify-between gap-3">
            <div>
                <h1 class="text-2xl font-bold">Fatture elettroniche</h1>
                <p class="text-sm text-muted">
                    Prepari la fattura, la emetti (da quel momento non si modifica più) e la mandi allo SDI. Per correggerla si fa una nota di credito.
                </p>
            </div>
            <div v-if="canEdit" class="flex gap-2">
                <Link href="/gestionale/fatture/nuova" class="btn btn-primary">Nuova fattura</Link>
                <Link href="/gestionale/fatture/nuova?tipo=nota" class="btn btn-secondary">Nuova nota di credito</Link>
            </div>
        </div>

        <p v-if="!quota.active" role="alert" class="mb-4 rounded-lg bg-warn-soft px-4 py-3 text-sm font-semibold text-warn-ink">
            Il pacchetto Fattura elettronica non è attivo: puoi leggere le fatture, ma non inviarne.
        </p>
        <p v-else class="mb-4 text-sm">
            Fatture ancora inviabili: <strong>{{ quota.remaining }}</strong>
            <span class="text-muted">({{ quota.included_left }} comprese quest’anno, {{ quota.topup_left }} da ricariche valide 12 mesi)</span>.
            <span v-if="quota.remaining < 1" class="font-semibold text-danger"> Per inviarne altre acquista una ricarica.</span>
        </p>

        <p v-if="simulated" class="mb-4 rounded-lg bg-warn-soft px-4 py-3 text-sm font-semibold text-warn-ink">
            Simulazione: per ora le fatture non vengono inviate davvero allo SDI né all’Agenzia delle Entrate.
        </p>

        <p v-if="!hasArchive" class="card mb-4 p-3 text-sm">
            <strong>Conservazione delle fatture:</strong> la legge chiede di conservarle per anni ed è a carico dell’associazione. Senza l’add-on «Archivio documenti» attivo e pagato
            le fatture si possono scaricare per 12 mesi dalla chiusura dell’anno fiscale a cui appartengono, poi si cancellano. Scarica per tempo la copia da <Link href="/gestionale/esportazione" class="font-semibold text-accent hover:underline">Copie di sicurezza</Link>
            (file XML, elenchi, ricevute dello SDI). Se disdici l’Archivio, quelle già più vecchie di 12 mesi si cancellano al primo controllo programmato, non dopo un anno dalla disdetta.
        </p>

        <div class="card overflow-x-auto">
            <table class="w-full text-sm">
                <thead>
                    <tr class="border-b border-line text-left">
                        <th class="p-2">Numero</th>
                        <th class="p-2">Data</th>
                        <th class="p-2">Tipo</th>
                        <th class="p-2">Cliente</th>
                        <th class="p-2 text-right">Totale</th>
                        <th class="p-2">Stato</th>
                        <th class="p-2"></th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-if="!invoices.length"><td colspan="7" class="p-3 text-muted">Nessuna fattura ancora.</td></tr>
                    <tr v-for="i in invoices" :key="i.id" class="border-b border-line">
                        <td class="p-2">{{ i.number ?? '—' }}</td>
                        <td class="p-2">{{ i.issue_date }}</td>
                        <td class="p-2">{{ typeLabel[i.type] }}</td>
                        <td class="p-2">{{ i.buyer }}</td>
                        <td class="p-2 text-right">{{ euro(i.total) }}</td>
                        <td class="p-2">{{ statusLabel[i.status] ?? i.status }}</td>
                        <td class="p-2"><Link :href="`/gestionale/fatture/${i.id}`" class="text-accent hover:underline">Apri</Link></td>
                    </tr>
                </tbody>
            </table>
        </div>
    </AppLayout>
</template>
