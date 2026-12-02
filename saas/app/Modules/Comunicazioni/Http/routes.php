<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;

// Add-on «communications»: senza interruttore acceso o senza il pacchetto comprato, 404 (Core\Contracts\AddOns).
Route::middleware(['web', 'auth', 'two-factor', 'operator', 'addon:communications'])->prefix('gestionale')->group(static function (): void {
    // Le rotte del modulo, con il permesso di ciascuna (middleware can:...).
});
