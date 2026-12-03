<?php

declare(strict_types=1);

namespace App\Modules\Sito\Models;

use App\Modules\Core\Contracts\OrgModel;
use Carbon\CarbonImmutable;

/**
 * Ricarica a pagamento di rigenerazioni con l'AI: scade dopo 12 mesi.
 *
 * @property string $id
 * @property int $credits
 * @property int $remaining
 * @property CarbonImmutable $expires_at
 */
final class SiteAiTopup extends OrgModel
{
    protected $table = 'sites.ai_topups';

    public $timestamps = false;

    /** @var list<string> */
    protected $fillable = ['credits', 'remaining', 'expires_at'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['credits' => 'integer', 'remaining' => 'integer', 'expires_at' => 'immutable_datetime'];
    }
}
