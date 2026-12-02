<?php

declare(strict_types=1);

namespace App\Modules\Contabilita\Fiscal;

use App\Modules\Core\Contracts\AddOnData;
use App\Modules\Core\Contracts\Feature;
use App\Modules\Core\Contracts\OrgContext;
use Illuminate\Database\DatabaseManager;

/** Il registro del 5 per mille dell'associazione corrente, per il ritiro del Fiscale (saas/docs/ADDON.md). La prima nota resta. */
final readonly class FivePerMilleAddOnData implements AddOnData
{
    public function __construct(private DatabaseManager $db, private OrgContext $context) {}

    public function feature(): Feature
    {
        return Feature::FivePerMille;
    }

    public function count(): int
    {
        return $this->db->connection($this->context->require()->connection)->table('app.five_per_mille')->count();
    }

    public function purge(): int
    {
        return $this->db->connection($this->context->require()->connection)->table('app.five_per_mille')->delete();
    }
}
