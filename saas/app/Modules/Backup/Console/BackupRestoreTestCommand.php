<?php

declare(strict_types=1);

namespace App\Modules\Backup\Console;

use App\Modules\Backup\Backups;
use Illuminate\Console\Command;
use Illuminate\Filesystem\FilesystemManager;
use Symfony\Component\Console\Attribute\AsCommand;
use Throwable;

/** Prova di ripristino: solo dove c'è la chiave privata dei backup (staging), mai in produzione. */
#[AsCommand(name: 'saas:backup:restore-test')]
final class BackupRestoreTestCommand extends Command
{
    protected $signature = 'saas:backup:restore-test
        {--database=shared : Database di cui provare il backup}
        {--file= : Percorso del dump nello spazio dei backup (vuoto = il più recente)}
        {--esterna : Legge il dump dalla copia esterna SFTP invece che dallo spazio dei backup}';

    protected $description = 'Ripristina un backup nel database di prova e controlla le righe';

    public function handle(Backups $backups, FilesystemManager $files): int
    {
        if ($this->laravel->isProduction()) {
            $this->error('La prova di ripristino non si fa in produzione: lì non deve esserci la chiave privata.');

            return self::FAILURE;
        }

        $file = $this->option('file');
        $disk = null;
        if ($this->option('esterna') === true) {
            $config = config('filesystems.disks.backups_external');
            if (! is_array($config)) {
                $this->error('Copia esterna non impostata (pannello o SAAS_BACKUP_EXTERNAL_SFTP_* nel file d\'ambiente).');

                return self::FAILURE;
            }
            $disk = $files->build($config);
        }

        try {
            $r = $backups->restoreTest((string) $this->option('database'), is_string($file) && $file !== '' ? $file : null, $disk);
        } catch (Throwable $e) {
            $this->error('Ripristino NON riuscito: '.$e->getMessage());
            report($e);

            return self::FAILURE;
        }

        $this->info("Ripristino riuscito: {$r['path']} · {$r['tables']} tabelle · {$r['rows']} righe · {$r['seconds']} s");
        if ($r['legacy']) {
            $this->warn('Backup nel vecchio formato: non dice di che database e di che ora è, e non si può controllare. I nuovi backup lo dicono.');
        }

        return self::SUCCESS;
    }
}
