<?php

namespace App\Console\Commands;

use App\Services\Backup\SupportBackup;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

class BackupDump extends Command
{
    protected $signature = 'wega:backup:dump';

    protected $description = 'Copia cifrata del database del supporto nello spazio dei backup (30 giorni)';

    public function handle(SupportBackup $backup): int
    {
        $db = config('database.connections.'.config('database.default'));
        $root = (string) config('backup.path');
        try {
            $r = $backup->dump([
                'host' => (string) $db['host'], 'port' => (string) $db['port'], 'database' => (string) $db['database'],
                'username' => (string) $db['username'], 'password' => (string) $db['password'], 'socket' => (string) ($db['unix_socket'] ?? ''),
            ], (string) config('backup.public_key'), $root, (string) config('backup.mysqldump'), CarbonImmutable::now('UTC'));
            $backup->prune($root, (int) config('backup.days'), CarbonImmutable::now('UTC'));
        } catch (Throwable $e) {
            Log::error('Copia del database del supporto non riuscita: '.$e->getMessage());
            $this->error('Copia non riuscita: '.$e->getMessage());

            return self::FAILURE;
        }
        $this->info(sprintf('Copia %s (%d byte, sha256 %s)', $r['path'], $r['size'], $r['sha256']));

        return self::SUCCESS;
    }
}
