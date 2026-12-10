<?php

declare(strict_types=1);

namespace App\Modules\Contabilita\CloudCopy;

use App\Modules\Cifratura\Contracts\EncryptedFiles;
use App\Modules\Cifratura\Contracts\StoredFile;
use App\Modules\Core\Contracts\CopyableDocument;
use App\Modules\Core\Contracts\CopyableDocuments;
use App\Modules\Core\Contracts\OrgContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\JoinClause;

/** PDF singoli delle ricevute per la copia nel cloud. Quelli già nell'archivio ZIP dell'anno li copia YearArchivesCopy. */
final readonly class ReceiptFilesCopy implements CopyableDocuments
{
    public function __construct(private DatabaseManager $db, private OrgContext $context, private EncryptedFiles $files) {}

    public function key(): string
    {
        return 'receipts';
    }

    public function folder(): string
    {
        return 'Ricevute';
    }

    public function documents(): iterable
    {
        $rows = $this->connection()->table('app.receipt_files as f')
            ->join('app.receipts as r', static fn (JoinClause $j): JoinClause => $j->on('r.org_id', '=', 'f.org_id')->on('r.id', '=', 'f.receipt_id'))
            ->whereNull('f.archived_year')->orderBy('f.fixed_at')->get(['f.receipt_id', 'r.issued_on', 'f.sha256']);
        foreach ($rows as $row) {
            $v = get_object_vars($row);
            if (is_string($v['receipt_id'] ?? null) && is_string($v['issued_on'] ?? null) && is_string($v['sha256'] ?? null)) {
                yield new CopyableDocument($v['receipt_id'], $v['sha256'], CarbonImmutable::parse($v['issued_on']), 'application/pdf');
            }
        }
    }

    public function fetchTo(string $id, string $targetPath): ?string
    {
        $row = $this->connection()->table('app.receipt_files')->where('receipt_id', $id)->whereNull('archived_year')->first(['path', 'original_name', 'size_bytes', 'sha256']);
        $v = $row === null ? [] : get_object_vars($row);
        if (! is_string($v['path'] ?? null) || ! is_string($v['sha256'] ?? null)) {
            return null;
        }
        $name = is_string($v['original_name'] ?? null) ? $v['original_name'] : 'ricevuta.pdf';
        $this->files->readToFile($this->context->require()->id, new StoredFile($v['path'], $name, 'application/pdf', is_numeric($v['size_bytes'] ?? null) ? (int) $v['size_bytes'] : 0, $v['sha256']), $targetPath);

        return $name;
    }

    private function connection(): ConnectionInterface
    {
        return $this->db->connection($this->context->require()->connection);
    }
}
