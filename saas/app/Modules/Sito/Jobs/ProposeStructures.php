<?php

declare(strict_types=1);

namespace App\Modules\Sito\Jobs;

use App\Modules\Core\Contracts\JobQueues;
use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Core\Contracts\OrgScopedJob;
use App\Modules\Core\Contracts\RunInOrgContext;
use App\Modules\Sito\Models\Site;
use App\Modules\Sito\Services\SiteError;
use App\Modules\Sito\Services\StructurePlanner;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Throwable;

/** Prepara le cinque proposte di schema con l'AI fuori dalla richiesta del cliente. Lo stato resta sul sito (wizard.status). */
final class ProposeStructures implements OrgScopedJob, ShouldQueue
{
    use Dispatchable;
    use Queueable;

    public int $tries = 1;

    public int $timeout = 300;

    public function __construct(public readonly string $org, public readonly string $siteId, public readonly string $orgName)
    {
        $this->onQueue(JobQueues::LONG);
    }

    public function orgId(): string
    {
        return $this->org;
    }

    /** @return list<object> */
    public function middleware(): array
    {
        return [new RunInOrgContext];
    }

    public function handle(StructurePlanner $planner): void
    {
        $site = Site::query()->find($this->siteId);
        if ($site === null) {
            return;
        }
        try {
            $planner->propose($site, $this->orgName);
        } catch (SiteError $e) {
            self::mark($site->fresh() ?? $site, 'failed', $e->getMessage());
        }
    }

    public function failed(Throwable $e): void
    {
        app(OrgContext::class)->run($this->org, function (): void {
            $site = Site::query()->find($this->siteId);
            if ($site !== null) {
                self::mark($site, 'failed', 'Non è stato possibile preparare le proposte adesso. Non è stata consumata nessuna rigenerazione: riprova tra poco.');
            }
        });
    }

    public static function mark(Site $site, string $status, ?string $message): void
    {
        $w = is_array($site->wizard) ? $site->wizard : StructurePlanner::initial();
        $site->wizard = ['status' => $status, 'message' => $message !== null ? mb_substr($message, 0, 500) : null] + $w;
        $site->save();
    }
}
