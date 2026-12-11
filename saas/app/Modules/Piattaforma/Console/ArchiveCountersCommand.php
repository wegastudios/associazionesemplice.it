<?php

declare(strict_types=1);

namespace App\Modules\Piattaforma\Console;

use App\Modules\Piattaforma\Usage\CounterArchive;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Symfony\Component\Console\Attribute\AsCommand;

/** Ogni notte, anche a conteggi spenti: quelli già raccolti scadono lo stesso. */
#[AsCommand(name: 'saas:usage:archive')]
final class ArchiveCountersCommand extends Command
{
    protected $signature = 'saas:usage:archive';

    protected $description = 'Conteggi d\'uso: oltre 24 mesi in CSV cifrato, oltre 48 cancellati';

    public function handle(CounterArchive $archive): int
    {
        $r = $archive->run(CarbonImmutable::now('Europe/Rome'));
        $this->line("RIEPILOGO: mesi passati in CSV {$r['archived']} (per il tetto {$r['early']}); CSV scaduti cancellati {$r['deleted']}");

        return self::SUCCESS;
    }
}
