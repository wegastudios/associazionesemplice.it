<?php

declare(strict_types=1);

namespace App\Modules\Backup;

use App\Modules\Core\Contracts\DatabaseNames;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Filesystem\FilesystemManager;
use RuntimeException;

/**
 * Invio dei dump alla copia esterna (decisione del titolare del 4/12/2026). Copia i file così come sono (già cifrati con
 * la chiave pubblica dei backup), dal più recente, prima il dump e poi la sua descrizione: la descrizione presente vuol
 * dire «dump arrivato intero». Poi sulla destinazione la stessa pulizia dello spazio dei backup (48 ore di dump orari,
 * 30 giorni di giornalieri): oltre i 30 giorni le copie esterne si cancellano.
 * Per ultimi i CSV dei conteggi d'uso, con la loro scadenza (ExternalUsage).
 */
final readonly class ExternalSync
{
    /** Oltre questo tempo l'invio si ferma e riprende al giro dopo (il primo invio può essere lungo). */
    private const MAX_SECONDS = 40 * 60;

    public function __construct(
        private Backups $backups,
        private DatabaseNames $databases,
        private FilesystemManager $files,
        private Repository $config,
        private ExternalUsage $usage,
    ) {}

    /** Acceso dal file d'ambiente e attivato dal pannello (dopo la prova e la conferma UE). */
    public function enabled(): bool
    {
        return self::isEnabled($this->config);
    }

    /** Senza costruire nulla (il controllo di salute non deve aprire lo spazio dei backup per saperlo). */
    public static function isEnabled(Repository $config): bool
    {
        return $config->get('saas.backup.external.enabled') === true
            && $config->get('saas.backup.external.active') === true
            && is_array($config->get('filesystems.disks.backups_external'));
    }

    /**
     * @return array{uploaded: int, bytes: int, deleted: int, pending: int, usage: array{uploaded: int, deleted: int}}
     *
     * @throws RuntimeException se la destinazione non è raggiungibile o un file arriva diverso
     */
    public function run(CarbonImmutable $now): array
    {
        $disk = $this->config->get('filesystems.disks.backups_external');
        if (! is_array($disk)) {
            throw new RuntimeException('destinazione non impostata');
        }
        $external = $this->files->build($disk);
        $local = $this->files->disk('backups');
        $started = microtime(true);
        $uploaded = $bytes = $deleted = $pending = 0;

        foreach ($this->databases->names() as $name) {
            $there = array_flip(array_keys($this->backups->dumps($name, $external)));
            foreach (array_reverse($this->backups->dumps($name, $local), true) as $path => $at) {
                // Già arrivato, oppure ancora in scrittura sul server (la descrizione si scrive per ultima).
                if ((isset($there[$path]) && $external->exists($path.'.json')) || ! $local->exists($path.'.json')) {
                    continue;
                }
                if (microtime(true) - $started > self::MAX_SECONDS) {
                    $pending++;

                    continue;
                }
                $bytes += $this->copy($local, $external, $path);
                $uploaded++;
            }
            $deleted += $this->backups->prune($name, $now, $external);
        }

        return ['uploaded' => $uploaded, 'bytes' => $bytes, 'deleted' => $deleted, 'pending' => $pending,
            'usage' => $this->usage->sync($external, $now)];
    }

    /** Copia un dump e poi la descrizione; controlla la dimensione arrivata. */
    private function copy(Filesystem $from, Filesystem $to, string $path): int
    {
        $size = $from->size($path);
        $in = $from->readStream($path) ?? throw new RuntimeException('dump non leggibile sul server');
        try {
            $to->writeStream($path, $in);
        } finally {
            if (is_resource($in)) {
                fclose($in);
            }
        }
        if ($to->size($path) !== $size) {
            $to->delete($path);

            throw new RuntimeException('un dump è arrivato con una dimensione diversa');
        }
        $json = $from->get($path.'.json');
        if ($json !== null) {
            $to->put($path.'.json', $json);
        }

        return $size;
    }
}
