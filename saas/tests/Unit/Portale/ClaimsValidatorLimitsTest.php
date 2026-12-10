<?php

declare(strict_types=1);

use App\Modules\Portale\Entitlements\ClaimsValidator;

/** @param  array<string, mixed>  $limits */
function communicationsLimits(array $limits): mixed
{
    return ClaimsValidator::entitlements([
        'sub' => '0193a000-0000-7000-8000-000000000001', 'ref' => 'sub_1', 'rev' => 1, 'status' => 'active', 'until' => '2027-01-31',
        'members' => 100, 'operators' => 3, 'storage_gb' => 5, 'packages' => ['communications' => $limits],
    ])['packages']['communications'];
}

it('accetta il tetto mensile degli SMS, anche zero, e chi non ce l\'ha resta valido', function (): void {
    expect(communicationsLimits(['sms_monthly' => 500]))->toBe(['sms_monthly' => 500])
        ->and(communicationsLimits(['sms_monthly' => 0]))->toBe(['sms_monthly' => 0])
        ->and(communicationsLimits([]))->toBe([]);
});

it('rifiuta un tetto degli SMS non valido e i limiti sconosciuti', function (array $limits, string $message): void {
    expect(fn (): mixed => communicationsLimits($limits))->toThrow(InvalidArgumentException::class, $message);
})->with([
    'negativo' => [['sms_monthly' => -1], 'communications.sms_monthly non valido'],
    'testo' => [['sms_monthly' => '500'], 'communications.sms_monthly non valido'],
    'altra chiave' => [['sms_daily' => 5], 'limite sconosciuto: communications.sms_daily'],
]);
