<?php

use App\Http\Controllers\Api\V1\SaasTicketController;
use App\Http\Middleware\VerifySaasSignature;
use Illuminate\Support\Facades\Route;

// Il sito di supporto parla con l'hub come client. Unica API in ingresso: i ticket aperti dal gestionale (firmati, vedi docs/SAAS_TICKETS.md).
Route::prefix('v1/saas')->middleware(['throttle:saas-tickets', VerifySaasSignature::class])->group(function () {
    Route::post('/tickets', [SaasTicketController::class, 'store']);
    Route::patch('/tickets/{requestUuid}', [SaasTicketController::class, 'update'])->whereUuid('requestUuid');
});
