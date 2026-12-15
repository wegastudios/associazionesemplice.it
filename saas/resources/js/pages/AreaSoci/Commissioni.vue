<script setup>
import { Head, useForm } from '@inertiajs/vue3';
import AppLayout from '../../layouts/AppLayout.vue';

const props = defineProps({ methods: Array });
const fields = {};
for (const m of props.methods) {
    fields[`${m.id}_fixed`] = m.fixed;
    fields[`${m.id}_pct`] = m.pct;
    fields[`${m.id}_pass`] = m.pass;
}
const form = useForm(fields);
const save = () => form.put('/gestionale/pagamenti-online/commissioni', { preserveScroll: true });
</script>

<template>
    <Head title="Commissioni di incasso" />
    <AppLayout>
        <h1 class="mb-1 text-2xl font-bold">Commissioni di incasso</h1>
        <p class="mb-4 text-sm text-muted">Quanto costa incassare con ogni metodo e, se vuoi, se farlo pagare a chi paga. La commissione non si aggiunge mai alle donazioni.</p>
        <div class="card mb-6 border-2 border-giallo p-4 text-sm" role="alert">
            <p class="font-semibold">Attenzione: in Italia e nell'Unione europea è vietato chiedere un supplemento ai consumatori che pagano con carta, e con alcuni bonifici e addebiti (direttiva PSD2, D.Lgs. 11/2010).</p>
            <p class="mt-1">La spunta parte spenta: accenderla è una scelta e una responsabilità dell'associazione. Nel dubbio, lasciala spenta.</p>
        </div>
        <form class="space-y-4" novalidate @submit.prevent="save">
            <section v-for="m in methods" :key="m.id" class="card space-y-3 p-4 text-sm sm:p-5">
                <h2 class="text-lg font-bold">{{ m.name }}</h2>
                <div class="flex flex-wrap items-end gap-3">
                    <label class="block space-y-1"><span class="font-semibold">Parte fissa (€)</span><input v-model="form[`${m.id}_fixed`]" class="field w-28" inputmode="decimal" placeholder="0,25" /></label>
                    <label class="block space-y-1"><span class="font-semibold">Percentuale (%)</span><input v-model="form[`${m.id}_pct`]" class="field w-28" inputmode="decimal" placeholder="1,5" /></label>
                </div>
                <p v-if="form.errors[`${m.id}_fixed`]" class="text-danger">{{ form.errors[`${m.id}_fixed`] }}</p>
                <p v-if="form.errors[`${m.id}_pct`]" class="text-danger">{{ form.errors[`${m.id}_pct`] }}</p>
                <p class="text-muted">Quanto ti costa incassare con questo metodo, per ogni pagamento. Controlla il tuo contratto con il gestore.</p>
                <label class="flex items-center gap-2"><input v-model="form[`${m.id}_pass`]" type="checkbox" /> Fai pagare la commissione a chi paga</label>
                <p class="text-muted">Con la spunta il totale da pagare aumenta di quanto serve a coprire la commissione, e il socio la vede indicata sotto il pulsante. In prima nota è una voce di entrata a parte.</p>
            </section>
            <button type="submit" class="btn btn-primary" :disabled="form.processing">Salva le commissioni</button>
        </form>
    </AppLayout>
</template>
