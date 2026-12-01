<?php

declare(strict_types=1);

namespace App\Modules\Contabilita\Models;

use App\Modules\Cifratura\Contracts\Encrypted;
use App\Modules\Core\Contracts\OrgModel;
use Carbon\CarbonImmutable;

/**
 * Allegato di un movimento di prima nota (passo E9a). Il nome del file è cifrato; il contenuto sta fuori dal database,
 * cifrato. Tolto, la riga resta (removed_at) senza più il file. Si legge e si scrive da TransactionAttachments.
 *
 * @property string $id
 * @property string $transaction_id
 * @property string|null $file_path
 * @property string $file_name
 * @property string $file_mime
 * @property int $file_size
 * @property string $file_sha256
 * @property string|null $created_by
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $removed_at
 * @property string|null $removed_by
 */
final class TransactionAttachment extends OrgModel
{
    public const UPDATED_AT = null;

    protected $table = 'app.transaction_attachments';

    /** @var list<string> */
    protected $fillable = ['transaction_id', 'file_path', 'file_name', 'file_mime', 'file_size', 'file_sha256', 'created_by'];

    /** @var list<string> */
    protected $hidden = ['file_name_enc'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'file_name' => Encrypted::class,
            'file_size' => 'integer',
            'created_at' => 'immutable_datetime',
            'removed_at' => 'immutable_datetime',
        ];
    }
}
