<?php

declare(strict_types=1);

namespace App\Modules\Contabilita\Watch;

use App\Modules\Audit\Contracts\AuditLog;
use App\Modules\Contabilita\Contracts\AttachmentsAdded;
use App\Modules\Contabilita\Contracts\LedgerError;
use App\Modules\Contabilita\Contracts\Money;
use App\Modules\Contabilita\Ledger\FundService;
use App\Modules\Contabilita\Rules\FundWatchRules;
use App\Modules\Core\Contracts\Feature;
use App\Modules\Core\Contracts\Features;
use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Documenti\Contracts\Csv;
use Illuminate\Contracts\Auth\Factory as Auth;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Str;

/**
 * Spese attribuite ai fondi (dal plugin, ExpenseFunds, passo E9b; nel plugin funzione di Pro Fiscale).
 *
 * Un fondo accantona i pagamenti di un corso per rimborsare il volontario; la spesa che il volontario ha sostenuto, quando
 * è documentata (scontrino o fattura allegati, o file del rimborso), dimostra a cosa servono quelle somme. L'attribuzione
 * collega una spesa a uno o più fondi, aperti o già liquidati, finché la documentazione copre quanto accantonato. Si fa da
 * sola quando arrivano i documenti, si può scegliere a mano e si annulla. La riga senza fondo vuol dire «nessun fondo, non
 * attribuire». Spento l'interruttore SAAS_FUND_WATCH (o i fondi), non fa nulla.
 *
 * @phpstan-type Coverage array{id: string, name: string, person_id: string|null, person: string, activity_id: string|null, created_at: string, closed_at: string|null, accrued: int, documented: int, missing: int}
 * @phpstan-type Uncovered array{id: string, tx_date: string, description: string, person_id: string|null, person: string, activity_id: string|null, amount_cents: int, attributed: int, remaining: int}
 * @phpstan-type Credit array{person_id: string, name: string, accrued: int, documented: int, credit: int}
 * @phpstan-type Recent array{tx_id: string, tx_date: string, description: string, amount_cents: int, parts: list<array{fund: string, cents: int, source: string}>}
 * @phpstan-type Allocation array{id: string, fund_id: string, cents: int, source: string, name: string}
 */
final readonly class ExpenseFundService
{
    public const AUTO = 'auto';

    public const MANUAL = 'manual';

    public function __construct(
        private DatabaseManager $db,
        private OrgContext $context,
        private AuditLog $audit,
        private Auth $auth,
        private FundService $funds,
        private WatchSettings $settings,
        private Features $features,
    ) {}

    public function enabled(): bool
    {
        return $this->features->enabled(Feature::FundWatch);
    }

    /** Attribuzione automatica accesa: interruttore e impostazione dell'associazione. */
    public function autoOn(): bool
    {
        return $this->enabled() && $this->settings->on('watch_auto_attribute');
    }

    // ---------- Agganci ----------

    /**
     * Dopo la registrazione di una spesa dal modulo: se chi registra ha scelto un fondo (o «nessuno») si applica subito;
     * altrimenti si aspettano i documenti. Un errore non ferma la registrazione: resta nel registro delle azioni.
     */
    public function onRecorded(string $txId, string $choice): void
    {
        if (! $this->enabled()) {
            return;
        }
        try {
            if ($choice === 'none') {
                $this->markNone($txId);
            } elseif (Str::isUuid($choice)) {
                $this->attach($txId, $choice, self::MANUAL);
            }
        } catch (LedgerError $e) {
            $this->audit->record('expense_fund.skipped', 'app.transactions', $txId, ['reason' => $e->getMessage()]);
        }
    }

    /** Dopo l'aggiunta dei documenti a una spesa (passo E9a): se serve, attribuzione automatica. */
    public function onAttachments(AttachmentsAdded $event): void
    {
        $this->onDocumented($event->transactionId);
    }

    /** La spesa ha appena avuto il suo documento (allegato, o pagamento di un rimborso con il file). */
    public function onDocumented(string $txId): void
    {
        if ($this->autoOn()) {
            $this->auto($txId);
        }
    }

    // ---------- Documentazione e coperture ----------

    /** La spesa ha un documento: un allegato attivo, oppure il file di una richiesta di rimborso pagata con quel movimento. */
    public function documented(string $txId): bool
    {
        return $this->connection()->table('app.transaction_attachments')->where('transaction_id', $txId)->whereNull('removed_at')->exists()
            || $this->connection()->table('app.volunteer_refunds')->where('tx_id', $txId)->whereNotNull('file_path')->exists();
    }

    /** Il movimento è il pagamento di un fondo estinto (non è una spesa da attribuire). */
    public function isPayout(string $txId): bool
    {
        return $this->connection()->table('app.fund_entries')->where('kind', 'payout')->where('tx_id', $txId)->exists();
    }

    /**
     * Tutti i fondi (aperti e liquidati) con quanto è stato accantonato, quanto è documentato e quanto manca. Accantonato =
     * quote meno liberazioni (senza le voci di un incasso stornato; la moneta interna non conta); documentato = attribuzioni
     * attive di spese non annullate.
     *
     * @return list<Coverage>
     */
    public function coverage(): array
    {
        $rows = $this->connection()->select(<<<'SQL'
            SELECT f.id, f.name, f.person_id, f.activity_id, f.created_at, f.closed_at, p.first_name, p.last_name,
                   coalesce(a.cents, 0) AS accrued, coalesce(d.cents, 0) AS documented
            FROM app.funds f
            LEFT JOIN app.people p ON p.org_id = f.org_id AND p.id = f.person_id
            LEFT JOIN (
                SELECT e.fund_id, sum(CASE e.kind WHEN 'share' THEN e.cents WHEN 'release' THEN -e.cents ELSE 0 END) AS cents
                FROM app.fund_entries e LEFT JOIN app.transactions t ON t.org_id = e.org_id AND t.id = e.tx_id
                WHERE t.voided_at IS NULL GROUP BY e.fund_id
            ) a ON a.fund_id = f.id
            LEFT JOIN (
                SELECT x.fund_id, sum(x.cents) AS cents
                FROM app.expense_funds x JOIN app.transactions t ON t.org_id = x.org_id AND t.id = x.tx_id AND t.voided_at IS NULL
                WHERE x.undone_at IS NULL AND x.fund_id IS NOT NULL GROUP BY x.fund_id
            ) d ON d.fund_id = f.id
            ORDER BY f.created_at, f.id
        SQL);
        $out = [];
        foreach ($rows as $r) {
            $v = Row::of($r);
            $accrued = max(0, Row::int($v, 'accrued'));
            $documented = Row::int($v, 'documented');
            $first = Row::str($v, 'first_name');
            $last = Row::str($v, 'last_name');
            $personId = Row::str($v, 'person_id');
            $out[] = ['id' => Row::text($v, 'id'), 'name' => Row::fund(Row::text($v, 'name'), Row::str($v, 'activity_id'), $first, $last),
                'person_id' => $personId, 'person' => $personId === null ? '' : Row::person($first, $last),
                'activity_id' => Row::str($v, 'activity_id'), 'created_at' => Row::text($v, 'created_at'), 'closed_at' => Row::str($v, 'closed_at'),
                'accrued' => $accrued, 'documented' => $documented, 'missing' => max(0, $accrued - $documented)];
        }

        return $out;
    }

    /**
     * Attribuzioni attive di una spesa.
     *
     * @return list<Allocation>
     */
    public function allocations(string $txId): array
    {
        $out = [];
        foreach ($this->connection()->table('app.expense_funds as x')->join('app.funds as f', static fn (JoinClause $j): JoinClause => $j->on('f.org_id', '=', 'x.org_id')->on('f.id', '=', 'x.fund_id'))
            ->leftJoin('app.people as p', static fn (JoinClause $j): JoinClause => $j->on('p.org_id', '=', 'f.org_id')->on('p.id', '=', 'f.person_id'))
            ->where('x.tx_id', $txId)->whereNull('x.undone_at')->whereNotNull('x.fund_id')->orderBy('x.id')
            ->get(['x.id', 'x.fund_id', 'x.cents', 'x.source', 'f.name', 'f.activity_id', 'p.first_name', 'p.last_name']) as $r) {
            $v = Row::of($r);
            $out[] = ['id' => Row::text($v, 'id'), 'fund_id' => Row::text($v, 'fund_id'), 'cents' => Row::int($v, 'cents'), 'source' => Row::text($v, 'source'),
                'name' => Row::fund(Row::text($v, 'name'), Row::str($v, 'activity_id'), Row::str($v, 'first_name'), Row::str($v, 'last_name'))];
        }

        return $out;
    }

    private function hasRows(string $txId): bool
    {
        return $this->connection()->table('app.expense_funds')->where('tx_id', $txId)->exists();
    }

    /** @return array{id: string, type: string, amount_cents: int, person_id: string|null, activity_id: string|null, fiscal_year: int, voided: bool}|null */
    private function tx(string $txId): ?array
    {
        if (! Str::isUuid($txId)) {
            return null;
        }
        $r = $this->connection()->table('app.transactions')->where('id', $txId)->first(['id', 'type', 'amount_cents', 'person_id', 'activity_id', 'fiscal_year', 'voided_at', 'reversal']);
        if ($r === null) {
            return null;
        }
        $v = Row::of($r);

        // Lo storno dell'entrata (restituzione di un incasso) non è una spesa da coprire con un fondo: tipo «reversal».
        return ['id' => Row::text($v, 'id'), 'type' => in_array($v['reversal'] ?? false, [true, 1, 't', '1'], true) ? 'reversal' : Row::text($v, 'type'), 'amount_cents' => Row::int($v, 'amount_cents'), 'person_id' => Row::str($v, 'person_id'),
            'activity_id' => Row::str($v, 'activity_id'), 'fiscal_year' => Row::int($v, 'fiscal_year'), 'voided' => ($v['voided_at'] ?? null) !== null];
    }

    // ---------- Attribuzione ----------

    /**
     * Attribuzione automatica: se la spesa è documentata e non è mai stata attribuita (né annullata, né esclusa a mano), la
     * divide tra i fondi del volontario che l'ha sostenuta; per chi non è volontario o senza beneficiario, tra i fondi con
     * documentazione scoperta (prima quelli della stessa attività, poi i più vecchi). Aperti o liquidati, fino a coprire
     * quanto manca. Il resto di un volontario va al suo fondo aperto più recente (o a uno nuovo): resta in credito.
     *
     * @return array<string, int> fondo => centesimi attribuiti
     */
    public function auto(string $txId): array
    {
        $tx = $this->tx($txId);
        if ($tx === null || $tx['type'] !== 'expense' || $tx['voided'] || $this->hasRows($txId) || $this->isPayout($txId) || ! $this->documented($txId)) {
            return [];
        }

        /** @return array<string, int> */
        $work = function () use ($tx): array {
            $this->lock();
            if ($this->hasRows($tx['id'])) {
                return [];
            }
            $own = [];
            $all = [];
            foreach ($this->coverage() as $f) {
                if ($f['missing'] <= 0) {
                    continue;
                }
                $all[] = $f;
                if ($tx['person_id'] !== null && $f['person_id'] === $tx['person_id']) {
                    $own[] = $f;
                }
            }
            $volunteer = $tx['person_id'] !== null && $this->connection()->table('app.people')->where('id', $tx['person_id'])->value('type') === 'volunteer';
            // Un volontario: solo i suoi fondi (oltre, resta a lui in credito). Chi non lo è: se ha un fondo con documentazione
            // scoperta la spesa è sua, ai suoi fondi; altrimenti si distribuisce tra i fondi con documentazione scoperta.
            $candidates = $volunteer ? $own : ($own !== [] ? $own : $all);
            $room = [];
            foreach (FundWatchRules::orderFunds($candidates, $tx['activity_id']) as $f) {
                $room[$f['id']] = $f['missing'];
            }
            $parts = FundWatchRules::split($tx['amount_cents'], $room);
            $rest = $tx['amount_cents'] - (int) array_sum($parts);
            if ($volunteer && $rest > 0 && $tx['person_id'] !== null) {
                $target = $this->creditFund($tx['person_id']);
                $parts[$target] = ($parts[$target] ?? 0) + $rest;
            }
            foreach ($parts as $fundId => $cents) {
                $this->insert($tx['id'], $fundId, $cents, self::AUTO);
            }
            if ($parts !== []) {
                $this->audit->record('expense_fund.auto', 'app.transactions', $tx['id'], ['funds' => array_map(static fn (string $fund, int $cents): string => $fund.':'.$cents, array_keys($parts), array_values($parts))]);
            }

            return $parts;
        };

        return $this->connection()->transaction($work);
    }

    /** Il fondo che porta il credito di un volontario: il suo fondo aperto più recente, o uno nuovo se non ne ha. */
    private function creditFund(string $personId): string
    {
        $id = $this->connection()->table('app.funds')->where('person_id', $personId)->whereNull('closed_at')->orderByDesc('created_at')->orderByDesc('id')->value('id');
        if (is_string($id)) {
            return $id;
        }
        $p = $this->connection()->table('app.people')->where('id', $personId)->first(['first_name', 'last_name']);
        $v = $p === null ? [] : Row::of($p);

        return $this->funds->create('Rimborso '.trim(Row::text($v, 'first_name').' '.Row::text($v, 'last_name')).' — spese anticipate', null, $personId, 0, null);
    }

    /**
     * Volontari in credito: le spese documentate attribuite ai suoi fondi superano quanto è stato accantonato. Si sana da
     * solo con i futuri incassi dei suoi corsi, o versando una somma nel fondo.
     *
     * @return list<Credit>
     */
    public function credits(): array
    {
        $by = [];
        foreach ($this->coverage() as $f) {
            if ($f['person_id'] === null) {
                continue;
            }
            $b = $by[$f['person_id']] ?? ['name' => $f['person'], 'accrued' => 0, 'documented' => 0];
            $by[$f['person_id']] = ['name' => $b['name'], 'accrued' => $b['accrued'] + $f['accrued'], 'documented' => $b['documented'] + $f['documented']];
        }
        $out = [];
        foreach ($by as $pid => $v) {
            if ($v['documented'] > $v['accrued']) {
                $out[] = ['person_id' => (string) $pid, 'name' => $v['name'], 'accrued' => $v['accrued'], 'documented' => $v['documented'], 'credit' => $v['documented'] - $v['accrued']];
            }
        }
        usort($out, static fn (array $a, array $b): int => $b['credit'] <=> $a['credit']);

        return $out;
    }

    /**
     * Attribuzione a mano di una spesa a un fondo (aperto o liquidato): al massimo quanto resta della spesa e quanto manca
     * al fondo. Vale anche per una spesa senza documenti.
     *
     * @return int centesimi attribuiti
     */
    public function attach(string $txId, string $fundId, string $source = self::MANUAL): int
    {
        $tx = $this->tx($txId);
        if ($tx === null || $tx['type'] !== 'expense' || $tx['voided']) {
            throw new LedgerError('Spesa non trovata o annullata.');
        }
        $this->assertOpenYear($tx['fiscal_year']);

        return $this->connection()->transaction(function () use ($tx, $fundId, $source): int {
            $this->lock();
            $fund = null;
            foreach ($this->coverage() as $f) {
                if ($f['id'] === $fundId) {
                    $fund = $f;
                }
            }
            if ($fund === null) {
                throw new LedgerError('Fondo non trovato.');
            }
            $already = (int) array_sum(array_column($this->allocations($tx['id']), 'cents'));
            $cents = min($tx['amount_cents'] - $already, $fund['missing']);
            if ($cents <= 0) {
                throw new LedgerError($fund['missing'] <= 0 ? 'Il fondo «'.$fund['name'].'» è già coperto dai documenti.' : 'La spesa è già attribuita per intero.');
            }
            $this->insert($tx['id'], $fundId, $cents, $source);
            $this->audit->record('expense_fund.attached', 'app.transactions', $tx['id'], ['fund' => $fundId, 'cents' => $cents]);

            return $cents;
        });
    }

    /** «Nessun fondo»: la spesa non si attribuisce, nemmeno quando arrivano i documenti. */
    public function markNone(string $txId): void
    {
        if ($this->hasRows($txId)) {
            return;
        }
        $this->insert($txId, null, 0, self::MANUAL);
        $this->audit->record('expense_fund.none', 'app.transactions', $txId);
    }

    /**
     * Annulla le attribuzioni di una spesa (automatiche o a mano): le righe annullate restano e la spesa non viene
     * riattribuita da sola.
     *
     * @return int attribuzioni annullate
     */
    public function undo(string $txId): int
    {
        $tx = $this->tx($txId);
        if ($tx === null) {
            throw new LedgerError('Spesa non trovata.');
        }
        $this->assertOpenYear($tx['fiscal_year']);
        $n = $this->connection()->table('app.expense_funds')->where('tx_id', $txId)->whereNull('undone_at')->whereNotNull('fund_id')
            ->update(['undone_at' => now(), 'undone_by' => $this->userId()]);
        if ($n > 0) {
            $this->audit->record('expense_fund.undone', 'app.transactions', $txId, ['rows' => $n]);
        }

        return $n;
    }

    // ---------- Elenchi ----------

    /**
     * Spese documentate non (del tutto) rimborsate: con beneficiario, con documento, non annullate, di cui resta una parte
     * non attribuita a nessun fondo, negli ultimi mesi dell'impostazione «watch_lookback_months».
     *
     * @return list<Uncovered>
     */
    public function uncoveredExpenses(): array
    {
        $since = now('Europe/Rome')->subMonthsNoOverflow($this->settings->get('watch_lookback_months'))->toDateString();
        $rows = $this->connection()->select(<<<'SQL'
            SELECT t.id, t.tx_date, t.description, t.person_id, t.activity_id, t.amount_cents, p.first_name, p.last_name,
                   coalesce((SELECT sum(x.cents) FROM app.expense_funds x WHERE x.org_id = t.org_id AND x.tx_id = t.id AND x.undone_at IS NULL AND x.fund_id IS NOT NULL), 0) AS attributed
            FROM app.transactions t
            LEFT JOIN app.people p ON p.org_id = t.org_id AND p.id = t.person_id
            WHERE t.voided_at IS NULL AND t.type = 'expense' AND NOT t.reversal AND t.person_id IS NOT NULL AND t.tx_date >= ?
              AND NOT EXISTS (SELECT 1 FROM app.fund_entries e WHERE e.org_id = t.org_id AND e.tx_id = t.id AND e.kind = 'payout')
              AND NOT EXISTS (SELECT 1 FROM app.expense_funds n WHERE n.org_id = t.org_id AND n.tx_id = t.id AND n.fund_id IS NULL)
              AND (EXISTS (SELECT 1 FROM app.transaction_attachments a WHERE a.org_id = t.org_id AND a.transaction_id = t.id AND a.removed_at IS NULL)
                   OR EXISTS (SELECT 1 FROM app.volunteer_refunds r WHERE r.org_id = t.org_id AND r.tx_id = t.id AND r.file_path IS NOT NULL))
            ORDER BY t.tx_date DESC, t.id DESC
            LIMIT 500
        SQL, [$since]);
        $out = [];
        foreach ($rows as $r) {
            $v = Row::of($r);
            $amount = Row::int($v, 'amount_cents');
            $attributed = Row::int($v, 'attributed');
            if ($amount - $attributed > 0) {
                $out[] = ['id' => Row::text($v, 'id'), 'tx_date' => substr(Row::text($v, 'tx_date'), 0, 10), 'description' => Row::text($v, 'description'),
                    'person_id' => Row::str($v, 'person_id'), 'person' => Row::person(Row::str($v, 'first_name'), Row::str($v, 'last_name')),
                    'activity_id' => Row::str($v, 'activity_id'), 'amount_cents' => $amount, 'attributed' => $attributed, 'remaining' => $amount - $attributed];
            }
        }

        return $out;
    }

    /**
     * Spese documentate senza beneficiario e senza nessuna attribuzione (richiesta dell'Audit, 1/12/2026): nel gestionale
     * chi registra non è una persona, quindi senza beneficiario la spesa non si attribuisce da sola. Qui compare con il
     * motivo, finché non la si attribuisce a mano o la si segna «Nessun fondo».
     *
     * @return list<array{id: string, tx_date: string, description: string, amount_cents: int, reason: string}>
     */
    public function unassignedExpenses(): array
    {
        $since = now('Europe/Rome')->subMonthsNoOverflow($this->settings->get('watch_lookback_months'))->toDateString();
        $rows = $this->connection()->select(<<<'SQL'
            SELECT t.id, t.tx_date, t.description, t.amount_cents
            FROM app.transactions t
            WHERE t.voided_at IS NULL AND t.type = 'expense' AND NOT t.reversal AND t.person_id IS NULL AND t.tx_date >= ?
              AND NOT EXISTS (SELECT 1 FROM app.fund_entries e WHERE e.org_id = t.org_id AND e.tx_id = t.id AND e.kind = 'payout')
              AND NOT EXISTS (SELECT 1 FROM app.expense_funds x WHERE x.org_id = t.org_id AND x.tx_id = t.id)
              AND EXISTS (SELECT 1 FROM app.transaction_attachments a WHERE a.org_id = t.org_id AND a.transaction_id = t.id AND a.removed_at IS NULL)
            ORDER BY t.tx_date DESC, t.id DESC
            LIMIT 500
        SQL, [$since]);
        $out = [];
        foreach ($rows as $r) {
            $v = Row::of($r);
            $out[] = ['id' => Row::text($v, 'id'), 'tx_date' => substr(Row::text($v, 'tx_date'), 0, 10), 'description' => Row::text($v, 'description'),
                'amount_cents' => Row::int($v, 'amount_cents'), 'reason' => 'Senza beneficiario: non si attribuisce da sola. Attribuiscila a mano a un fondo, oppure segna «Nessun fondo».'];
        }

        return $out;
    }

    /**
     * Fondi accantonati non documentati (o documentati solo in parte), aperti o liquidati.
     *
     * @return list<Coverage>
     */
    public function undocumentedFunds(): array
    {
        return array_values(array_filter($this->coverage(), static fn (array $f): bool => $f['missing'] > 0));
    }

    /**
     * Le ultime spese attribuite, con le parti tra i fondi, per poterle annullare.
     *
     * @return list<Recent>
     */
    public function recent(int $limit = 20): array
    {
        $rows = $this->connection()->table('app.expense_funds as x')
            ->join('app.funds as f', static fn (JoinClause $j): JoinClause => $j->on('f.org_id', '=', 'x.org_id')->on('f.id', '=', 'x.fund_id'))
            ->join('app.transactions as t', static fn (JoinClause $j): JoinClause => $j->on('t.org_id', '=', 'x.org_id')->on('t.id', '=', 'x.tx_id'))
            ->leftJoin('app.people as p', static fn (JoinClause $j): JoinClause => $j->on('p.org_id', '=', 'f.org_id')->on('p.id', '=', 'f.person_id'))
            ->whereNull('t.voided_at')->whereNull('x.undone_at')->whereNotNull('x.fund_id')->orderByDesc('x.id')->limit(max(1, $limit) * 3)
            ->get(['x.tx_id', 'x.cents', 'x.source', 'f.name', 'f.activity_id', 'p.first_name', 'p.last_name', 't.tx_date', 't.description', 't.amount_cents']);
        $out = [];
        foreach ($rows as $r) {
            $v = Row::of($r);
            $id = Row::text($v, 'tx_id');
            $item = $out[$id] ?? ['tx_id' => $id, 'tx_date' => substr(Row::text($v, 'tx_date'), 0, 10), 'description' => Row::text($v, 'description'),
                'amount_cents' => Row::int($v, 'amount_cents'), 'parts' => []];
            $item['parts'][] = ['fund' => Row::fund(Row::text($v, 'name'), Row::str($v, 'activity_id'), Row::str($v, 'first_name'), Row::str($v, 'last_name')),
                'cents' => Row::int($v, 'cents'), 'source' => Row::text($v, 'source')];
            $out[$id] = $item;
        }

        return array_slice(array_values($out), 0, $limit);
    }

    public function uncoveredCsv(): string
    {
        $rows = [];
        foreach ($this->uncoveredExpenses() as $r) {
            $rows[] = [$r['tx_date'], $r['person'], $r['description'], Money::plain($r['amount_cents']), Money::plain($r['attributed']), Money::plain($r['remaining'])];
        }

        return Csv::build(['Data', 'Beneficiario', 'Descrizione', 'Importo', 'Attribuito ai fondi', 'Non attribuito'], $rows);
    }

    public function undocumentedCsv(): string
    {
        $rows = [];
        foreach ($this->undocumentedFunds() as $f) {
            $rows[] = [$f['name'], $f['closed_at'] === null ? 'aperto' : 'liquidato', Money::plain($f['accrued']), Money::plain($f['documented']), Money::plain($f['missing'])];
        }

        return Csv::build(['Fondo', 'Stato', 'Accantonato', 'Documentato', 'Da documentare'], $rows);
    }

    /** Dopo il salvataggio di una spesa: a quale fondo (e per quanto) è stata attribuita, e dove cambiarla. */
    public function savedNote(string $txId): string
    {
        if (! $this->enabled()) {
            return '';
        }
        $parts = array_map(static fn (array $a): string => $a['name'].' ('.Money::format($a['cents']).')', $this->allocations($txId));
        if ($parts !== []) {
            return ' Attribuita al fondo: '.implode(' + ', $parts).'. Per cambiarla: Fondi → Spese e fondi → Attribuzioni recenti.';
        }

        return $this->autoOn() ? ' Non è ancora attribuita a un fondo: succede in automatico quando alleghi un documento e c\'è un fondo ancora da documentare.' : '';
    }

    // ---------- Supporto ----------

    /** Le attribuzioni di un anno fiscale chiuso non cambiano più (il chiuso è chiuso). */
    private function assertOpenYear(int $year): void
    {
        if ($this->connection()->table('app.fiscal_years')->where('year', $year)->where('status', 'closed')->exists()) {
            throw new LedgerError('L\'anno fiscale '.$year.' è chiuso: per modificarlo va riaperto.');
        }
    }

    private function insert(string $txId, ?string $fundId, int $cents, string $source): void
    {
        $this->connection()->table('app.expense_funds')->insert(['org_id' => $this->context->require()->id, 'id' => Str::uuid7()->toString(), 'tx_id' => $txId,
            'fund_id' => $fundId, 'cents' => $cents, 'source' => $source, 'created_by' => $this->userId()]);
    }

    /** Un'attribuzione alla volta per associazione: due spese documentate insieme non riempiono due volte lo stesso fondo. */
    private function lock(): void
    {
        $this->connection()->select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ['expense-funds:'.$this->context->require()->id]);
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
