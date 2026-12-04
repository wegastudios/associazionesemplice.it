<?php

declare(strict_types=1);

namespace App\Modules\Soci\Contracts;

/**
 * Soci sospesi (decisione del titolare del 4/12/2026, come il plugin): un socio sospeso non si prenota, non si iscrive e
 * non gli si incassa la quota finché non lo si riattiva a mano. Con l'interruttore spento nessuno risulta sospeso.
 */
interface Suspensions
{
    public function isSuspended(string $personId): bool;
}
