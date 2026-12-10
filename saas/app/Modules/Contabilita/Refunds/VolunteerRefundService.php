<?php

declare(strict_types=1);

namespace App\Modules\Contabilita\Refunds;

use App\Modules\Audit\Contracts\AuditLog;
use App\Modules\Cifratura\Contracts\EncryptedFiles;
use App\Modules\Cifratura\Contracts\StorageFull;
use App\Modules\Cifratura\Contracts\StorageQuota;
use App\Modules\Cifratura\Contracts\StoredFile;
use App\Modules\Contabilita\Contracts\CategoryKind;
use App\Modules\Contabilita\Contracts\Expense;
use App\Modules\Contabilita\Contracts\Ledger;
use App\Modules\Contabilita\Contracts\LedgerError;
use App\Modules\Contabilita\Contracts\Money;
use App\Modules\Contabilita\Contracts\TransactionVoided;
use App\Modules\Contabilita\Contracts\VolunteerRefunds;
use App\Modules\Contabilita\Fiscal\ContabilitaFiscalRules;
use App\Modules\Contabilita\Models\VolunteerRefund;
use App\Modules\Contabilita\Rules\RefundRules;
use App\Modules\Contabilita\Watch\ExpenseFundService;
use App\Modules\Core\Contracts\AddOns;
use App\Modules\Core\Contracts\Feature;
use App\Modules\Core\Contracts\FiscalRules;
use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Core\Contracts\OrgSettings;
use App\Modules\Documenti\Contracts\Csv;
use App\Modules\Soci\Contracts\MemberType;
use DateTimeImmutable;
use Illuminate\Contracts\Auth\Factory as Auth;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * Rimborsi spese dei volontari (dal plugin, Refunds, passo E8a): richiesta registrata dalla segreteria, approvazione,
 * rifiuto, annullamento e pagamento, che registra l'uscita «Rimborso spese socio/volontario» in prima nota nella stessa
 * transazione. Ogni passaggio avviene sotto il blocco della riga; i limiti dell'autocertificazione si controllano sotto il
 * blocco della persona, alla richiesta e di nuovo all'approvazione. Il giustificativo è cifrato come i certificati medici
 * e ogni download finisce nel registro delle azioni. Le regole pure stanno in {@see RefundRules}.
 *
 * Dall'area soci (passo E8b, {@see VolunteerRefunds}) il volontario chiede, ritira e scarica il proprio giustificativo;
 * approvazione, rifiuto e pagamento gli arrivano per email ({@see RefundNotices}).
 *
 * @phpstan-type Refund array{id: string, number: int, person_id: string, person: string, person_email: string|null, kind: string, expense_date: string, description: string, activity_id: string|null, km: int|null, amount_cents: int, status: string, has_file: bool, decided_on: string|null, reject_reason: string|null, paid_on: string|null, account_id: string|null, tx_id: string|null, created_at: string}
 *
 * @phpstan-import-type MemberRefund from VolunteerRefunds
 */
final readonly class VolunteerRefundService implements VolunteerRefunds
{
    /** Tariffa al chilometro in centesimi (0 = niente rimborso chilometrico). */
    public const KM_RATE = 'contabilita.refund_km_rate_cents';

    /** Chi ha chiesto il rimborso può anche approvarlo e pagarlo: spento di partenza. */
    public const SELF_APPROVE = 'contabilita.refund_self_approve';

    /** Tipi di file ammessi per il giustificativo: PDF e foto. */
    public const MIMES = ['application/pdf', 'image/jpeg', 'image/png', 'image/webp'];

    /** Righe al massimo nell'elenco e nell'esportazione, come nel plugin. */
    public const LIMIT = 500;

    private const COLUMNS = ['r.id', 'r.number', 'r.person_id', 'r.kind', 'r.expense_date', 'r.description', 'r.activity_id', 'r.km', 'r.amount_cents', 'r.status',
        'r.file_path', 'r.decided_on', 'r.reject_reason', 'r.paid_on', 'r.account_id', 'r.tx_id', 'r.created_at', 'p.first_name', 'p.last_name', 'p.email', 'p.anonymized_at'];

    public function __construct(
        private DatabaseManager $db,
        private OrgContext $context,
        private AuditLog $audit,
        private Auth $auth,
        private Ledger $ledger,
        private OrgSettings $settings,
        private EncryptedFiles $files,
        private StorageQuota $quota,
        private RefundNotices $notices,
        private AddOns $features,
        private FiscalRules $rules,
    ) {}

    /**
     * I limiti dell'autocertificazione in vigore il giorno della spesa (regole fiscali dell'ente, di partenza quelli di legge).
     *
     * @return array{dayLimit: int, monthLimit: int}
     */
    public function selfcertLimits(string $expenseDate): array
    {
        return [
            'dayLimit' => $this->rules->int(ContabilitaFiscalRules::REFUND_DAY_LIMIT, $expenseDate),
            'monthLimit' => $this->rules->int(ContabilitaFiscalRules::REFUND_MONTH_LIMIT, $expenseDate),
        ];
    }

    public function enabled(): bool
    {
        return $this->features->enabled(Feature::VolunteerRefunds);
    }

    /**
     * Rimborsi pagati con i movimenti dati (prima nota): lo scontrino sta nel rimborso, non tra gli allegati del movimento,
     * e la scheda del movimento rimanda lì. Vuoto con la funzione spenta.
     *
     * @param  list<string>  $txIds
     * @return array<string, array{id: string, number: int, has_file: bool}>
     */
    public function byTransactions(array $txIds): array
    {
        if ($txIds === [] || ! $this->enabled()) {
            return [];
        }
        $out = [];
        foreach ($this->connection()->table('app.volunteer_refunds')->whereIn('tx_id', $txIds)->get(['id', 'tx_id', 'number', 'file_path']) as $row) {
            if (is_string($row->tx_id) && is_string($row->id)) {
                $out[$row->tx_id] = ['id' => $row->id, 'number' => is_numeric($row->number) ? (int) $row->number : 0, 'has_file' => $row->file_path !== null];
            }
        }

        return $out;
    }

    public function kmRate(): int
    {
        return max(0, $this->settings->int(self::KM_RATE, 0));
    }

    public function selfApprovalAllowed(): bool
    {
        return $this->settings->get(self::SELF_APPROVE) === true;
    }

    public function saveSettings(int $kmRateCents, bool $selfApprove): void
    {
        if ($kmRateCents < 0 || $kmRateCents > RefundRules::MAX_CENTS) {
            throw new LedgerError('Tariffa al chilometro non valida.');
        }
        $this->settings->set(self::KM_RATE, $kmRateCents);
        $this->settings->set(self::SELF_APPROVE, $selfApprove);
        $this->audit->record('refund.settings', 'app.settings', null, ['km_rate_cents' => $kmRateCents, 'self_approve' => $selfApprove]);
    }

    // ---------- Richiesta ----------

    /**
     * Registra una richiesta di rimborso «Da approvare».
     *
     * @param  string|null  $amount  l'importo scritto (non per il chilometrico)
     * @param  int|null  $km  i chilometri (solo per il chilometrico)
     * @param  bool  $byMember  chiesta dal volontario dall'area soci: nessun operatore in requested_by
     * @return array{id: string, number: int}
     */
    public function request(string $personId, string $kind, string $expenseDate, string $description, ?string $amount, ?int $km, ?UploadedFile $file, bool $byMember = false): array
    {
        $person = Str::isUuid($personId) ? $this->connection()->table('app.people')->where('id', $personId)->first(['type', 'anonymized_at']) : null;
        $type = $person === null ? null : ($person->type ?? null);
        if ($person === null || ! is_string($type) || MemberType::tryFrom($type)?->isMember() !== true || ($person->anonymized_at ?? null) !== null) {
            throw new LedgerError('Il rimborso si chiede per un socio o un volontario.');
        }
        $rate = $this->kmRate();
        if (! isset(RefundRules::availableKinds($rate)[$kind])) {
            throw new LedgerError('Tipo di rimborso non valido.');
        }
        $error = RefundRules::checkExpenseDate($expenseDate, $this->today());
        if ($error !== null) {
            throw new LedgerError($error);
        }
        $description = mb_substr(trim((string) preg_replace('/\s+/u', ' ', strip_tags($description))), 0, 255);
        if ($description === '') {
            throw new LedgerError('Scrivi a cosa si riferisce la spesa.');
        }
        if ($kind === RefundRules::KM) {
            if ($km === null || $km <= 0) {
                throw new LedgerError('Indica i chilometri percorsi.');
            }
            $cents = RefundRules::kmAmount($km, $rate);
        } else {
            $km = null;
            $cents = Money::parse($amount ?? '') ?? 0;
        }
        if (RefundRules::needsReceipt($kind) && $file === null) {
            throw new LedgerError('Allega lo scontrino o la fattura (PDF o foto).');
        }
        // Importo vuoto o troppo alto: si rifiuta prima di salvare il file. I limiti dell'autocertificazione dopo, sotto blocco.
        $error = RefundRules::amountRefusal(RefundRules::DOCUMENTED, $cents);
        if ($error !== null) {
            throw new LedgerError($error);
        }

        $orgId = $this->context->require()->id;
        $stored = $file === null ? null : $this->store($orgId, $file);
        try {
            $refund = $this->connection()->transaction(function () use ($personId, $kind, $expenseDate, $description, $cents, $km, $stored, $byMember): VolunteerRefund {
                // Totali, controllo e inserimento sotto lo stesso blocco per persona: il limite vale anche con più richieste insieme.
                $this->lockPerson($personId);
                if ($kind === RefundRules::SELFCERT) {
                    [$day, $month] = $this->selfcertTotals($personId, $expenseDate, null);
                    $error = RefundRules::amountRefusal($kind, $cents, $day, $month, ...$this->selfcertLimits($expenseDate));
                    if ($error !== null) {
                        throw new LedgerError($error);
                    }
                }
                $number = $this->nextNumber();
                $refund = new VolunteerRefund([
                    'number' => $number, 'person_id' => $personId, 'kind' => $kind, 'expense_date' => $expenseDate, 'description' => $description,
                    'km' => $km, 'amount_cents' => $cents, 'status' => RefundRules::REQUESTED, 'requested_by' => $byMember ? null : $this->userId(),
                    'file_path' => $stored?->path, 'file_name' => $stored?->originalName, 'file_mime' => $stored?->mime, 'file_size' => $stored?->size, 'file_sha256' => $stored?->sha256,
                ]);
                $refund->save();
                $this->audit->record('refund.requested', 'app.volunteer_refunds', $refund->id, ['number' => $number, 'kind' => $kind, 'cents' => $cents]);

                return $refund;
            });
        } catch (Throwable $e) {
            if ($stored !== null) {
                $this->files->delete($orgId, $stored);
            }
            throw $e;
        }

        return ['id' => $refund->id, 'number' => $refund->number];
    }

    private function store(string $orgId, UploadedFile $file): StoredFile
    {
        $mime = (string) $file->getMimeType();
        if (! in_array($mime, self::MIMES, true)) {
            throw new LedgerError('Il file deve essere un PDF o una foto (JPG, PNG, WebP).');
        }
        try {
            $this->quota->assertRoom($orgId, (int) $file->getSize());
        } catch (StorageFull) {
            throw new LedgerError('Lo spazio del piano è esaurito: la richiesta non è stata salvata.');
        }

        return $this->files->store($orgId, (string) $file->getRealPath(), $file->getClientOriginalName(), $mime);
    }

    /**
     * Autocertificazioni della persona nel giorno e nel mese solare della spesa (da approvare, approvate e pagate),
     * senza la richiesta $exceptId.
     *
     * @return array{0: int, 1: int} [giorno, mese]
     */
    public function selfcertTotals(string $personId, string $date, ?string $exceptId): array
    {
        [$from, $to] = RefundRules::month($date);
        $q = $this->connection()->table('app.volunteer_refunds')->where('person_id', $personId)->where('kind', RefundRules::SELFCERT)
            ->whereIn('status', RefundRules::COUNTED)->whereBetween('expense_date', [$from, $to]);
        if ($exceptId !== null) {
            $q->where('id', '<>', $exceptId);
        }
        $r = $q->selectRaw('coalesce(sum(CASE WHEN expense_date = ? THEN amount_cents ELSE 0 END), 0) AS d, coalesce(sum(amount_cents), 0) AS m', [$date])->first();
        $v = $r === null ? [] : get_object_vars($r);

        return [is_numeric($v['d'] ?? null) ? (int) $v['d'] : 0, is_numeric($v['m'] ?? null) ? (int) $v['m'] : 0];
    }

    // ---------- Lettura ----------

    /** @return Refund|null */
    public function get(string $id): ?array
    {
        if (! Str::isUuid($id)) {
            return null;
        }
        $r = $this->base()->where('r.id', $id)->first(self::COLUMNS);

        return $r === null ? null : self::row(get_object_vars($r));
    }

    /**
     * Le richieste, dalla più recente, al massimo 500; $status vuoto = tutte.
     *
     * @return list<Refund>
     */
    public function all(string $status = ''): array
    {
        $q = $this->base();
        if (isset(RefundRules::statuses()[$status])) {
            $q->where('r.status', $status);
        }
        $out = [];
        foreach ($q->orderByDesc('r.created_at')->orderByDesc('r.number')->limit(self::LIMIT)->get(self::COLUMNS) as $r) {
            $out[] = self::row(get_object_vars($r));
        }

        return $out;
    }

    /** @return array<string, int> stato => quante */
    public function counts(): array
    {
        $out = array_fill_keys(array_keys(RefundRules::statuses()), 0);
        foreach ($this->connection()->table('app.volunteer_refunds')->groupBy('status')->selectRaw('status, count(*) AS n')->get() as $r) {
            $v = get_object_vars($r);
            if (is_string($v['status'] ?? null) && isset($out[$v['status']])) {
                $out[$v['status']] = is_numeric($v['n'] ?? null) ? (int) $v['n'] : 0;
            }
        }

        return $out;
    }

    // ---------- Area soci (E8b) ----------

    public function availableTo(string $personId): bool
    {
        if (! $this->enabled() || ! Str::isUuid($personId)) {
            return false;
        }
        $p = $this->connection()->table('app.people')->where('id', $personId)->whereNull('deleted_at')->first(['type', 'anonymized_at']);

        return $p !== null && ($p->type ?? null) === MemberType::Volunteer->value && ($p->anonymized_at ?? null) === null;
    }

    public function memberKinds(): array
    {
        return RefundRules::availableKinds($this->kmRate());
    }

    public function mine(string $personId): array
    {
        if (! Str::isUuid($personId)) {
            return [];
        }
        $kinds = RefundRules::kinds();
        $labels = RefundRules::statuses();
        $out = [];
        foreach ($this->base()->where('r.person_id', $personId)->orderByDesc('r.created_at')->orderByDesc('r.number')->limit(self::LIMIT)->get(self::COLUMNS) as $row) {
            $r = self::row(get_object_vars($row));
            $out[] = [
                'id' => $r['id'], 'number' => $r['number'], 'kind' => $r['kind'], 'kind_label' => $kinds[$r['kind']] ?? '', 'expense_date' => $r['expense_date'],
                'description' => $r['description'], 'km' => $r['km'], 'amount_cents' => $r['amount_cents'], 'status' => $r['status'], 'status_label' => $labels[$r['status']] ?? '',
                'reject_reason' => $r['reject_reason'], 'has_file' => $r['has_file'], 'can_withdraw' => $r['status'] === RefundRules::REQUESTED,
            ];
        }

        return $out;
    }

    public function requestAsMember(string $personId, string $kind, string $expenseDate, string $description, ?string $amount, ?int $km, ?UploadedFile $file): array
    {
        if (! $this->availableTo($personId)) {
            throw new LedgerError(self::VOLUNTEERS_ONLY);
        }

        return $this->request($personId, $kind, $expenseDate, $description, $amount, $km, $file, true);
    }

    public function withdraw(string $refundId, string $personId): void
    {
        // Prima di tutto la proprietà: a chi non è suo non si dice nemmeno in che stato è.
        $owner = Str::isUuid($refundId) ? $this->connection()->table('app.volunteer_refunds')->where('id', $refundId)->value('person_id') : null;
        if ($owner !== $personId) {
            throw new LedgerError('Puoi ritirare solo le tue richieste.');
        }
        $this->cancel($refundId, $personId);
    }

    public function memberFile(string $refundId, string $personId): StreamedResponse
    {
        $owner = Str::isUuid($refundId) ? $this->connection()->table('app.volunteer_refunds')->where('id', $refundId)->value('person_id') : null;
        if ($owner !== $personId) {
            throw new LedgerError('File non trovato.');
        }

        return $this->download($refundId);
    }

    private function base(): Builder
    {
        return $this->connection()->table('app.volunteer_refunds as r')
            ->leftJoin('app.people as p', static fn (JoinClause $j) => $j->on('p.org_id', '=', 'r.org_id')->on('p.id', '=', 'r.person_id'));
    }

    /**
     * @param  array<mixed>  $v
     * @return Refund
     */
    private static function row(array $v): array
    {
        $s = static fn (string $k): ?string => is_string($v[$k] ?? null) ? $v[$k] : null;
        $i = static fn (string $k): ?int => is_numeric($v[$k] ?? null) ? (int) $v[$k] : null;
        $person = $s('anonymized_at') !== null ? 'Persona anonimizzata' : trim(($s('first_name') ?? '').' '.($s('last_name') ?? ''));
        $date = static fn (string $k): ?string => $s($k) === null ? null : substr((string) $s($k), 0, 10);

        return [
            'id' => (string) $s('id'), 'number' => $i('number') ?? 0, 'person_id' => (string) $s('person_id'), 'person' => $person, 'person_email' => $s('email'),
            'kind' => (string) $s('kind'), 'expense_date' => (string) $date('expense_date'), 'description' => (string) $s('description'), 'activity_id' => $s('activity_id'),
            'km' => $i('km'), 'amount_cents' => $i('amount_cents') ?? 0, 'status' => (string) $s('status'), 'has_file' => $s('file_path') !== null,
            'decided_on' => $date('decided_on'), 'reject_reason' => $s('reject_reason'), 'paid_on' => $date('paid_on'), 'account_id' => $s('account_id'),
            'tx_id' => $s('tx_id'), 'created_at' => (string) $s('created_at'),
        ];
    }

    // ---------- Decisioni ----------

    public function approve(string $id, ?string $operatorEmail): void
    {
        $r = $this->connection()->transaction(function () use ($id, $operatorEmail): array {
            $r = $this->locked($id, RefundRules::APPROVED, true);
            $this->guardSelf($r, $operatorEmail);
            if ($r['kind'] === RefundRules::SELFCERT) {
                // Si ricontrolla senza la richiesta stessa: nel frattempo possono esserne arrivate altre.
                [$day, $month] = $this->selfcertTotals($r['person_id'], $r['expense_date'], $r['id']);
                $error = RefundRules::amountRefusal(RefundRules::SELFCERT, $r['amount_cents'], $day, $month, ...$this->selfcertLimits($r['expense_date']));
                if ($error !== null) {
                    throw new LedgerError($error);
                }
            }
            $this->update($r['id'], ['status' => RefundRules::APPROVED, 'decided_by' => $this->userId(), 'decided_on' => $this->today(), 'reject_reason' => null]);
            $this->audit->record('refund.approved', 'app.volunteer_refunds', $r['id'], ['number' => $r['number']] + $this->emails($r, $operatorEmail));

            return $r;
        });
        $this->notices->send(RefundNotices::APPROVED, $r['id'], $r['person_id'], 'Rimborso approvato',
            'la tua richiesta di rimborso '.self::summary($r).' è stata approvata. La segreteria ti pagherà il rimborso.');
    }

    /**
     * «Spese di trasporto» del 05/03/2026, 8,00 € (come nel plugin).
     *
     * @param  Refund  $r
     */
    private static function summary(array $r): string
    {
        return '«'.$r['description'].'» del '.date('d/m/Y', (int) strtotime($r['expense_date'])).', '.Money::format($r['amount_cents']);
    }

    public function reject(string $id, string $reason, ?string $operatorEmail): void
    {
        $reason = mb_substr(trim((string) preg_replace('/\s+/u', ' ', strip_tags($reason))), 0, 255);
        if ($reason === '') {
            throw new LedgerError('Scrivi il motivo del rifiuto.');
        }
        $r = $this->connection()->transaction(function () use ($id, $reason, $operatorEmail): array {
            $r = $this->locked($id, RefundRules::REJECTED);
            $this->guardSelf($r, $operatorEmail);
            $this->update($r['id'], ['status' => RefundRules::REJECTED, 'decided_by' => $this->userId(), 'decided_on' => $this->today(), 'reject_reason' => $reason]);
            $this->audit->record('refund.rejected', 'app.volunteer_refunds', $r['id'], ['number' => $r['number']] + $this->emails($r, $operatorEmail));

            return $r;
        });
        $this->notices->send(RefundNotices::REJECTED, $r['id'], $r['person_id'], 'Rimborso rifiutato',
            'la tua richiesta di rimborso '.self::summary($r).' è stata rifiutata. Motivo: '.$reason);
    }

    /**
     * Annulla una richiesta ancora da approvare. Con $byPersonId (il volontario dall'area soci, passo E8b) solo le sue.
     */
    public function cancel(string $id, ?string $byPersonId = null): void
    {
        $this->connection()->transaction(function () use ($id, $byPersonId): void {
            $r = $this->locked($id, RefundRules::CANCELLED);
            if ($byPersonId !== null && $r['person_id'] !== $byPersonId) {
                throw new LedgerError('Puoi ritirare solo le tue richieste.');
            }
            $this->update($r['id'], ['status' => RefundRules::CANCELLED]);
            $this->audit->record('refund.cancelled', 'app.volunteer_refunds', $r['id'], ['number' => $r['number']]);
        });
    }

    /**
     * Paga il rimborso: registra l'uscita in prima nota dal conto indicato (voce «Rimborso spese socio/volontario»), alla
     * data indicata (non futura), e la collega alla richiesta, tutto o niente.
     *
     * @return string l'id del movimento in prima nota
     */
    public function pay(string $id, string $accountId, string $date, ?string $operatorEmail): string
    {
        $today = $this->today();
        $date = $date === '' ? $today : $date;
        $d = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        if ($d === false || $d->format('Y-m-d') !== $date) {
            throw new LedgerError('Indica la data del pagamento.');
        }
        if ($date > $today) {
            throw new LedgerError('La data del pagamento non può essere futura.');
        }
        if (! Str::isUuid($accountId)) {
            throw new LedgerError('Conto non trovato.');
        }

        [$tx, $r] = $this->connection()->transaction(function () use ($id, $accountId, $date, $operatorEmail): array {
            $r = $this->locked($id, RefundRules::PAID);
            $this->guardSelf($r, $operatorEmail);
            $category = $this->ledger->categoryFor(CategoryKind::MemberReimbursement)
                ?? throw new LedgerError('Manca la voce «Rimborso spese socio/volontario» in prima nota e non si ricrea da sola: scrivi all\'assistenza.');
            $tx = $this->ledger->recordExpense(new Expense($date, $accountId, $category, $r['amount_cents'], null,
                mb_substr('Rimborso n. '.$r['number'].': '.$r['description'], 0, 255), $r['person_id'], 'RIMB-'.$r['number'], null, $r['activity_id']));
            $this->update($r['id'], ['status' => RefundRules::PAID, 'paid_on' => $date, 'paid_by' => $this->userId(), 'account_id' => $accountId, 'tx_id' => $tx]);
            $this->audit->record('refund.paid', 'app.volunteer_refunds', $r['id'], ['number' => $r['number'], 'tx' => $tx, 'cents' => $r['amount_cents']] + $this->emails($r, $operatorEmail));
            // Il file della richiesta è il documento della spesa: attribuzione ai fondi del volontario (E9b, come nel plugin).
            app(ExpenseFundService::class)->onDocumented($tx);

            return [$tx, $r];
        });
        $this->notices->send(RefundNotices::PAID, $r['id'], $r['person_id'], 'Rimborso pagato',
            'il rimborso '.self::summary($r).' è stato pagato il '.date('d/m/Y', (int) strtotime($date)).'.');

        return $tx;
    }

    /**
     * Storno in prima nota (differenza n. 3 del piano E8): un rimborso pagato il cui movimento è stato stornato torna
     * «Approvato, da pagare», senza movimento né data di pagamento, con una riga nel registro. Gira nella transazione dello storno.
     */
    public function onVoided(TransactionVoided $event): void
    {
        $rows = $this->connection()->table('app.volunteer_refunds as r')
            ->join('app.transactions as t', static fn (JoinClause $j) => $j->on('t.org_id', '=', 'r.org_id')->on('t.id', '=', 'r.tx_id'))
            ->where('r.status', RefundRules::PAID)->whereNotNull('t.voided_at')->get(['r.id', 'r.number', 'r.tx_id']);
        foreach ($rows as $row) {
            $v = get_object_vars($row);
            if (! is_string($v['id'] ?? null)) {
                continue;
            }
            // Solo se è ancora pagato: due storni insieme non scrivono due righe.
            $done = $this->connection()->table('app.volunteer_refunds')->where('id', $v['id'])->where('status', RefundRules::PAID)
                ->update(['status' => RefundRules::APPROVED, 'tx_id' => null, 'paid_on' => null, 'paid_by' => null, 'account_id' => null, 'updated_at' => now()]);
            if ($done === 0) {
                continue;
            }
            $this->audit->record('refund.unpaid', 'app.volunteer_refunds', $v['id'], ['number' => is_numeric($v['number'] ?? null) ? (int) $v['number'] : 0,
                'tx' => is_string($v['tx_id'] ?? null) ? $v['tx_id'] : null, 'voided' => $event->transactionId]);
        }
    }

    /**
     * Dentro la transazione del passaggio: blocca la riga (e, con $lockPerson, prima la persona, nello stesso ordine della
     * richiesta), la rilegge e controlla che si possa passare a $to.
     *
     * @return Refund
     */
    private function locked(string $id, string $to, bool $lockPerson = false): array
    {
        if (! Str::isUuid($id)) {
            throw new LedgerError('Richiesta non trovata.');
        }
        if ($lockPerson) {
            $personId = $this->connection()->table('app.volunteer_refunds')->where('id', $id)->value('person_id');
            if (is_string($personId)) {
                $this->lockPerson($personId);
            }
        }
        $this->connection()->table('app.volunteer_refunds')->where('id', $id)->lockForUpdate()->value('id');
        $r = $this->get($id) ?? throw new LedgerError('Richiesta non trovata.');
        if (! RefundRules::canMove($r['status'], $to)) {
            throw new LedgerError(RefundRules::moveRefusal($r['status']));
        }

        return $r;
    }

    /** @param  Refund  $r */
    private function guardSelf(array $r, ?string $operatorEmail): void
    {
        if (RefundRules::selfApprovalBlocked($operatorEmail, $r['person_email'], $this->selfApprovalAllowed())) {
            throw new LedgerError(RefundRules::SELF_BLOCKED);
        }
    }

    /**
     * Le due email nel registro, come per i fondi: un cambio di email per aggirare il controllo resta tracciato.
     *
     * @param  Refund  $r
     * @return array{operator_email: string|null, volunteer_email: string|null}
     */
    private function emails(array $r, ?string $operatorEmail): array
    {
        return ['operator_email' => RefundRules::email($operatorEmail), 'volunteer_email' => RefundRules::email($r['person_email'])];
    }

    /** @param  array<string, mixed>  $values */
    private function update(string $id, array $values): void
    {
        $this->connection()->table('app.volunteer_refunds')->where('id', $id)->update($values + ['updated_at' => now()]);
    }

    // ---------- File ed esportazione ----------

    public function download(string $id): StreamedResponse
    {
        $refund = Str::isUuid($id) ? VolunteerRefund::query()->find($id) : null;
        if ($refund === null || $refund->file_path === null || $refund->file_sha256 === null) {
            throw new LedgerError('File non trovato.');
        }
        $this->audit->record('refund.file_read', 'app.volunteer_refunds', $refund->id, ['number' => $refund->number]);
        $name = (string) ($refund->file_name ?? '');
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));

        return $this->files->download($this->context->require()->id, new StoredFile(
            $refund->file_path,
            'rimborso-'.$refund->number.(preg_match('/^[a-z0-9]{1,5}$/', $ext) === 1 ? '.'.$ext : ''),
            (string) $refund->file_mime,
            (int) $refund->file_size,
            $refund->file_sha256,
        ));
    }

    public function forgetPerson(string $personId): int
    {
        $orgId = $this->context->require()->id;
        $files = [];
        $rows = $this->connection()->table('app.volunteer_refunds')->where('person_id', $personId)->get(['id', 'file_path', 'file_mime', 'file_size', 'file_sha256']);
        foreach ($rows as $r) {
            $v = get_object_vars($r);
            if (is_string($v['file_path'] ?? null) && is_string($v['file_sha256'] ?? null)) {
                $files[] = new StoredFile($v['file_path'], 'giustificativo', is_string($v['file_mime'] ?? null) ? $v['file_mime'] : '', is_numeric($v['file_size'] ?? null) ? (int) $v['file_size'] : 0, $v['file_sha256']);
            }
        }
        if ($rows->isEmpty()) {
            return 0;
        }
        $this->connection()->table('app.volunteer_refunds')->where('person_id', $personId)->update([
            'file_path' => null, 'file_name_enc' => null, 'file_mime' => null, 'file_size' => null, 'file_sha256' => null,
            'description' => 'Dato cancellato', 'updated_at' => now(),
        ]);
        // I file si tolgono dal disco a transazione conclusa: se l'eliminazione si annulla, restano.
        if ($files !== []) {
            $delete = function () use ($orgId, $files): void {
                foreach ($files as $file) {
                    $this->files->delete($orgId, $file);
                }
            };
            $connection = $this->connection();
            if ($connection instanceof Connection) {
                $connection->afterCommit($delete);
            } else {
                $delete();
            }
        }

        return $rows->count();
    }

    /** CSV con le colonne del plugin; $status vuoto = tutte. */
    public function csv(string $status = ''): string
    {
        $kinds = RefundRules::kinds();
        $labels = RefundRules::statuses();
        $rows = [];
        foreach ($this->all($status) as $r) {
            $rows[] = [$r['number'], $r['person'], $r['expense_date'], $kinds[$r['kind']] ?? '', $r['description'], $r['km'] ?? '', Money::plain($r['amount_cents']),
                $labels[$r['status']] ?? '', $r['paid_on'] ?? '', $r['tx_id'] ?? ''];
        }
        $this->audit->record('refund.exported', 'app.volunteer_refunds', null, ['rows' => count($rows), 'status' => $status]);

        return Csv::build(['N.', 'Volontario', 'Data spesa', 'Tipo', 'Descrizione', 'Km', 'Importo', 'Stato', 'Pagato il', 'Movimento di prima nota'], $rows);
    }

    // ---------- Supporto ----------

    private function lockPerson(string $personId): void
    {
        $this->connection()->select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ['refunds:'.$this->context->require()->id.':'.$personId]);
    }

    /** Il prossimo «N.», sotto il blocco della numerazione (l'unicità la garantisce anche il database). */
    private function nextNumber(): int
    {
        $this->connection()->select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ['refunds-number:'.$this->context->require()->id]);
        $max = $this->connection()->table('app.volunteer_refunds')->max('number');

        return (is_numeric($max) ? (int) $max : 0) + 1;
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
