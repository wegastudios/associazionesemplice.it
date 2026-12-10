<?php

declare(strict_types=1);

namespace App\Modules\Contabilita\CloudCopy;

use App\Modules\Cifratura\Contracts\EncryptedFiles;
use App\Modules\Cifratura\Contracts\StoredFile;
use App\Modules\Contabilita\Models\VolunteerRefund;
use App\Modules\Core\Contracts\CopyableDocument;
use App\Modules\Core\Contracts\CopyableDocuments;
use App\Modules\Core\Contracts\OrgContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\DatabaseManager;

/** Giustificativi dei rimborsi ai volontari per la copia nel cloud, con il numero del rimborso al posto del nome del file. */
final readonly class VolunteerRefundsCopy implements CopyableDocuments
{
    public function __construct(private DatabaseManager $db, private OrgContext $context, private EncryptedFiles $files) {}

    public function key(): string
    {
        return 'volunteer_refunds';
    }

    public function folder(): string
    {
        return 'Rimborsi ai volontari';
    }

    public function documents(): iterable
    {
        $rows = $this->db->connection($this->context->require()->connection)->table('app.volunteer_refunds')
            ->whereNotNull('file_path')->orderBy('created_at')->get(['id', 'expense_date', 'file_sha256', 'file_mime']);
        foreach ($rows as $row) {
            $v = get_object_vars($row);
            if (is_string($v['id'] ?? null) && is_string($v['expense_date'] ?? null) && is_string($v['file_sha256'] ?? null)) {
                yield new CopyableDocument($v['id'], $v['file_sha256'], CarbonImmutable::parse($v['expense_date']), is_string($v['file_mime'] ?? null) ? $v['file_mime'] : '');
            }
        }
    }

    public function fetchTo(string $id, string $targetPath): ?string
    {
        $r = VolunteerRefund::query()->find($id);
        if ($r === null || $r->file_path === null || $r->file_sha256 === null) {
            return null;
        }
        $ext = strtolower(pathinfo((string) $r->file_name, PATHINFO_EXTENSION));
        $name = 'rimborso-'.$r->number.(preg_match('/^[a-z0-9]{1,5}$/', $ext) === 1 ? '.'.$ext : '');
        $this->files->readToFile($this->context->require()->id, new StoredFile($r->file_path, $name, (string) $r->file_mime, (int) $r->file_size, $r->file_sha256), $targetPath);

        return $name;
    }
}
