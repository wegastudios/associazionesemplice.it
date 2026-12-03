<?php

declare(strict_types=1);

namespace App\Modules\Ai\Models;

use App\Modules\Cifratura\Contracts\Encrypted;
use App\Modules\Core\Contracts\OrgModel;

/**
 * Fornitore AI scelto dall'associazione con la sua chiave, per tutte le funzioni AI. La chiave è cifrata e non torna mai
 * al browser.
 *
 * @property string $id
 * @property string $provider
 * @property string $model
 * @property array<string, string>|null $config
 */
final class AiKey extends OrgModel
{
    protected $table = 'app.ai_keys';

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
