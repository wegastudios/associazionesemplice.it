<script setup>
import { router, usePage } from '@inertiajs/vue3';
import { computed, onMounted, ref } from 'vue';

// Notifiche push dell'area soci: si attivano su ogni dispositivo, dopo il permesso del browser. Le email continuano come sempre.
const props = defineProps({ push: Object });
const supported = ref(true);
const subscribed = ref(false);
const message = ref('');
const error = computed(() => usePage().props.errors?.push ?? null);
const iosNeedsInstall = /iphone|ipad|ipod/i.test(navigator.userAgent) && !(window.matchMedia?.('(display-mode: standalone)').matches || window.navigator.standalone);

const toBytes = (s) => {
    const pad = '='.repeat((4 - (s.length % 4)) % 4);
    const raw = atob((s + pad).replace(/-/g, '+').replace(/_/g, '/'));
    return Uint8Array.from(raw, (c) => c.charCodeAt(0));
};
const registration = () => navigator.serviceWorker.getRegistration('/area/').then((r) => r ?? navigator.serviceWorker.ready);

const refresh = async () => {
    const reg = await registration();
    subscribed.value = !!(await reg.pushManager.getSubscription());
    if (!subscribed.value && Notification.permission === 'denied') {
        message.value = 'Le notifiche sono bloccate nelle impostazioni del browser.';
    }
};

onMounted(() => {
    if (!('serviceWorker' in navigator) || !('PushManager' in window) || !('Notification' in window)) {
        supported.value = false;
        message.value = `Questo dispositivo o browser non supporta le notifiche${iosNeedsInstall ? ": su iPhone aggiungi prima l'app alla schermata Home." : '.'}`;
        return;
    }
    refresh().catch(() => {});
});

const turnOn = async () => {
    message.value = '';
    try {
        if ((await Notification.requestPermission()) !== 'granted') {
            message.value = 'Permesso negato: puoi cambiarlo dalle impostazioni del browser.';
            return;
        }
        const reg = await registration();
        const sub = await reg.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: toBytes(props.push.key) });
        const j = sub.toJSON();
        router.post('/area/notifiche', { endpoint: j.endpoint, p256dh: j.keys?.p256dh ?? '', auth: j.keys?.auth ?? '' }, {
            preserveScroll: true,
            onError: () => { sub.unsubscribe(); },
            onFinish: () => { refresh(); },
        });
    } catch {
        message.value = 'Non è stato possibile attivare le notifiche.';
    }
};

const turnOff = async () => {
    const reg = await registration();
    const sub = await reg.pushManager.getSubscription();
    if (!sub) { subscribed.value = false; return; }
    const endpoint = sub.endpoint;
    await sub.unsubscribe();
    router.post('/area/notifiche/togli', { endpoint }, { preserveScroll: true, onFinish: () => { refresh(); } });
};

const test = () => router.post('/area/notifiche/prova', {}, { preserveScroll: true });
</script>

<template>
    <section class="mb-6 card p-4 sm:p-5 text-sm" aria-labelledby="push-title">
        <h2 id="push-title" class="mb-2 text-lg font-bold">Notifiche</h2>
        <p class="mb-3 text-muted">Ricevi un avviso sul telefono per le novità dell'associazione. Le email continuano ad arrivare come sempre.</p>
        <div v-if="supported" class="flex flex-wrap items-center gap-3">
            <button v-if="!subscribed" type="button" class="btn btn-primary" @click="turnOn">Attiva le notifiche</button>
            <template v-else>
                <button type="button" class="btn" @click="test">Invia una prova</button>
                <button type="button" class="btn btn-ghost text-danger" @click="turnOff">Togli da questo dispositivo</button>
            </template>
        </div>
        <p v-if="subscribed" class="mt-2 text-muted">Le notifiche sono attive su questo dispositivo.</p>
        <p v-if="message" class="mt-2 text-muted" role="status">{{ message }}</p>
        <p v-if="error" class="mt-2 font-semibold text-danger" role="alert">{{ error }}</p>
    </section>
</template>
