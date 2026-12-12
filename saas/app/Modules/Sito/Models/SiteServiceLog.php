<?php

declare(strict_types=1);

namespace App\Modules\Sito\Models;

use App\Modules\Core\Contracts\OrgModel;
use Carbon\CarbonImmutable;

/**
 * Riga del registro dei servizi collegati: solo inserimento (nessun aggiornamento, nessuna cancellazione).
 *
 * @property string $site_id
 * @property string $code
 * @property string $action on|off
 * @property array<string, string> $params
 * @property string|null $user_id
 * @property int|null $ack_version
 * @property CarbonImmutable $at
 */
final class SiteServiceLog extends OrgModel
{
    protected $table = 'sites.site_service_log';

    public $timestamps = false;

    /** @var list<string> */
    protected $fillable = ['site_id', 'code', 'action', 'params', 'user_id', 'ack_version'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['params' => 'array', 'ack_version' => 'integer', 'at' => 'immutable_datetime'];
    }
}
