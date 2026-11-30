<script setup>
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import { computed } from 'vue';
import MemberLayout from '../../layouts/MemberLayout.vue';

const props = defineProps({ member: Object, code: String, charge: { type: Object, default: null } });
const page = usePage();
const error = computed(() => page.props.errors?.charge ?? null);
const pay = () => router.post(`/area/crediti/qr/${props.code}`, {}, { preserveScroll: true });
</script>

<template>
    <Head title="Pagamento con il QR" />
    <MemberLayout>
        <section class="card p-5 text-center">
            <template v-if="!charge">
                <h1 class="mb-2 text-xl font-bold">QR non valido</h1>
                <p class="text-muted">Questo QR non corrisponde a nessun pagamento.</p>
            </template>
            <template v-else-if="charge.paid_by_me">
                <h1 class="mb-2 text-xl font-bold">Pagato</h1>
                <p>Pagato in {{ charge.plural }}. Saldo: {{ charge.balance }}.</p>
            </template>
            <template v-else-if="charge.state !== 'ok'">
                <h1 class="mb-2 text-xl font-bold">Non disponibile</h1>
                <p>{{ charge.message }}</p>
            </template>
            <template v-else>
                <h1 class="mb-2 text-xl font-bold">Pagare in {{ charge.plural }}?</h1>
                <p class="text-3xl font-bold tabular-nums">{{ charge.amount }}</p>
                <p class="mb-2 text-muted">{{ charge.label }}</p>
                <p class="mb-4">Saldo: {{ charge.balance }}.</p>
                <p v-if="error" class="mb-3 rounded-lg border border-danger/40 bg-danger/10 px-3 py-2 text-sm font-semibold text-danger" role="alert">{{ error }}</p>
                <button type="button" class="btn btn-primary" @click="pay">Conferma e paga</button>
                <p class="mt-3 text-sm"><Link href="/area/quote" class="text-accent hover:underline">Ricarica dalla tua area soci</Link></p>
            </template>
        </section>
    </MemberLayout>
</template>
