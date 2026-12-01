<?php

declare(strict_types=1);

namespace App\Modules\Contabilita\Models;

use App\Modules\Cifratura\Contracts\Encrypted;
use App\Modules\Core\Contracts\OrgModel;

/**
 * Richiesta di rimborso spese di un volontario (passo E8a). Il nome del file del giustificativo è cifrato; il resto si
 * legge e si scrive da VolunteerRefundService, che annota ogni passaggio nel registro delle azioni.
 *
 * @property string $id
 * @property int $number
 * @property string $person_id
 * @property string $kind
 * @property string $status
 * @property string|null $file_path
 * @property string|null $file_name
 * @property string|null $file_mime
 * @property int|null $file_size
 * @property string|null $file_sha256
 */
final class VolunteerRefund extends OrgModel
{
    protected $table = 'app.volunteer_refunds';

    /** @var list<string> */
    protected $fillable = ['number', 'person_id', 'kind', 'expense_date', 'description', 'activity_id', 'km', 'amount_cents', 'status',
        'file_path', 'file_name', 'file_mime', 'file_size', 'file_sha256', 'requested_by'];

    /** @var list<string> */
    protected $hidden = ['file_name_enc'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'file_name' => Encrypted::class,
            'number' => 'integer',
            'km' => 'integer',
            'amount_cents' => 'integer',
            'file_size' => 'integer',
        ];
    }
}
