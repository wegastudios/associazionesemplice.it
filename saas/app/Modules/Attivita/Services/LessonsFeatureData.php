<?php

declare(strict_types=1);

namespace App\Modules\Attivita\Services;

use App\Modules\Core\Contracts\Feature;
use App\Modules\Core\Contracts\FeatureData;
use App\Modules\Core\Contracts\OrgContext;
use Illuminate\Database\DatabaseManager;

/** Quanti corsi a lezioni effettive ha l'associazione corrente (vedi FeatureData). */
final readonly class LessonsFeatureData implements FeatureData
{
    public function __construct(private DatabaseManager $db, private OrgContext $context) {}

    public function counts(): array
    {
        return [Feature::LessonsBilling->value => $this->db->connection($this->context->require()->connection)->table('app.activities')->where('billing', 'lessons')->count()];
    }
}
