<script setup>
import { Head, useForm } from '@inertiajs/vue3';
import MemberLayout from '../../layouts/MemberLayout.vue';

const props = defineProps({ member: Object, notices: Array, leading: Array });
const form = useForm({ activity_id: props.leading[0]?.id ?? '', subject: '', body: '' });
const send = () => form.post('/area/avvisi', { preserveScroll: true, onSuccess: () => form.reset('subject', 'body') });
</script>

<template>
    <Head title="Avvisi" />
    <MemberLayout>
        <h1 class="mb-4 text-2xl font-bold">Avvisi</h1>
        <form v-if="leading.length" class="mb-6 card space-y-3 p-4 text-sm sm:p-5" @submit.prevent="send">
            <h2 class="text-lg font-bold">Scrivi agli iscritti</h2>
            <p class="text-muted">L'avviso arriva per email a ciascuno, senza mostrare gli indirizzi degli altri, e resta qui. Niente indirizzi web né coordinate bancarie.</p>
            <label class="block space-y-1"><span class="font-semibold">Attività</span>
                <select v-model="form.activity_id" class="field w-full"><option v-for="a in leading" :key="a.id" :value="a.id">{{ a.name }}</option></select></label>
            <label class="block space-y-1"><span class="font-semibold">Titolo</span><input v-model="form.subject" class="field w-full" maxlength="100" required /></label>
            <label class="block space-y-1"><span class="font-semibold">Testo</span><textarea v-model="form.body" class="field w-full" rows="5" maxlength="2000" required /></label>
            <button type="submit" class="btn btn-primary" :disabled="form.processing">Manda l'avviso</button>
        </form>
        <p v-if="!notices.length" class="card p-5 text-center text-muted">Nessun avviso recente.</p>
        <article v-for="n in notices" :key="n.id" class="mb-3 card p-4 text-sm">
            <h2 class="font-bold">{{ n.subject }}</h2>
            <p class="text-xs text-muted">{{ n.date }}</p>
            <p class="mt-2 whitespace-pre-line">{{ n.body }}</p>
        </article>
    </MemberLayout>
</template>
