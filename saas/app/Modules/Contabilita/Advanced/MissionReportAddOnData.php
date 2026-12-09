<?php

declare(strict_types=1);

namespace App\Modules\Contabilita\Advanced;

use App\Modules\Core\Contracts\AddOnData;
use App\Modules\Core\Contracts\Feature;

/** I testi della relazione di missione, per il ritiro della Contabilità avanzata (saas/docs/ADDON.md). */
final readonly class MissionReportAddOnData implements AddOnData
{
    public function __construct(private MissionReport $report) {}

    public function feature(): Feature
    {
        return Feature::MissionReport;
    }

    public function count(): int
    {
        return $this->report->count();
    }

    public function purge(): int
    {
        return $this->report->purge();
    }
}
