<?php

declare(strict_types=1);

namespace App\Modules\Fatturazione\Models;

use App\Modules\Core\Contracts\OrgModel;
use Carbon\CarbonImmutable;

/**
 * Impronta SHA-256 di un file da conservare, a sola aggiunta.
 *
 * @property string $id
 * @property string $source issued|received|receipt
 * @property string $ref_id
 * @property string $name
 * @property string $sha256
 * @property CarbonImmutable $captured_at
 */
final class EInvoiceDigest extends OrgModel
{
    public const UPDATED_AT = null;

    public const CREATED_AT = null;

    protected $table = 'app.einvoice_digests';

    /** @var list<string> */
    protected $fillable = ['source', 'ref_id', 'name', 'sha256', 'captured_at'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['captured_at' => 'immutable_datetime'];
    }
}
