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
 * Documenti dell'archivio della vita associativa a fine conservazione (9/12/2026): l'anno è quello della data del
 * documento (senza data, il caricamento). Si cancella il file cifrato; la riga resta tolta dall'elenco (deleted_at) con
 * file_expired_at come traccia. I verbali firmati hanno la loro fonte (SignedMinutesRetention); il testo dei verbali non scade mai.
 */
final readonly class DocumentsRetention implements DocumentRetention
{
    public function __construct(private DatabaseManager $db, private OrgContext $context, private EncryptedFiles $files, private AuditLog $audit) {}

    public function label(): string
    {
        return 'documenti della vita associativa';
    }

    public function documents(): iterable
    {
        $rows = $this->connection()->table('app.documents')->whereNotNull('file_path')->orderBy('created_at')->get(['id', 'doc_date', 'created_at', 'file_size']);
        foreach ($rows as $row) {
            $v = get_object_vars($row);
            if (is_string($v['id'] ?? null) && is_string($v['created_at'] ?? null)) {
                $stored = CarbonImmutable::parse($v['created_at'])->setTimezone('Europe/Rome');
                $date = is_string($v['doc_date'] ?? null) ? CarbonImmutable::parse($v['doc_date']) : $stored;
                yield new RetainedDocument($v['id'], $date, $stored, is_numeric($v['file_size'] ?? null) ? (int) $v['file_size'] : 0);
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
                $rows = $this->connection()->table('app.documents')->whereIn('id', $chunk)->whereNotNull('file_path')->lockForUpdate()
                    ->get(['id', 'file_path', 'file_name', 'file_mime', 'file_size', 'file_sha256']);
                foreach ($rows as $row) {
                    $v = get_object_vars($row);
                    if (is_string($v['file_path'] ?? null) && is_string($v['file_sha256'] ?? null)) {
                        $files[] = new StoredFile($v['file_path'], is_string($v['file_name'] ?? null) ? $v['file_name'] : 'documento', is_string($v['file_mime'] ?? null) ? $v['file_mime'] : '', is_numeric($v['file_size'] ?? null) ? (int) $v['file_size'] : 0, $v['file_sha256']);
                    }
                }
                $done += $this->connection()->table('app.documents')->whereIn('id', $rows->pluck('id')->all())
                    ->update(['file_path' => null, 'deleted_at' => now(), 'file_expired_at' => now()]);
            });
            // I file si tolgono dal disco a transazione conclusa: se il disco non risponde, la riga resta tolta e il file
            // lo ritrova il riconteggio notturno.
            foreach ($files as $file) {
                $this->files->delete($orgId, $file);
            }
        }
        if ($done > 0) {
            $this->audit->record('life.documents_expired', 'app.documents', null, ['files' => $done]);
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
