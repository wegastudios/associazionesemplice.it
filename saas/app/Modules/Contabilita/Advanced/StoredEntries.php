<?php

declare(strict_types=1);

namespace App\Modules\Contabilita\Advanced;

use App\Modules\Core\Contracts\OrgContext;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;

/**
 * Le scritture salvate della partita doppia (fase F2), lette per il libro giornale: quelle dell'anno non annullate e
 * lo storno, il primo giorno dell'anno, delle scritture di assestamento dell'anno prima.
 *
 * @phpstan-import-type Entry from DoubleEntry
 * @phpstan-import-type Line from DoubleEntry
 */
final readonly class StoredEntries
{
    public const MANUAL = 'manuale';

    public const REVERSAL = 'storno';

    public function __construct(private DatabaseManager $db, private OrgContext $context) {}

    /**
     * @param  array{year: int, starts_on: string, ends_on: string, status: string}  $fy
     * @return list<Entry>
     */
    public function forYear(array $fy): array
    {
        $out = [];
        foreach ($this->load($fy['year'], false) as $e) {
            $out[] = $e;
        }
        foreach ($this->load($fy['year'] - 1, true) as $e) {
            $lines = [];
            foreach ($e['lines'] as $l) {
                $lines[] = ['code' => $l['code'], 'debit' => $l['credit'], 'credit' => $l['debit'], 'detail' => $l['detail']];
            }
            $out[] = ['id' => 'storno-'.$e['id'], 'date' => $fy['starts_on'], 'ref' => '', 'description' => 'Storno: '.$e['description'], 'source' => self::REVERSAL, 'lines' => $lines];
        }

        return $out;
    }

    /**
     * Le scritture non annullate di un anno, con le righe; solo quelle da stornare se $reverseOnly.
     *
     * @return list<Entry>
     */
    public function load(int $year, bool $reverseOnly): array
    {
        $c = $this->connection();
        $q = $c->table('app.gl_entries')->where('fiscal_year', $year)->whereNull('voided_at');
        if ($reverseOnly) {
            $q->where('reverse_next', true);
        }
        $entries = [];
        foreach ($q->orderBy('entry_date')->orderBy('created_at')->get(['id', 'entry_date', 'description']) as $r) {
            if (is_object($r) && is_string($r->id ?? null) && is_string($r->entry_date ?? null) && is_string($r->description ?? null)) {
                $entries[$r->id] = ['id' => $r->id, 'date' => substr($r->entry_date, 0, 10), 'ref' => '', 'description' => $r->description, 'source' => self::MANUAL, 'lines' => []];
            }
        }
        if ($entries === []) {
            return [];
        }
        foreach ($c->table('app.gl_entry_lines')->whereIn('entry_id', array_keys($entries))->orderBy('entry_id')->orderBy('line_no')->get() as $l) {
            if (! is_object($l) || ! is_string($l->entry_id ?? null) || ! isset($entries[$l->entry_id]) || ! is_string($l->code ?? null)) {
                continue;
            }
            $entries[$l->entry_id]['lines'][] = self::line($l->code, $l->debit_cents ?? 0, $l->credit_cents ?? 0, $l->detail ?? '');
        }

        return array_values($entries);
    }

    /** @return Line */
    private static function line(string $code, mixed $debit, mixed $credit, mixed $detail): array
    {
        return ['code' => $code, 'debit' => is_numeric($debit) ? (int) $debit : 0, 'credit' => is_numeric($credit) ? (int) $credit : 0, 'detail' => is_string($detail) ? $detail : ''];
    }

    private function connection(): ConnectionInterface
    {
        return $this->db->connection($this->context->require()->connection);
    }
}
