<?php

declare(strict_types=1);

namespace App\Modules\Sito\Services;

use App\Modules\Sito\Contracts\SiteSupportTickets;

/** Finché il collegamento col supporto non c'è: la richiesta resta nella coda della moderazione. */
final readonly class NullSiteSupportTickets implements SiteSupportTickets
{
    public function open(string $requestUuid, string $orgId, string $siteId, string $moduleId, string $moduleName): void {}

    public function close(string $requestUuid, string $note): void {}
}
