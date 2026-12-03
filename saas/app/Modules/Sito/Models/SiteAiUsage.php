<?php

declare(strict_types=1);

namespace App\Modules\Sito\Models;

use App\Modules\Core\Contracts\OrgModel;

/**
 * Rigenerazioni con l'AI usate in un mese (una riga per associazione e mese).
 *
 * @property string $month primo giorno del mese
 * @property int $used
 */
final class SiteAiUsage extends OrgModel
{
    protected $table = 'sites.ai_usage';

    public $timestamps = false;

    /** @var list<string> */
    protected $fillable = ['month', 'used', 'byok_used'];
}
