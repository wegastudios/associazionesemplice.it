<?php

declare(strict_types=1);

namespace App\Modules\Fatturazione\Models;

use App\Modules\Core\Contracts\OrgModel;
use Carbon\CarbonImmutable;

/**
 * Fattura passiva ricevuta dal ponte.
 *
 * @property string $id
 * @property string $bridge_id
 * @property string $file_name
 * @property CarbonImmutable|null $received_at
 * @property string|null $xml
 * @property string|null $doc_type
 * @property string|null $number
 * @property string|null $issue_date
 * @property string|null $supplier_name
 * @property string|null $supplier_vat
 * @property string|null $supplier_tax_code
 * @property int|null $total_cents
 * @property string|null $parse_error
 * @property string $status new|registered|ignored
 * @property string|null $ledger_id
 * @property CarbonImmutable|null $file_expired_at
 * @property CarbonImmutable $created_at
 */
final class EInvoiceInbox extends OrgModel
{
    protected $table = 'app.einvoice_inbox';

    /** @var list<string> */
    protected $fillable = [
        'bridge_id', 'file_name', 'received_at', 'xml', 'doc_type', 'number', 'issue_date', 'supplier_name', 'supplier_vat',
        'supplier_tax_code', 'total_cents', 'parse_error', 'status', 'ledger_id', 'file_expired_at',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['received_at' => 'immutable_datetime', 'file_expired_at' => 'immutable_datetime', 'total_cents' => 'integer', 'created_at' => 'immutable_datetime'];
    }
}
