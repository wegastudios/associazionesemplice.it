<?php

declare(strict_types=1);

namespace App\Modules\VitaAssociativa\Models;

use App\Modules\Core\Contracts\OrgModel;

/**
 * Una delega tra soci per un'assemblea: chi delega, chi riceve.
 *
 * @property string $id
 * @property string $assembly_id
 * @property string $delegator_id
 * @property string $delegate_id
 * @property string|null $created_by
 */
final class AssemblyProxy extends OrgModel
{
    public const UPDATED_AT = null;

    protected $table = 'app.assembly_proxies';

    /** @var list<string> */
    protected $fillable = ['assembly_id', 'delegator_id', 'delegate_id', 'created_by'];
}
