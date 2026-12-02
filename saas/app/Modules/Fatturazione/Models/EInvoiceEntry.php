<?php

declare(strict_types=1);

namespace App\Modules\Fatturazione\Models;

use App\Modules\Core\Contracts\OrgModel;
use Carbon\CarbonImmutable;

/**
 * Movimento della quota di fatture: ricarica (`topup`, con la sua scadenza a 12 mesi dall'acquisto) o fattura inviata
 * (`sent`, nell'anno solare in cui parte).
 *
 * @property string $id
 * @property int $year
 * @property string $kind topup|sent
 * @property int $delta
 * @property string|null $einvoice_id
 * @property CarbonImmutable|null $expires_at
 * @property CarbonImmutable $created_at
 */
final class EInvoiceEntry extends OrgModel
{
    public const UPDATED_AT = null;

    protected $table = 'app.einvoice_entries';

    /** @var list<string> */
    protected $fillable = ['year', 'kind', 'delta', 'einvoice_id', 'expires_at', 'created_at'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['year' => 'integer', 'delta' => 'integer', 'expires_at' => 'immutable_datetime', 'created_at' => 'immutable_datetime'];
    }
}
