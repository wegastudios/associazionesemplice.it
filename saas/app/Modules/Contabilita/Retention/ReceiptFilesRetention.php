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
use Illuminate\Database\Query\JoinClause;
use LogicException;

/**
 * PDF singoli delle ricevute a fine conservazione (9/12/2026): l'anno è quello dell'emissione. Si cancella il file e la sua
 * riga in receipt_files; la traccia in receipt_files_expired dice che il PDF non va più rifatto. La ricevuta resta.
 * I PDF già nell'archivio ZIP dell'anno li toglie YearArchivesRetention.
 */
final readonly class ReceiptFilesRetention implements DocumentRetention
{
    public function __construct(private DatabaseManager $db, private OrgContext $context, private EncryptedFiles $files, private AuditLog $audit) {}

    public function label(): string
    {
        return 'PDF delle ricevute';
    }

    public function documents(): iterable
    {
        $rows = $this->connection()->table('app.receipt_files as f')
            ->join('app.receipts as r', static fn (JoinClause $j): JoinClause => $j->on('r.org_id', '=', 'f.org_id')->on('r.id', '=', 'f.receipt_id'))
            ->whereNull('f.archived_year')->orderBy('f.fixed_at')->get(['f.receipt_id', 'r.issued_on', 'f.fixed_at', 'f.size_bytes']);
        foreach ($rows as $row) {
            $v = get_object_vars($row);
            if (is_string($v['receipt_id'] ?? null) && is_string($v['issued_on'] ?? null) && is_string($v['fixed_at'] ?? null)) {
                yield new RetainedDocument($v['receipt_id'], CarbonImmutable::parse($v['issued_on']), CarbonImmutable::parse($v['fixed_at'])->setTimezone('Europe/Rome'), is_numeric($v['size_bytes'] ?? null) ? (int) $v['size_bytes'] : 0);
            }
        }
    }

    public function forget(array $ids): int
    {
        $orgId = $this->context->require()->id;
        $done = 0;
        foreach (array_chunk($ids, 500) as $chunk) {
            $files = [];
            $this->connection()->transaction(function () use ($chunk, $orgId, &$files, &$done): void {
                $rows = $this->connection()->table('app.receipt_files')->whereIn('receipt_id', $chunk)->whereNull('archived_year')->lockForUpdate()
                    ->get(['receipt_id', 'path', 'original_name', 'size_bytes', 'sha256']);
                $gone = [];
                foreach ($rows as $row) {
                    $v = get_object_vars($row);
                    if (is_string($v['receipt_id'] ?? null) && is_string($v['path'] ?? null) && is_string($v['sha256'] ?? null)) {
                        $gone[] = $v['receipt_id'];
                        $files[] = new StoredFile($v['path'], is_string($v['original_name'] ?? null) ? $v['original_name'] : 'ricevuta.pdf', 'application/pdf', is_numeric($v['size_bytes'] ?? null) ? (int) $v['size_bytes'] : 0, $v['sha256']);
                    }
                }
                if ($gone === []) {
                    return;
                }
                $this->connection()->table('app.receipt_files_expired')->insertOrIgnore(array_map(static fn (string $id): array => ['org_id' => $orgId, 'receipt_id' => $id, 'expired_at' => now()], $gone));
                $done += $this->connection()->table('app.receipt_files')->whereIn('receipt_id', $gone)->delete();
            });
            foreach ($files as $file) {
                $this->files->delete($orgId, $file);
            }
        }
        if ($done > 0) {
            $this->audit->record('receipts.files_expired', 'app.receipt_files', null, ['files' => $done]);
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
