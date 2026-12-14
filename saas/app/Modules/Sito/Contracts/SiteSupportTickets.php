<?php

declare(strict_types=1);

namespace App\Modules\Sito\Contracts;

/** Il ticket di assistenza per lo staff quando un modulo chiede l'approvazione (decisione di Luca, 10/12/2026). */
interface SiteSupportTickets
{
    public function open(string $requestUuid, string $orgId, string $siteId, string $moduleId, string $moduleName): void;

    public function close(string $requestUuid, string $note): void;
}
