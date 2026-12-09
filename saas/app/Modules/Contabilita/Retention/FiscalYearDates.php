<?php

declare(strict_types=1);

namespace App\Modules\Contabilita\Retention;

use App\Modules\Core\Contracts\FiscalYearCalendar;
use App\Modules\Core\Contracts\OrgContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\DatabaseManager;

/** Gli anni fiscali dell'associazione corrente per le scadenze dei documenti: inizio, fine e giorno di chiusura (a Roma). */
final readonly class FiscalYearDates implements FiscalYearCalendar
{
    public function __construct(private DatabaseManager $db, private OrgContext $context) {}

    public function years(): array
    {
        $out = [];
        foreach ($this->db->connection($this->context->require()->connection)->table('app.fiscal_years')->orderBy('starts_on')->get(['starts_on', 'ends_on', 'status', 'closed_at']) as $row) {
            $v = get_object_vars($row);
            if (! is_string($v['starts_on'] ?? null) || ! is_string($v['ends_on'] ?? null)) {
                continue;
            }
            $closed = ($v['status'] ?? null) === 'closed' && is_string($v['closed_at'] ?? null)
                ? CarbonImmutable::parse($v['closed_at'])->setTimezone('Europe/Rome')->startOfDay() : null;
            $out[] = ['starts' => CarbonImmutable::parse($v['starts_on']), 'ends' => CarbonImmutable::parse($v['ends_on']), 'closed' => $closed];
        }

        return $out;
    }
}
