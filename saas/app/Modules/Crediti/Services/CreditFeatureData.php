<?php

declare(strict_types=1);

namespace App\Modules\Crediti\Services;

use App\Modules\Core\Contracts\Feature;
use App\Modules\Core\Contracts\FeatureData;
use App\Modules\Core\Contracts\OrgContext;
use Illuminate\Database\DatabaseManager;

/** Quanti movimenti di AssoCrediti ha l'associazione corrente (vedi FeatureData). */
final readonly class CreditFeatureData implements FeatureData
{
    public function __construct(private DatabaseManager $db, private OrgContext $context) {}

    public function counts(): array
    {
        return [Feature::Credits->value => $this->db->connection($this->context->require()->connection)->table('app.credit_entries')->count()];
    }
}
