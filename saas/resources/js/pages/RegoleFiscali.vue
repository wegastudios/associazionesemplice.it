<script setup>
import { Head, router, useForm } from '@inertiajs/vue3';
import AppLayout from '../layouts/AppLayout.vue';
import PageHeader from '../components/ui/PageHeader.vue';

const props = defineProps({ sections: Array, today: String, canEdit: Boolean });

const forms = {};
const copy = (items) => items.map((i) => ({ ...i }));
const form = (r) => (forms[r.key] ??= useForm(r.type === 'list'
    ? { key: r.key, items: copy(r.items), valid_from: props.today }
    : { key: r.key, value: r.input, valid_from: props.today }));
// Dopo il salvataggio di un elenco le voci nuove hanno la chiave data dal server: il modulo le riprende dalla pagina.
const refresh = (r) => {
    if (r.type !== 'list') return;
    const fresh = props.sections.flatMap((s) => s.rules).find((x) => x.key === r.key);
    if (fresh) form(r).items = copy(fresh.items);
};
const save = (r) => form(r).post('/gestionale/regole-fiscali', { preserveScroll: true, onSuccess: () => refresh(r) });
const addItem = (r) => form(r).items.push({ key: '', label: '', active: true });
const dropItem = (r, i) => form(r).items.splice(i, 1);
const firstError = (r) => Object.values(form(r).errors)[0];
const remove = (r, h) => window.confirm(`Togliere la scelta «${h.value}» valida dal ${h.valid_from}? Da quel giorno torna a valere la regola precedente.`)
    && router.delete(`/gestionale/regole-fiscali/${h.id}`, { preserveScroll: true, onSuccess: () => refresh(r), onError: (e) => form(r).setError('value', Object.values(e)[0]) });
const unit = (t) => ({ cents: '€', bp: '%', days: 'giorni', months: 'mesi' })[t] ?? '';
const field = 'field';
</script>

<template>
    <Head title="Regole fiscali" />
    <AppLayout>
        <PageHeader title="Regole fiscali" subtitle="Soglie, percentuali, termini e regimi che il gestionale usa nei calcoli. Le leggi cambiano: qui l’associazione può adeguarli, da una data." />

        <p class="mb-4 rounded border border-warn-ink/30 bg-warn-soft p-3 text-sm text-warn-ink" role="note">
            I valori di partenza sono quelli di legge alla data indicata nella fonte. Prima di cambiarli, chiedi al commercialista dell’associazione: ogni cambio resta nel registro delle azioni, con chi e quando.
        </p>

        <p v-if="!sections.length" class="text-sm text-muted">Nessuna regola impostabile per ora.</p>

        <section v-for="s in sections" :key="s.name" class="mt-6">
            <h2 class="mb-3 text-lg font-bold">{{ s.name }}</h2>
            <ul class="space-y-3">
                <li v-for="r in s.rules" :key="r.key" class="card space-y-2 p-4">
                    <div class="flex flex-wrap items-baseline justify-between gap-2">
                        <p class="font-semibold">{{ r.label }}</p>
                        <p class="text-sm">Oggi: <span class="font-semibold">{{ r.current }}</span><span v-if="r.current !== r.default" class="text-muted"> · {{ r.type === 'list' ? 'di partenza' : 'di legge' }} {{ r.default }}</span></p>
                    </div>
                    <p class="text-sm text-muted">Fonte: {{ r.source }}</p>
                    <ul v-if="r.history.length" class="space-y-1 text-sm">
                        <li v-for="h in r.history" :key="h.id" class="flex flex-wrap items-center gap-2">
                            <span>Dal {{ h.valid_from }}: <span class="font-semibold">{{ h.value }}</span></span>
                            <span v-if="h.future" class="text-warn-ink">(da venire)</span>
                            <span class="text-muted">· {{ h.by || 'operatore non più presente' }}, {{ h.at }}</span>
                            <button v-if="canEdit" type="button" class="text-danger hover:underline" @click="remove(r, h)">Togli</button>
                        </li>
                    </ul>
                    <form v-if="canEdit" class="flex flex-wrap items-end gap-2" @submit.prevent="save(r)">
                        <fieldset v-if="r.type === 'list'" class="w-full space-y-2 text-sm">
                            <legend class="font-semibold">Voci</legend>
                            <p class="text-muted">Una voce salvata si può rinominare o spegnere, non togliere: i dati già registrati la usano.</p>
                            <div v-for="(item, i) in form(r).items" :key="item.key || `nuova-${i}`" class="flex flex-wrap items-center gap-3">
                                <input v-model="item.label" type="text" maxlength="80" required class="w-64 max-w-full" :class="field" :aria-label="`Nome della voce ${i + 1}`" />
                                <label class="flex items-center gap-2"><input v-model="item.active" type="checkbox" :aria-label="`Voce ${i + 1} attiva`" /> Attiva</label>
                                <button v-if="!item.key" type="button" class="text-danger hover:underline" :aria-label="`Togli la voce ${i + 1}`" @click="dropItem(r, i)">Togli</button>
                            </div>
                            <button type="button" class="btn btn-secondary btn-sm" :disabled="form(r).items.length >= 50" @click="addItem(r)">Aggiungi una voce</button>
                        </fieldset>
                        <!-- Le scelte hanno nomi lunghi: in un elenco vanno a capo e si leggono interi anche sul telefono. -->
                        <fieldset v-else-if="r.type === 'choice'" class="w-full space-y-2 text-sm">
                            <legend class="font-semibold">Nuovo valore</legend>
                            <label v-for="(label, v) in r.choices" :key="v" class="flex items-start gap-2"><input v-model="form(r).value" type="radio" :name="`scelta-${r.key}`" :value="v" class="mt-0.5" /><span>{{ label }}</span></label>
                        </fieldset>
                        <label v-else class="space-y-1 text-sm"><span class="font-semibold">Nuovo valore</span>
                            <select v-if="r.type === 'bool'" v-model="form(r).value" :class="field"><option value="1">Sì</option><option value="0">No</option></select>
                            <span v-else class="flex items-center gap-1"><input v-model="form(r).value" type="text" inputmode="decimal" maxlength="20" required class="w-32" :class="field" /><span class="text-muted">{{ unit(r.type) }}</span></span>
                        </label>
                        <label class="space-y-1 text-sm"><span class="font-semibold">Valido dal</span><input v-model="form(r).valid_from" type="date" required :class="field" /></label>
                        <button type="submit" class="btn btn-secondary btn-sm" :disabled="form(r).processing">Salva</button>
                        <p v-if="firstError(r)" class="w-full text-sm text-danger" role="alert">{{ firstError(r) }}</p>
                    </form>
                </li>
            </ul>
        </section>
    </AppLayout>
</template>
