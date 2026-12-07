<?php

declare(strict_types=1);

namespace App\Modules\Sito\Jobs;

use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Sito\Models\Site;
use App\Modules\Sito\Services\SiteComposer;
use App\Modules\Sito\Services\SiteError;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Throwable;

/**
 * Riscrive la bozza del sito con l'AI fuori dalla richiesta del cliente (la risposta del fornitore può richiedere minuti).
 * Nel lavoro ci sono solo identificativi, il nome dell'associazione e l'eventuale richiesta scritta dal cliente; le risposte
 * del questionario si leggono dal sito. Lo stato resta sul sito (regen_status) e l'editor lo mostra.
 */
final class RegenerateSite implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 1;

    public int $timeout = 300;

    public function __construct(
        public readonly string $orgId,
        public readonly string $siteId,
        public readonly string $orgName,
        public readonly ?string $instruction,
    ) {}

    public function handle(OrgContext $context, SiteComposer $composer): void
    {
        $context->run($this->orgId, function () use ($composer): void {
            $site = Site::query()->find($this->siteId);
            if ($site === null) {
                return;
            }
            try {
                $composer->regenerate($site, $this->orgName, $site->brief, $this->instruction);
                $this->finish($site, 'idle', null);
            } catch (SiteError $e) {
                $this->finish($site, 'failed', $e->getMessage());
            }
        });
    }

    public function failed(Throwable $e): void
    {
        $text = 'Non è stato possibile riscrivere il sito adesso. Non è stata consumata nessuna rigenerazione: riprova tra poco.';
        $this->orgContextRun(fn () => $this->mark('failed', $text));
    }

    private function finish(Site $site, string $status, ?string $message): void
    {
        $site->regen_status = $status;
        $site->regen_message = $message !== null ? mb_substr($message, 0, 500) : null;
        $site->save();
    }

    private function mark(string $status, ?string $message): void
    {
        $site = Site::query()->find($this->siteId);
        if ($site !== null) {
            $this->finish($site, $status, $message);
        }
    }

    private function orgContextRun(callable $callback): void
    {
        app(OrgContext::class)->run($this->orgId, $callback);
    }
}
