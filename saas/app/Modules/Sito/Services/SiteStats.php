<?php

declare(strict_types=1);

namespace App\Modules\Sito\Services;

use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Sito\Models\Site;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/** Contatori giornalieri per pagina, senza cookie né dati personali (solo se l'associazione li accende). */
final readonly class SiteStats
{
    /** Giorni di storico conservati. */
    public const KEEP_DAYS = 400;

    private const BOTS = '/bot|crawl|spider|slurp|preview|monitor|curl|wget|python|headless/i';

    public function __construct(private OrgContext $context) {}

    /** Conta una visita alla pagina (percorso «/», «/eventi/»…), se le statistiche del sito sono accese e non è un robot. Va chiamato dentro il contesto dell'associazione. */
    public function record(string $siteId, string $page, ?string $userAgent): void
    {
        if (preg_match(self::BOTS, (string) $userAgent) === 1 || strlen($page) > 200) {
            return;
        }
        $site = Site::query()->find($siteId);
        if ($site === null || ! $site->stats_enabled) {
            return;
        }
        $orgId = $this->context->require()->id;
        DB::table('sites.site_visits')->upsert(
            [['org_id' => $orgId, 'site_id' => $siteId, 'day' => now()->toDateString(), 'path' => $page, 'hits' => 1]],
            ['org_id', 'site_id', 'day', 'path'],
            ['hits' => DB::raw('sites.site_visits.hits + 1')],
        );
        if (Cache::add('site-stats-prune:'.$siteId, true, 86400)) {
            DB::table('sites.site_visits')->where('site_id', $siteId)->where('day', '<', now()->subDays(self::KEEP_DAYS)->toDateString())->delete();
        }
    }

    /** @return array{total: int, days: int, pages: list<array{path: string, hits: int}>} visite degli ultimi giorni, pagine più viste in testa */
    public function summary(string $siteId, int $days = 30): array
    {
        $rows = DB::table('sites.site_visits')->where('site_id', $siteId)->where('day', '>', now()->subDays($days)->toDateString())
            ->groupBy('path')->selectRaw('path, sum(hits)::int as hits')->orderByDesc('hits')->limit(10)->get();
        $pages = [];
        foreach ($rows as $row) {
            $pages[] = ['path' => is_string($row->path ?? null) ? $row->path : '/', 'hits' => is_numeric($row->hits ?? null) ? (int) $row->hits : 0];
        }
        $total = DB::table('sites.site_visits')->where('site_id', $siteId)->where('day', '>', now()->subDays($days)->toDateString())->sum('hits');

        return ['total' => is_numeric($total) ? (int) $total : 0, 'days' => $days, 'pages' => $pages];
    }
}
