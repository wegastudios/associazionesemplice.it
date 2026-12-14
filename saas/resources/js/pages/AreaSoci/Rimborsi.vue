<script setup>
import { Head, router, useForm, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import MemberLayout from '../../layouts/MemberLayout.vue';

const props = defineProps({
    member: Object, allowed: Boolean, refusal: { type: String, default: null }, rows: Array, kinds: Array,
    kmRate: { type: String, default: null }, today: String,
});
const page = usePage();
const refundError = computed(() => page.props.errors?.refund ?? null);
const uploadsOff = computed(() => !!page.props.demo_uploads_off);

// Testi e regole del plugin (area soci, RefundsFront): chiedere e ritirare, la segreteria decide e avvisa per email.
const form = useForm({ kind: props.kinds[0]?.value ?? '', expense_date: props.today, description: '', amount: '', km: '', file: null });
const fileInput = ref(null);
const send = () => form
    .transform((d) => ({ ...d, km: d.kind === 'km' ? d.km : null, amount: d.kind === 'km' ? null : d.amount }))
    .post('/area/rimborsi', { forceFormData: true, preserveScroll: true, onSuccess: () => { form.reset(); if (fileInput.value) fileInput.value.value = ''; } });
const withdraw = (r) => window.confirm('Ritirare la richiesta?') && router.post(`/area/rimborsi/${r.id}/ritira`, {}, { preserveScroll: true });
const badge = { requested: 'bg-giallo/25', approved: 'bg-giallo/25', paid: 'bg-salvia/15', rejected: 'bg-danger/15 text-danger', cancelled: 'bg-surface' };
</script>

<template>
    <Head title="Rimborsi spese" />
    <MemberLayout>
        <h1 class="mb-4 text-2xl font-bold">Rimborsi spese</h1>
        <p v-if="!allowed" class="card p-5 text-center text-muted sm:p-6">{{ refusal }}</p>

        <template v-else>
            <p v-if="refundError" class="mb-4 rounded-lg border border-danger/40 bg-danger/10 px-3 py-2 text-sm font-semibold text-danger" role="alert">{{ refundError }}</p>

            <ul v-if="rows.length" class="mb-6 divide-y divide-line card px-4 text-sm">
                <li v-for="r in rows" :key="r.id" class="flex flex-wrap items-start gap-3 py-3">
                    <div class="min-w-0 flex-1">
                        <p class="font-semibold">{{ r.description }}</p>
                        <p class="text-muted">{{ r.date }} · <span class="tabular-nums">{{ r.amount }}</span> ·
                            <span class="rounded px-1.5 py-0.5 font-semibold text-ink" :class="badge[r.status]">{{ r.status_label }}</span></p>
                        <p v-if="r.reject_reason">Motivo: {{ r.reject_reason }}</p>
                        <a v-if="r.has_file" :href="`/area/rimborsi/${r.id}/file`" target="_blank" class="text-accent hover:underline">Scontrino o fattura</a>
                    </div>
                    <button v-if="r.can_withdraw" type="button" class="text-danger hover:underline" @click="withdraw(r)">Ritira la richiesta</button>
                </li>
            </ul>

            <section class="card p-4 sm:p-5" aria-labelledby="refund-new">
                <h2 id="refund-new" class="mb-3 text-lg font-bold">Chiedi un rimborso</h2>
                <form class="grid gap-3 text-sm sm:grid-cols-2" @submit.prevent="send">
                    <label class="space-y-1"><span class="block font-semibold">Tipo</span>
                        <select v-model="form.kind" class="field"><option v-for="k in kinds" :key="k.value" :value="k.value">{{ k.label }}</option></select></label>
                    <label class="space-y-1"><span class="block font-semibold">Data della spesa</span><input v-model="form.expense_date" type="date" :max="today" class="field" required /></label>
                    <label class="space-y-1 sm:col-span-2"><span class="block font-semibold">A cosa si riferisce</span><input v-model="form.description" class="field" maxlength="255" required /></label>
                    <label v-if="form.kind !== 'km'" class="space-y-1"><span class="block font-semibold">Importo in euro</span><input v-model="form.amount" inputmode="decimal" class="field w-32" /></label>
                    <label v-if="kmRate && form.kind === 'km'" class="space-y-1"><span class="block font-semibold">Chilometri (solo rimborso chilometrico: {{ kmRate }} al km)</span>
                        <input v-model="form.km" type="number" min="1" class="field w-28" /></label>
                    <label class="space-y-1 sm:col-span-2"><span class="block font-semibold">Scontrino o fattura (PDF o foto; obbligatorio per le spese documentate)</span>
                        <input ref="fileInput" type="file" accept="image/*,application/pdf" class="field" :disabled="uploadsOff" @input="form.file = $event.target.files[0] ?? null" />
                        <span v-if="uploadsOff" class="block font-semibold text-warn-ink">Nella demo il caricamento dei file è spento.</span></label>
                    <p v-if="Object.keys(form.errors).length" class="font-semibold text-danger sm:col-span-2" role="alert">{{ Object.values(form.errors)[0] }}</p>
                    <div class="sm:col-span-2"><button type="submit" class="btn btn-primary" :disabled="form.processing">Invia la richiesta</button></div>
                </form>
            </section>
        </template>
    </MemberLayout>
</template>
