<script setup>
// Calcolo del resto (dal plugin, assets/admin.js): per un incasso in contanti si scrive quanto si è ricevuto e dice il
// resto, con le banconote e le monete da dare. Solo un aiuto a video: non si salva niente.
import { computed, ref } from 'vue';

const props = defineProps({ total: { type: Number, default: 0 } }); // centesimi
const tendered = ref('');
const eur = (c) => new Intl.NumberFormat('it-IT', { style: 'currency', currency: 'EUR' }).format(c / 100);
const plain = (c) => (c / 100).toFixed(2).replace('.', ',');
const parse = (v) => {
    const s = String(v ?? '').trim().replace(/\./g, '').replace(',', '.');
    if (s === '' || !/^\d+(\.\d{0,2})?$/.test(s)) return null;
    return Math.round(Number(s) * 100);
};
const quick = computed(() => {
    const q = [props.total];
    [500, 1000, 2000, 5000, 10000, 20000].forEach((x) => { if (x >= props.total && !q.includes(x)) q.push(x); });
    return q.slice(0, 4);
});
const pieces = [50000, 20000, 10000, 5000, 2000, 1000, 500, 200, 100, 50, 20, 10, 5, 2, 1];
const result = computed(() => {
    const got = parse(tendered.value);
    if (got === null) return null;
    if (got < props.total) return { ok: false, text: `Mancano ${eur(props.total - got)}` };
    let rest = got - props.total;
    const parts = [];
    pieces.forEach((d) => { const k = Math.floor(rest / d); if (k > 0) { parts.push(`${k} × ${eur(d)}`); rest -= k * d; } });
    return { ok: true, text: `Resto da dare: ${eur(got - props.total)}${parts.length ? ` (${parts.join(' · ')})` : ''}` };
});
</script>

<template>
    <div v-if="total > 0" class="space-y-2 rounded-xl border border-line p-3 text-sm">
        <label class="block space-y-1"><span class="font-semibold">Contanti ricevuti</span>
            <input v-model="tendered" inputmode="decimal" class="field" placeholder="Es. 50,00" aria-describedby="resto-esito" /></label>
        <div class="flex flex-wrap gap-2">
            <button v-for="v in quick" :key="v" type="button" class="btn btn-secondary btn-sm" @click="tendered = plain(v)">{{ v === total ? 'Esatto' : eur(v).replace(',00', '') }}</button>
        </div>
        <p id="resto-esito" class="font-semibold" :class="result && !result.ok ? 'text-danger' : ''" aria-live="polite">{{ result?.text ?? '' }}</p>
    </div>
</template>
