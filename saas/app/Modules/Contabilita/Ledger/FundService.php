<?php

declare(strict_types=1);

namespace App\Modules\Contabilita\Ledger;

use App\Modules\Audit\Contracts\AuditLog;
use App\Modules\Contabilita\Contracts\CategoryKind;
use App\Modules\Contabilita\Contracts\Expense;
use App\Modules\Contabilita\Contracts\Funds;
use App\Modules\Contabilita\Contracts\Ledger;
use App\Modules\Contabilita\Contracts\LedgerError;
use App\Modules\Contabilita\Contracts\Money;
use App\Modules\Contabilita\Contracts\PaymentMethod;
use App\Modules\Contabilita\Contracts\TransactionVoided;
use App\Modules\Contabilita\Fiscal\ContabilitaFiscalRules;
use App\Modules\Contabilita\Rules\FundYears;
use App\Modules\Core\Contracts\AddOns;
use App\Modules\Core\Contracts\Feature;
use App\Modules\Core\Contracts\FiscalRules;
use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Core\Contracts\OrgSettings;
use App\Modules\Crediti\Contracts\CreditError;
use App\Modules\Crediti\Contracts\Credits;
use App\Modules\Soci\Contracts\MemberType;
use App\Modules\Soci\Contracts\PersonDeleted;
use Illuminate\Contracts\Auth\Factory as Auth;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Str;

/**
 * Fondi per i rimborsi ai volontari (dal plugin, FundService, passo E1). Saldo = accantonato − liberato − liquidato, senza
 * le voci collegate a un incasso stornato. Le voci non si modificano: ogni operazione è una voce nuova, datata, e in un
 * anno fiscale chiuso non si scrive (lo controlla anche il database). La moneta interna (colonna coins) non entra mai nei
 * saldi in euro né nella disponibilità reale.
 *
 * @phpstan-import-type Row from FundYears
 *
 * @phpstan-type Fund array{id: string, name: string, activity_id: string|null, person_id: string|null, created_at: string, closed_at: string|null, cents: int, coins: int}
 */
final readonly class FundService implements Funds
{
    public function __construct(
        private DatabaseManager $db,
        private OrgContext $context,
        private FiscalYearService $years,
        private AuditLog $audit,
        private Auth $auth,
        private Ledger $ledger,
        private OrgSettings $settings,
        private AddOns $features,
        private FiscalRules $rules,
    ) {}

    public function enabled(): bool
    {
        return $this->features->enabled(Feature::Funds);
    }

    /**
     * I fondi, aperti per primi, con i saldi.
     *
     * @return list<Fund>
     */
    public function all(bool $withClosed = false): array
    {
        $q = $this->connection()->table('app.funds');
        if (! $withClosed) {
            $q->whereNull('closed_at');
        }
        $balances = $this->balances();
        $out = [];
        foreach ($q->orderByRaw('closed_at IS NOT NULL')->orderBy('name')->get(['id', 'name', 'activity_id', 'person_id', 'created_at', 'closed_at']) as $r) {
            $v = get_object_vars($r);
            $s = static fn (string $k): ?string => is_string($v[$k] ?? null) ? $v[$k] : null;
            $id = (string) $s('id');
            $out[] = ['id' => $id, 'name' => (string) $s('name'), 'activity_id' => $s('activity_id'), 'person_id' => $s('person_id'), 'created_at' => (string) $s('created_at'),
                'closed_at' => $s('closed_at'), 'cents' => $balances[$id]['cents'] ?? 0, 'coins' => $balances[$id]['coins'] ?? 0];
        }

        return $out;
    }

    /** @return Fund|null */
    public function get(string $fundId): ?array
    {
        foreach ($this->all(true) as $f) {
            if ($f['id'] === $fundId) {
                return $f;
            }
        }

        return null;
    }

    /**
     * Persona eliminata (dal plugin, Privacy::scrub_copies): nel nome dei fondi a lei intestati il suo nome diventa
     * «[anonimizzato]». Il fondo, i saldi e le voci restano.
     */
    public function onPersonDeleted(PersonDeleted $event): void
    {
        $parts = preg_split('/\s+/u', trim($event->fullName)) ?: [];
        $names = array_values(array_unique(array_filter([implode(' ', $parts), implode(' ', array_reverse($parts))], static fn (string $n): bool => $n !== '')));
        foreach ($names as $name) {
            $this->connection()->update("UPDATE app.funds SET name = replace(name, ?, '[anonimizzato]') WHERE person_id = ? AND strpos(name, ?) > 0", [$name, $event->personId, $name]);
        }
    }

    public function openFor(string $activityId, string $name, ?string $personId): string
    {
        $open = $this->openId($activityId);
        if ($open !== null) {
            return $open;
        }
        try {
            return $this->create($name, $activityId, $personId, 0, null);
        } catch (UniqueConstraintViolationException) {
            // Due incassi insieme: l'altro l'ha appena creato.
            return $this->openId($activityId) ?? throw new LedgerError('Fondo dell\'attività non trovato.');
        }
    }

    /** Il fondo aperto dell'attività, se c'è. */
    public function openId(string $activityId): ?string
    {
        $id = $this->connection()->table('app.funds')->where('activity_id', $activityId)->whereNull('closed_at')->value('id');

        return is_string($id) ? $id : null;
    }

    public function openList(): array
    {
        return array_map(static fn (array $f): array => ['id' => $f['id'], 'name' => $f['name'], 'cents' => $f['cents']], $this->all());
    }

    public function createNamed(string $name): string
    {
        return $this->create($name, null, null, 0, null);
    }

    public function isOpen(string $fundId): bool
    {
        return $this->connection()->table('app.funds')->where('id', $fundId)->whereNull('closed_at')->exists();
    }

    /**
     * Fondo nuovo, con una somma iniziale facoltativa alla data $date (oggi se null).
     *
     * @param  array<string, string>  $origin  nel registro: da dove nasce (per esempio il fondo liquidato di una riattivazione)
     */
    public function create(string $name, ?string $activityId, ?string $personId, int $initialCents, ?string $date, array $origin = []): string
    {
        $name = trim(mb_substr($name, 0, 200));
        if ($name === '') {
            throw new LedgerError('Dai un nome al fondo.');
        }
        if ($initialCents < 0) {
            throw new LedgerError('L\'importo non può essere negativo.');
        }
        if ($personId !== null && ! $this->connection()->table('app.people')->where('id', $personId)->exists()) {
            throw new LedgerError('Persona non trovata.');
        }

        return $this->connection()->transaction(function () use ($name, $activityId, $personId, $initialCents, $date, $origin): string {
            $id = Str::uuid7()->toString();
            $this->connection()->table('app.funds')->insert(['org_id' => $this->context->require()->id, 'id' => $id, 'name' => $name,
                'activity_id' => $activityId, 'person_id' => $personId, 'created_by' => $this->userId()]);
            if ($initialCents > 0) {
                $this->entry($id, 'share', $initialCents, 0, $date ?? $this->today(), null, 'Somma iniziale');
            }
            // Senza il nome: può contenere quello di una persona, e il registro non si modifica (decisione D4 di Audit).
            $this->audit->record('fund.created', 'app.funds', $id, ['cents' => $initialCents] + $origin);

            return $id;
        });
    }

    public function shareToFund(string $fundId, int $cents, string $date, ?string $txId, string $note): ?string
    {
        if ($cents <= 0) {
            return null;
        }
        $this->openFund($fundId);

        return $this->entry($fundId, 'share', $cents, 0, $date, $txId, $note);
    }

    /**
     * Accantonamento nel mese di competenza (regola dei fondi, decisione del titolare 4/12/2026: nel base i fondi seguono
     * la competenza). Un incasso di dicembre per una prenotazione o un mese di corso di gennaio si accantona il 1° gennaio:
     * a fine dicembre non è ancora vincolato. Il mese si guarda per primo: l'interruttore si legge solo per gli anticipi.
     * DA FAR CONTROLLARE AI CONSULENTI.
     */
    public function shareDate(string $date, ?string $month): string
    {
        // D32 (titolare 9/12/2026): impostabile dall'ente, competenza (mese dell'attività) o cassa (giorno dell'incasso).
        if ($month === null || preg_match('/^\d{4}-\d{2}$/', $month) !== 1 || $month <= substr($date, 0, 7) || ! $this->rule()
            || $this->rules->choice(ContabilitaFiscalRules::FUND_SHARE_DATE, $date) !== ContabilitaFiscalRules::FUND_SHARE_ACCRUAL) {
            return $date;
        }

        return $month.'-01';
    }

    public function takeBack(string $fundId, int $cents, string $date, string $note): int
    {
        if ($cents <= 0 || $this->connection()->table('app.funds')->where('id', $fundId)->whereNull('closed_at')->doesntExist()) {
            return 0;
        }

        return $this->connection()->transaction(function () use ($fundId, $cents, $date, $note): int {
            $this->lock($fundId);
            $take = min($cents, $this->balance($fundId));
            if ($take > 0) {
                $this->entry($fundId, 'release', $take, 0, $date, null, $note);
            }

            return $take;
        });
    }

    public function shareCoins(string $fundId, int $coins, string $date, string $note): ?string
    {
        if ($coins <= 0) {
            return null;
        }
        $this->openFund($fundId);

        return $this->entry($fundId, 'share', 0, $coins, $date, null, $note);
    }

    public function takeBackCoins(string $fundId, int $coins, string $date, string $note): int
    {
        if ($coins <= 0 || $this->connection()->table('app.funds')->where('id', $fundId)->whereNull('closed_at')->doesntExist()) {
            return 0;
        }

        return $this->connection()->transaction(function () use ($fundId, $coins, $date, $note): int {
            $this->lock($fundId);
            $take = min($coins, $this->coins($fundId));
            if ($take > 0) {
                $this->entry($fundId, 'release', 0, $take, $date, null, $note);
            }

            return $take;
        });
    }

    public function expireCoins(string $yearEnd, string $date, string $note): int
    {
        $n = 0;
        foreach ($this->all() as $f) {
            if ($f['coins'] <= 0) {
                continue;
            }
            $coins = $this->connection()->transaction(function () use ($f, $yearEnd, $date, $note): int {
                $this->lock($f['id']);
                if ($this->connection()->table('app.fund_entries')->where('fund_id', $f['id'])->where('kind', 'expire')->where('note', $note)->exists()) {
                    return 0;
                }
                // La moneta che c'era a fine anno sociale, mai più di quella di adesso.
                $coins = min($this->balances($f['id'], $yearEnd)[$f['id']]['coins'] ?? 0, $this->coins($f['id']));
                if ($coins > 0) {
                    $this->entry($f['id'], 'expire', 0, $coins, $date, null, $note);
                }

                return $coins;
            });
            if ($coins > 0) {
                $n++;
                $this->audit->record('fund.coins_expired', 'app.funds', $f['id'], ['coins' => $coins]);
            }
        }

        return $n;
    }

    /**
     * Le scadenze della moneta dei fondi ancora da riattivare (anche di fondi liquidati), le più recenti prima.
     *
     * @return list<array{id: string, fund: string, coins: int, note: string, date: string}>
     */
    public function expiredCoins(): array
    {
        $labels = [];
        foreach ($this->all(true) as $f) {
            $labels[$f['id']] = $this->label($f);
        }
        $out = [];
        foreach ($this->connection()->table('app.fund_entries as e')->where('e.kind', 'expire')
            ->whereNotExists(static fn (Builder $q): Builder => $q->from('app.fund_entries as r')->whereColumn('r.ref_entry_id', 'e.id'))
            ->orderByDesc('e.entry_date')->orderByDesc('e.created_at')->limit(200)->get(['e.id', 'e.fund_id', 'e.coins', 'e.note', 'e.entry_date']) as $r) {
            $v = get_object_vars($r);
            $fund = is_string($v['fund_id'] ?? null) ? $v['fund_id'] : '';
            $out[] = ['id' => is_string($v['id'] ?? null) ? $v['id'] : '', 'fund' => $labels[$fund] ?? '', 'coins' => is_numeric($v['coins'] ?? null) ? (int) $v['coins'] : 0,
                'note' => is_string($v['note'] ?? null) ? $v['note'] : '', 'date' => substr(is_string($v['entry_date'] ?? null) ? $v['entry_date'] : '', 0, 10)];
        }

        return $out;
    }

    /**
     * «Riattiva» la moneta scaduta di un fondo (dal plugin, CoinExpiry::revive_fund): una voce nuova alla data $date, legata
     * alla scadenza, con il motivo; tutta o in parte, una volta sola (in qualunque fondo). Niente incasso né prima nota. Se il
     * fondo è stato liquidato, la moneta va nel fondo aperto dello stesso referente e attività; se non c'è, in uno nuovo con
     * lo stesso nome (nel registro «fund.created» indica il fondo d'origine).
     *
     * @return string il fondo in cui è tornata la moneta
     */
    public function reviveCoins(string $entryId, int $coins, string $reason, string $date): string
    {
        $reason = trim($reason);
        if ($reason === '') {
            throw new LedgerError('Scrivi il motivo della riattivazione.');
        }
        $e = $this->connection()->table('app.fund_entries')->where('id', $entryId)->where('kind', 'expire')->first(['fund_id', 'coins', 'note']);
        $v = $e === null ? [] : get_object_vars($e);
        if (! is_string($v['fund_id'] ?? null) || ! is_numeric($v['coins'] ?? null)) {
            throw new LedgerError('Scadenza non trovata.');
        }
        $from = $v['fund_id'];
        $max = (int) $v['coins'];
        $note = is_string($v['note'] ?? null) ? $v['note'] : '';
        if ($this->revived($entryId)) {
            throw new LedgerError('Questa scadenza è già stata riattivata.');
        }
        if ($coins < 1 || $coins > $max) {
            throw new LedgerError('Puoi riattivare al massimo '.(app()->bound(Credits::class) ? app(Credits::class)->coinName()->n($max) : $max.' unità di moneta interna').'.');
        }

        $to = $this->connection()->transaction(function () use ($from, $entryId, $coins, $note, $reason, $date): string {
            $to = $this->fundForRevive($from);
            $this->lock($to);
            if ($this->revived($entryId)) {
                throw new LedgerError('Questa scadenza è già stata riattivata.');
            }
            $this->entry($to, 'revive', 0, $coins, $date, null, 'Riattivati da «'.$note.'» — motivo: '.$reason, $entryId, mb_substr($reason, 0, 190));

            return $to;
        });
        $this->audit->record('fund.coins_revived', 'app.funds', $to, ['entry' => $entryId, 'coins' => $coins, 'from_fund' => $from]);

        return $to;
    }

    private function revived(string $entryId): bool
    {
        return $this->connection()->table('app.fund_entries')->where('ref_entry_id', $entryId)->exists();
    }

    /** Dove torna la moneta riattivata: il fondo stesso se è aperto; liquidato, quello aperto dello stesso referente e attività, o uno nuovo. */
    private function fundForRevive(string $fundId): string
    {
        $f = $this->get($fundId) ?? throw new LedgerError('Fondo non trovato.');
        if ($f['closed_at'] === null) {
            return $fundId;
        }
        $open = $this->connection()->table('app.funds')->whereNull('closed_at')
            ->whereRaw('activity_id IS NOT DISTINCT FROM ?::uuid', [$f['activity_id']])->whereRaw('person_id IS NOT DISTINCT FROM ?::uuid', [$f['person_id']])
            ->orderBy('created_at')->value('id');
        if (is_string($open)) {
            return $open;
        }
        // Un solo fondo aperto per attività: se c'è già, ma di un altro referente, il fondo nuovo resta senza attività (il nome la ricorda).
        $activity = $f['activity_id'] !== null && $this->openId($f['activity_id']) === null ? $f['activity_id'] : null;

        return $this->create($f['name'], $activity, $f['person_id'], 0, null, ['from_fund' => $fundId]);
    }

    /**
     * «Converti <Moneta> in euro»: la segreteria scrive quanto vale in euro la quota; due voci, -N moneta e +X euro, con la
     * stessa nota. Poi si liquida in euro come sempre.
     */
    public function convertCoins(string $fundId, int $coins, int $cents, string $date, string $coinPlural): void
    {
        $this->openFund($fundId);
        $this->connection()->transaction(function () use ($fundId, $coins, $cents, $date, $coinPlural): void {
            $this->lock($fundId);
            $have = $this->coins($fundId);
            if ($coins < 1 || $coins > $have) {
                throw new LedgerError('Puoi convertire da 1 fino a '.$have.'.');
            }
            if ($cents <= 0) {
                throw new LedgerError('Indica in euro quanto vale la conversione.');
            }
            $note = 'Conversione '.$coinPlural.': '.$coins.' '.$coinPlural.' = '.Money::format($cents);
            $this->entry($fundId, 'release', 0, $coins, $date, null, $note);
            $this->entry($fundId, 'share', $cents, 0, $date, null, $note);
        });
        $this->audit->record('fund.coins_converted', 'app.funds', $fundId, ['coins' => $coins, 'cents' => $cents]);
    }

    /** «Accredita <Moneta> al volontario»: voce di liquidazione in moneta e accredito sul suo saldo, nella stessa operazione. */
    public function creditCoins(string $fundId, int $coins, string $date): void
    {
        $f = $this->get($fundId);
        if ($f === null || $f['closed_at'] !== null) {
            throw new LedgerError('Fondo non trovato o già chiuso.');
        }
        $credits = app(Credits::class);
        $name = $credits->coinName()->plural;
        if ($f['person_id'] === null) {
            throw new LedgerError('Il fondo non ha un volontario a cui accreditare.');
        }
        $type = $this->connection()->table('app.people')->where('id', $f['person_id'])->value('type');
        if (! is_string($type) || MemberType::tryFrom($type)?->isMember() !== true) {
            throw new LedgerError(ucfirst($name).' si accreditano solo a un volontario socio.');
        }
        $who = $this->personName($f['person_id']);
        $this->connection()->transaction(function () use ($f, $coins, $date, $credits, $who): void {
            $this->lock($f['id']);
            $have = $this->coins($f['id']);
            if ($coins < 1 || $coins > $have) {
                throw new LedgerError('Puoi accreditare da 1 fino a '.$have.'.');
            }
            $this->entry($f['id'], 'payout', 0, $coins, $date, null, 'Accreditati a '.$who);
            try {
                $credits->grant((string) $f['person_id'], $coins, 'Quota del fondo «'.$this->label($f).'»');
            } catch (CreditError $e) {
                throw new LedgerError($e->getMessage(), 0, $e);
            }
        });
        $this->audit->record('fund.coins_credited', 'app.funds', $f['id'], ['coins' => $coins]);
    }

    private function personName(string $personId): string
    {
        $p = $this->connection()->table('app.people')->where('id', $personId)->first(['first_name', 'last_name']);
        $v = $p === null ? [] : get_object_vars($p);

        return trim((is_string($v['first_name'] ?? null) ? $v['first_name'] : '').' '.(is_string($v['last_name'] ?? null) ? $v['last_name'] : ''));
    }

    /** «Accantona una somma»: aggiunge soldi al fondo. */
    public function deposit(string $fundId, int $cents, string $date, string $note = 'Somma accantonata'): void
    {
        if ($cents <= 0) {
            throw new LedgerError('Indica un importo maggiore di zero.');
        }
        $this->openFund($fundId);
        $this->entry($fundId, 'share', $cents, 0, $date, null, $note);
        $this->audit->record('fund.deposited', 'app.funds', $fundId, ['cents' => $cents]);
    }

    /** «Libera una parte del fondo»: torna nella disponibilità reale, senza muovere conti. */
    public function release(string $fundId, int $cents, string $date, string $note = 'Somma liberata'): void
    {
        $this->openFund($fundId);
        $this->connection()->transaction(function () use ($fundId, $cents, $date, $note): void {
            $this->lock($fundId);
            $balance = $this->balance($fundId);
            if ($cents <= 0 || $cents > $balance) {
                throw new LedgerError('Puoi liberare da zero fino a '.Money::format($balance).'.');
            }
            $this->entry($fundId, 'release', $cents, 0, $date, null, $note);
        });
        $this->audit->record('fund.released', 'app.funds', $fundId, ['cents' => $cents]);
    }

    /** Chi liquida un fondo intestato a sé: vietato, salvo questa opzione dell'ente (Audit, decisione 6). */
    public const SELF_SETTLE = 'contabilita.funds_self_settle';

    /**
     * «Chiudi il fondo e paga il rimborso»: un'uscita «Rimborso spese socio/volontario» di tutto il saldo (o spesa generale
     * se il fondo non ha una persona), poi la voce di liquidazione e la chiusura, tutto o niente. Senza documenti di spesa:
     * serve la conferma esplicita, che resta nel registro. Un fondo a zero si chiude senza uscita.
     *
     * @return int i centesimi pagati
     */
    public function settle(string $fundId, string $accountId, ?PaymentMethod $method, string $date, bool $confirmed, ?string $operatorEmail): int
    {
        $f = $this->get($fundId);
        if ($f === null || $f['closed_at'] !== null) {
            throw new LedgerError('Fondo non trovato o già chiuso.');
        }
        if ($f['coins'] > 0) {
            $name = app()->bound(Credits::class) ? app(Credits::class)->coinName()->plural : 'unità di moneta interna';
            throw new LedgerError('Nel fondo restano '.$f['coins'].' '.$name.': prima convertili in euro o accreditali al volontario, poi chiudi il fondo.');
        }
        if ($f['cents'] > 0 && ! $confirmed) {
            throw new LedgerError('Conferma di pagare il rimborso senza documenti di spesa allegati.');
        }
        // Regola provvisoria (Audit, 30/11/2026): l'operatore non paga un rimborso a una persona con la sua stessa email.
        // Le due email restano nel registro, così un cambio di email per aggirare il controllo resta tracciato.
        $volunteerEmail = null;
        if ($f['person_id'] !== null) {
            $mail = $this->connection()->table('app.people')->where('id', $f['person_id'])->value('email');
            $volunteerEmail = is_string($mail) && trim($mail) !== '' ? mb_strtolower(trim($mail)) : null;
        }
        $operatorEmail = $operatorEmail === null ? null : mb_strtolower(trim($operatorEmail));
        if ($volunteerEmail !== null && $operatorEmail !== null && $this->settings->get(self::SELF_SETTLE) !== true) {
            if ($volunteerEmail === $operatorEmail) {
                throw new LedgerError('Non puoi pagare un rimborso a tuo nome: deve farlo un\'altra persona della segreteria o del direttivo. Per permetterlo, attiva l\'opzione nella pagina dei fondi.');
            }
        }

        return $this->connection()->transaction(function () use ($f, $accountId, $method, $date, $confirmed, $operatorEmail, $volunteerEmail): int {
            $this->lock($f['id']);
            if ($this->connection()->table('app.funds')->where('id', $f['id'])->whereNull('closed_at')->doesntExist()) {
                throw new LedgerError('Fondo non trovato o già chiuso.');
            }
            $cents = $this->balance($f['id']);
            if ($cents > 0) {
                $kind = $f['person_id'] !== null ? CategoryKind::MemberReimbursement : CategoryKind::GeneralCost;
                $category = $this->ledger->categoryFor($kind) ?? throw new LedgerError('Manca la voce per il rimborso in prima nota.');
                $tx = $this->ledger->recordExpense(new Expense($date, $accountId, $category, $cents, $method, mb_substr($this->label($f).' (fondo estinto)', 0, 255),
                    $f['person_id'], null, null, $f['activity_id']));
                $this->entry($f['id'], 'payout', $cents, 0, $date, $tx, 'Rimborso pagato');
            }
            $this->connection()->table('app.funds')->where('id', $f['id'])->update(['closed_at' => now()]);
            $this->audit->record('fund.settled', 'app.funds', $f['id'], ['cents' => $cents, 'without_documents_confirmed' => $confirmed,
                'operator_email' => $operatorEmail, 'volunteer_email' => $volunteerEmail]);

            return $cents;
        });
    }

    /**
     * Il nome da mostrare: per il fondo di un'attività «Rimborso <Nome Cognome> — <attività>», col nome di oggi del referente.
     *
     * @param  Fund  $f
     */
    public function label(array $f): string
    {
        if ($f['activity_id'] === null) {
            return $f['name'];
        }
        $who = '';
        if ($f['person_id'] !== null) {
            $p = $this->connection()->table('app.people')->where('id', $f['person_id'])->first(['first_name', 'last_name']);
            $v = $p === null ? [] : get_object_vars($p);
            $who = trim((is_string($v['first_name'] ?? null) ? $v['first_name'] : '').' '.(is_string($v['last_name'] ?? null) ? $v['last_name'] : ''));
        }

        return 'Rimborso '.($who !== '' ? $who.' ' : '').'— '.$f['name'];
    }

    public function sharesOf(array $txIds): array
    {
        if ($txIds === []) {
            return [];
        }
        $out = [];
        foreach ($this->live()->whereIn('e.tx_id', $txIds)->where('e.kind', 'share')->groupBy('e.fund_id')->selectRaw('e.fund_id, sum(e.cents) AS cents')->get() as $r) {
            $v = get_object_vars($r);
            if (is_string($v['fund_id'] ?? null) && is_numeric($v['cents'] ?? null)) {
                $out[$v['fund_id']] = (int) $v['cents'];
            }
        }

        return $out;
    }

    public function fundOfEntry(string $entryId): ?string
    {
        $id = $this->connection()->table('app.fund_entries')->where('id', $entryId)->value('fund_id');

        return is_string($id) ? $id : null;
    }

    public function balance(string $fundId): int
    {
        return $this->balances($fundId)[$fundId]['cents'] ?? 0;
    }

    public function coins(string $fundId): int
    {
        return $this->balances($fundId)[$fundId]['coins'] ?? 0;
    }

    public function total(): int
    {
        if (! $this->enabled()) {
            return 0;
        }
        $sum = 0;
        if (! $this->rule()) {
            // Senza la regola: i soli fondi aperti, come prima.
            $open = $this->connection()->table('app.funds')->whereNull('closed_at')->pluck('id')->all();
            foreach ($this->balances() as $id => $b) {
                if (in_array($id, $open, true)) {
                    $sum += $b['cents'];
                }
            }

            return $sum;
        }
        // Come il plugin (regola dei fondi, PR 1599): tutti i fondi, anche chiusi; un fondo sotto zero conta zero.
        foreach ($this->balances() as $b) {
            $sum += max(0, $b['cents']);
        }

        return $sum;
    }

    /**
     * Somme vincolate nei fondi alla data (regola dei fondi, QA-4 del 4/12/2026): il saldo di ogni fondo a quella data,
     * che passa all'anno dopo come «saldo dall'anno prima»; un fondo sotto zero conta zero.
     */
    public function boundAt(string $date): int
    {
        $sum = 0;
        foreach ($this->balances(null, $date) as $b) {
            $sum += max(0, $b['cents']);
        }

        return $sum;
    }

    /** La regola dei fondi del plugin (PR 1601) è accesa: interruttore a parte, spento finché il titolare non decide. */
    public function rule(): bool
    {
        return $this->enabled() && $this->features->enabled(Feature::FundRule);
    }

    /**
     * Rimborso annullato in prima nota (regola dei fondi del plugin, 1A, decisione del titolare 3/12/2026): il fondo chiuso
     * che ha un rimborso annullato e un saldo di nuovo positivo si riapre con la somma da rimborsare (le voci del movimento
     * annullato non contano più da sole). Se l'attività ha già un altro fondo aperto non si riapre (un solo fondo aperto per
     * attività): resta chiuso con il saldo, visibile nella pagina Fondi, e il registro lo dice. Si può ripetere senza danni.
     *
     * @param  bool  $past  i casi di prima della regola (comando una tantum): voce di registro a parte
     * @return int i fondi riaperti
     */
    public function reopenVoidedPayouts(bool $past = false): int
    {
        if (! $this->rule()) {
            return 0;
        }
        $c = $this->connection();
        $ids = $c->table('app.funds as f')->whereNotNull('f.closed_at')
            ->whereExists(static fn (Builder $q) => $q->from('app.fund_entries as e')->join('app.transactions as t', 't.id', '=', 'e.tx_id')
                ->whereColumn('e.fund_id', 'f.id')->where('e.kind', 'payout')->whereNotNull('t.voided_at'))
            ->pluck('f.id')->all();
        $reopened = 0;
        foreach ($ids as $id) {
            if (! is_string($id) || ($cents = $this->balance($id)) <= 0) {
                continue;
            }
            $activity = $c->table('app.funds')->where('id', $id)->value('activity_id');
            if (is_string($activity) && $this->openId($activity) !== null) {
                $this->audit->record('fund.reopen_blocked', 'app.funds', $id, ['cents' => $cents]);

                continue;
            }
            $c->table('app.funds')->where('id', $id)->update(['closed_at' => null]);
            $this->audit->record($past ? 'fund.reopened_payout_voided_past' : 'fund.reopened_payout_voided', 'app.funds', $id, ['cents' => $cents]);
            $reopened++;
        }

        return $reopened;
    }

    /** Un movimento annullato in prima nota: se era il pagamento di un rimborso, il fondo si riapre. */
    public function onVoided(TransactionVoided $event): void
    {
        if ($this->rule() && $this->connection()->table('app.fund_entries')->where('tx_id', $event->transactionId)->where('kind', 'payout')->exists()) {
            $this->reopenVoidedPayouts();
        }
    }

    /**
     * Rimborsi pagati oltre l'accantonato (regola dei fondi del plugin, 2B): per fondo, gli accantonamenti validi coprono in
     * ordine di data liberazioni e rimborsi; la parte non coperta di un rimborso è un costo di competenza (titolare, P3 «i
     * bilanci vanno per competenza», 4/12/2026): dell'anno fiscale dell'ultimo accantonamento del fondo fino al pagamento,
     * cioè l'anno dell'attività (data: la fine di quell'anno, o il pagamento se è lo stesso anno); senza accantonamenti,
     * dell'anno del pagamento. Se quell'anno è chiuso, la parte in più va al primo giorno del primo anno aperto come
     * rettifica con l'anno di competenza (risposta Q-B): l'anno chiuso resta com'è. DA FAR CONTROLLARE AI CONSULENTI.
     *
     * @return array<string, array{cents: int, date: string, paid: string, competence: int, rettifica: bool}> id del pagamento => parte in più
     */
    public function payoutExcess(): array
    {
        if (! $this->rule()) {
            return [];
        }
        $byFund = [];
        foreach ($this->live()->where('e.cents', '>', 0)->orderBy('e.entry_date')->orderBy('e.id')->get(['e.fund_id', 'e.kind', 'e.cents', 'e.tx_id', 'e.entry_date']) as $r) {
            $v = get_object_vars($r);
            if (is_string($v['fund_id'] ?? null) && is_string($v['kind'] ?? null) && is_numeric($v['cents'] ?? null)) {
                $byFund[$v['fund_id']][] = ['kind' => $v['kind'], 'cents' => (int) $v['cents'], 'tx' => is_string($v['tx_id'] ?? null) ? $v['tx_id'] : null,
                    'date' => is_string($v['entry_date'] ?? null) ? substr($v['entry_date'], 0, 10) : ''];
            }
        }
        $out = [];
        $years = $this->fiscalYears();
        foreach ($byFund as $rows) {
            $left = 0;
            $shares = [];
            foreach ($rows as $e) {
                if ($e['kind'] === 'share') {
                    $shares[] = $e['date'];
                }
                if (in_array($e['kind'], ['share', 'revive'], true)) {
                    $left += $e['cents'];
                }
            }
            foreach ($rows as $e) {
                if (in_array($e['kind'], ['share', 'revive'], true)) {
                    continue;
                }
                $cover = min($left, $e['cents']);
                $left -= $cover;
                if ($e['kind'] === 'payout' && $e['tx'] !== null && $e['cents'] > $cover) {
                    $out[$e['tx']] = ['cents' => $e['cents'] - $cover, 'paid' => $e['date']] + self::competenceOf($shares, $e['date'], $years);
                }
            }
        }

        return $out;
    }

    /**
     * Il costo di competenza di un fondo alla data: l'anno fiscale dell'ultimo accantonamento fino a quella data (la fine
     * dell'anno, o la data stessa se è lo stesso anno); senza accantonamenti, l'anno della data. Anno chiuso: il primo
     * giorno del primo anno aperto dopo, come rettifica.
     *
     * @param  list<string>  $shares  date degli accantonamenti
     * @param  list<array{year: int, from: string, to: string, closed: bool}>  $years
     * @return array{date: string, competence: int, rettifica: bool}
     */
    private static function competenceOf(array $shares, string $date, array $years): array
    {
        $last = null;
        foreach ($shares as $d) {
            if ($d <= $date && ($last === null || $d > $last)) {
                $last = $d;
            }
        }
        $yearOf = static function (string $d) use ($years): ?array {
            foreach ($years as $y) {
                if ($d >= $y['from'] && $d <= $y['to']) {
                    return $y;
                }
            }

            return null;
        };
        $here = $yearOf($date);
        $comp = $last === null ? $here : ($yearOf($last) ?? $here);
        if ($comp === null) {
            return ['date' => $date, 'competence' => (int) substr($date, 0, 4), 'rettifica' => false];
        }
        $at = $here !== null && $here['year'] === $comp['year'] ? $date : $comp['to'];
        if (! $comp['closed']) {
            return ['date' => $at, 'competence' => $comp['year'], 'rettifica' => false];
        }
        $first = null;
        foreach ($years as $y) {
            if (! $y['closed'] && $y['from'] > $comp['to'] && ($first === null || $y['from'] < $first['from'])) {
                $first = $y;
            }
        }

        return $first === null ? ['date' => $at, 'competence' => $comp['year'], 'rettifica' => false]
            : ['date' => $first['from'], 'competence' => $comp['year'], 'rettifica' => true];
    }

    /** @return list<array{year: int, from: string, to: string, closed: bool}> */
    private function fiscalYears(): array
    {
        $out = [];
        foreach ($this->connection()->table('app.fiscal_years')->orderBy('starts_on')->get(['year', 'starts_on', 'ends_on', 'status']) as $y) {
            $v = get_object_vars($y);
            $out[] = ['year' => is_numeric($v['year'] ?? null) ? (int) $v['year'] : 0, 'from' => substr(is_string($v['starts_on'] ?? null) ? $v['starts_on'] : '', 0, 10),
                'to' => substr(is_string($v['ends_on'] ?? null) ? $v['ends_on'] : '', 0, 10), 'closed' => ($v['status'] ?? null) === 'closed'];
        }

        return $out;
    }

    /**
     * La data di competenza di un fondo per una voce di oggi (porta a zero, residuo liberato).
     *
     * @return array{date: string, competence: int, rettifica: bool}
     */
    private function competenceFor(string $fundId, string $date): array
    {
        $shares = [];
        foreach ($this->live()->where('e.fund_id', $fundId)->where('e.kind', 'share')->where('e.cents', '>', 0)->pluck('e.entry_date') as $d) {
            if (is_string($d)) {
                $shares[] = substr($d, 0, 10);
            }
        }

        return self::competenceOf($shares, $date, $this->fiscalYears());
    }

    /**
     * Le rettifiche di anni precedenti nel periodo: la parte dei rimborsi oltre l'accantonato di competenza di un anno chiuso.
     *
     * @return array<int, int> anno di competenza => centesimi
     */
    public function payoutExcessAdjustmentsIn(string $from, string $to): array
    {
        $out = [];
        foreach ($this->payoutExcess() as $x) {
            if ($x['rettifica'] && $x['date'] >= $from && $x['date'] <= $to) {
                $out[$x['competence']] = ($out[$x['competence']] ?? 0) + $x['cents'];
            }
        }
        ksort($out);

        return $out;
    }

    /** La parte dei rimborsi pagata oltre l'accantonato, nel periodo. */
    public function payoutExcessIn(string $from, string $to): int
    {
        $sum = 0;
        foreach ($this->payoutExcess() as $x) {
            if ($x['date'] >= $from && $x['date'] <= $to) {
                $sum += $x['cents'];
            }
        }

        return $sum;
    }

    /**
     * «Porta a zero» un fondo sotto zero (regola dei fondi del plugin): un accantonamento pari al negativo, che annulla la
     * parte pagata oltre l'accantonato. Nessuna data da scegliere: va all'anno di competenza del fondo (l'anno dei suoi
     * accantonamenti), o come rettifica nel primo anno aperto se quell'anno è chiuso (P3 e Q-B, 4/12/2026).
     *
     * @return int i centesimi accantonati
     *
     * @throws LedgerError
     */
    public function bringToZero(string $fundId): int
    {
        if (! $this->rule() || $this->get($fundId) === null) {
            throw new LedgerError('Fondo non trovato.');
        }
        $cents = $this->connection()->transaction(function () use ($fundId): int {
            $this->lock($fundId);
            $balance = $this->balance($fundId);
            if ($balance >= 0) {
                throw new LedgerError('Il fondo non è sotto zero.');
            }
            $at = $this->competenceFor($fundId, $this->today());
            $this->entry($fundId, 'share', -$balance, 0, $at['date'], null, 'Portato a zero: rimborsi o liberazioni oltre l\'accantonato'.self::adjustment($at));

            return -$balance;
        });
        $this->audit->record('fund.brought_to_zero', 'app.funds', $fundId, ['cents' => $cents]);

        return $cents;
    }

    /** @param  array{date: string, competence: int, rettifica: bool}  $at */
    private static function adjustment(array $at): string
    {
        return $at['rettifica'] ? ' (rettifica di competenza dell\'anno '.$at['competence'].')' : '';
    }

    /**
     * Attività annullata (regola dei fondi del plugin, 2A, «evento eliminato»): gli accantonamenti restano, il residuo
     * si libera nell'anno di competenza del fondo (l'anno dei suoi accantonamenti; rettifica nel primo anno aperto se è
     * chiuso, P3 e Q-B del 4/12/2026) e il fondo si chiude se resta a zero.
     *
     * @return int i centesimi liberati
     */
    public function releaseRest(string $activityId, string $activityName): int
    {
        $fund = $this->openId($activityId);
        if ($fund === null || ! $this->rule()) {
            return 0;
        }
        $cents = max(0, $this->balance($fund));
        try {
            if ($cents > 0) {
                $at = $this->competenceFor($fund, $this->today());
                $this->release($fund, $cents, $at['date'], mb_substr('Liberato: attività annullata ('.$activityName.')'.self::adjustment($at), 0, 255));
            }
        } catch (LedgerError) {
            return 0;
        }
        if ($this->balance($fund) === 0 && $this->coins($fund) === 0) {
            $this->connection()->table('app.funds')->where('id', $fund)->update(['closed_at' => now()]);
            $this->audit->record('fund.closed', 'app.funds', $fund, ['reason' => 'activity_cancelled']);
        }

        return $cents;
    }

    /**
     * Le voci di un fondo, dalla più recente.
     *
     * @return list<array{id: string, kind: string, cents: int, coins: int, date: string, note: string, voided: bool}>
     */
    public function entries(string $fundId, int $limit = 30): array
    {
        $out = [];
        foreach ($this->connection()->table('app.fund_entries as e')->leftJoin('app.transactions as t', 't.id', '=', 'e.tx_id')->where('e.fund_id', $fundId)
            ->orderByDesc('e.entry_date')->orderByDesc('e.created_at')->limit($limit)->get(['e.id', 'e.kind', 'e.cents', 'e.coins', 'e.entry_date', 'e.note', 't.voided_at']) as $r) {
            $v = get_object_vars($r);
            $out[] = ['id' => is_string($v['id'] ?? null) ? $v['id'] : '', 'kind' => is_string($v['kind'] ?? null) ? $v['kind'] : '',
                'cents' => is_numeric($v['cents'] ?? null) ? (int) $v['cents'] : 0, 'coins' => is_numeric($v['coins'] ?? null) ? (int) $v['coins'] : 0,
                'date' => substr(is_string($v['entry_date'] ?? null) ? $v['entry_date'] : '', 0, 10), 'note' => is_string($v['note'] ?? null) ? $v['note'] : '',
                'voided' => ($v['voided_at'] ?? null) !== null];
        }

        return $out;
    }

    /**
     * Per ogni fondo, quanto accantonato per anno fiscale e quanto ancora da rimborsare (solo euro).
     *
     * @return array<string, array<int, Row>> fondo => anno => centesimi
     */
    public function yearly(): array
    {
        $years = [];
        foreach ($this->connection()->table('app.fiscal_years')->get(['year', 'starts_on', 'ends_on']) as $y) {
            $v = get_object_vars($y);
            $years[] = ['year' => is_numeric($v['year'] ?? null) ? (int) $v['year'] : 0, 'from' => substr(is_string($v['starts_on'] ?? null) ? $v['starts_on'] : '', 0, 10),
                'to' => substr(is_string($v['ends_on'] ?? null) ? $v['ends_on'] : '', 0, 10)];
        }
        $per = [];
        foreach ($this->live()->where('e.cents', '>', 0)->orderBy('e.entry_date')->get(['e.fund_id', 'e.kind', 'e.cents', 'e.entry_date']) as $r) {
            $v = get_object_vars($r);
            $date = substr(is_string($v['entry_date'] ?? null) ? $v['entry_date'] : '', 0, 10);
            $year = (int) substr($date, 0, 4);
            foreach ($years as $y) {
                if ($date >= $y['from'] && $date <= $y['to']) {
                    $year = $y['year'];
                }
            }
            $per[is_string($v['fund_id'] ?? null) ? $v['fund_id'] : ''][] = ['kind' => is_string($v['kind'] ?? null) ? $v['kind'] : '',
                'cents' => is_numeric($v['cents'] ?? null) ? (int) $v['cents'] : 0, 'year' => $year];
        }

        return array_map(FundYears::byYear(...), $per);
    }

    /** Accantonato e non ancora rimborsato né liberato, negli anni fino a $year compreso (blocco della chiusura). */
    public function unsettledUntilYear(int $year): int
    {
        $sum = 0;
        foreach (FundYears::totals(array_values($this->yearly())) as $y => $r) {
            if ($y <= $year) {
                $sum += $r['unsettled'];
            }
        }

        return $sum;
    }

    /** @return array<string, array{cents: int, coins: int}> */
    private function balances(?string $fundId = null, ?string $until = null): array
    {
        $q = $this->live();
        if ($fundId !== null) {
            $q->where('e.fund_id', $fundId);
        }
        if ($until !== null) {
            $q->where('e.entry_date', '<=', $until);
        }
        $out = [];
        // Entrano l'accantonato e la moneta riattivata; escono liberato, liquidato e moneta scaduta.
        foreach ($q->groupBy('e.fund_id')->selectRaw("e.fund_id, coalesce(sum(CASE WHEN e.kind IN ('share', 'revive') THEN e.cents ELSE -e.cents END), 0) AS cents, coalesce(sum(CASE WHEN e.kind IN ('share', 'revive') THEN e.coins ELSE -e.coins END), 0) AS coins")->get() as $r) {
            $v = get_object_vars($r);
            if (is_string($v['fund_id'] ?? null)) {
                $out[$v['fund_id']] = ['cents' => is_numeric($v['cents'] ?? null) ? (int) $v['cents'] : 0, 'coins' => is_numeric($v['coins'] ?? null) ? (int) $v['coins'] : 0];
            }
        }

        return $out;
    }

    /** Le voci che contano: senza quelle di un incasso stornato. */
    private function live(): Builder
    {
        return $this->connection()->table('app.fund_entries as e')->leftJoin('app.transactions as t', 't.id', '=', 'e.tx_id')->whereNull('t.voided_at');
    }

    private function entry(string $fundId, string $kind, int $cents, int $coins, string $date, ?string $txId, string $note, ?string $refEntryId = null, ?string $reason = null): string
    {
        $year = $this->years->yearFor($date); // l'anno fiscale della data deve esistere (lo ricontrolla il database)
        if ($this->connection()->table('app.fiscal_years')->where('year', $year)->where('status', 'closed')->exists()) {
            throw new LedgerError('L\'anno fiscale '.$year.' è chiuso: per modificarlo va riaperto.');
        }
        $id = Str::uuid7()->toString();
        $this->connection()->table('app.fund_entries')->insert(['org_id' => $this->context->require()->id, 'id' => $id, 'fund_id' => $fundId, 'kind' => $kind,
            'cents' => $cents, 'coins' => $coins, 'tx_id' => $txId, 'entry_date' => $date, 'note' => mb_substr($note, 0, 255), 'created_by' => $this->userId(),
            'ref_entry_id' => $refEntryId, 'reason' => $reason]);

        return $id;
    }

    private function openFund(string $fundId): void
    {
        if ($this->connection()->table('app.funds')->where('id', $fundId)->whereNull('closed_at')->doesntExist()) {
            throw new LedgerError('Fondo non trovato o già chiuso.');
        }
    }

    private function lock(string $fundId): void
    {
        $this->connection()->table('app.funds')->where('id', $fundId)->lockForUpdate()->value('id');
    }

    private function today(): string
    {
        return now('Europe/Rome')->toDateString();
    }

    private function userId(): ?string
    {
        $id = $this->auth->guard()->id();

        return is_string($id) ? $id : null;
    }

    private function connection(): ConnectionInterface
    {
        return $this->db->connection($this->context->require()->connection);
    }
}
