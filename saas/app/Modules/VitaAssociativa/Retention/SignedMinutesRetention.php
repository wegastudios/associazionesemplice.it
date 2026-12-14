<?php

declare(strict_types=1);

namespace App\Modules\VitaAssociativa\Retention;

use App\Modules\Audit\Contracts\AuditLog;
use App\Modules\Cifratura\Contracts\EncryptedFiles;
use App\Modules\Cifratura\Contracts\StoredFile;
use App\Modules\Core\Contracts\DocumentRetention;
use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Core\Contracts\RetainedDocument;
use Carbon\CarbonImmutable;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use LogicException;

/**
 * Verbali firmati a fine conservazione («solo i file allegati ai verbali», 9/12/2026): l'anno è quello della riunione.
 * Si cancella il file; il testo del verbale resta, con signed_expired_at come traccia.
 */
final readonly class SignedMinutesRetention implements DocumentRetention
{
    public function __construct(private DatabaseManager $db, private OrgContext $context, private EncryptedFiles $files, private AuditLog $audit) {}

    public function label(): string
    {
        return 'verbali firmati';
    }

    public function documents(): iterable
    {
        $rows = $this->connection()->table('app.minutes')->whereNotNull('signed_path')->orderBy('signed_at')->get(['id', 'meeting_date', 'signed_at', 'signed_size']);
        foreach ($rows as $row) {
            $v = get_object_vars($row);
            if (is_string($v['id'] ?? null) && is_string($v['meeting_date'] ?? null) && is_string($v['signed_at'] ?? null)) {
                yield new RetainedDocument($v['id'], CarbonImmutable::parse($v['meeting_date']), CarbonImmutable::parse($v['signed_at'])->setTimezone('Europe/Rome'), is_numeric($v['signed_size'] ?? null) ? (int) $v['signed_size'] : 0);
            }
        }
    }

    public function forget(array $ids): int
    {
        $orgId = $this->context->require()->id;
        $done = 0;
        foreach (array_chunk($ids, 500) as $chunk) {
            $files = [];
            $this->connection()->transaction(function () use ($chunk, &$files, &$done): void {
                $rows = $this->connection()->table('app.minutes')->whereIn('id', $chunk)->whereNotNull('signed_path')->lockForUpdate()
                    ->get(['id', 'signed_path', 'signed_name', 'signed_mime', 'signed_size', 'signed_sha256']);
                foreach ($rows as $row) {
                    $v = get_object_vars($row);
                    if (is_string($v['signed_path'] ?? null) && is_string($v['signed_sha256'] ?? null)) {
                        $files[] = new StoredFile($v['signed_path'], is_string($v['signed_name'] ?? null) ? $v['signed_name'] : 'verbale', is_string($v['signed_mime'] ?? null) ? $v['signed_mime'] : '', is_numeric($v['signed_size'] ?? null) ? (int) $v['signed_size'] : 0, $v['signed_sha256']);
                    }
                }
                $done += $this->connection()->table('app.minutes')->whereIn('id', $rows->pluck('id')->all())->update([
                    'signed_kind' => null, 'signed_path' => null, 'signed_name' => null, 'signed_mime' => null, 'signed_size' => null,
                    'signed_sha256' => null, 'signed_info' => null, 'signed_at' => null, 'signed_by' => null, 'signed_expired_at' => now(),
                ]);
            });
            // I file si tolgono a transazione conclusa, come per i documenti.
            foreach ($files as $file) {
                $this->files->delete($orgId, $file);
            }
        }
        if ($done > 0) {
            $this->audit->record('life.signed_minutes_expired', 'app.minutes', null, ['files' => $done]);
        }

        return $done;
    }

    private function connection(): Connection
    {
        $c = $this->db->connection($this->context->require()->connection);
        if (! $c instanceof Connection) {
            throw new LogicException('Connessione al database non valida.');
        }

        return $c;
    }
}
