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
 * Allegati della prima nota a fine conservazione (9/12/2026): l'anno è quello del movimento. Si cancella il file cifrato;
 * la riga resta tolta (removed_at, senza chi) con expired_at come traccia, anche negli anni chiusi.
 */
final readonly class LedgerAttachmentsRetention implements DocumentRetention
{
    public function __construct(private DatabaseManager $db, private OrgContext $context, private EncryptedFiles $files, private AuditLog $audit) {}

    public function label(): string
    {
        return 'allegati della prima nota';
    }

    public function documents(): iterable
    {
        $rows = $this->connection()->table('app.transaction_attachments as a')
            ->join('app.transactions as t', static fn (JoinClause $j): JoinClause => $j->on('t.org_id', '=', 'a.org_id')->on('t.id', '=', 'a.transaction_id'))
            ->whereNotNull('a.file_path')->orderBy('a.created_at')->get(['a.id', 't.tx_date', 'a.created_at', 'a.file_size']);
        foreach ($rows as $row) {
            $v = get_object_vars($row);
            if (is_string($v['id'] ?? null) && is_string($v['tx_date'] ?? null) && is_string($v['created_at'] ?? null)) {
                yield new RetainedDocument($v['id'], CarbonImmutable::parse($v['tx_date']), CarbonImmutable::parse($v['created_at'])->setTimezone('Europe/Rome'), is_numeric($v['file_size'] ?? null) ? (int) $v['file_size'] : 0);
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
                $rows = $this->connection()->table('app.transaction_attachments')->whereIn('id', $chunk)->whereNotNull('file_path')->lockForUpdate()
                    ->get(['id', 'file_path', 'file_mime', 'file_size', 'file_sha256']);
                foreach ($rows as $row) {
                    $v = get_object_vars($row);
                    if (is_string($v['file_path'] ?? null) && is_string($v['file_sha256'] ?? null)) {
                        $files[] = new StoredFile($v['file_path'], 'allegato', is_string($v['file_mime'] ?? null) ? $v['file_mime'] : '', is_numeric($v['file_size'] ?? null) ? (int) $v['file_size'] : 0, $v['file_sha256']);
                    }
                }
                $done += $this->connection()->table('app.transaction_attachments')->whereIn('id', $rows->pluck('id')->all())
                    ->update(['file_path' => null, 'removed_at' => now(), 'removed_by' => null, 'expired_at' => now()]);
            });
            // I file si tolgono dal disco a transazione conclusa: se il disco non risponde, la riga resta tolta e il file
            // lo ritrova il riconteggio notturno.
            foreach ($files as $file) {
                $this->files->delete($orgId, $file);
            }
        }
        if ($done > 0) {
            $this->audit->record('ledger.attachments_expired', 'app.transaction_attachments', null, ['files' => $done]);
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
