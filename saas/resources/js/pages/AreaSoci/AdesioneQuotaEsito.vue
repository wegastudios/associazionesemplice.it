<script setup>
import { Head } from '@inertiajs/vue3';

defineProps({ org: Object, token: String, payment: Object });
</script>

<template>
    <Head :title="`Quota associativa · ${org.name}`" />
    <main class="mx-auto max-w-md px-4 py-10">
        <section class="card p-5 text-center sm:p-6" aria-labelledby="t">
            <h1 id="t" class="text-xl font-bold">
                <template v-if="['held', 'settled', 'review'].includes(payment.status)">Quota ricevuta, grazie!</template>
                <template v-else-if="payment.status === 'pending'">Quota in attesa di conferma</template>
                <template v-else>Pagamento non riuscito</template>
            </h1>
            <p class="mt-1 text-sm text-muted">{{ org.name }}</p>
            <p class="mt-2 text-2xl font-bold tabular-nums">{{ payment.amount }}</p>
            <p v-if="['held', 'settled', 'review'].includes(payment.status)" class="mt-3 text-sm">La segreteria esamina la domanda e ti risponde per email. Se non viene accolta, ti restituiamo la quota.</p>
            <p v-else-if="payment.status === 'pending'" class="mt-3 text-sm">Il servizio di pagamento non ha ancora confermato: ricarica la pagina tra qualche istante.</p>
            <template v-else>
                <p class="mt-3 text-sm text-muted">Non ti è stato addebitato nulla. Puoi riprovare.</p>
                <a :href="`/adesione/${org.slug}/quota/${token}`" class="btn btn-secondary mt-5 inline-block text-sm">Riprova a pagare</a>
            </template>
        </section>
    </main>
</template>
