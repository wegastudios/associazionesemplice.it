<?php

declare(strict_types=1);

namespace App\Modules\Fatturazione\Models;

use App\Modules\Core\Contracts\OrgModel;
use Carbon\CarbonImmutable;

/**
 * Passaggio o ricevuta di una fattura, a sola aggiunta.
 *
 * @property string $id
 * @property string $einvoice_id
 * @property string $kind
 * @property string $detail
 * @property CarbonImmutable $created_at
 */
final class EInvoiceEvent extends OrgModel
{
    public const UPDATED_AT = null;

    protected $table = 'app.einvoice_events';

    /** @var list<string> */
    protected $fillable = ['einvoice_id', 'kind', 'detail'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['created_at' => 'immutable_datetime'];
    }
}
