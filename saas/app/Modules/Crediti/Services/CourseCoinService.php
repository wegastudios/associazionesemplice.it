<?php

declare(strict_types=1);

namespace App\Modules\Crediti\Services;

use App\Modules\Attivita\Contracts\Activities;
use App\Modules\Attivita\Contracts\EnrollmentClosed;
use App\Modules\Audit\Contracts\AuditLog;
use App\Modules\Contabilita\Contracts\Expense;
use App\Modules\Contabilita\Contracts\FundRules;
use App\Modules\Contabilita\Contracts\Funds;
use App\Modules\Contabilita\Contracts\FundShare;
use App\Modules\Contabilita\Contracts\Ledger;
use App\Modules\Contabilita\Contracts\LedgerError;
use App\Modules\Contabilita\Contracts\Money;
use App\Modules\Contabilita\Contracts\PaymentMethod;
use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Core\Contracts\OrgSettings;
use App\Modules\Crediti\Contracts\CourseCoins;
use App\Modules\Crediti\Contracts\CreditError;
use App\Modules\Crediti\Contracts\LessonCancelledCoins;
use App\Modules\Soci\Contracts\People;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Throwable;

/**
 * Mese di un corso pagato nella moneta interna (dal plugin, CourseCoins): per intero, niente misto con gli euro; il mese
 * risulta pagato e in prima nota non si scrive nulla (l'entrata è la vendita dei pacchetti). Costo = prezzo in moneta del
 * corso in proporzione al dovuto del mese, mai sotto 1.
 *
 * Tre scelte dell'associazione, accese di partenza (spegnerle vale da lì in poi): (a) pagare il mese in moneta,
 * (b) restituire in moneta (passo D6), (c) il genitore paga per il figlio minorenne. Chi può pagare: per sé, per il mese di
 * un altro socio di cui è il pagante, e con (c) per il figlio minorenne (decisione D3 dell'Audit: mai per gli ospiti).
 */
final readonly class CourseCoinService implements CourseCoins, LessonCancelledCoins
{
    public const MONTHS = 'crediti.course_months';

    public const REFUND_IN_COINS = 'crediti.refund_in_coins';

    public const FOR_MINORS = 'crediti.for_minors';

    /** Minuti in cui un pagamento online aperto sullo stesso mese blocca il pagamento in moneta. */
    private const CHECKOUT_MINUTES = 30;

    public function __construct(
        private DatabaseManager $db,
        private OrgContext $context,
        private OrgSettings $settings,
        private CreditService $credits,
        private Activities $activities,
        private People $people,
        private AuditLog $audit,
        private Ledger $ledger,
    ) {}

    /** Una delle tre scelte (accesa se non è mai stata salvata). */
    public function on(string $key): bool
    {
        return $this->settings->get($key) !== false;
    }

    /**
     * La bozza del regolamento della moneta, con il nome e le scelte di adesso (dal plugin, CourseCoins::rules_draft): un
     * testo di partenza da adattare e far approvare; il programma non lo pubblica.
     */
    public function rulesDraft(): string
    {
        $m = $this->credits->coinName()->plural;
        $months = $this->on(self::MONTHS);
        $n = $months ? 8 : 5;
        $lines = ['Regolamento '.$m.' (bozza da adattare)', '',
            '1. Che cosa sono. '.$m.' è la moneta interna dell\'associazione. Si acquistano a pacchetti dall\'area soci o in segreteria; quanto si versa è un contributo per le attività dell\'associazione. '.$m.' non sono denaro: i soci non possono convertirli in euro né cederli ad altri.',
            '2. Chi li usa. Solo i soci con la tessera valida.',
            '3. Dove si spendono. Nelle attività e nelle risorse che li accettano, al costo indicato.'];
        if ($months) {
            $lines[] = '4. Corsi. Il mese di un corso che indica un costo in '.$m.' si può pagare in '.$m.', per intero: un mese non si paga in parte in euro e in parte in '.$m.'.';
            $lines[] = '5. Figli minorenni. '.($this->on(self::FOR_MINORS)
                ? 'Il genitore o tutore socio può pagare in '.$m.' i mesi del figlio minorenne.'
                : 'Ognuno paga in '.$m.' solo per sé: i mesi dei figli minorenni si pagano in euro.');
            $lines[] = '6. Lezioni annullate e iscrizioni cancellate. '.($this->on(self::REFUND_IN_COINS)
                ? 'Se l\'associazione annulla una lezione di un mese pagato in '.$m.', o se l\'iscrizione viene cancellata prima che il mese cominci, '.$m.' di quella parte tornano sul saldo di chi li ha spesi.'
                : 'Se l\'iscrizione viene cancellata prima che il mese cominci, la segreteria restituisce in euro il valore di quel mese, pari al contributo del mese e non al prezzo del pacchetto. '.$m.' spesi non tornano sul saldo.');
            $lines[] = '7. Quota dell\'istruttore. Per i mesi pagati in '.$m.' la parte destinata all\'istruttore volontario si accantona in '.$m.'. L\'associazione la converte in euro, per il rimborso al volontario, oppure la accredita in '.$m.' al volontario, se è socio.';
        } else {
            $lines[] = '4. Corsi. I mesi dei corsi si pagano in euro: '.$m.' non si usano per i corsi.';
        }
        // Segue la scelta «a fine anno sociale» (testi del plugin, CourseCoins::rules_draft).
        $lines[] = $n.'. Saldo e scadenza. Il saldo si vede nell\'area soci. '.($this->credits->expirySince() !== null
            ? $m.' non usati scadono alla fine dell\'anno sociale. Un mese prima l\'associazione avvisa chi ha un saldo. La segreteria può riattivare '.$m.' scaduti, con un motivo: tornano disponibili come nuovi, senza un nuovo pagamento.'
            : $m.' non scadono: restano disponibili anche negli anni sociali successivi.')
            .' Ai soci non si convertono in denaro: l\'associazione converte in euro solo la quota dell\'istruttore. [Da completare: cosa succede al saldo di chi lascia l\'associazione.]';
        $lines[] = ($n + 1).'. Modifiche. Il consiglio direttivo può cambiare queste regole; le modifiche valgono da quando sono comunicate ai soci e non toccano quanto già pagato.';

        return implode("\n", $lines);
    }

    /** Salva le tre scelte dell'associazione: valgono da adesso, quanto è già stato pagato non cambia. */
    public function saveRules(bool $months, bool $refundInCoins, bool $forMinors): void
    {
        $this->settings->set(self::MONTHS, $months);
        $this->settings->set(self::REFUND_IN_COINS, $refundInCoins);
        $this->settings->set(self::FOR_MINORS, $forMinors);
        $this->audit->record('credits.rules', null, null, ['months' => $months, 'refund_in_coins' => $refundInCoins, 'for_minors' => $forMinors]);
    }

    /** Il costo in moneta di un mese: prezzo del corso × dovuto del mese / quota intera, arrotondato, almeno 1. */
    public static function price(int $creditPrice, int $due, int $fee): int
    {
        if ($creditPrice < 1 || $due <= 0 || $fee <= 0) {
            return 0;
        }

        return max(1, (int) round($creditPrice * $due / $fee));
    }

    /**
     * I mesi che $payerId può pagare in moneta ora, per sé e per le schede che gestisce (area soci), con il costo.
     *
     * @param  list<string>  $personIds
     * @return list<array{activity_id: string, activity: string, person_id: string, person: string, month: string, due: int, credits: int}>
     */
    public function payable(array $personIds, string $payerId): array
    {
        if (! $this->credits->enabled() || ! $this->on(self::MONTHS)) {
            return [];
        }
        $out = [];
        foreach ($this->activities->coinMonths($personIds, $payerId) as $m) {
            if ($this->mayPay($m['person_id'], $payerId, $m['payer']) === null) {
                $out[] = ['activity_id' => $m['activity_id'], 'activity' => $m['activity'], 'person_id' => $m['person_id'], 'person' => $m['person'], 'month' => $m['month'],
                    'due' => $m['due'], 'credits' => self::price($m['credit_price'], $m['due'], $m['fee'])];
            }
        }

        return $out;
    }

    /** Paga il mese in moneta. Restituisce le unità spese. @throws CreditError */
    public function pay(string $activityId, string $personId, string $month, string $payerId, ?string $userId): int
    {
        $name = $this->credits->coinName();
        if (! $this->credits->enabled()) {
            throw new CreditError('Questo corso non si paga in '.$name->plural.'.');
        }
        if (! $this->on(self::MONTHS)) {
            throw new CreditError('L\'associazione non accetta più il pagamento dei mesi dei corsi in '.$name->plural.': si paga in euro.');
        }
        $m = $this->activities->coinMonth($activityId, $personId, $month);
        if ($m === null) {
            if ($this->paidRow($activityId, $personId, $month) !== null) {
                throw new CreditError('Questo mese è già pagato in '.$name->plural.'.');
            }
            throw new CreditError('Mese del corso non trovato.');
        }
        $why = $this->mayPay($personId, $payerId, $m['payer']);
        if ($why !== null) {
            throw new CreditError($why);
        }
        if ($m['due'] <= 0) {
            throw new CreditError('Per questo mese non c\'è nulla da pagare.');
        }
        if ($m['euro_paid'] > 0) {
            throw new CreditError('Questo mese è già pagato in parte in euro: si completa in euro, non in '.$name->plural.'.');
        }
        $this->assertYearOpen($month);
        if ($this->onlineOpen($activityId, $personId, $month)) {
            throw new CreditError('Per questo mese c\'è un pagamento online appena aperto: finiscilo o aspetta 30 minuti prima di pagare in '.$name->plural.'.');
        }
        if ($this->connection()->table('app.course_coin_payments')->where('activity_id', $activityId)->where('person_id', $personId)->where('month', $month)
            ->where('eur_due', '>', 0)->whereNull('eur_tx')->exists()) {
            throw new CreditError('Per questo mese la segreteria deve ancora restituire in euro un pagamento precedente: prima si registra la restituzione.');
        }
        $credits = self::price($m['credit_price'], $m['due'], $m['fee']);
        $org = $this->context->require()->id;
        $this->connection()->transaction(function () use ($org, $activityId, $personId, $month, $payerId, $userId, $credits, $m): void {
            // Come gli incassi: prima il corso, poi la persona (il blocco della persona lo prende la spesa).
            $this->connection()->select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ['coins-course:'.$org.':'.$activityId]);
            if ($this->paidRow($activityId, $personId, $month) !== null) {
                throw new CreditError('Questo mese è già pagato in '.$this->credits->coinName()->plural.'.');
            }
            $entry = $this->credits->spend($payerId, $credits, $m['activity'].' — '.self::monthLabel($month), 'course_month', $activityId);
            $this->connection()->table('app.course_coin_payments')->where('activity_id', $activityId)->where('person_id', $personId)->where('month', $month)->delete();
            $paymentId = Str::uuid7()->toString();
            $this->connection()->table('app.course_coin_payments')->insert([
                'org_id' => $org, 'id' => $paymentId, 'activity_id' => $activityId, 'person_id' => $personId, 'payer_id' => $payerId,
                'month' => $month, 'credits' => $credits, 'cents' => $m['due'], 'entry_id' => $entry, 'created_by' => $userId,
            ]);
            $this->shareToFund($paymentId, $activityId, $credits, $m['due'], $m['activity']);
        });
        $this->audit->record('course.paid_in_coins', 'app.activities', $activityId, ['person_id' => $personId, 'month' => $month, 'credits' => $credits]);
        $this->mail($payerId, $m['activity'], $month, $personId !== $payerId ? $m['person'] : null, $credits);

        return $credits;
    }

    /**
     * Iscrizione chiusa (anche il ritiro dell'altro socio): i mesi pagati in moneta dopo l'ultimo mese dovuto non si devono
     * più. Con la restituzione in moneta accesa (b) tornano sul saldo di chi li ha spesi; spenta, la moneta non torna e la
     * segreteria restituisce in euro il dovuto del mese («Da restituire in euro»).
     */
    public function enrollmentClosed(EnrollmentClosed $e): void
    {
        $rows = $this->connection()->table('app.course_coin_payments')->where('activity_id', $e->activityId)->where('person_id', $e->personId)
            ->where('month', '>', $e->lastMonth)->where('status', 'paid')->where('credits', '>', 0)->get(['id', 'payer_id', 'month', 'credits', 'cents', 'fund_entry_id', 'fund_coins']);
        if ($rows->isEmpty()) {
            return;
        }
        $name = $this->credits->coinName();
        $activity = $this->activityName($e->activityId);
        $inCoins = $this->on(self::REFUND_IN_COINS);
        foreach ($rows as $r) {
            $v = get_object_vars($r);
            $id = is_string($v['id'] ?? null) ? $v['id'] : '';
            $payer = is_string($v['payer_id'] ?? null) ? $v['payer_id'] : '';
            $month = is_string($v['month'] ?? null) ? $v['month'] : '';
            $credits = is_numeric($v['credits'] ?? null) ? (int) $v['credits'] : 0;
            $cents = is_numeric($v['cents'] ?? null) ? (int) $v['cents'] : 0;
            $fundEntry = is_string($v['fund_entry_id'] ?? null) ? $v['fund_entry_id'] : null;
            $fundCoins = is_numeric($v['fund_coins'] ?? null) ? (int) $v['fund_coins'] : 0;
            $mm = substr($month, 5, 2).'/'.substr($month, 0, 4);
            try {
                $done = $this->connection()->transaction(function () use ($id, $payer, $month, $credits, $cents, $inCoins, $fundEntry, $fundCoins, $name): bool {
                    // Una volta sola: la riga passa da «pagato» a «restituito» prima del riaccredito.
                    if ($this->connection()->table('app.course_coin_payments')->where('id', $id)->where('status', 'paid')
                        ->update(['status' => 'refunded', 'refunded_at' => now(), 'cents' => 0] + ($inCoins ? ['credits' => 0] : ['eur_due' => $cents])) !== 1) {
                        return false;
                    }
                    if ($inCoins) {
                        $this->credits->refund($payer, $credits, 'Iscrizione cancellata ('.$month.')', 'course_month', null);
                    }
                    // La quota del referente di quel mese cade con il mese (E5/E6).
                    $this->takeFundCoins($id, $fundEntry, $fundCoins, $fundCoins, 'iscrizione cancellata (mese pagato in '.$name->plural.')');

                    return true;
                });
            } catch (CreditError $err) {
                // Il riaccredito non è riuscito (per esempio non è più socio): la riga resta pagata, va in Bacheca e la segreteria rettifica a mano.
                report($err);
                $this->connection()->table('app.course_coin_payments')->where('id', $id)->update(['refund_failed_at' => now()]);

                continue;
            }
            if (! $done) {
                continue;
            }
            $this->audit->record($inCoins ? 'credits.refunded' : 'course.coins_refund_eur_due', 'app.activities', $e->activityId, ['person_id' => $e->personId, 'month' => $month]);
            $this->notify($payer, 'Iscrizione cancellata: '.$activity, $inCoins
                ? 'per «'.$activity.'», mese '.$mm.', ti tornano '.$name->n($credits).' (iscrizione cancellata).'
                : 'per «'.$activity.'», mese '.$mm.', pagato in '.$name->plural.': la moneta non torna sul saldo, ti verranno restituiti '.Money::format($cents).' (iscrizione cancellata). La segreteria ti contatterà.');
        }
    }

    /**
     * Lezione annullata in un mese pagato in moneta (C7): con la restituzione in moneta accesa torna la quota della lezione
     * (unità × prezzo della lezione / dovuto pagato, arrotondato, non oltre le unità rimaste) e il mese pagato scende del
     * prezzo della lezione; spenta, nulla torna in moneta e Attivita crea l'importo a favore in euro.
     */
    public function lessonCancelled(string $activityId, string $personId, string $month, int $priceCents, string $date): ?string
    {
        if (! $this->on(self::REFUND_IN_COINS) || $priceCents <= 0) {
            return null;
        }
        $row = $this->paidRow($activityId, $personId, $month);
        $v = $row === null ? [] : get_object_vars($row);
        $id = is_string($v['id'] ?? null) ? $v['id'] : '';
        $payer = is_string($v['payer_id'] ?? null) ? $v['payer_id'] : '';
        $credits = is_numeric($v['credits'] ?? null) ? (int) $v['credits'] : 0;
        $cents = is_numeric($v['cents'] ?? null) ? (int) $v['cents'] : 0;
        if ($id === '' || $credits <= 0 || $cents <= 0) {
            return null;
        }
        $back = min($credits, (int) round($credits * min($priceCents, $cents) / $cents));
        $name = $this->credits->coinName();
        $activity = $this->activityName($activityId);
        // Quota del referente in moneta (E5/E6): si riprende in proporzione, mai oltre quella accantonata.
        $fundEntry = is_string($v['fund_entry_id'] ?? null) ? $v['fund_entry_id'] : null;
        $fundCoins = is_numeric($v['fund_coins'] ?? null) ? (int) $v['fund_coins'] : 0;
        $fundBack = min($fundCoins, (int) round($fundCoins * min($priceCents, $cents) / $cents));
        try {
            $this->connection()->transaction(function () use ($id, $payer, $credits, $cents, $back, $priceCents, $activity, $date, $fundEntry, $fundCoins, $fundBack, $name): void {
                $updated = $this->connection()->table('app.course_coin_payments')->where('id', $id)->where('credits', $credits)->where('cents', $cents)
                    ->update(['credits' => $credits - $back, 'cents' => max(0, $cents - $priceCents)]);
                if ($updated !== 1) {
                    throw new CreditError('Il pagamento in moneta è cambiato nel frattempo.');
                }
                if ($back > 0) {
                    $this->credits->refund($payer, $back, $activity.' — lezione annullata del '.date('d/m/Y', (int) strtotime($date)), 'course_month', null);
                }
                $this->takeFundCoins($id, $fundEntry, $fundCoins, $fundBack, 'lezione annullata (mese pagato in '.$name->plural.')');
            });
        } catch (CreditError $e) {
            report($e);

            return null; // non è tornata in moneta: nasce l'importo a favore in euro
        }
        $this->audit->record('credits.refunded', 'app.activities', $activityId, ['person_id' => $personId, 'month' => $month, 'credits' => $back, 'lesson' => $date]);
        if ($back > 0) {
            $this->notify($payer, 'Lezione annullata: '.$activity, 'la lezione di «'.$activity.'» del '.date('d/m/Y', (int) strtotime($date)).' è annullata: ti '.($back === 1 ? 'torna ' : 'tornano ').$name->n($back).', la quota di quella lezione nel mese pagato in '.$name->plural.'.');
        }

        return 'restituit'.($back === 1 ? 'o ' : 'i ').$name->n($back);
    }

    /**
     * Restituzioni in moneta non riuscite, da sistemare a mano (Bacheca e pagina della moneta).
     *
     * @return list<array{id: string, label: string}>
     */
    public function failedRefunds(): array
    {
        $out = [];
        foreach ($this->connection()->table('app.course_coin_payments as c')->join('app.activities as a', 'a.id', '=', 'c.activity_id')
            ->join('app.people as p', 'p.id', '=', 'c.payer_id')->whereNotNull('c.refund_failed_at')->where('c.status', 'paid')->orderBy('c.refund_failed_at')
            ->get(['c.id', 'a.name', 'c.month', 'c.credits', 'p.first_name', 'p.last_name']) as $r) {
            $v = get_object_vars($r);
            $s = static fn (string $k): string => is_string($v[$k] ?? null) ? $v[$k] : '';
            $out[] = ['id' => $s('id'), 'label' => $s('name').' · '.ucfirst(self::monthName($s('month'))).' · '.trim($s('first_name').' '.$s('last_name')).' · '
                .$this->credits->coinName()->n(is_numeric($v['credits'] ?? null) ? (int) $v['credits'] : 0)];
        }

        return $out;
    }

    /** La segreteria ha sistemato a mano la restituzione non riuscita: esce dalla Bacheca. */
    public function failedRefundHandled(string $id): void
    {
        $this->connection()->table('app.course_coin_payments')->where('id', $id)->update(['refund_failed_at' => null]);
        $this->audit->record('credits.refund_handled', 'app.course_coin_payments', $id, []);
    }

    /**
     * I mesi pagati in moneta e poi cancellati con la restituzione in moneta spenta: la segreteria restituisce gli euro.
     *
     * @return list<array{id: string, label: string, cents: int}>
     */
    public function euroToReturn(): array
    {
        $out = [];
        foreach ($this->connection()->table('app.course_coin_payments as c')->join('app.activities as a', 'a.id', '=', 'c.activity_id')
            ->join('app.people as p', 'p.id', '=', 'c.person_id')->leftJoin('app.people as q', 'q.id', '=', 'c.payer_id')
            ->where('c.eur_due', '>', 0)->whereNull('c.eur_tx')->orderBy('c.refunded_at')
            ->get(['c.id', 'a.name', 'c.month', 'p.first_name', 'p.last_name', 'c.person_id', 'c.payer_id', 'q.first_name as payer_first', 'q.last_name as payer_last', 'c.eur_due']) as $r) {
            $v = get_object_vars($r);
            $s = static fn (string $k): string => is_string($v[$k] ?? null) ? $v[$k] : '';
            $who = trim($s('first_name').' '.$s('last_name'));
            $by = $s('payer_id') !== $s('person_id') ? ' (pagato da '.trim($s('payer_first').' '.$s('payer_last')).')' : '';
            $cents = is_numeric($v['eur_due'] ?? null) ? (int) $v['eur_due'] : 0;
            $out[] = ['id' => $s('id'), 'label' => $s('name').' · '.ucfirst(self::monthName($s('month'))).' · '.$who.$by.' · '.Money::format($cents), 'cents' => $cents];
        }

        return $out;
    }

    /** La segreteria restituisce in euro: un'uscita in prima nota sul conto e alla data scelti, legata al corso. Restituisce i centesimi. */
    public function returnEuro(string $id, string $accountId, string $date, ?string $method): int
    {
        $name = $this->credits->coinName();

        return $this->connection()->transaction(function () use ($id, $accountId, $date, $method, $name): int {
            $row = $this->connection()->table('app.course_coin_payments as c')->join('app.activities as a', 'a.id', '=', 'c.activity_id')
                ->join('app.people as p', 'p.id', '=', 'c.person_id')->where('c.id', $id)->where('c.eur_due', '>', 0)->whereNull('c.eur_tx')
                ->lockForUpdate()->first(['c.activity_id', 'c.month', 'c.person_id', 'c.payer_id', 'c.eur_due', 'a.name', 'p.first_name', 'p.last_name']);
            if ($row === null) {
                throw new CreditError('Per questo mese non resta niente da restituire in euro.');
            }
            $v = get_object_vars($row);
            $s = static fn (string $k): string => is_string($v[$k] ?? null) ? $v[$k] : '';
            $cents = is_numeric($v['eur_due'] ?? null) ? (int) $v['eur_due'] : 0;
            $mm = substr($s('month'), 5, 2).'/'.substr($s('month'), 0, 4);
            // Storno dell'entrata (decisione del titolare 1/12/2026), come nel plugin: la voce dell'ultimo incasso della persona
            // per il corso, nel mese o in generale; senza incassi in euro «Contributo attività / corso».
            $category = $this->ledger->reversalCategoryFor($s('activity_id'), $s('person_id'), $s('month'));
            try {
                $tx = $this->ledger->recordExpense(new Expense($date, $accountId, $category, $cents, $method !== null && $method !== '' ? PaymentMethod::from($method) : null,
                    'Storno: mese '.$mm.' di '.$s('name').' pagato in '.$name->plural.' ('.trim($s('first_name').' '.$s('last_name')).')', $s('payer_id'), null, null, $s('activity_id'), reversal: true));
            } catch (LedgerError $e) {
                throw new CreditError($e->getMessage(), 0, $e);
            }
            $this->connection()->table('app.course_coin_payments')->where('id', $id)->update(['eur_tx' => $tx]);
            $this->audit->record('course.coins_refunded_eur', 'app.activities', $s('activity_id'), ['month' => $s('month'), 'cents' => $cents]);

            return $cents;
        });
    }

    /**
     * La quota del referente di un mese pagato in moneta va nel suo fondo in moneta, mai in euro (consulenti 27/11, passo E6):
     * unità = min(costo, arrotondato(costo × quota in euro del dovuto / dovuto)).
     */
    private function shareToFund(string $paymentId, string $activityId, int $credits, int $due, string $activity): void
    {
        $funds = app(Funds::class);
        if (! $funds->enabled() || $due <= 0 || ! app()->bound(FundRules::class)) {
            return;
        }
        $rule = app(FundRules::class)->ruleFor($activityId);
        if ($rule === null) {
            return;
        }
        $coins = min($credits, (int) round($credits * FundShare::cents($rule['mode'], $rule['value'], $due) / $due));
        if ($coins <= 0) {
            return;
        }
        $entry = $funds->shareCoins($funds->openFor($activityId, $rule['name'], $rule['person_id']), $coins, now('Europe/Rome')->toDateString(),
            'Mensilità di «'.$activity.'» pagata in '.$this->credits->coinName()->plural);
        $this->connection()->table('app.course_coin_payments')->where('id', $paymentId)->update(['fund_entry_id' => $entry, 'fund_coins' => $coins]);
    }

    /** Riprende dal fondo del referente $take unità della quota accantonata per il mese pagato (mai oltre quelle che ci sono). */
    private function takeFundCoins(string $paymentId, ?string $fundEntry, int $fundCoins, int $take, string $why): void
    {
        $funds = app(Funds::class);
        if ($fundEntry === null || $take <= 0 || ! $funds->enabled()) {
            return;
        }
        $fund = $funds->fundOfEntry($fundEntry);
        if ($fund === null) {
            return;
        }
        $taken = $funds->takeBackCoins($fund, $take, now('Europe/Rome')->toDateString(), 'Annullo dell\'accantonamento: '.$why);
        $this->connection()->table('app.course_coin_payments')->where('id', $paymentId)->update(['fund_coins' => max(0, $fundCoins - $taken)]);
    }

    private function activityName(string $id): string
    {
        $n = $this->connection()->table('app.activities')->where('id', $id)->value('name');

        return is_string($n) ? $n : '';
    }

    private static function monthName(string $ym): string
    {
        $names = ['gennaio', 'febbraio', 'marzo', 'aprile', 'maggio', 'giugno', 'luglio', 'agosto', 'settembre', 'ottobre', 'novembre', 'dicembre'];

        return ($names[(int) substr($ym, 5, 2) - 1] ?? '').' '.substr($ym, 0, 4);
    }

    private function notify(string $personId, string $subject, string $line): void
    {
        try {
            $p = $this->connection()->table('app.people')->where('id', $personId)->first(['first_name', 'email']);
            $v = $p === null ? [] : get_object_vars($p);
            $email = is_string($v['email'] ?? null) ? $v['email'] : '';
            if (filter_var($email, FILTER_VALIDATE_EMAIL) !== false) {
                Notification::route('mail', $email)->notify(new CoinMail($subject, 'Ciao '.(is_string($v['first_name'] ?? null) ? $v['first_name'] : '').',', [$line]));
            }
        } catch (Throwable $e) {
            report($e);
        }
    }

    /** Null se $payerId può pagare il mese di $personId, altrimenti il motivo. */
    private function mayPay(string $personId, string $payerId, ?string $monthPayer): ?string
    {
        if ($monthPayer !== null) {
            return $monthPayer === $payerId ? null : $this->notAllowed();
        }
        if ($personId === $payerId) {
            return null;
        }
        if ($this->on(self::FOR_MINORS)) {
            $card = $this->people->card($personId);
            $birth = $card['birth_date'] ?? null;
            $minor = is_string($birth) && $birth !== '' && strtotime($birth.' +18 years') > time();
            foreach ($minor ? $this->people->guardians($personId) : [] as $g) {
                if ($g['id'] === $payerId) {
                    return null;
                }
            }
        }

        return $this->notAllowed();
    }

    private function notAllowed(): string
    {
        $name = $this->credits->coinName()->plural;

        return $this->on(self::FOR_MINORS)
            ? 'Si paga in '.$name.' per sé, per un figlio minorenne (con la data di nascita in anagrafica) di cui si risulta genitore o per il mese di un altro socio che si è iscritto e che si paga.'
            : 'Si paga in '.$name.' per sé o per il mese di un altro socio che si è iscritto e che si paga.';
    }

    private function paidRow(string $activityId, string $personId, string $month): ?object
    {
        return $this->connection()->table('app.course_coin_payments')->where('activity_id', $activityId)->where('person_id', $personId)->where('month', $month)
            ->where('status', 'paid')->where('credits', '>', 0)->first();
    }

    /** Il mese sta in un anno fiscale chiuso: non si cambia (annualità chiusa fotografata). */
    private function assertYearOpen(string $month): void
    {
        $day = $month.'-01';
        $year = $this->connection()->table('app.fiscal_years')->where('status', 'closed')->where('starts_on', '<=', $day)->where('ends_on', '>=', $day)->value('year');
        if (is_numeric($year)) {
            throw new CreditError('L\'anno fiscale '.$year.' è chiuso: questo mese non si paga più. Per correggerlo riapri l\'anno dal Rendiconto.');
        }
    }

    /** Un pagamento online aperto negli ultimi 30 minuti sullo stesso mese (voce m:{corso}:{persona}:{mese}). */
    private function onlineOpen(string $activityId, string $personId, string $month): bool
    {
        $key = 'm:'.$activityId.':'.$personId.':'.$month;

        return $this->connection()->table('app.online_payments')->whereIn('status', ['created', 'pending'])
            ->where('created_at', '>', now()->subMinutes(self::CHECKOUT_MINUTES))->whereRaw('items::text LIKE ?', ['%"'.$key.'"%'])->exists();
    }

    private function mail(string $payerId, string $activity, string $month, ?string $for, int $credits): void
    {
        try {
            $p = $this->connection()->table('app.people')->where('id', $payerId)->first(['first_name', 'email']);
            $v = $p === null ? [] : get_object_vars($p);
            $email = is_string($v['email'] ?? null) ? $v['email'] : '';
            if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
                return;
            }
            $name = $this->credits->coinName();
            $mm = substr($month, 5, 2).'/'.substr($month, 0, 4);
            Notification::route('mail', $email)->notify(new CoinMail('Mese pagato in '.$name->plural.': '.$activity,
                'Ciao '.(is_string($v['first_name'] ?? null) ? $v['first_name'] : '').',',
                ['il mese '.$mm.' di «'.$activity.'»'.($for !== null ? ' per '.$for : '').' è pagato con '.$name->n($credits).'. Ti restano '.$name->n($this->credits->balance($payerId)).'.']));
        } catch (Throwable $e) {
            report($e); // il mese è pagato: un errore di posta non lo annulla
        }
    }

    private function connection(): ConnectionInterface
    {
        return $this->db->connection($this->context->require()->connection);
    }

    /** «dicembre 2026» per le note dei movimenti (giro sulla demo, 1/12/2026: si leggeva «2026-12»). */
    private static function monthLabel(string $ym): string
    {
        $names = ['gennaio', 'febbraio', 'marzo', 'aprile', 'maggio', 'giugno', 'luglio', 'agosto', 'settembre', 'ottobre', 'novembre', 'dicembre'];

        return $names[(int) substr($ym, 5, 2) - 1].' '.substr($ym, 0, 4);
    }
}
