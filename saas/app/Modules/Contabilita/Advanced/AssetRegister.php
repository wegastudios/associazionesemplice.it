<?php

declare(strict_types=1);

namespace App\Modules\Contabilita\Advanced;

use App\Modules\Audit\Contracts\AuditLog;
use App\Modules\Contabilita\Contracts\LedgerError;
use App\Modules\Contabilita\Contracts\Money;
use App\Modules\Contabilita\Rules\AssetRules;
use App\Modules\Contabilita\Rules\ChartRules;
use App\Modules\Contabilita\Rules\VatRules;
use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Core\Contracts\OrgSettings;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Str;

/**
 * Il registro dei cespiti (fase F3): aggiungere, dismettere e togliere i beni. DA FAR CONTROLLARE AI CONSULENTI.
 * Un bene comprato da quando si usa il gestionale si collega alla sua spesa della prima nota; uno comprato prima si
 * scrive con l'ammortamento già fatto. Niente che cambi un anno fiscale chiuso.
 */
final readonly class AssetRegister
{
    /** La soglia dei beni di piccolo valore scelta dall'ente, in centesimi; vuota = {@see AssetRules::SMALL_VALUE}. */
    public const SMALL_KEY = 'contabilita.small_asset_threshold';

    public function __construct(
        private DatabaseManager $db,
        private OrgContext $context,
        private AuditLog $audit,
        private AssetBook $book,
        private DoubleEntry $ledger,
        private OrgSettings $settings,
    ) {}

    /** Fino a questo costo (compreso) il bene va a costo dell'anno e non nel registro. */
    public function smallThreshold(): int
    {
        $v = $this->settings->get(self::SMALL_KEY);

        return is_numeric($v) ? (int) $v : AssetRules::SMALL_VALUE;
    }

    /** @throws LedgerError */
    public function saveSmallThreshold(int $cents): void
    {
        if ($cents < 0 || $cents > 100_000_000) {
            throw new LedgerError('Soglia dei beni di piccolo valore non valida.');
        }
        $this->settings->set(self::SMALL_KEY, $cents === AssetRules::SMALL_VALUE ? null : $cents);
        $this->audit->record('double_entry.small_threshold', null, null, ['cents' => $cents]);
    }

    /**
     * I beni con quota dell'anno, fondo a fine anno e residuo.
     *
     * @return list<array{id: string, name: string, kind: string, account: string, cost: int, rate_bp: int, half_first: bool, method: string, donated: bool, acquired_on: string, disposed_on: string|null, linked: bool, quota: int, fund: int, residual: int}>
     */
    public function register(int $year): array
    {
        $out = [];
        foreach ($this->book->assets() as $a) {
            if ($a['acquired_year'] > $year) {
                continue;
            }
            $p = $this->book->position($a, $year);
            $out[] = ['id' => $a['id'], 'name' => $a['name'], 'kind' => $a['kind'], 'account' => $a['account'], 'cost' => $a['cost'], 'rate_bp' => $a['rate_bp'], 'half_first' => $a['half_first'], 'method' => $a['method'], 'donated' => $a['donated'],
                'acquired_on' => $a['acquired_on'], 'disposed_on' => $a['disposed_on'], 'linked' => $a['tx_id'] !== null] + $p;
        }

        return $out;
    }

    /**
     * Le spese dell'anno che si possono collegare a un bene: non annullate, non storni, non pagate da un fondo, non già collegate.
     *
     * @return list<array{id: string, date: string, description: string, net: int}>
     */
    public function linkable(int $year): array
    {
        $out = [];
        foreach ($this->connection()->select(<<<'SQL'
            SELECT t.id, t.tx_date, t.description, t.amount_cents, t.vat_cents, t.vat_deductible_bp, y.prorata_bp FROM app.transactions t
            LEFT JOIN app.vat_years y ON y.org_id = t.org_id AND y.year = extract(year FROM t.tx_date)::int
            WHERE t.fiscal_year = ? AND t.type = 'expense' AND NOT t.reversal AND t.voided_at IS NULL
              AND NOT EXISTS (SELECT 1 FROM app.gl_assets a WHERE a.org_id = t.org_id AND a.tx_id = t.id)
              AND NOT EXISTS (SELECT 1 FROM app.fund_entries fe WHERE fe.org_id = t.org_id AND fe.tx_id = t.id AND fe.kind = 'payout')
            ORDER BY t.tx_date DESC, t.created_at DESC LIMIT 300
        SQL, [$year]) as $r) {
            if (is_object($r) && is_string($r->id ?? null) && is_string($r->tx_date ?? null) && is_numeric($r->amount_cents ?? null) && is_numeric($r->vat_cents ?? null)) {
                $n = static fn (string $k): ?int => is_numeric($r->{$k} ?? null) ? (int) $r->{$k} : null;
                $out[] = ['id' => $r->id, 'date' => substr($r->tx_date, 0, 10), 'description' => is_string($r->description ?? null) ? $r->description : '',
                    'net' => (int) $r->amount_cents - VatRules::deductible((int) $r->vat_cents, $n('vat_deductible_bp'), $n('prorata_bp'))];
            }
        }

        return $out;
    }

    /**
     * Un bene nuovo. Con la spesa ($txId) costo e data vengono dalla prima nota; senza, il bene è di prima del primo anno
     * fiscale e si scrive con l'ammortamento già fatto.
     *
     * @throws LedgerError
     */
    public function add(string $name, string $kind, int $rateBp, bool $halfFirst, string $costCode, ?string $txId, int $cost = 0, string $acquiredOn = '', int $prior = 0, string $method = AssetRules::STRAIGHT, bool $donated = false): string
    {
        $name = trim($name);
        $k = AssetRules::kind($kind) ?? throw new LedgerError('Scegli il tipo di bene.');
        if ($name === '' || mb_strlen($name) > 120) {
            throw new LedgerError('Scrivi il nome del bene (al massimo 120 caratteri).');
        }
        if (! in_array($method, [AssetRules::STRAIGHT, AssetRules::DECLINING], true)) {
            throw new LedgerError('Scegli il piano di ammortamento: quote costanti o decrescenti.');
        }
        if ($rateBp < 1 || $rateBp > AssetRules::MAX_RATE_BP) {
            throw new LedgerError('L\'aliquota deve stare tra 0,01% e 100%.');
        }
        if (! isset($this->ledger->names()[$costCode]) || ChartRules::nature($costCode) !== ChartRules::COST) {
            throw new LedgerError('Scegli un conto di costo per gli ammortamenti.');
        }
        $c = $this->connection();
        if ($txId !== null) {
            $tx = $c->table('app.transactions')->where('id', $txId)->first(['tx_date', 'type', 'reversal', 'voided_at', 'amount_cents', 'vat_cents', 'vat_deductible_bp']);
            if (! is_object($tx) || ($tx->type ?? '') !== 'expense' || (bool) ($tx->reversal ?? false) || ($tx->voided_at ?? null) !== null
                || ! is_string($tx->tx_date ?? null) || ! is_numeric($tx->amount_cents ?? null) || ! is_numeric($tx->vat_cents ?? null)) {
                throw new LedgerError('Scegli una spesa valida della prima nota.');
            }
            if ($c->table('app.gl_assets')->where('tx_id', $txId)->exists()) {
                throw new LedgerError('Questa spesa è già collegata a un bene.');
            }
            $acquiredOn = substr($tx->tx_date, 0, 10);
            // Il costo del bene comprende l'IVA che non si detrae (spesa promiscua, pro-rata dell'anno), come in partita doppia.
            $cost = (int) $tx->amount_cents - $this->deductibleVat((int) $tx->vat_cents, is_numeric($tx->vat_deductible_bp ?? null) ? (int) $tx->vat_deductible_bp : null, (int) substr($acquiredOn, 0, 4));
            $prior = 0;
            if ($cost <= $this->smallThreshold()) {
                throw new LedgerError('Bene di piccolo valore (fino a '.Money::format($this->smallThreshold()).'): il costo va tutto nell\'anno e non nel registro. La soglia si cambia nel registro dei cespiti.');
            }
        } elseif ($donated) {
            // Ricevuto in dono da quando si usa il gestionale: niente spesa, entra al valore normale con il provento in A.R4.
            $first = $c->table('app.fiscal_years')->min('starts_on');
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $acquiredOn) !== 1 || strtotime($acquiredOn) === false) {
                throw new LedgerError('Scrivi la data in cui avete ricevuto il bene.');
            }
            if (! is_string($first) || $acquiredOn < substr($first, 0, 10)) {
                throw new LedgerError('Un bene ricevuto in dono prima di usare il gestionale si scrive come bene di prima, con l\'ammortamento già fatto.');
            }
            if ($cost <= 0) {
                throw new LedgerError('Scrivi il valore normale del bene.');
            }
            $prior = 0;
        } else {
            $first = $c->table('app.fiscal_years')->min('starts_on');
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $acquiredOn) !== 1 || strtotime($acquiredOn) === false) {
                throw new LedgerError('Scrivi la data d\'acquisto.');
            }
            if (is_string($first) && $acquiredOn >= substr($first, 0, 10)) {
                throw new LedgerError('Per un bene comprato da quando usi il gestionale collega la spesa della prima nota; se l\'avete ricevuto in dono, scegli «ricevuto in dono».');
            }
            if ($cost <= 0) {
                throw new LedgerError('Scrivi il costo del bene.');
            }
            if ($prior < 0 || $prior > $cost) {
                throw new LedgerError('L\'ammortamento già fatto non può superare il costo.');
            }
        }
        $this->assertOpenFrom(max($this->book->yearFor($acquiredOn), $this->book->firstYear()));
        $id = (string) Str::uuid();
        $c->table('app.gl_assets')->insert(['org_id' => $this->context->require()->id, 'id' => $id, 'name' => $name, 'kind' => $kind, 'account' => $k['account'], 'cost_code' => $costCode,
            'cost_cents' => $cost, 'prior_cents' => $prior, 'acquired_on' => $acquiredOn, 'rate_bp' => $rateBp, 'half_first' => $halfFirst, 'method' => $method, 'donated' => $donated && $txId === null, 'tx_id' => $txId]);
        $this->audit->record('double_entry.asset_added', 'app.gl_assets', null, ['id' => $id]);

        return $id;
    }

    /** Dismette il bene a una data, o toglie la dismissione con null. @throws LedgerError */
    public function dispose(string $id, ?string $date): void
    {
        $a = $this->find($id);
        if ($date === null) {
            if ($a['disposed_on'] === null) {
                return;
            }
            $this->assertOpenFrom((int) $a['disposed_year']);
        } else {
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) !== 1 || $date < $a['acquired_on']) {
                throw new LedgerError('La dismissione non può venire prima dell\'acquisto.');
            }
            if ($date > now('Europe/Rome')->toDateString()) {
                throw new LedgerError('La data della dismissione non può essere futura.');
            }
            $this->assertOpenFrom($this->book->yearFor($date));
        }
        $this->connection()->table('app.gl_assets')->where('id', $id)->update(['disposed_on' => $date]);
        $this->audit->record($date === null ? 'double_entry.asset_restored' : 'double_entry.asset_disposed', 'app.gl_assets', null, ['id' => $id]);
    }

    /** Toglie un bene scritto per sbaglio, se nessun anno toccato è chiuso. @throws LedgerError */
    public function remove(string $id): void
    {
        $a = $this->find($id);
        $this->assertOpenFrom(max($a['acquired_year'], $this->book->firstYear()));
        $this->connection()->table('app.gl_assets')->where('id', $id)->delete();
        $this->audit->record('double_entry.asset_removed', 'app.gl_assets', null, ['id' => $id]);
    }

    /**
     * @return array{id: string, name: string, kind: string, account: string, cost_code: string, cost: int, prior: int, acquired_on: string, rate_bp: int, half_first: bool, tx_id: string|null, disposed_on: string|null, acquired_year: int, disposed_year: int|null}
     *
     * @throws LedgerError
     */
    private function find(string $id): array
    {
        foreach ($this->book->assets() as $a) {
            if ($a['id'] === $id) {
                return $a;
            }
        }

        throw new LedgerError('Bene non trovato.');
    }

    /** Gli anni fiscali da $year in poi devono essere aperti: le scritture dei beni li toccano tutti. @throws LedgerError */
    private function assertOpenFrom(int $year): void
    {
        $closed = $this->connection()->table('app.fiscal_years')->where('year', '>=', $year)->where('status', 'closed')->max('year');
        if (is_numeric($closed)) {
            throw new LedgerError('L\'anno fiscale '.$closed.' è chiuso: questo bene cambierebbe le sue scritture.');
        }
    }

    /** L'IVA detraibile di una spesa, con il pro-rata dell'anno IVA della data. */
    private function deductibleVat(int $vat, ?int $bp, int $year): int
    {
        $prorata = $this->connection()->table('app.vat_years')->where('year', $year)->value('prorata_bp');

        return VatRules::deductible($vat, $bp, is_numeric($prorata) ? (int) $prorata : null);
    }

    private function connection(): ConnectionInterface
    {
        return $this->db->connection($this->context->require()->connection);
    }
}
