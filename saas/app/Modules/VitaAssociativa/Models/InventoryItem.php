<?php

declare(strict_types=1);

namespace App\Modules\VitaAssociativa\Models;

use App\Modules\Core\Contracts\OrgModel;
use Carbon\CarbonImmutable;

/**
 * Un bene dell'associazione (dal plugin, tabella items).
 *
 * @property string $id
 * @property string $name
 * @property string $category
 * @property string|null $code
 * @property int $quantity
 * @property string $state
 * @property string $location
 * @property int|null $value_cents
 * @property CarbonImmutable|null $purchased_on
 * @property string $notes
 * @property CarbonImmutable|null $deleted_at
 */
final class InventoryItem extends OrgModel
{
    protected $table = 'app.inventory_items';

    /** @var list<string> */
    protected $fillable = ['name', 'category', 'code', 'quantity', 'state', 'location', 'value_cents', 'purchased_on', 'notes', 'deleted_at'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['quantity' => 'integer', 'value_cents' => 'integer', 'purchased_on' => 'immutable_date', 'deleted_at' => 'immutable_datetime'];
    }
}
