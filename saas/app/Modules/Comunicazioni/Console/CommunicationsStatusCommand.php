<?php

declare(strict_types=1);

namespace App\Modules\Comunicazioni\Console;

use App\Modules\AreaSoci\Contracts\AreaSociReadiness;
use App\Modules\Comunicazioni\Contracts\ComunicazioniReadiness;
use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Core\Contracts\OrgDirectory;
use Illuminate\Console\Command;
use Symfony\Component\Console\Attribute\AsCommand;

/**
 * Cosa è «pronta», «spenta» o «da completare» tra email, SMS, newsletter, app dei soci, notifiche, Wallet e SumUp
 * (docs/ACCENSIONE_COMUNICAZIONI.md). Sola lettura: non accende, non invia e non chiama nessun fornitore.
 */
#[AsCommand(name: 'saas:communications:status')]
final class CommunicationsStatusCommand extends Command
{
    protected $signature = 'saas:communications:status {--org= : indirizzo (slug) di un\'associazione}';

    protected $description = 'Stato di Comunicazioni, app dei soci, Wallet e SumUp: pronta, spenta o cosa manca (sola lettura)';

    public function handle(OrgDirectory $directory, OrgContext $context, ComunicazioniReadiness $communications, AreaSociReadiness $members): int
    {
        $slug = $this->option('org');
        if (! is_string($slug) || $slug === '') {
            $this->line('Piattaforma (interruttori globali; per un\'associazione: --org=indirizzo):');
            $this->report([...$members->rows(), ...$communications->rows()]);

            return self::SUCCESS;
        }
        $org = $directory->activeBySlug($slug);
        if ($org === null) {
            $this->error("Nessuna associazione attiva con indirizzo «{$slug}».");

            return self::FAILURE;
        }
        $this->line("Associazione: {$org['name']}");
        $context->run($org['id'], function () use ($org, $members, $communications): void {
            $this->report([...$members->rows($org['id']), ...$communications->rows($org['id'])]);
        });

        return self::SUCCESS;
    }

    /** @param  list<array{name: string, on: bool, missing: list<string>, note: string|null}>  $rows */
    private function report(array $rows): void
    {
        foreach ($rows as $row) {
            $state = ! $row['on'] ? 'SPENTA' : ($row['missing'] === [] ? 'PRONTA' : 'DA COMPLETARE');
            $detail = $row['missing'] === [] ? '' : ' · manca: '.implode('; ', $row['missing']);
            $note = $row['note'] === null ? '' : " ({$row['note']})";
            $this->line("{$row['name']}: {$state}{$detail}{$note}");
        }
    }
}
