<?php

declare(strict_types=1);

namespace App\Modules\Ai\Models;

use App\Modules\Core\Contracts\OrgModel;

/**
 * Richieste all'AI con la chiave propria in un mese, per scopo (una riga per associazione, mese e scopo).
 *
 * @property string $id
 * @property string $month primo giorno del mese
 * @property string $purpose
 * @property int $used
 */
final class AiUsage extends OrgModel
{
    protected $table = 'app.ai_usage';

    public $timestamps = false;

    /** @var list<string> */
    protected $fillable = ['month', 'purpose', 'used'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['used' => 'integer'];
    }
}
