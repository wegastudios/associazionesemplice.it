<?php

declare(strict_types=1);

namespace App\Modules\Contabilita\Fiscal;

use App\Modules\Core\Contracts\AddOnData;
use App\Modules\Core\Contracts\Feature;
use App\Modules\Core\Contracts\OrgContext;
use Illuminate\Database\DatabaseManager;

/** Le situazioni di fine mese del rendiconto provvisorio, per il ritiro del Fiscale (saas/docs/ADDON.md). La prima nota resta. */
final readonly class ProvisionalAddOnData implements AddOnData
{
    public function __construct(private DatabaseManager $db, private OrgContext $context) {}

    public function feature(): Feature
    {
        return Feature::ProvisionalStatement;
    }

    public function count(): int
    {
        return $this->db->connection($this->context->require()->connection)->table('app.balance_snapshots')->count();
    }

    public function purge(): int
    {
        return $this->db->connection($this->context->require()->connection)->table('app.balance_snapshots')->delete();
    }
}
