<script setup>
import { ref } from 'vue';
import { Head, router, useForm } from '@inertiajs/vue3';
import AppLayout from '../../layouts/AppLayout.vue';
import PageHeader from '../../components/ui/PageHeader.vue';

const props = defineProps({
    year: Number, years: Array, categories: Array, rows: Array, total: String, threshold: String, mustPublish: Boolean, due: String,
    publishedOn: { type: String, default: null }, warnDays: Number, canEdit: Boolean,
});

const field = 'field';
const idsForm = useForm({ ids: props.categories.filter((c) => c.public).map((c) => c.id) });
const saveIds = () => idsForm.put('/gestionale/trasparenza/voci', { preserveScroll: true });
const publishedDate = ref('');
const publish = () => router.put(`/gestionale/trasparenza/${props.year}/pubblicazione`, { published_on: publishedDate.value }, { preserveScroll: true });
const unpublish = () => router.put(`/gestionale/trasparenza/${props.year}/pubblicazione`, { published_on: '' }, { preserveScroll: true });
const goYear = (y) => router.get('/gestionale/trasparenza', { anno: y });
</script>

<template>
    <Head title="Trasparenza contributi" />
    <AppLayout>
        <PageHeader title="Trasparenza dei contributi pubblici" subtitle="L. 124/2017: i contributi ricevuti nell’anno dalle pubbliche amministrazioni, se superano la soglia, si pubblicano sul sito entro la scadenza dell’anno dopo. Qui li trovi dalla prima nota e il gestionale ti ricorda la scadenza. Cosa pubblicare lo decidi con il commercialista." />

        <section class="card p-4 sm:p-5">
            <div class="mb-3 flex flex-wrap items-end justify-between gap-3">
                <h2 class="text-lg font-bold">Contributi pubblici del {{ year }}</h2>
                <div class="flex flex-wrap items-end gap-3">
                    <label class="space-y-1 text-sm"><span class="block font-semibold">Anno</span>
                        <select :class="field" :value="year" @change="goYear($event.target.value)"><option v-for="y in years" :key="y" :value="y">{{ y }}</option></select></label>
                    <a v-if="rows.length" :href="`/gestionale/trasparenza/${year}/esporta`" class="btn btn-secondary btn-sm">Scarica CSV</a>
                </div>
            </div>
            <div class="grid gap-4 sm:grid-cols-2">
                <div class="rounded border border-line p-3"><p class="text-sm text-muted">Totale incassato</p><p class="text-xl font-bold tabular-nums">{{ total }}</p><p class="text-xs text-muted">soglia {{ threshold }}</p></div>
                <div class="rounded border border-line p-3"><p class="text-sm text-muted">Pubblicazione</p>
                    <p v-if="!mustPublish" class="text-sm">Sotto la soglia: non c’è da pubblicare.</p>
                    <p v-else-if="publishedOn" class="text-sm">Pubblicati il <strong>{{ publishedOn }}</strong>.
                        <button v-if="canEdit" type="button" class="ml-2 text-xs underline" @click="unpublish">togli</button></p>
                    <template v-else>
                        <p class="text-sm">Da pubblicare entro il <strong>{{ due }}</strong>. Il promemoria compare in Bacheca {{ warnDays }} giorni prima.</p>
                        <form v-if="canEdit" class="mt-2 flex flex-wrap items-end gap-2" @submit.prevent="publish">
                            <label class="space-y-1 text-sm"><span class="block font-semibold">Pubblicati il</span><input v-model="publishedDate" type="date" required :class="field" /></label>
                            <button type="submit" class="btn btn-secondary btn-sm">Segna come pubblicati</button>
                        </form>
                    </template>
                </div>
            </div>

            <div class="mt-4 overflow-x-auto">
                <table class="w-full text-sm">
                    <thead class="text-left text-muted"><tr><th class="px-3 py-3">Data</th><th class="px-3 py-3">Descrizione</th><th class="px-3 py-3 text-right">Importo</th></tr></thead>
                    <tbody>
                        <tr v-for="(r, i) in rows" :key="i" class="border-t border-line">
                            <td class="px-3 py-2">{{ r.date }}</td><td class="px-3 py-2">{{ r.description }}</td><td class="px-3 py-2 text-right tabular-nums">{{ r.amount }}</td>
                        </tr>
                        <tr v-if="!rows.length" class="border-t border-line"><td colspan="3" class="px-3 py-3 text-muted">Nessun incasso nelle voci dei contributi pubblici.</td></tr>
                    </tbody>
                </table>
            </div>
            <p class="mt-2 text-xs text-muted">Si contano gli incassi dell’anno (meno le restituzioni). Soglia e scadenza sono nelle Regole fiscali, sezione Trasparenza. Per la pagina del sito servono anche l’ente che ha dato il contributo e la causale: scrivili nella descrizione dell’incasso.</p>
        </section>

        <form v-if="canEdit" class="mt-8 card space-y-3 p-4 sm:p-5" @submit.prevent="saveIds">
            <h2 class="text-lg font-bold">Voci d’entrata dei contributi pubblici</h2>
            <p class="text-sm text-muted">Spunta le voci in cui registri i contributi di Comune, Regione, Stato e altri enti pubblici. Il 5 per mille ha già la sua pagina: lascialo fuori, salvo diversa indicazione del commercialista.</p>
            <label v-for="c in categories" :key="c.id" class="flex items-center gap-2 border-t border-line pt-2 text-sm">
                <input v-model="idsForm.ids" type="checkbox" :value="c.id" /><span>{{ c.name }}</span>
            </label>
            <button type="submit" class="btn btn-primary" :disabled="idsForm.processing">Salva le voci</button>
        </form>
    </AppLayout>
</template>
