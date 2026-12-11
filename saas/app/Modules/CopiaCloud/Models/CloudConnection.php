<?php

declare(strict_types=1);

namespace App\Modules\CopiaCloud\Models;

use App\Modules\Cifratura\Contracts\Encrypted;
use App\Modules\Core\Contracts\OrgModel;
use Carbon\CarbonImmutable;

/**
 * Il cloud collegato dall'associazione, uno solo. Il token è cifrato con la chiave dell'associazione e non torna mai al browser.
 *
 * @property string $id
 * @property string $org_id
 * @property string $provider
 * @property string $state
 * @property array<string, string>|null $token
 * @property bool $include_sensitive
 * @property CarbonImmutable|null $last_run_at
 */
final class CloudConnection extends OrgModel
{
    public const ACTIVE = 'active';

    public const RECONNECT = 'reconnect';

    public const FULL = 'full';

    protected $table = 'app.cloud_connections';

    /** @var list<string> */
    protected $fillable = ['provider', 'state', 'token', 'include_sensitive', 'last_run_at'];

    /** @var list<string> */
    protected $hidden = ['token_enc'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['token' => Encrypted::class.':json,bound', 'include_sensitive' => 'boolean', 'last_run_at' => 'immutable_datetime'];
    }
}
