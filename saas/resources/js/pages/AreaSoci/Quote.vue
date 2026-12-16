<script setup>
import { Head, Link } from '@inertiajs/vue3';
import MemberLayout from '../../layouts/MemberLayout.vue';

defineProps({ due: { type: Object, default: null }, details: Object, enrollments: Array, receipts: Array, statementYears: { type: Array, default: () => [] }, member: Object, coins: { type: Object, default: null } });
</script>

<template>
    <Head title="Quote e ricevute" />
    <MemberLayout>
        <div class="mb-4 flex flex-wrap items-center justify-between gap-3">
            <h1 class="text-2xl font-bold">Quote e ricevute</h1>
            <Link href="/area/paga" class="btn btn-primary">Paga online</Link>
        </div>
        <Link v-if="due" href="/area/paga" class="card mb-6 flex items-center gap-3 border-warn-ink/30 bg-warn-soft p-4 text-warn-ink">
            <span class="min-w-0 flex-1"><span class="block font-semibold">{{ due.count === 1 ? 'Hai 1 pagamento da fare' : `Hai ${due.count} pagamenti da fare` }}</span><span class="block text-sm">Totale {{ due.total }}</span></span>
            <span class="font-semibold underline">Vedi cosa</span>
        </Link>
        <section class="mb-6 card p-4 sm:p-5" aria-labelledby="a">
            <h2 id="a" class="mb-3 text-lg font-bold">Corsi e attività</h2>
            <p v-if="!enrollments.length" class="text-sm text-muted">Nessuna iscrizione.</p>
            <ul class="divide-y divide-line text-sm">
                <li v-for="(e, i) in enrollments" :key="i" class="py-3">
                    <div class="flex flex-wrap items-center gap-2">
                        <span class="font-semibold">{{ e.activity }}</span><span class="text-muted">{{ e.kind }} · dal {{ e.from }}<template v-if="e.to"> al {{ e.to }}</template></span>
                        <span class="ml-auto rounded px-2 py-0.5" :class="e.regular ? 'bg-salvia/15' : 'bg-danger/15 text-danger'">{{ e.regular ? 'in regola' : 'da versare ' + e.missing }}</span>
                    </div>
                    <p class="mt-1 text-xs text-muted">Dovuto finora {{ e.due_label }} · versato {{ e.paid_label }}</p>
                </li>
            </ul>
        </section>
        <section v-if="coins" class="mb-6 card p-4 sm:p-5" aria-labelledby="coins">
            <h2 id="coins" class="mb-1 text-lg font-bold">{{ coins.plural }}</h2>
            <p class="mb-2">Saldo: <span class="text-2xl font-bold tabular-nums">{{ coins.balance_label }}</span></p>
            <p v-if="coins.expires_on" class="mb-2 text-sm">Come stabilito dall'associazione, {{ coins.plural }} non usati scadono alla fine dell'anno sociale, il {{ coins.expires_on }}.</p>
            <p v-if="coins.can_buy" class="mb-2"><Link href="/area/paga" class="btn btn-secondary">Ricarica</Link></p>
            <p v-else class="mb-2 text-sm text-muted">Per ricaricare rivolgiti alla segreteria.</p>
            <p class="mb-2 text-sm text-muted">{{ coins.plural }}: si spendono nelle attività e nelle risorse che li accettano. Dal vivo inquadra con il telefono il QR che ti mostra lo staff, poi conferma.</p>
            <ul v-if="coins.recent.length" class="divide-y divide-line text-sm">
                <li v-for="(m, i) in coins.recent" :key="i" class="flex justify-between gap-3 py-1"><span>{{ m.day }} · {{ m.label }}</span><span class="tabular-nums" :class="m.delta < 0 ? 'text-danger' : ''">{{ m.delta_label }}</span></li>
            </ul>
        </section>
        <section v-if="statementYears.length" class="mb-6 card p-4 sm:p-5" aria-labelledby="att">
            <h2 id="att" class="mb-1 text-lg font-bold">Attestazione dei versamenti</h2>
            <p class="mb-2 text-sm text-muted">Il riepilogo dell'anno per la dichiarazione dei redditi, in PDF.</p>
            <p class="flex flex-wrap gap-2"><a v-for="y in statementYears" :key="y" class="btn btn-secondary" :href="`/area/attestazione/${y}.pdf`" target="_blank" rel="noopener">Anno {{ y }}</a></p>
        </section>
        <section class="card p-4 sm:p-5" aria-labelledby="r">
            <h2 id="r" class="mb-3 text-lg font-bold">Ricevute</h2>
            <p v-if="!receipts.length" class="text-sm text-muted">Nessuna ricevuta.</p>
            <ul class="divide-y divide-line text-sm">
                <li v-for="r in receipts" :key="r.id" class="flex flex-wrap items-center gap-3 py-3">
                    <a :href="`/area/ricevute/${r.id}.pdf`" target="_blank" class="font-semibold text-accent hover:underline">Ricevuta n. {{ r.number }}</a>
                    <span class="text-muted">{{ r.date }}</span>
                    <span class="min-w-0 flex-1 truncate text-muted">{{ r.description }}</span>
                    <span class="font-semibold tabular-nums">{{ r.total_label }}</span>
                </li>
            </ul>
        </section>
    </MemberLayout>
</template>
