<?php

declare(strict_types=1);

namespace App\Modules\Sito\Jobs;

use App\Modules\Core\Contracts\JobQueues;
use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Core\Contracts\OrgScopedJob;
use App\Modules\Core\Contracts\RunInOrgContext;
use App\Modules\Sito\Models\Site;
use App\Modules\Sito\Services\SiteComposer;
use App\Modules\Sito\Services\SiteError;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Throwable;

/**
 * Riscrive la bozza del sito con l'AI fuori dalla richiesta del cliente (la risposta del fornitore può richiedere minuti).
 * Nel lavoro ci sono solo identificativi, il nome dell'associazione e l'eventuale richiesta scritta dal cliente; le risposte
 * del questionario si leggono dal sito. Lo stato resta sul sito (regen_status) e l'editor lo mostra. Coda dei lavori lunghi.
 */
final class RegenerateSite implements OrgScopedJob, ShouldQueue
{
    use Dispatchable;
    use Queueable;

    /** Un solo tentativo: un lavoro perso si vede dallo stato «in corso» che scade (l'editor lo mostra come non riuscito). */
    public int $tries = 1;

    public int $timeout = 300;

    public function __construct(
        public readonly string $org,
        public readonly string $siteId,
        public readonly string $orgName,
        public readonly ?string $instruction,
        /** @var array{page: string, section: string}|null */
        public readonly ?array $only = null,
    ) {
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

    public function handle(SiteComposer $composer): void
    {
        $site = Site::query()->find($this->siteId);
        if ($site === null) {
            return;
        }
        try {
            $composer->regenerate($site, $this->orgName, $site->brief, $this->instruction, $this->only);
            $this->finish($site, 'idle', null);
        } catch (SiteError $e) {
            $this->finish($site, 'failed', $e->getMessage());
        }
    }

    public function failed(Throwable $e): void
    {
        app(OrgContext::class)->run($this->org, function (): void {
            $site = Site::query()->find($this->siteId);
            if ($site !== null) {
                $this->finish($site, 'failed', 'Non è stato possibile riscrivere il sito adesso. Non è stata consumata nessuna rigenerazione: riprova tra poco.');
            }
        });
    }

    private function finish(Site $site, string $status, ?string $message): void
    {
        $site->regen_status = $status;
        $site->regen_message = $message !== null ? mb_substr($message, 0, 500) : null;
        $site->save();
    }
}
