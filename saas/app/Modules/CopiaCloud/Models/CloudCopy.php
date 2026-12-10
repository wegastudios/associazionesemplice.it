<?php

declare(strict_types=1);

namespace App\Modules\CopiaCloud\Models;

use App\Modules\Core\Contracts\OrgModel;
use Carbon\CarbonImmutable;

/**
 * Un documento copiato, o da riprovare. Niente nomi di file: solo fonte, identificativo e impronta.
 *
 * @property string $id
 * @property string $connection_id
 * @property string $source
 * @property string $document_id
 * @property string $sha256
 * @property string|null $remote_ref
 * @property CarbonImmutable|null $copied_at
 * @property int $attempts
 * @property CarbonImmutable|null $next_try_at
 */
final class CloudCopy extends OrgModel
{
    protected $table = 'app.cloud_copies';

    /** @var list<string> */
    protected $fillable = ['connection_id', 'source', 'document_id', 'sha256', 'remote_ref', 'copied_at', 'attempts', 'next_try_at'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['attempts' => 'integer', 'copied_at' => 'immutable_datetime', 'next_try_at' => 'immutable_datetime'];
    }
}
