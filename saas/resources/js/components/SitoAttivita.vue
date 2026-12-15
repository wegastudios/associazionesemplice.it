<script setup>
import { useForm, usePage } from '@inertiajs/vue3';
import { computed } from 'vue';

// Sezione «Sul sito» della scheda di un'attività (add-on Sito): la mostra la pagina solo se il server la manda.
const props = defineProps({ activityId: { type: String, required: true }, site: { type: Object, required: true } });

// Le scelte per i non soci arrivano solo con l'interruttore delle richieste dal sito acceso (site.requests).
const requests = props.site.requests ?? null;
const form = useForm({
    on_site: props.site.on_site, description: props.site.description ?? '', poster: null, remove_poster: false,
    ...(requests ? { site_requests: requests.enabled, site_approval: requests.approval, site_max_seats: requests.max_seats } : {}),
});
const error = computed(() => usePage().props.errors?.site);
const pick = (e) => { form.poster = e.target.files?.[0] ?? null; form.remove_poster = false; };
const save = () => form.post(`/gestionale/attivita/${props.activityId}/sito`, { forceFormData: true, preserveScroll: true, onSuccess: () => form.reset('poster') });
</script>

<template>
    <section class="card mt-6 p-4" aria-labelledby="sito-titolo">
        <h2 id="sito-titolo" class="text-lg font-semibold">Sul sito</h2>
        <p class="caption mt-1">Sul sito vanno solo nome, date, orari, luogo, prezzo, posti liberi, la descrizione qui sotto e la locandina. Le note interne e i nomi delle persone non ci vanno mai.</p>
        <form class="mt-3 space-y-3" @submit.prevent="save">
            <label class="flex min-h-11 items-center gap-2 font-semibold">
                <input v-model="form.on_site" type="checkbox" class="size-5"> Mostra questa attività sul sito
            </label>
            <div v-if="requests && requests.events" class="space-y-1">
                <label class="flex min-h-11 items-center gap-2 font-semibold">
                    <input v-model="form.site_requests" type="checkbox" class="size-5"> I non soci possono chiedere un posto dal sito
                </label>
                <label v-if="form.site_requests" class="flex min-h-11 items-center gap-2 font-semibold">
                    <input v-model="form.site_approval" type="checkbox" class="size-5"> Le richieste vanno approvate dalla segreteria
                </label>
                <div v-if="form.site_requests">
                    <label for="sito-posti" class="block font-semibold">Numero massimo di posti per richiesta</label>
                    <input id="sito-posti" v-model="form.site_max_seats" type="number" min="0" max="10" class="field mt-1 w-24" aria-describedby="sito-posti-aiuto">
                    <p id="sito-posti-aiuto" class="caption">Chi scrive può chiedere posti anche per altre persone, al massimo 10. 0 = nessun altro limite, 1 = un posto per volta.</p>
                </div>
                <p class="caption">Chi non è socio conferma la richiesta dall'email e diventa ospite; senza approvazione il posto si prenota da solo. Le richieste da approvare sono in Attività → Richieste dal sito.</p>
            </div>
            <div v-else-if="requests && requests.courses" class="space-y-1">
                <label class="flex min-h-11 items-center gap-2 font-semibold">
                    <input v-model="form.site_requests" type="checkbox" class="size-5"> I non soci possono chiedere l'iscrizione dal sito
                </label>
                <p class="caption">Chi non è socio conferma la richiesta dall'email; la segreteria la approva sempre, in Attività → Richieste dal sito. Approvando diventa ospite ed è iscritto dal mese in corso.</p>
            </div>
            <div>
                <label for="sito-descrizione" class="block font-semibold">Descrizione per il sito</label>
                <textarea id="sito-descrizione" v-model="form.description" rows="5" maxlength="3000" class="field mt-1 w-full"
                    aria-describedby="sito-descrizione-aiuto"></textarea>
                <p id="sito-descrizione-aiuto" class="caption">Al massimo 3.000 caratteri. Scrivila per chi non vi conosce: a chi si rivolge, cosa si fa, cosa portare.</p>
            </div>
            <div>
                <label for="sito-locandina" class="block font-semibold">Locandina</label>
                <p v-if="site.has_poster && !form.remove_poster" class="mt-1 text-sm">
                    C'è già una locandina: <a :href="`/gestionale/attivita/${activityId}/sito/locandina`" class="font-semibold text-accent hover:underline">guardala</a>.
                    <button type="button" class="ml-2 font-semibold text-danger hover:underline" @click="form.remove_poster = true; form.poster = null">Toglila</button>
                </p>
                <p v-if="form.remove_poster" class="mt-1 text-sm">La locandina verrà tolta quando salvi.</p>
                <input id="sito-locandina" type="file" accept="image/jpeg,image/png,image/webp" class="mt-1 block" aria-describedby="sito-locandina-aiuto" @change="pick">
                <p id="sito-locandina-aiuto" class="caption">Immagine JPEG, PNG o WebP, al massimo 5 MB. Conta nello spazio dell'associazione.</p>
            </div>
            <p v-if="error" role="alert" class="text-sm font-semibold text-danger">{{ error }}</p>
            <button type="submit" class="btn btn-primary" :disabled="form.processing">Salva per il sito</button>
        </form>
    </section>
</template>
