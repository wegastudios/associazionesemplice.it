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
 * Archivi ZIP delle ricevute di un anno fiscale a fine conservazione (9/12/2026): l'id è l'anno, la data il primo giorno
 * di quell'anno fiscale. Si cancellano lo ZIP, la sua riga e le righe dei PDF che conteneva, con la stessa traccia dei
 * PDF singoli (receipt_files_expired). Le ricevute restano.
 */
final readonly class YearArchivesRetention implements DocumentRetention
{
    public function __construct(private DatabaseManager $db, private OrgContext $context, private EncryptedFiles $files, private AuditLog $audit) {}

    public function label(): string
    {
        return 'archivi ZIP delle ricevute';
    }

    public function documents(): iterable
    {
        $rows = $this->connection()->table('app.year_archives as a')->leftJoin('app.fiscal_years as y', 'y.year', '=', 'a.fiscal_year')
            ->orderBy('a.fiscal_year')->get(['a.fiscal_year', 'y.starts_on', 'a.archived_at', 'a.size_bytes']);
        foreach ($rows as $row) {
            $v = get_object_vars($row);
            if (is_numeric($v['fiscal_year'] ?? null) && is_string($v['archived_at'] ?? null)) {
                $date = is_string($v['starts_on'] ?? null) ? CarbonImmutable::parse($v['starts_on']) : CarbonImmutable::create((int) $v['fiscal_year'], 1, 1);
                yield new RetainedDocument((string) (int) $v['fiscal_year'], $date ?? CarbonImmutable::parse($v['archived_at']), CarbonImmutable::parse($v['archived_at'])->setTimezone('Europe/Rome'), is_numeric($v['size_bytes'] ?? null) ? (int) $v['size_bytes'] : 0);
            }
        }
    }

    public function forget(array $ids): int
    {
        $orgId = $this->context->require()->id;
        $done = 0;
        foreach ($ids as $id) {
            if (preg_match('/^\d{4}$/', $id) !== 1) {
                continue;
            }
            $year = (int) $id;
            $file = $this->connection()->transaction(function () use ($year, $orgId): ?StoredFile {
                $arc = $this->connection()->table('app.year_archives')->where('fiscal_year', $year)->first(['path', 'size_bytes', 'sha256']);
                // Prima la riga dell'archivio: il DELETE la blocca, e un altro giro che arriva insieme trova 0 righe e si ferma.
                if ($arc === null || $this->connection()->table('app.year_archives')->where('fiscal_year', $year)->delete() === 0) {
                    return null;
                }
                $ids = $this->connection()->table('app.receipt_files')->where('archived_year', $year)->pluck('receipt_id')->all();
                $ids = array_values(array_filter($ids, is_string(...)));
                if ($ids !== []) {
                    $this->connection()->table('app.receipt_files_expired')->insertOrIgnore(array_map(static fn (string $r): array => ['org_id' => $orgId, 'receipt_id' => $r, 'expired_at' => now()], $ids));
                    $this->connection()->table('app.receipt_files')->whereIn('receipt_id', $ids)->delete();
                }

                return new StoredFile(is_string($arc->path ?? null) ? $arc->path : '', 'archivio.zip', 'application/zip',
                    is_numeric($arc->size_bytes ?? null) ? (int) $arc->size_bytes : 0, is_string($arc->sha256 ?? null) ? $arc->sha256 : '');
            });
            if ($file !== null) {
                $this->files->delete($orgId, $file);
                $done++;
                $this->audit->record('receipts.year_archive_expired', 'app.year_archives', null, ['year' => $year]);
            }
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
