<?php

declare(strict_types=1);

namespace App\Modules\Soci\Services;

use App\Modules\Core\Contracts\Feature;
use App\Modules\Core\Contracts\FeatureData;
use App\Modules\Core\Contracts\OrgContext;
use Illuminate\Database\DatabaseManager;

/** Quante persone eliminate aspettano ancora di diventare anonime nell'associazione corrente (vedi FeatureData). */
final readonly class PersonDeleteFeatureData implements FeatureData
{
    public function __construct(private DatabaseManager $db, private OrgContext $context) {}

    public function counts(): array
    {
        return [Feature::PersonDelete->value => $this->db->connection($this->context->require()->connection)
            ->table('app.people')->whereNotNull('deleted_at')->whereNull('anonymized_at')->count()];
    }
}
