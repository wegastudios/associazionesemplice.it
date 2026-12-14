<?php

declare(strict_types=1);

namespace App\Modules\Risorse\Http\Controllers;

use App\Modules\Contabilita\Contracts\Money;
use App\Modules\Risorse\Services\ReservationService;
use App\Modules\Risorse\Services\ResourceReport;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** Risorse → Occupazione: il report del plugin (ResourcesReportPage), dal primo del mese a oggi se non si sceglie altro. */
final readonly class ResourceReportController
{
    public function __construct(private ResourceReport $report) {}

    public function __invoke(Request $request): Response
    {
        $today = substr(ReservationService::now(), 0, 10);
        $from = self::day($request->string('dal')->toString()) ?? substr($today, 0, 8).'01';
        $to = self::day($request->string('al')->toString()) ?? $today;
        if ($to < $from) {
            [$from, $to] = [$to, $from];
        }
        if ((int) ((strtotime($to) - strtotime($from)) / 86400) >= ResourceReport::MAX_DAYS) {
            $to = date('Y-m-d', (int) strtotime($from.' +'.(ResourceReport::MAX_DAYS - 1).' days'));
        }
        $money = $request->user()?->can('accounting.view') ?? false;

        return Inertia::render('Risorse/Occupazione', [
            'from' => $from,
            'to' => $to,
            'rows' => array_map(static fn (array $r): array => $r + [
                'hours_label' => self::hours($r['available']), 'booked_label' => self::hours($r['booked']), 'activities_label' => self::hours($r['activities']), 'blocked_label' => self::hours($r['blocked']),
                'cents_label' => $money ? Money::format($r['cents']) : null,
            ], $this->report->occupancy($from, $to)),
            'money' => $money,
        ]);
    }

    private static function day(string $v): ?string
    {
        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) === 1 && strtotime($v) !== false ? $v : null;
    }

    private static function hours(int $minutes): string
    {
        return $minutes % 60 === 0 ? intdiv($minutes, 60).' h' : intdiv($minutes, 60).' h '.($minutes % 60).' min';
    }
}
