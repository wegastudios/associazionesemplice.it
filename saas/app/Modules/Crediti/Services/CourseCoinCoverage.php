<?php

declare(strict_types=1);

namespace App\Modules\Crediti\Services;

use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Crediti\Contracts\CoinCoverage;
use Illuminate\Database\DatabaseManager;

/** Vedi CoinCoverage: legge solo app.course_coin_payments (nessuna dipendenza dal resto del modulo). */
final readonly class CourseCoinCoverage implements CoinCoverage
{
    public function __construct(
        private DatabaseManager $db,
        private OrgContext $context,
    ) {}

    public function coveredCents(string $activityId): array
    {
        $out = [];
        foreach ($this->db->connection($this->context->require()->connection)->table('app.course_coin_payments')
            ->where('activity_id', $activityId)->where('status', 'paid')->where('cents', '>', 0)->get(['person_id', 'month', 'cents']) as $r) {
            $v = get_object_vars($r);
            if (is_string($v['person_id'] ?? null) && is_string($v['month'] ?? null) && is_numeric($v['cents'] ?? null)) {
                $out[$v['person_id']][$v['month']] = (int) $v['cents'];
            }
        }

        return $out;
    }
}
