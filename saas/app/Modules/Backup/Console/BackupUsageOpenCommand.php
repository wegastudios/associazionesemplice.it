<?php

declare(strict_types=1);

namespace App\Modules\Backup\Console;

use App\Modules\Backup\ExternalUsage;
use Illuminate\Console\Command;
use Illuminate\Filesystem\FilesystemManager;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/** Dal computer di chi gestisce, come la prova di ripristino: apre un mese dei conteggi d'uso dalla copia esterna. */
#[AsCommand(name: 'saas:backup:usage-open')]
final class BackupUsageOpenCommand extends Command
{
    protected $signature = 'saas:backup:usage-open
        {mese : Mese da aprire (AAAA-MM)}
        {--ambiente=production : Ambiente da cui viene la copia}';

    protected $description = 'Stampa il CSV dei conteggi d\'uso di un mese, dalla copia esterna';

    public function handle(ExternalUsage $usage, FilesystemManager $files): int
    {
        $month = $this->argument('mese');
        $environment = $this->option('ambiente');
        $disk = config('filesystems.disks.backups_external');
        if ($this->laravel->isProduction() || ! is_array($disk)) {
            $this->error($this->laravel->isProduction() ? 'Non si fa in produzione: lì non deve esserci la chiave privata.' : 'Copia esterna non impostata.');

            return self::FAILURE;
        }
        if (preg_match('/^\d{4}-\d{2}$/', $month) !== 1 || ! is_string($environment) || preg_match('/^[a-z]+$/', $environment) !== 1) {
            $this->error('Mese (AAAA-MM) o ambiente non validi.');

            return self::FAILURE;
        }
        try {
            $this->output->write($usage->open($files->build($disk), $environment, $month), false, OutputInterface::OUTPUT_RAW);
        } catch (Throwable $e) {
            $this->error('Archivio NON aperto: '.$e->getMessage());

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
