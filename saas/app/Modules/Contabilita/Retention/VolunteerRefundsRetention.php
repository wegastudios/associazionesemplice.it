<?php

declare(strict_types=1);

namespace App\Modules\Contabilita\Retention;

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
 * Giustificativi dei rimborsi ai volontari a fine conservazione (9/12/2026): l'anno è quello della spesa. Si cancella il
 * file cifrato; la richiesta resta con file_expired_at come traccia.
 */
final readonly class VolunteerRefundsRetention implements DocumentRetention
{
    public function __construct(private DatabaseManager $db, private OrgContext $context, private EncryptedFiles $files, private AuditLog $audit) {}

    public function label(): string
    {
        return 'giustificativi dei rimborsi ai volontari';
    }

    public function documents(): iterable
    {
        foreach ($this->connection()->table('app.volunteer_refunds')->whereNotNull('file_path')->orderBy('created_at')->get(['id', 'expense_date', 'created_at', 'file_size']) as $row) {
            $v = get_object_vars($row);
            if (is_string($v['id'] ?? null) && is_string($v['expense_date'] ?? null) && is_string($v['created_at'] ?? null)) {
                yield new RetainedDocument($v['id'], CarbonImmutable::parse($v['expense_date']), CarbonImmutable::parse($v['created_at'])->setTimezone('Europe/Rome'), is_numeric($v['file_size'] ?? null) ? (int) $v['file_size'] : 0);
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
                $rows = $this->connection()->table('app.volunteer_refunds')->whereIn('id', $chunk)->whereNotNull('file_path')->lockForUpdate()
                    ->get(['id', 'file_path', 'file_mime', 'file_size', 'file_sha256']);
                foreach ($rows as $row) {
                    $v = get_object_vars($row);
                    if (is_string($v['file_path'] ?? null) && is_string($v['file_sha256'] ?? null)) {
                        $files[] = new StoredFile($v['file_path'], 'giustificativo', is_string($v['file_mime'] ?? null) ? $v['file_mime'] : '', is_numeric($v['file_size'] ?? null) ? (int) $v['file_size'] : 0, $v['file_sha256']);
                    }
                }
                $done += $this->connection()->table('app.volunteer_refunds')->whereIn('id', $rows->pluck('id')->all())->update([
                    'file_path' => null, 'file_name_enc' => null, 'file_mime' => null, 'file_size' => null, 'file_sha256' => null,
                    'file_expired_at' => now(), 'updated_at' => now(),
                ]);
            });
            foreach ($files as $file) {
                $this->files->delete($orgId, $file);
            }
        }
        if ($done > 0) {
            $this->audit->record('refunds.files_expired', 'app.volunteer_refunds', null, ['files' => $done]);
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
