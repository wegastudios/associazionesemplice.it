<?php

declare(strict_types=1);

namespace App\Modules\Fatturazione\Models;

use App\Modules\Core\Contracts\OrgModel;
use Carbon\CarbonImmutable;

/**
 * Fattura elettronica o nota di credito. Da `issued` in poi l'XML e i dati non cambiano più.
 *
 * @property string $id
 * @property int $year
 * @property string $type TD01|TD04
 * @property int|null $seq
 * @property string|null $number
 * @property string $issue_date
 * @property string $status draft|issued|queued|sent|delivered|undelivered|accepted|refused|rejected|impossible
 * @property int $total_cents
 * @property array<string, mixed> $invoice
 * @property string|null $file_name
 * @property string|null $xml
 * @property string|null $bridge_id
 * @property string|null $last_error
 * @property string|null $related_id
 * @property list<string>|null $ledger_ids
 * @property CarbonImmutable|null $ledger_at
 * @property CarbonImmutable|null $file_expired_at
 * @property string|null $created_by
 * @property CarbonImmutable $created_at
 */
final class EInvoice extends OrgModel
{
    protected $table = 'app.einvoices';

    /** @var list<string> */
    protected $fillable = [
        'year', 'type', 'seq', 'number', 'issue_date', 'status', 'total_cents', 'invoice', 'file_name', 'xml', 'bridge_id',
        'last_error', 'related_id', 'created_by', 'ledger_ids', 'ledger_at', 'file_expired_at',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'year' => 'integer',
            'file_expired_at' => 'immutable_datetime',
            'seq' => 'integer',
            'total_cents' => 'integer',
            'invoice' => 'array',
            'ledger_ids' => 'array',
            'ledger_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
        ];
    }
}
