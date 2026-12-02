<?php

declare(strict_types=1);

namespace App\Modules\Fatturazione\Models;

use App\Modules\Core\Contracts\OrgModel;
use Carbon\CarbonImmutable;

/**
 * Movimento della quota di fatture dell'anno solare: ricarica (`topup`) o fattura inviata (`sent`).
 *
 * @property string $id
 * @property int $year
 * @property string $kind topup|sent
 * @property int $delta
 * @property string|null $einvoice_id
 * @property CarbonImmutable $created_at
 */
final class EInvoiceEntry extends OrgModel
{
    public const UPDATED_AT = null;

    protected $table = 'app.einvoice_entries';

    /** @var list<string> */
    protected $fillable = ['year', 'kind', 'delta', 'einvoice_id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['year' => 'integer', 'delta' => 'integer', 'created_at' => 'immutable_datetime'];
    }
}
