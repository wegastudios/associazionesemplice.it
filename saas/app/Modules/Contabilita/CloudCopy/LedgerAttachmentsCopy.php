<?php

declare(strict_types=1);

namespace App\Modules\Contabilita\CloudCopy;

use App\Modules\Cifratura\Contracts\EncryptedFiles;
use App\Modules\Cifratura\Contracts\StoredFile;
use App\Modules\Contabilita\Models\TransactionAttachment;
use App\Modules\Contabilita\Rules\AttachmentRules;
use App\Modules\Core\Contracts\CopyableDocument;
use App\Modules\Core\Contracts\CopyableDocuments;
use App\Modules\Core\Contracts\OrgContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\JoinClause;

/** Allegati della prima nota per la copia nel cloud: la data è quella del movimento. */
final readonly class LedgerAttachmentsCopy implements CopyableDocuments
{
    public function __construct(private DatabaseManager $db, private OrgContext $context, private EncryptedFiles $files) {}

    public function key(): string
    {
        return 'ledger_attachments';
    }

    public function folder(): string
    {
        return 'Allegati della prima nota';
    }

    public function documents(): iterable
    {
        $rows = $this->db->connection($this->context->require()->connection)->table('app.transaction_attachments as a')
            ->join('app.transactions as t', static fn (JoinClause $j): JoinClause => $j->on('t.org_id', '=', 'a.org_id')->on('t.id', '=', 'a.transaction_id'))
            ->whereNotNull('a.file_path')->orderBy('a.created_at')->get(['a.id', 't.tx_date', 'a.file_sha256', 'a.file_mime']);
        foreach ($rows as $row) {
            $v = get_object_vars($row);
            if (is_string($v['id'] ?? null) && is_string($v['tx_date'] ?? null) && is_string($v['file_sha256'] ?? null)) {
                yield new CopyableDocument($v['id'], $v['file_sha256'], CarbonImmutable::parse($v['tx_date']), is_string($v['file_mime'] ?? null) ? $v['file_mime'] : '');
            }
        }
    }

    public function fetchTo(string $id, string $targetPath): ?string
    {
        $a = TransactionAttachment::query()->find($id);
        if ($a === null || $a->file_path === null) {
            return null;
        }
        $name = AttachmentRules::displayName($a->file_name);
        $this->files->readToFile($this->context->require()->id, new StoredFile($a->file_path, $name, $a->file_mime, $a->file_size, $a->file_sha256), $targetPath);

        return $name;
    }
}
