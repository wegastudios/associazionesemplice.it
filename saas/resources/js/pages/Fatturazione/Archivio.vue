<script setup>
import { Head, Link } from '@inertiajs/vue3';
import AppLayout from '../../layouts/AppLayout.vue';

defineProps({ issued: Array, received: Array });

const euro = (v) => (v === null || v === undefined ? '—' : `${String(v).replace('.', ',')} €`);
</script>

<template>
    <Head title="Archivio documenti" />
    <AppLayout>
        <div class="mb-6">
            <h1 class="text-2xl font-bold">Archivio documenti</h1>
            <p class="text-sm text-muted">Le fatture emesse e ricevute, in sola lettura, con il file XML di ciascuna. Restano qui finché l’add-on «Archivio documenti» è attivo e pagato, anche se non usi più la fattura elettronica. Se lo disdici, le fatture già più vecchie di 12 mesi si cancellano al primo controllo programmato; le altre 12 mesi dopo la chiusura dell’anno fiscale. La conservazione è a carico dell’associazione: scarica prima la copia da «Copie di sicurezza».</p>
        </div>

        <div class="card mb-6 p-4 text-sm">
            <p>
                Per avere tutto in una volta (file XML, elenchi, ricevute dello SDI e indice con le impronte) usa
                <Link href="/gestionale/esportazione" class="font-semibold text-accent hover:underline">Copie di sicurezza</Link>.
                La conservazione di legge delle fatture resta a carico dell’associazione (per esempio con il servizio gratuito dell’Agenzia delle Entrate):
                l’indice con le impronte serve a provare che i file non sono cambiati. Qui hai lo spazio per tenere i documenti, non una conservazione a norma.
            </p>
        </div>

        <h2 class="mb-2 text-lg font-semibold">Fatture emesse</h2>
        <div class="card mb-8 overflow-x-auto">
            <table class="w-full text-sm">
                <thead>
                    <tr class="border-b border-line text-left">
                        <th class="p-2">Data</th>
                        <th class="p-2">Numero</th>
                        <th class="p-2">Tipo</th>
                        <th class="p-2 text-right">Totale</th>
                        <th class="p-2">Stato</th>
                        <th class="p-2"></th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-if="!issued.length"><td colspan="6" class="p-3 text-muted">Nessuna fattura emessa.</td></tr>
                    <tr v-for="i in issued" :key="i.id" class="border-b border-line">
                        <td class="p-2">{{ i.issue_date }}</td>
                        <td class="p-2">{{ i.number }}</td>
                        <td class="p-2">{{ i.type }}</td>
                        <td class="p-2 text-right">{{ euro(i.total) }}</td>
                        <td class="p-2">{{ i.status }}</td>
                        <td class="p-2"><a v-if="i.has_xml" :href="`/gestionale/fatture-archivio/emesse/${i.id}/xml`" class="text-accent hover:underline">Scarica XML</a></td>
                    </tr>
                </tbody>
            </table>
        </div>

        <h2 class="mb-2 text-lg font-semibold">Fatture ricevute</h2>
        <div class="card overflow-x-auto">
            <table class="w-full text-sm">
                <thead>
                    <tr class="border-b border-line text-left">
                        <th class="p-2">Data</th>
                        <th class="p-2">Fornitore</th>
                        <th class="p-2">Numero</th>
                        <th class="p-2 text-right">Totale</th>
                        <th class="p-2"></th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-if="!received.length"><td colspan="5" class="p-3 text-muted">Nessuna fattura ricevuta.</td></tr>
                    <tr v-for="i in received" :key="i.id" class="border-b border-line">
                        <td class="p-2">{{ i.issue_date ?? '—' }}</td>
                        <td class="p-2">{{ i.supplier ?? '—' }}</td>
                        <td class="p-2">{{ i.number ?? '—' }}</td>
                        <td class="p-2 text-right">{{ euro(i.total) }}</td>
                        <td class="p-2"><a v-if="i.has_xml" :href="`/gestionale/fatture-archivio/ricevute/${i.id}/xml`" class="text-accent hover:underline">Scarica XML</a></td>
                    </tr>
                </tbody>
            </table>
        </div>
    </AppLayout>
</template>
