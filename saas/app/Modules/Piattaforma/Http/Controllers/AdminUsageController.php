<?php

declare(strict_types=1);

namespace App\Modules\Piattaforma\Http\Controllers;

use App\Modules\Core\Contracts\ProductCounters;
use App\Modules\Piattaforma\Usage\CounterArchive;
use Illuminate\Database\DatabaseManager;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\View\View;

/**
 * Conteggi d'uso del gestionale (core.product_counters), in sola lettura per lo staff: accessi, passi della configurazione,
 * configurazioni terminate, add-on accesi. Solo numeri aggregati per giorno, settimana o mese; mai agli enti clienti.
 */
final readonly class AdminUsageController
{
    /** periodo => [troncamento SQL, quanti periodi indietro, unità] */
    private const PERIODS = ['giorno' => ['day', 90, 'days'], 'settimana' => ['week', 26, 'weeks'], 'mese' => ['month', 24, 'months']];

    public const LABELS = [
        ProductCounters::LOGIN => 'Accessi',
        ProductCounters::ONBOARDING_STEP => 'Passi della configurazione',
        ProductCounters::ONBOARDING_COMPLETED => 'Configurazioni terminate',
        ProductCounters::MODULE_ENABLED => 'Add-on accesi',
    ];

    public function __construct(private DatabaseManager $db, private CounterArchive $archive) {}

    public function index(Request $request): View
    {
        $period = self::period($request);

        return view('admin.usage', [
            'period' => $period,
            'periods' => array_keys(self::PERIODS),
            'rows' => $this->rows($period),
            'labels' => self::LABELS,
            'enabled' => ProductCounters::enabled(),
            'archive' => $this->archive->months(),
        ]);
    }

    public function csv(Request $request): Response
    {
        $period = self::period($request);
        $lines = ['periodo;evento;dettaglio;conteggio'];
        foreach ($this->rows($period) as $r) {
            $lines[] = implode(';', array_map(static fn (string|int $v): string => '"'.str_replace('"', '""', (string) $v).'"', [$r['period'], $r['event'], $r['detail'], $r['count']]));
        }

        return response(implode("\r\n", $lines)."\r\n", 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="conteggi-uso-'.$period.'.csv"',
        ]);
    }

    /** Un mese più vecchio di 24, dall'archivio. */
    public function archived(string $month): Response
    {
        $csv = $this->archive->read($month);
        abort_if($csv === null, 404);

        return response($csv, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="conteggi-uso-'.$month.'.csv"',
        ]);
    }

    private static function period(Request $request): string
    {
        $p = $request->string('periodo')->toString();

        return isset(self::PERIODS[$p]) ? $p : 'giorno';
    }

    /** @return list<array{period: string, event: string, detail: string, count: int}> */
    private function rows(string $period): array
    {
        [$trunc, $back, $unit] = self::PERIODS[$period];
        $from = now('Europe/Rome')->sub($unit, $back)->toDateString();
        $out = [];
        foreach ($this->db->connection('pgsql')->table('core.product_counters')->where('day', '>=', $from)
            ->selectRaw("date_trunc('{$trunc}', day)::date as period, event, detail, sum(count) as total")
            ->groupByRaw('1, 2, 3')->orderByDesc('period')->orderBy('event')->orderBy('detail')->get() as $r) {
            $out[] = [
                'period' => is_string($r->period ?? null) ? $r->period : '',
                'event' => is_string($r->event ?? null) ? $r->event : '',
                'detail' => is_string($r->detail ?? null) ? $r->detail : '',
                'count' => is_numeric($r->total ?? null) ? (int) $r->total : 0,
            ];
        }

        return $out;
    }
}
