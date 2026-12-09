<?php

declare(strict_types=1);

namespace App\Modules\VitaAssociativa\Models;

use App\Modules\Core\Contracts\OrgModel;

/**
 * Una delega scritta a mano dal socio (nome digitato non riconosciuto), da verificare dalla segreteria.
 *
 * @property string $id
 * @property string $assembly_id
 * @property string $delegator_id
 * @property string $delegate_text
 */
final class AssemblyProxyRequest extends OrgModel
{
    public const UPDATED_AT = null;

    protected $table = 'app.assembly_proxy_requests';

    /** @var list<string> */
    protected $fillable = ['assembly_id', 'delegator_id', 'delegate_text'];
}
