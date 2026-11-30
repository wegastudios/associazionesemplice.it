<script setup>
import { Head, useForm, usePage } from '@inertiajs/vue3';
import { computed } from 'vue';
import AppLayout from '../../layouts/AppLayout.vue';
import PersonPicker from '../../components/PersonPicker.vue';

const props = defineProps({ coin: Object, saved_name: Object, outstanding: String, packs_text: String, movements: Array, canAdmin: Boolean, canEdit: Boolean });
const page = usePage();
const error = computed(() => page.props.errors?.credits ?? null);

const name = useForm({ singular: props.saved_name.singular, plural: props.saved_name.plural });
const packs = useForm({ packs: props.packs_text });
const adjust = useForm({ person_id: '', delta: '', note: '' });
const saveName = () => name.put('/gestionale/crediti/nome', { preserveScroll: true });
const savePacks = () => packs.put('/gestionale/crediti/pacchetti', { preserveScroll: true });
const applyAdjust = () => adjust.post('/gestionale/crediti/rettifica', { preserveScroll: true, onSuccess: () => adjust.reset() });
const field = 'field';
const label = 'space-y-1 text-sm';
</script>

<template>
    <Head :title="coin.plural" />
    <AppLayout>
        <h1 class="mb-1 text-2xl font-bold">{{ coin.plural }}</h1>
        <p class="mb-4 text-sm text-muted">Il socio compra pacchetti di {{ coin.plural }} e li spende nelle risorse e nelle attività che li accettano, anche dal vivo con un QR. In circolazione: <span class="font-semibold">{{ outstanding }}</span>. Quando vendi un pacchetto l'incasso entra in prima nota; quando il socio li spende la prima nota non cambia.</p>
        <p v-if="error" class="mb-4 rounded-lg border border-danger/40 bg-danger/10 px-3 py-2 text-sm font-semibold text-danger" role="alert">{{ error }}</p>

        <section v-if="canAdmin" class="card mb-6 p-4 sm:p-5" aria-labelledby="name-title">
            <h2 id="name-title" class="mb-1 text-lg font-bold">Nome della moneta</h2>
            <p class="mb-3 text-sm text-muted">Come i soci vedono la moneta in area soci, email, ricevute ed esportazioni (per esempio «Stella» e «Stelle»). Vuoto = AssoCredito / AssoCrediti. I saldi non cambiano.</p>
            <form class="grid gap-3 sm:grid-cols-[1fr_1fr_auto]" @submit.prevent="saveName">
                <label :class="label"><span class="block font-semibold">Singolare</span><input v-model="name.singular" placeholder="AssoCredito" maxlength="24" :class="field" /></label>
                <label :class="label"><span class="block font-semibold">Plurale</span><input v-model="name.plural" placeholder="AssoCrediti" maxlength="24" :class="field" /></label>
                <button type="submit" class="self-end btn btn-secondary" :disabled="name.processing">Salva</button>
            </form>
        </section>

        <section class="card mb-6 p-4 sm:p-5" aria-labelledby="packs-title">
            <h2 id="packs-title" class="mb-1 text-lg font-bold">Pacchetti in vendita</h2>
            <p v-if="!canAdmin" class="text-sm text-muted">Il listino dei pacchetti lo modifica un amministratore.</p>
            <pre v-if="!canAdmin && packs_text" class="mt-2 text-sm">{{ packs_text }}</pre>
            <form v-if="canAdmin" class="space-y-3" @submit.prevent="savePacks">
                <textarea v-model="packs.packs" rows="5" :placeholder="'10 = 10,00\n50 = 45,00'" aria-label="Pacchetti in vendita" :class="field"></textarea>
                <p class="text-sm text-muted">Una riga per pacchetto: quantità = prezzo in euro (al massimo 12). Il socio li compra online dalla sua area; in segreteria si vendono qui sotto.</p>
                <button type="submit" class="btn btn-secondary" :disabled="packs.processing">Salva i pacchetti</button>
            </form>
        </section>

        <section v-if="canEdit" class="card mb-6 p-4 sm:p-5" aria-labelledby="adjust-title">
            <h2 id="adjust-title" class="mb-1 text-lg font-bold">Rettifica a mano</h2>
            <p class="mb-3 text-sm text-muted">Per regali, errori o rimborsi: si aggiunge o si toglie una quantità con il motivo, che resta nei movimenti. Il saldo non scende sotto zero.</p>
            <form class="grid gap-3 text-sm sm:grid-cols-[2fr_1fr_2fr_auto]" @submit.prevent="applyAdjust">
                <div class="space-y-1"><label for="adjust-person" class="font-semibold">Socio</label><PersonPicker id="adjust-person" v-model="adjust.person_id" /></div>
                <label class="space-y-1"><span class="block font-semibold">± quantità</span><input v-model="adjust.delta" inputmode="numeric" placeholder="-5 / 10" :class="field" /></label>
                <label class="space-y-1"><span class="block font-semibold">Motivo (obbligatorio)</span><input v-model="adjust.note" maxlength="190" :class="field" /></label>
                <button type="submit" class="self-end btn btn-secondary" :disabled="!adjust.person_id || adjust.processing">Applica</button>
            </form>
        </section>

        <section class="card p-4 sm:p-5" aria-labelledby="moves-title">
            <h2 id="moves-title" class="mb-3 text-lg font-bold">Ultimi movimenti</h2>
            <p v-if="!movements.length" class="text-sm text-muted">Nessun movimento.</p>
            <div v-else class="overflow-x-auto">
                <table class="w-full text-left text-sm">
                    <thead><tr class="text-muted"><th class="py-1 pr-3">Data</th><th class="py-1 pr-3">Socio</th><th class="py-1 pr-3">Tipo</th><th class="py-1 pr-3 text-right">{{ coin.plural }}</th><th class="py-1">Note</th></tr></thead>
                    <tbody class="divide-y divide-line">
                        <tr v-for="(m, i) in movements" :key="i">
                            <td class="py-1 pr-3 tabular-nums">{{ m.day }}</td><td class="py-1 pr-3">{{ m.name }}</td><td class="py-1 pr-3">{{ m.kind_label }}</td>
                            <td class="py-1 pr-3 text-right tabular-nums" :class="m.delta < 0 ? 'text-danger' : ''">{{ m.delta_label }}</td><td class="py-1">{{ m.label }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </section>
    </AppLayout>
</template>
