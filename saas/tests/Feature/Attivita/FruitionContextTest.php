<?php

declare(strict_types=1);

use App\Modules\Attivita\Services\ActivityService;
use App\Modules\Attivita\Services\FruitionContext;
use App\Modules\Attivita\Services\LessonExceptionService;
use App\Modules\Soci\Services\MembershipService;

// Il già fruito di un corso reale (passo R1): lunedì e mercoledì, oggi mercoledì 11 marzo 2026 alle 18. Dati inventati.

it('le lezioni svolte vengono dal calendario del corso, con le lezioni annullate', function (): void {
    $this->travelTo(new DateTimeImmutable('2026-03-11 18:00:00', new DateTimeZone('Europe/Rome')));
    $org = $this->createOrg('Circolo Mu');
    $this->orgContext()->run($org->id, function (): void {
        $yoga = app(ActivityService::class)->save(null, ['name' => 'Yoga', 'kind' => 'course', 'social_year' => app(MembershipService::class)->socialYearLabel(),
            'billing' => 'monthly', 'fee_cents' => 9000, 'weekdays' => [1, 3]]);
        $ctx = app(FruitionContext::class);
        // Svolte 2, 4 e 9 marzo su 9 lezioni: si rendono 6/9 del mese; aprile non è cominciato.
        expect($ctx->refundCents($yoga, 9000, null, '2026-03', null))->toBe(6000)
            ->and($ctx->refundCents($yoga, 9000, null, '2026-04', null))->toBe(9000);

        app(LessonExceptionService::class)->cancel($yoga->id, '2026-03-30', false, null, false, null);
        // Il 30 marzo annullato: 8 lezioni, ne restano 5.
        expect($ctx->refundCents($yoga->fresh(), 8000, null, '2026-03', null))->toBe(5000);
    });
});
