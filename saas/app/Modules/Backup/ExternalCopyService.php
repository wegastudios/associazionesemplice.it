<?php

declare(strict_types=1);

namespace App\Modules\Backup;

use App\Modules\Backup\Contracts\ExternalCopy;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Database\DatabaseManager;
use Illuminate\Filesystem\FilesystemManager;
use Throwable;

/** Vedi ExternalCopy. */
final readonly class ExternalCopyService implements ExternalCopy
{
    /** Azione registrata da saas:keys:recovery (Cifratura\Keys\KeyAudit::RECOVERY_CREATED). */
    private const RECOVERY_CREATED = 'keys.recovery_created';

    public function __construct(
        private Repository $config,
        private FilesystemManager $files,
        private DatabaseManager $db,
        private ExternalState $state,
        private ExternalSync $sync,
    ) {}

    public function test(): array
    {
        $disk = $this->config->get('filesystems.disks.backups_external');
        if (! is_array($disk)) {
            return ['ok' => false, 'message' => 'Destinazione non impostata: servono almeno server e impronta.'];
        }

        $name = '.prova-'.bin2hex(random_bytes(6)).'.txt';
        $body = 'Associazione Semplice: prova di scrittura della copia esterna.';
        try {
            $fs = $this->files->build($disk);
            $fs->put($name, $body);
            $read = $fs->get($name);
            $fs->delete($name);
            if ($read !== $body) {
                return ['ok' => false, 'message' => 'Il file di prova riletto non è uguale a quello scritto.'];
            }
        } catch (Throwable $e) {
            return ['ok' => false, 'message' => 'Collegamento non riuscito ('.class_basename($e).'): '.self::clean($e->getMessage())];
        }

        return ['ok' => true, 'message' => 'Collegamento riuscito: scrittura, lettura e cancellazione di un file di prova.'];
    }

    public function status(): array
    {
        $audit = $this->db->connection('pgsql')->table('core.platform_audit');
        $lastChange = (clone $audit)->where('action', self::UPDATED)->max('created_at');
        $test = (clone $audit)->where('action', self::TESTED)->orderByDesc('created_at')->first(['details', 'created_at']);
        $recovery = (clone $audit)->where('action', self::RECOVERY_CREATED)->max('created_at');

        $lastTest = null;
        if (is_object($test) && is_string($test->created_at ?? null)) {
            $details = is_string($test->details ?? null) ? json_decode($test->details, true) : null;
            $lastTest = ['ok' => is_array($details) && ($details['ok'] ?? false) === true, 'at' => $test->created_at];
        }
        $lastChange = is_string($lastChange) ? $lastChange : null;
        $configured = is_array($this->config->get('filesystems.disks.backups_external'));

        return [
            'configured' => $configured,
            'active' => $this->config->get('saas.backup.external.active') === true,
            'enabled' => $this->config->get('saas.backup.external.enabled') === true,
            'last_test' => $lastTest,
            'last_change' => $lastChange,
            'recovery_at' => is_string($recovery) ? $recovery : null,
            // Si attiva solo dopo una prova riuscita fatta dopo l'ultima modifica della destinazione.
            'can_activate' => $configured && $lastTest !== null && $lastTest['ok']
                && ($lastChange === null || strtotime($lastTest['at']) >= strtotime($lastChange)),
            'sync' => $this->state->get(),
        ];
    }

    public function problem(): ?string
    {
        if (! $this->sync->enabled()) {
            return null;
        }
        $s = $this->state->get();
        if ($s['error_since'] !== null) {
            return "invio non riuscito dal {$s['error_since']}: ".($s['reason'] ?? 'motivo non indicato');
        }
        if ($s['ok_at'] === null || CarbonImmutable::parse($s['ok_at'])->lt(CarbonImmutable::now()->subHours(3))) {
            return 'nessun invio riuscito nelle ultime 3 ore';
        }

        return null;
    }

    /** Una riga, corta, senza a capo: il messaggio della libreria può essere lungo. */
    private static function clean(string $message): string
    {
        $one = trim((string) preg_replace('/\s+/', ' ', $message));

        return mb_strlen($one) > 200 ? mb_substr($one, 0, 200).'…' : ($one === '' ? 'nessun dettaglio.' : $one);
    }
}
