<?php

declare(strict_types=1);

namespace App\Modules\VitaAssociativa\Models;

use App\Modules\Core\Contracts\OrgModel;
use Carbon\CarbonImmutable;

/**
 * Il prestito di un bene a un socio o volontario (dal plugin, tabella loans).
 *
 * @property string $id
 * @property string $item_id
 * @property string $person_id
 * @property int $quantity
 * @property CarbonImmutable $lent_on
 * @property CarbonImmutable $due_on
 * @property CarbonImmutable|null $returned_on
 * @property string $notes_out
 * @property string $notes_in
 * @property string|null $created_by
 */
final class InventoryLoan extends OrgModel
{
    public const UPDATED_AT = null;

    protected $table = 'app.inventory_loans';

    /** @var list<string> */
    protected $fillable = ['item_id', 'person_id', 'quantity', 'lent_on', 'due_on', 'returned_on', 'notes_out', 'notes_in', 'created_by'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['quantity' => 'integer', 'lent_on' => 'immutable_date', 'due_on' => 'immutable_date', 'returned_on' => 'immutable_date'];
    }
}
