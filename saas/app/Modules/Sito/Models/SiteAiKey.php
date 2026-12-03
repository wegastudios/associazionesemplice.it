<?php

declare(strict_types=1);

namespace App\Modules\Sito\Models;

use App\Modules\Cifratura\Contracts\Encrypted;
use App\Modules\Core\Contracts\OrgModel;

/**
 * Fornitore AI scelto dall'associazione con la sua chiave. La chiave è cifrata e non torna mai al browser.
 *
 * @property string $id
 * @property string $provider
 * @property string $model
 * @property array<string, string>|null $config
 */
final class SiteAiKey extends OrgModel
{
    protected $table = 'sites.ai_keys';

    /** @var list<string> */
    protected $fillable = ['provider', 'model', 'config'];

    /** @var list<string> */
    protected $hidden = ['config_enc'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['config' => Encrypted::class.':json,bound'];
    }
}
