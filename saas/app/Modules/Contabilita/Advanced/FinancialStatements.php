<?php

declare(strict_types=1);

namespace App\Modules\Contabilita\Advanced;

use App\Modules\Contabilita\Rules\ChartRules;

/**
 * Stato patrimoniale (Mod. A) e rendiconto gestionale (Mod. B) del D.M. 5/3/2020, dalla partita doppia, con l'anno
 * prima accanto (fase F4). DA FAR CONTROLLARE AI CONSULENTI: le voci sono i conti di base del piano, i sottoconti si
 * sommano nel loro conto; i fondi ammortamento stanno tra le immobilizzazioni, in diminuzione.
 *
 * @phpstan-import-type Total from DoubleEntry
 *
 * @phpstan-type Row array{code: string, name: string, current: int, previous: int|null}
 * @phpstan-type Section array{key: string, label: string, rows: list<Row>, current: int, previous: int|null}
 * @phpstan-type BalanceSheet array{assets: list<Section>, liabilities: list<Section>, total_assets: int, total_liabilities: int, previous_assets: int|null, previous_liabilities: int|null, has_previous: bool}
 * @phpstan-type Area array{key: string, label: string, costs: list<Row>, revenues: list<Row>, costs_total: int, revenues_total: int, result: int, previous_result: int|null}
 * @phpstan-type Operating array{areas: list<Area>, before_taxes: int, taxes: int, result: int, previous_result: int|null, has_previous: bool}
 *
 * Mod. A e B sono una bozza da confermare con il commercialista (decisione del titolare, 3/12/2026). Alla chiusura
 * dell'anno fiscale si salvano nella fotografia così come sono e da lì si leggono: l'anno chiuso non cambia più, nemmeno
 * se poi cambiano i nomi o lo schema delle voci. Le fotografie di prima non li hanno: per quelle si ricalcolano.
 */
final readonly class FinancialStatements
{
    public const ASSET_SECTIONS = ['SP.A', 'SP.B', 'SP.C', 'SP.D'];

    public const LIABILITY_SECTIONS = ['SP.PN', 'SP.FR', 'SP.TFR', 'SP.DB', 'SP.E'];

    public const AREAS = ['RG.A', 'RG.B', 'RG.C', 'RG.D', 'RG.E'];

    public function __construct(private DoubleEntry $ledger) {}

    /**
     * Mod. A: attivo e passivo, con i totali; l'avanzo o disavanzo dell'anno nel patrimonio netto.
     *
     * @return BalanceSheet
     */
    public function balanceSheet(int $year): array
    {
        $saved = $this->saved($year);
        if ($saved !== null) {
            return $saved['balance_sheet'];
        }
        $current = self::byBase($this->ledger->closing($year));
        $prev = $this->previousYear($year);
        $previous = $prev === null ? null : self::byBase($this->ledger->closing($prev));
        $assets = $this->sections(self::ASSET_SECTIONS, $current, $previous, 1);
        $liabilities = $this->sections(self::LIABILITY_SECTIONS, $current, $previous, -1);

        return [
            'assets' => $assets, 'liabilities' => $liabilities,
            'total_assets' => self::sum($assets, 'current'), 'total_liabilities' => self::sum($liabilities, 'current'),
            'previous_assets' => $previous === null ? null : self::sum($assets, 'previous'), 'previous_liabilities' => $previous === null ? null : self::sum($liabilities, 'previous'),
            'has_previous' => $previous !== null,
        ];
    }

    /**
     * Mod. B: per area costi e oneri, proventi e ricavi, avanzo o disavanzo dell'area; poi imposte e risultato.
     *
     * @return Operating
     */
    public function operatingStatement(int $year): array
    {
        $saved = $this->saved($year);
        if ($saved !== null) {
            return $saved['operating'];
        }
        $current = self::byBase(self::economic($this->ledger->trialBalance($year)));
        $prev = $this->previousYear($year);
        $previous = $prev === null ? null : self::byBase(self::economic($this->ledger->trialBalance($prev)));
        $areas = [];
        $before = 0;
        $beforePrev = 0;
        foreach (self::AREAS as $key) {
            $costs = $this->rows($key, ChartRules::COST, $current, $previous, 1);
            $revenues = $this->rows($key, ChartRules::REVENUE, $current, $previous, -1);
            $c = self::total($costs, 'current');
            $r = self::total($revenues, 'current');
            $pr = $previous === null ? null : self::total($revenues, 'previous') - self::total($costs, 'previous');
            $before += $r - $c;
            $beforePrev += $pr ?? 0;
            $areas[] = ['key' => $key, 'label' => ChartRules::SECTIONS[$key], 'costs' => $costs, 'revenues' => $revenues, 'costs_total' => $c, 'revenues_total' => $r,
                'result' => $r - $c, 'previous_result' => $pr];
        }
        $taxes = $current['RG.I'] ?? 0;
        $taxesPrev = $previous['RG.I'] ?? 0;

        return ['areas' => $areas, 'before_taxes' => $before, 'taxes' => $taxes, 'result' => $before - $taxes,
            'previous_result' => $previous === null ? null : $beforePrev - $taxesPrev, 'has_previous' => $previous !== null];
    }

    /**
     * Mod. A e B calcolati adesso, da salvare nella fotografia alla chiusura dell'anno.
     *
     * @return array{balance_sheet: BalanceSheet, operating: Operating}
     */
    public function freeze(int $year): array
    {
        return ['balance_sheet' => $this->balanceSheet($year), 'operating' => $this->operatingStatement($year)];
    }

    /** L'anno è chiuso con Mod. A e B salvati? Allora si mostrano quelli, non la bozza. */
    public function frozen(int $year): bool
    {
        return $this->saved($year) !== null;
    }

    /** @return array{balance_sheet: BalanceSheet, operating: Operating}|null */
    private function saved(int $year): ?array
    {
        $statements = $this->ledger->snapshotPayload($year)['statements'] ?? null;
        if (! is_array($statements) || ! is_array($statements['balance_sheet'] ?? null) || ! is_array($statements['operating'] ?? null)) {
            return null;
        }

        /** @var array{balance_sheet: BalanceSheet, operating: Operating} $statements */
        return $statements;
    }

    private function previousYear(int $year): ?int
    {
        foreach ($this->ledger->bookYears() as $y) {
            if ($y['year'] === $year - 1) {
                return $y['year'];
            }
        }

        return null;
    }

    /**
     * @param  list<string>  $keys
     * @param  array<string, int>  $current
     * @param  array<string, int>|null  $previous
     * @return list<Section>
     */
    private function sections(array $keys, array $current, ?array $previous, int $sign): array
    {
        $out = [];
        foreach ($keys as $key) {
            $rows = [];
            foreach (ChartRules::base() as $a) {
                if ($a['section'] !== $key || ChartRules::isEconomic($a['code'])) {
                    continue;
                }
                $cur = $sign * ($current[$a['code']] ?? 0);
                $pre = $previous === null ? null : $sign * ($previous[$a['code']] ?? 0);
                if ($cur !== 0 || ($pre ?? 0) !== 0) {
                    $rows[] = ['code' => $a['code'], 'name' => $a['name'], 'current' => $cur, 'previous' => $pre];
                }
            }
            $out[] = ['key' => $key, 'label' => ChartRules::SECTIONS[$key] ?? $key, 'rows' => $rows, 'current' => self::total($rows, 'current'),
                'previous' => $previous === null ? null : self::total($rows, 'previous')];
        }

        return $out;
    }

    /**
     * @param  array<string, int>  $current
     * @param  array<string, int>|null  $previous
     * @return list<Row>
     */
    private function rows(string $area, string $nature, array $current, ?array $previous, int $sign): array
    {
        $rows = [];
        foreach (ChartRules::base() as $a) {
            if ($a['section'] !== $area || $a['nature'] !== $nature) {
                continue;
            }
            $cur = $sign * ($current[$a['code']] ?? 0);
            $pre = $previous === null ? null : $sign * ($previous[$a['code']] ?? 0);
            if ($cur !== 0 || ($pre ?? 0) !== 0) {
                $rows[] = ['code' => $a['code'], 'name' => $a['name'], 'current' => $cur, 'previous' => $pre];
            }
        }

        return $rows;
    }

    /**
     * Dare meno avere dei conti economici.
     *
     * @param  array{rows: list<Total>, debit: int, credit: int, balanced: bool, result: int}  $trial
     * @return array<string, int>
     */
    private static function economic(array $trial): array
    {
        $out = [];
        foreach ($trial['rows'] as $r) {
            if (ChartRules::isEconomic($r['code'])) {
                $out[$r['code']] = $r['debit'] - $r['credit'];
            }
        }

        return $out;
    }

    /**
     * I saldi sommati sul conto di base.
     *
     * @param  array<string, int>  $nets
     * @return array<string, int>
     */
    private static function byBase(array $nets): array
    {
        $out = [];
        foreach ($nets as $code => $net) {
            $base = ChartRules::baseOf((string) $code) ?? (string) $code;
            $out[$base] = ($out[$base] ?? 0) + $net;
        }

        return $out;
    }

    /** @param list<Row> $rows */
    private static function total(array $rows, string $key): int
    {
        $sum = 0;
        foreach ($rows as $r) {
            $sum += $key === 'current' ? $r['current'] : ($r['previous'] ?? 0);
        }

        return $sum;
    }

    /** @param list<Section> $sections */
    private static function sum(array $sections, string $key): int
    {
        $sum = 0;
        foreach ($sections as $s) {
            $sum += $key === 'current' ? $s['current'] : ($s['previous'] ?? 0);
        }

        return $sum;
    }
}
