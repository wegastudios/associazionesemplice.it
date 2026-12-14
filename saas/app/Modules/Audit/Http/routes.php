<?php

declare(strict_types=1);

use App\Modules\Audit\Http\Controllers\AuditLogController;
use Illuminate\Support\Facades\Route;

Route::middleware(['web', 'auth', 'two-factor', 'operator', 'can:audit.view'])->prefix('gestionale')->group(function (): void {
    Route::get('/registro', AuditLogController::class)->name('audit.log');
});
