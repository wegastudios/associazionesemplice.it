<?php

declare(strict_types=1);

namespace App\Modules\Sito\Models;

use App\Modules\Core\Contracts\OrgModel;

/**
 * Un servizio del catalogo collegato a un sito (uno per sito e codice). Si scrive solo tramite SiteServices.
 *
 * @property string $id
 * @property string $site_id
 * @property string $code
 * @property bool $active
 * @property array<string, string> $params
 */
final class SiteServiceSetting extends OrgModel
{
    protected $table = 'sites.site_services';

    public $timestamps = false;

    /** @var list<string> */
    protected $fillable = ['site_id', 'code', 'active', 'params', 'updated_at'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['active' => 'boolean', 'params' => 'array'];
    }
}
