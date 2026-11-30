<?php

declare(strict_types=1);

namespace App\Modules\Contabilita\Rules;

/**
 * Fondi per anno fiscale (dal plugin, FundYears, passo E1): quanto è stato accantonato in ogni anno e quanto di quello è
 * già stato rimborsato o liberato. Rimborsi e liberazioni coprono prima gli accantonamenti più vecchi.
 *
 * @phpstan-type Row array{accrued: int, settled: int, unsettled: int}
 */
final class FundYears
{
    /**
     * @param  list<array{kind: string, cents: int, year: int}>  $entries
     * @return array<int, Row> anno => centesimi
     */
    public static function byYear(array $entries): array
    {
        $accrued = [];
        $out = 0;
        foreach ($entries as $e) {
            if ($e['kind'] === 'share') {
                $accrued[$e['year']] = ($accrued[$e['year']] ?? 0) + $e['cents'];
            } else {
                $out += $e['cents'];
            }
        }
        ksort($accrued);
        $rows = [];
        foreach ($accrued as $y => $cents) {
            $settled = min($cents, $out);
            $out -= $settled;
            $rows[$y] = ['accrued' => $cents, 'settled' => $settled, 'unsettled' => $cents - $settled];
        }

        return $rows;
    }

    /**
     * La somma di più fondi.
     *
     * @param  list<array<int, Row>>  $perFund
     * @return array<int, Row>
     */
    public static function totals(array $perFund): array
    {
        $out = [];
        foreach ($perFund as $rows) {
            foreach ($rows as $y => $r) {
                $o = $out[$y] ?? ['accrued' => 0, 'settled' => 0, 'unsettled' => 0];
                $out[$y] = ['accrued' => $o['accrued'] + $r['accrued'], 'settled' => $o['settled'] + $r['settled'], 'unsettled' => $o['unsettled'] + $r['unsettled']];
            }
        }
        ksort($out);

        return $out;
    }
}
