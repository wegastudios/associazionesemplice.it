<script setup>
import { Head, useForm, usePage } from '@inertiajs/vue3';
import { computed } from 'vue';

const props = defineProps({ org: Object, token: String, name: String, amount: String, providers: Array, paid: Boolean });
const form = useForm({ provider: '' });
const page = usePage();
const status = computed(() => page.props.flash?.status ?? page.props.status ?? null);
const pay = (provider) => {
    form.provider = provider;
    form.post(`/adesione/${props.org.slug}/quota/${props.token}`);
};
</script>

<template>
    <Head :title="`Quota associativa · ${org.name}`" />
    <main class="mx-auto max-w-md px-4 py-10">
        <section class="card p-5 sm:p-6" aria-labelledby="t">
            <h1 id="t" class="text-xl font-bold">Quota associativa</h1>
            <p class="mt-1 text-sm text-muted">{{ org.name }} · domanda di adesione di {{ name }}</p>
            <p v-if="status" class="mt-3 text-sm font-semibold" role="status">{{ status }}</p>
            <template v-if="paid">
                <p class="mt-4 text-sm">La quota è già stata pagata: la segreteria esamina la domanda e ti risponde per email.</p>
            </template>
            <template v-else>
                <p class="mt-4 text-3xl font-bold tabular-nums">{{ amount }}</p>
                <p class="mt-2 text-sm text-muted">Paghi sulla pagina sicura del servizio scelto: l'associazione non vede i dati della carta. Se la domanda non viene accolta, la quota ti viene restituita.</p>
                <p v-if="form.errors.provider" class="mt-3 text-sm font-semibold text-danger" role="alert">{{ form.errors.provider }}</p>
                <div class="mt-4 flex flex-wrap gap-3">
                    <button v-if="providers.includes('stripe')" type="button" class="btn btn-primary flex-1" :disabled="form.processing" @click="pay('stripe')">Paga con carta</button>
                    <button v-if="providers.includes('paypal')" type="button" class="btn btn-secondary flex-1" :disabled="form.processing" @click="pay('paypal')">Paga con PayPal</button>
                    <button v-if="providers.includes('satispay')" type="button" class="btn btn-secondary flex-1" :disabled="form.processing" @click="pay('satispay')">Paga con Satispay</button>
                    <button v-if="providers.includes('sumup')" type="button" class="btn btn-secondary flex-1" :disabled="form.processing" @click="pay('sumup')">Paga con SumUp</button>
                </div>
            </template>
        </section>
    </main>
</template>
