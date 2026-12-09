<?php

declare(strict_types=1);

namespace App\Modules\VitaAssociativa\Models;

use App\Modules\Core\Contracts\OrgModel;
use Carbon\CarbonImmutable;

/**
 * Un documento dell'archivio (dal plugin, tabella documents). Il file è cifrato fuori dal database.
 *
 * @property string $id
 * @property string $title
 * @property string $category
 * @property CarbonImmutable|null $doc_date
 * @property string $visibility
 * @property string $description
 * @property string|null $file_path
 * @property string $file_name
 * @property string $file_mime
 * @property int $file_size
 * @property string $file_sha256
 * @property string|null $uploaded_by
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $deleted_at
 */
final class Document extends OrgModel
{
    protected $table = 'app.documents';

    /** @var list<string> */
    protected $fillable = ['title', 'category', 'doc_date', 'visibility', 'description', 'file_path', 'file_name', 'file_mime', 'file_size', 'file_sha256', 'uploaded_by', 'deleted_at'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['doc_date' => 'immutable_date', 'file_size' => 'integer', 'created_at' => 'immutable_datetime', 'deleted_at' => 'immutable_datetime'];
    }
}
