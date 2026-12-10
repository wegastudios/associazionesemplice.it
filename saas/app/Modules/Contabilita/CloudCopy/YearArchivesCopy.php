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

/** Archivi ZIP delle ricevute degli anni chiusi, per la copia nel cloud. L'identificativo è l'anno. */
final readonly class YearArchivesCopy implements CopyableDocuments
{
    public function __construct(private DatabaseManager $db, private OrgContext $context, private EncryptedFiles $files) {}

    public function key(): string
    {
        return 'year_archives';
    }

    public function folder(): string
    {
        return 'Ricevute';
    }

    public function documents(): iterable
    {
        $rows = $this->connection()->table('app.year_archives as a')->leftJoin('app.fiscal_years as y', 'y.year', '=', 'a.fiscal_year')
            ->orderBy('a.fiscal_year')->get(['a.fiscal_year', 'y.starts_on', 'a.archived_at', 'a.sha256']);
        foreach ($rows as $row) {
            $v = get_object_vars($row);
            $date = $v['starts_on'] ?? $v['archived_at'] ?? null;
            if (is_numeric($v['fiscal_year'] ?? null) && is_string($date) && is_string($v['sha256'] ?? null)) {
                yield new CopyableDocument((string) (int) $v['fiscal_year'], $v['sha256'], CarbonImmutable::parse($date), 'application/zip');
            }
        }
    }

    public function fetchTo(string $id, string $targetPath): ?string
    {
        $row = $this->connection()->table('app.year_archives')->where('fiscal_year', (int) $id)->first(['path', 'size_bytes', 'sha256']);
        $v = $row === null ? [] : get_object_vars($row);
        if (! is_string($v['path'] ?? null) || ! is_string($v['sha256'] ?? null)) {
            return null;
        }
        $name = 'ricevute-'.(int) $id.'.zip';
        $this->files->readToFile($this->context->require()->id, new StoredFile($v['path'], $name, 'application/zip', is_numeric($v['size_bytes'] ?? null) ? (int) $v['size_bytes'] : 0, $v['sha256']), $targetPath);

        return $name;
    }

    private function connection(): ConnectionInterface
    {
        return $this->db->connection($this->context->require()->connection);
    }
}
