<script setup>
import { router } from '@inertiajs/vue3';
import { onBeforeUnmount, ref, watch } from 'vue';
import Sheet from './ui/Sheet.vue';

// Conferma della password sulla stessa pagina (app/Modules/Core/Http/Middleware/ConfirmPassword.php): il server rifiuta il
// salvataggio con l'errore «password_confirm», qui si chiede la password e poi si ripete la stessa richiesta, con i dati già
// scritti. I dati (a volte chiavi dei fornitori) restano solo in memoria e si dimenticano appena finito.
const open = ref(false);
const password = ref('');
const error = ref('');
const busy = ref(false);
let last = null;
let waiting = null;

const stops = [
    router.on('before', (e) => {
        if (e.detail.visit.method !== 'get') last = e.detail.visit;
    }),
    router.on('error', (e) => {
        if (!e.detail.errors?.password_confirm || !last) return;
        waiting = last;
        password.value = '';
        error.value = '';
        open.value = true;
    }),
    router.on('finish', () => { last = null; }),
];
onBeforeUnmount(() => stops.forEach((stop) => stop()));
watch(open, (v) => {
    if (v) return;
    password.value = '';
    waiting = null;
});

const token = () => decodeURIComponent(document.cookie.split('; ').find((c) => c.startsWith('XSRF-TOKEN='))?.split('=')[1] ?? '');
const problem = (status) => {
    if (status === 422) return 'La password non è giusta.';
    if (status === 429) return 'Troppi tentativi: riprova tra un minuto.';
    if (status === 401 || status === 419) return 'La sessione è scaduta: ricarica la pagina ed entra di nuovo.';

    return 'Non riusciamo a controllare la password: riprova tra poco.';
};

const confirm = async () => {
    if (busy.value || !waiting) return;
    busy.value = true;
    error.value = '';
    let status = 0;
    try {
        const res = await fetch('/conferma-password', {
            method: 'POST',
            credentials: 'same-origin',
            redirect: 'manual',
            headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-XSRF-TOKEN': token() },
            body: JSON.stringify({ password: password.value }),
        });
        status = res.status;
    } catch {
        status = 0;
    }
    busy.value = false;
    if (!waiting) return;
    if (status !== 201) {
        error.value = problem(status);
        return;
    }
    // Stessa richiesta di prima, con le sue funzioni di ritorno; onBefore no: chiederebbe di nuovo «sei sicuro?».
    const { id, cancelled, completed, interrupted, onBefore, url, ...options } = waiting;
    open.value = false;
    router.visit(url, options);
};
</script>

<template>
    <Sheet v-model="open" title="Conferma la password" description="È un'operazione delicata: scrivi la tua password del gestionale e l'operazione prosegue da sola.">
        <form class="space-y-4" novalidate @submit.prevent="confirm">
            <label class="block space-y-1 text-sm">
                <span class="font-semibold">Password</span>
                <input v-model="password" type="password" autocomplete="current-password" required data-autofocus class="field" :aria-invalid="error !== ''" aria-describedby="conferma-password-errore" />
            </label>
            <p id="conferma-password-errore" class="text-sm font-semibold text-danger" role="alert">{{ error }}</p>
            <div class="flex flex-wrap justify-end gap-2">
                <button type="button" class="btn btn-ghost" @click="open = false">Annulla</button>
                <button type="submit" class="btn btn-primary" :disabled="busy || password === ''">Conferma</button>
            </div>
        </form>
    </Sheet>
</template>
