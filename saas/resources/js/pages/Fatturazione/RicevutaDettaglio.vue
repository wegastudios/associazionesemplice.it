<script setup>
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import { computed, reactive } from 'vue';
import AppLayout from '../../layouts/AppLayout.vue';

const props = defineProps({ item: Object, warning: String, canEdit: Boolean, ledger: Object });

const errors = computed(() => usePage().props.errors ?? {});
const statusLabel = { new: 'Da guardare', registered: 'In prima nota', ignored: 'Messa da parte' };
const euro = (v) => (v === null || v === undefined ? '—' : `${String(v).replace('.', ',')} €`);
const form = reactive({ account_id: props.ledger.accounts[0]?.id ?? '', date: props.item.issue_date ?? props.ledger.today, method: '', kind: 'general' });
const post = (path, confirm) => {
    if (!confirm || window.confirm(confirm)) {
        router.post(`/gestionale/fatture-ricevute/${props.item.id}/${path}`, {}, { preserveScroll: true });
    }
};
const register = () => router.post(`/gestionale/fatture-ricevute/${props.item.id}/prima-nota`, { ...form }, { preserveScroll: true });
</script>

<template>
    <Head :title="`Fattura ricevuta ${item.number ?? ''}`" />
    <AppLayout>
        <Link href="/gestionale/fatture-ricevute" class="text-sm text-accent hover:underline">← Fatture ricevute</Link>
        <h1 class="mb-1 mt-2 text-2xl font-bold">{{ item.supplier ?? 'Fattura ricevuta' }} · {{ item.number ?? item.file_name }}</h1>
        <p class="mb-4 text-sm text-muted">{{ item.issue_date ?? 'Data da leggere dal file' }} · {{ statusLabel[item.status] }}</p>

        <p v-if="errors.inbox" role="alert" class="mb-4 rounded-lg bg-warn-soft px-4 py-3 text-sm font-semibold text-warn-ink">{{ errors.inbox }}</p>
        <p v-if="item.parse_error" role="alert" class="mb-4 rounded-lg bg-warn-soft px-4 py-3 text-sm text-warn-ink">{{ item.parse_error }}</p>
        <p v-if="warning" role="alert" class="mb-4 rounded-lg bg-warn-soft px-4 py-3 text-sm text-warn-ink">{{ warning }}</p>

        <div class="card mb-6 grid gap-4 p-4 sm:grid-cols-2">
            <div>
                <h2 class="mb-1 font-semibold">Fornitore</h2>
                <p>{{ item.supplier ?? '—' }}</p>
                <p class="text-sm text-muted">{{ item.supplier_vat ? `P. IVA ${item.supplier_vat}` : '' }}</p>
            </div>
            <div>
                <h2 class="mb-1 font-semibold">Totale</h2>
                <p class="text-2xl font-bold">{{ euro(item.total) }}</p>
                <p class="text-sm text-muted">Tipo documento {{ item.doc_type ?? '—' }}</p>
            </div>
        </div>

        <div class="mb-6 flex flex-wrap gap-3">
            <a v-if="item.has_xml" :href="`/gestionale/fatture-ricevute/${item.id}/xml`" class="btn btn-secondary">Scarica il file XML</a>
            <p v-else class="self-center text-sm text-muted">Il file XML è stato cancellato a fine conservazione: restano i dati della fattura.</p>
            <template v-if="canEdit">
                <button v-if="item.status === 'registered'" type="button" class="btn btn-secondary" @click="post('prima-nota/togli', 'Togliere la spesa dalla prima nota? Viene stornata.')">Togli dalla prima nota</button>
                <button v-if="item.status === 'new'" type="button" class="btn btn-secondary" @click="post('metti-da-parte')">Metti da parte</button>
                <button v-if="item.status === 'ignored'" type="button" class="btn btn-secondary" @click="post('ripristina')">Rimetti tra quelle da guardare</button>
            </template>
        </div>

        <section v-if="canEdit && item.status !== 'registered' && item.total" class="card mb-6 p-4">
            <h2 class="mb-1 text-lg font-semibold">Registra come spesa</h2>
            <p class="mb-3 text-sm text-muted">Quando la paghi, scegli il conto e la data. Si registra il totale della fattura; l’IVA e i calcoli fiscali li guarda il commercialista.</p>
            <form class="grid gap-3 sm:grid-cols-2 xl:grid-cols-4" @submit.prevent="register">
                <div>
                    <label for="ra" class="mb-1 block text-sm font-semibold">Conto</label>
                    <select id="ra" v-model="form.account_id" class="field" required>
                        <option value="">Scegli…</option>
                        <option v-for="a in ledger.accounts" :key="a.id" :value="a.id">{{ a.name }}</option>
                    </select>
                </div>
                <div>
                    <label for="rd" class="mb-1 block text-sm font-semibold">Data</label>
                    <input id="rd" v-model="form.date" type="date" class="field" required />
                </div>
                <div>
                    <label for="rm" class="mb-1 block text-sm font-semibold">Modalità</label>
                    <select id="rm" v-model="form.method" class="field">
                        <option value="">Non indicare</option>
                        <option v-for="m in ledger.methods" :key="m.value" :value="m.value">{{ m.label }}</option>
                    </select>
                </div>
                <div>
                    <label for="rk" class="mb-1 block text-sm font-semibold">Tipo di costo</label>
                    <select id="rk" v-model="form.kind" class="field">
                        <option value="general">Costo generale</option>
                        <option value="activity">Costo di un’attività</option>
                    </select>
                </div>
                <div class="sm:col-span-2 xl:col-span-4"><button type="submit" class="btn btn-primary">Registra nella prima nota</button></div>
            </form>
        </section>
        <p v-else-if="item.status === 'registered'" class="mb-6 text-sm">Registrata nella prima nota come spesa. Il documento fiscale è questa fattura.</p>
    </AppLayout>
</template>
