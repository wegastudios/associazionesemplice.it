<?php

declare(strict_types=1);

namespace App\Modules\Core\Console;

use App\Modules\Core\Contracts\DatabaseNames;
use App\Modules\Core\Platform\PublicSchemaCleanup;
use Illuminate\Console\Command;
use Illuminate\Database\DatabaseManager;
use Symfony\Component\Console\Attribute\AsCommand;
use Throwable;

/**
 * Sistema lo schema `public` (residui D3): oggetti non del proprietario passati al ruolo proprietario, CREATE revocato
 * ad applicazione, backup, ruolo di gruppo e PUBLIC. Con la connessione del proprietario, in una transazione per database.
 * `--dry-run` conta e basta. Senza `--dry-run` serve `--ritorno=<file>`: prima di scrivere ci mette le istruzioni di
 * ritorno (permessi 600); `--ripristina=<file>` le esegue. Nessun nome in uscita: solo conteggi (il log è pubblico).
 */
#[AsCommand(name: 'saas:db:public-schema')]
final class DatabasePublicSchemaCommand extends Command
{
    protected $signature = 'saas:db:public-schema
        {--dry-run : Solo conteggi, senza scrivere}
        {--ritorno= : File dove salvare le istruzioni di ritorno (obbligatorio per eseguire)}
        {--ripristina= : Esegue le istruzioni di ritorno da questo file}';

    protected $description = 'Passa al proprietario gli oggetti dello schema public e revoca CREATE su public agli altri ruoli';

    public function handle(DatabaseNames $databases, DatabaseManager $db): int
    {
        $restore = $this->option('ripristina');
        if (is_string($restore) && $restore !== '') {
            return $this->restore($databases, $db, $restore);
        }
        $dry = (bool) $this->option('dry-run');
        $file = $this->option('ritorno');
        if (! $dry && (! is_string($file) || $file === '')) {
            $this->components->error('Per eseguire serve --ritorno=<file>: nessun permesso toccato.');

            return self::FAILURE;
        }

        $failed = false;
        $rollback = [];
        foreach ($databases->names() as $index => $name) {
            $label = $index === 0 ? 'database condiviso' : 'database dedicato '.$index;
            try {
                $connection = $db->connection($databases->ownerConnection($name));
                [$owner, $app, $backup] = array_map(static fn (string $k): string => is_string($v = $connection->getConfig($k)) ? $v : '', ['username', 'app_role', 'backup_role']);
                $found = PublicSchemaCleanup::findings($connection, $owner, $app, $backup);
                $this->line("{$label}: oggetti non del proprietario ".count($found['objects']).', concessioni di CREATE '.count($found['create'])
                    .', CREATE effettivo per '.($found['effective'] === [] ? 'nessuno' : implode(' e ', $found['effective'])));
                if ($dry) {
                    continue;
                }
                $plan = PublicSchemaCleanup::statements($found, $owner);
                if ($plan['apply'] === [] && $found['effective'] === []) {
                    $this->line("{$label}: niente da fare");

                    continue;
                }
                // Il ritorno si salva PRIMA di scrivere.
                $rollback[$name] = $plan['rollback'];
                $this->saveRollback((string) $file, $rollback);
                $result = PublicSchemaCleanup::apply($connection, $owner, $app, $backup);
                $rollback[$name] = $result['rollback'];
                $this->saveRollback((string) $file, $rollback);
                $this->line("{$label}: fatto ({$result['applied']} istruzioni), verifica superata");
            } catch (Throwable $e) {
                $failed = true;
                $this->components->error("{$label}: non fatto, nulla scritto (".class_basename($e).')');
            }
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    /** @param  array<string, list<string>>  $rollback */
    private function saveRollback(string $file, array $rollback): void
    {
        file_put_contents($file, (string) json_encode($rollback, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        chmod($file, 0600);
    }

    private function restore(DatabaseNames $databases, DatabaseManager $db, string $file): int
    {
        $data = json_decode((string) @file_get_contents($file), true);
        if (! is_array($data)) {
            $this->components->error('File di ritorno non leggibile.');

            return self::FAILURE;
        }
        $failed = false;
        foreach ($databases->names() as $name) {
            $statements = $data[$name] ?? [];
            if (! is_array($statements) || $statements === []) {
                continue;
            }
            try {
                $connection = $db->connection($databases->ownerConnection($name));
                $connection->transaction(static function () use ($connection, $statements): void {
                    foreach ($statements as $sql) {
                        if (is_string($sql) && preg_match('/^(ALTER [A-Z ]+ .+ OWNER TO |(GRANT|REVOKE) CREATE ON SCHEMA public (TO|FROM) )/', $sql) === 1) {
                            $connection->statement($sql);
                        }
                    }
                });
                $this->line('ripristinate '.count($statements).' istruzioni');
            } catch (Throwable $e) {
                $failed = true;
                $this->components->error('ripristino non riuscito, nulla scritto ('.class_basename($e).')');
            }
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
