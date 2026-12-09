<?php

declare(strict_types=1);

namespace App\Modules\Contabilita\Advanced;

use App\Modules\Contabilita\Fiscal\ContabilitaFiscalRules;
use App\Modules\Contabilita\Rules\AssetRules;
use App\Modules\Contabilita\Rules\ChartRules;
use App\Modules\Core\Contracts\FiscalRules;
use App\Modules\Core\Contracts\OrgContext;
use DateTimeImmutable;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;

/**
 * Il registro dei cespiti letto per la partita doppia (fase F3). DA FAR CONTROLLARE AI CONSULENTI (fonti in
 * {@see AssetRules}). Niente si salva oltre al registro: ogni anno si ricavano
 * - l'acquisto: la spesa collegata va sul conto del bene invece che sul costo (lo fa {@see DoubleEntry::journal});
 * - il bene ricevuto in dono: al valore normale sul conto del bene, con il provento tra le erogazioni liberali (A.R4);
 * - le quote dell'anno, all'ultimo giorno: dare il costo degli ammortamenti, avere il fondo ammortamento;
 * - la dismissione: si chiude il bene contro il fondo, il residuo è una minusvalenza;
 * - l'apertura: costo e fondo dei beni comprati prima dell'anno.
 * Un bene la cui spesa è stata annullata non conta più.
 *
 * @phpstan-import-type Entry from DoubleEntry
 * @phpstan-import-type Line from DoubleEntry
 *
 * @phpstan-type Asset array{id: string, name: string, kind: string, account: string, cost_code: string, cost: int, prior: int, acquired_on: string, rate_bp: int, half_first: bool, method: string, donated: bool, tx_id: string|null, disposed_on: string|null, acquired_year: int, disposed_year: int|null, disposed_part_bp: int}
 */
final readonly class AssetBook
{
    public const DEPRECIATION = 'ammortamenti';

    public const DISPOSAL = 'dismissione';

    public const DONATION = 'dono';

    public function __construct(private DatabaseManager $db, private OrgContext $context, private FiscalRules $rules) {}

    /**
     * I beni del registro, con l'anno fiscale d'acquisto e di dismissione.
     *
     * @return list<Asset>
     */
    public function assets(): array
    {
        $years = $this->fiscalYears();
        $out = [];
        foreach ($this->connection()->select(<<<'SQL'
            SELECT a.* FROM app.gl_assets a
            LEFT JOIN app.transactions t ON t.org_id = a.org_id AND t.id = a.tx_id
            WHERE a.tx_id IS NULL OR t.voided_at IS NULL
            ORDER BY a.acquired_on, a.name
        SQL) as $r) {
            if (! is_object($r) || ! is_string($r->id ?? null) || ! is_string($r->name ?? null) || ! is_string($r->acquired_on ?? null)) {
                continue;
            }
            $acquired = substr($r->acquired_on, 0, 10);
            $disposed = is_string($r->disposed_on ?? null) ? substr($r->disposed_on, 0, 10) : null;
            $out[] = [
                'id' => $r->id, 'name' => $r->name, 'kind' => is_string($r->kind ?? null) ? $r->kind : '', 'account' => is_string($r->account ?? null) ? $r->account : AssetRules::TANGIBLE,
                'cost_code' => is_string($r->cost_code ?? null) ? $r->cost_code : ChartRules::DEPRECIATION,
                'cost' => is_numeric($r->cost_cents ?? null) ? (int) $r->cost_cents : 0, 'prior' => is_numeric($r->prior_cents ?? null) ? (int) $r->prior_cents : 0,
                'acquired_on' => $acquired, 'rate_bp' => is_numeric($r->rate_bp ?? null) ? (int) $r->rate_bp : 0, 'half_first' => (bool) ($r->half_first ?? true),
                'method' => ($r->method ?? null) === AssetRules::DECLINING ? AssetRules::DECLINING : AssetRules::STRAIGHT,
                'donated' => (bool) ($r->donated ?? false),
                'tx_id' => is_string($r->tx_id ?? null) ? $r->tx_id : null, 'disposed_on' => $disposed,
                'acquired_year' => self::yearOf($acquired, $years), 'disposed_year' => $disposed === null ? null : self::yearOf($disposed, $years),
                'disposed_part_bp' => $disposed === null ? 0 : $this->disposedPart($disposed, $years),
            ];
        }

        return $out;
    }

    /** @return array<string, string> id della spesa => conto del bene */
    public function txAccounts(): array
    {
        $out = [];
        foreach ($this->assets() as $a) {
            if ($a['tx_id'] !== null) {
                $out[$a['tx_id']] = $a['account'];
            }
        }

        return $out;
    }

    /**
     * Quota dell'anno, fondo a fine anno e residuo di un bene.
     *
     * @param  Asset  $a
     * @return array{quota: int, fund: int, residual: int}
     */
    public function position(array $a, int $year): array
    {
        // Prima del primo anno fiscale vale l'ammortamento già fatto (prior).
        $schedule = AssetRules::schedule($a['cost'], $a['prior'], $a['rate_bp'], $a['half_first'], $a['acquired_year'], $a['disposed_year'], $this->firstYear(), $year, $a['method'], $a['disposed_part_bp']);
        $fund = $a['prior'];
        foreach ($schedule as $q) {
            $fund += $q;
        }

        return ['quota' => $schedule[$year] ?? 0, 'fund' => $fund, 'residual' => $a['cost'] - $fund];
    }

    /**
     * Le scritture dell'anno: quote all'ultimo giorno, dismissioni alla loro data.
     *
     * @param  array{year: int, starts_on: string, ends_on: string, status: string}  $fy
     * @return list<Entry>
     */
    public function forYear(array $fy): array
    {
        $lines = [];
        $entries = [];
        foreach ($this->assets() as $a) {
            $p = $this->position($a, $fy['year']);
            // Bene ricevuto in dono: entra al valore normale nel giorno in cui arriva, con il provento tra le erogazioni liberali.
            if ($a['donated'] && $a['acquired_year'] === $fy['year']) {
                $entries[] = ['id' => 'dono-'.$a['id'], 'date' => $a['acquired_on'], 'ref' => '', 'description' => 'Bene ricevuto in dono: '.$a['name'], 'source' => self::DONATION,
                    'lines' => [['code' => $a['account'], 'debit' => $a['cost'], 'credit' => 0, 'detail' => $a['name']],
                        ['code' => AssetRules::DONATION_REVENUE, 'debit' => 0, 'credit' => $a['cost'], 'detail' => 'Valore normale del bene']]];
            }
            $disposing = $a['disposed_year'] === $fy['year'] && $a['disposed_on'] !== null;
            if ($p['quota'] > 0 && ! $disposing) {
                $lines[] = ['code' => $a['cost_code'], 'debit' => $p['quota'], 'credit' => 0, 'detail' => $a['name']];
                $lines[] = ['code' => AssetRules::fundFor($a['account']), 'debit' => 0, 'credit' => $p['quota'], 'detail' => $a['name']];
            }
            if ($disposing) {
                // La quota fino alla data (titolare 9/12/2026) sta nella scrittura della dismissione, alla sua data: il fondo
                // che si chiude la comprende.
                $fund = $p['fund'];
                $out = [];
                if ($p['quota'] > 0) {
                    $out[] = ['code' => $a['cost_code'], 'debit' => $p['quota'], 'credit' => 0, 'detail' => 'Quota fino alla dismissione'];
                    $out[] = ['code' => AssetRules::fundFor($a['account']), 'debit' => 0, 'credit' => $p['quota'], 'detail' => 'Quota fino alla dismissione'];
                }
                if ($fund > 0) {
                    $out[] = ['code' => AssetRules::fundFor($a['account']), 'debit' => $fund, 'credit' => 0, 'detail' => ''];
                }
                if ($a['cost'] - $fund > 0) {
                    $out[] = ['code' => ChartRules::DISPOSAL_LOSS, 'debit' => $a['cost'] - $fund, 'credit' => 0, 'detail' => 'Valore residuo eliminato (vendita e plusvalenza a mano)'];
                }
                $out[] = ['code' => $a['account'], 'debit' => 0, 'credit' => $a['cost'], 'detail' => ''];
                $entries[] = ['id' => 'dismissione-'.$a['id'], 'date' => $a['disposed_on'], 'ref' => '', 'description' => 'Dismissione del bene: '.$a['name'], 'source' => self::DISPOSAL, 'lines' => $out];
            }
        }
        if ($lines !== []) {
            $entries[] = ['id' => 'ammortamenti-'.$fy['year'], 'date' => $fy['ends_on'], 'ref' => '', 'description' => 'Quote di ammortamento dell\'anno', 'source' => self::DEPRECIATION, 'lines' => $lines];
        }

        return $entries;
    }

    /**
     * Le righe d'apertura dei beni comprati prima dell'anno e non ancora dismessi: costo in dare, fondo in avere.
     *
     * @param  array{year: int, starts_on: string, ends_on: string, status: string}  $fy
     * @return list<Line>
     */
    public function openingLines(array $fy): array
    {
        $out = [];
        foreach ($this->assets() as $a) {
            if ($a['acquired_on'] >= $fy['starts_on'] || ($a['disposed_on'] !== null && $a['disposed_on'] < $fy['starts_on'])) {
                continue;
            }
            $fund = $this->position($a, $fy['year'] - 1)['fund'];
            $out[] = ['code' => $a['account'], 'debit' => $a['cost'], 'credit' => 0, 'detail' => $a['name']];
            if ($fund > 0) {
                $out[] = ['code' => AssetRules::fundFor($a['account']), 'debit' => 0, 'credit' => $fund, 'detail' => $a['name']];
            }
        }

        return $out;
    }

    public function count(): int
    {
        return $this->connection()->table('app.gl_assets')->count();
    }

    public function purge(): int
    {
        return $this->connection()->table('app.gl_assets')->delete();
    }

    /** Il primo anno fiscale dell'associazione (o quello in corso, se non ce n'è). */
    public function firstYear(): int
    {
        $first = $this->connection()->table('app.fiscal_years')->min('year');

        return is_numeric($first) ? (int) $first : (int) now('Europe/Rome')->format('Y');
    }

    /** L'anno fiscale che contiene la data; prima del primo anno fiscale, l'anno della data. */
    public function yearFor(string $date): int
    {
        return self::yearOf($date, $this->fiscalYears());
    }

    /**
     * @param  list<array{0: int, 1: string, 2: string}>  $years
     */
    private static function yearOf(string $date, array $years): int
    {
        foreach ($years as [$year, $start, $end]) {
            if ($date >= $start && $date <= $end) {
                return $year;
            }
        }

        return (int) substr($date, 0, 4);
    }

    /**
     * La parte dell'anno fiscale fino alla dismissione compresa, in centesimi di punto; 0 se la regola dell'ente dice di
     * non fare la quota (titolare 9/12/2026, cespiti.quota_dismissione, di partenza sì).
     *
     * @param  list<array{0: int, 1: string, 2: string}>  $years
     */
    private function disposedPart(string $disposed, array $years): int
    {
        if (! $this->rules->bool(ContabilitaFiscalRules::ASSET_DISPOSAL_QUOTA, $disposed)) {
            return 0;
        }
        $start = substr($disposed, 0, 4).'-01-01';
        $end = substr($disposed, 0, 4).'-12-31';
        foreach ($years as [, $s, $e]) {
            if ($disposed >= $s && $disposed <= $e) {
                [$start, $end] = [$s, $e];
            }
        }
        $days = static fn (string $from, string $to): int => (int) (new DateTimeImmutable($from))->diff(new DateTimeImmutable($to))->days + 1;

        return intdiv($days($start, $disposed) * 10000, $days($start, $end));
    }

    /** @return list<array{0: int, 1: string, 2: string}> */
    private function fiscalYears(): array
    {
        $out = [];
        foreach ($this->connection()->table('app.fiscal_years')->orderBy('year')->get(['year', 'starts_on', 'ends_on']) as $r) {
            if (is_object($r) && is_numeric($r->year ?? null) && is_string($r->starts_on ?? null) && is_string($r->ends_on ?? null)) {
                $out[] = [(int) $r->year, substr($r->starts_on, 0, 10), substr($r->ends_on, 0, 10)];
            }
        }

        return $out;
    }

    private function connection(): ConnectionInterface
    {
        return $this->db->connection($this->context->require()->connection);
    }
}
