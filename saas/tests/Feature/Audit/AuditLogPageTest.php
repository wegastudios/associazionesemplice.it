<?php

declare(strict_types=1);

use App\Modules\Audit\Contracts\AuditLog;
use App\Modules\Core\Contracts\OrgRole;
use Inertia\Testing\AssertableInertia as Assert;

// Registro delle azioni consultabile (come l'AuditPage del plugin). Dati inventati.
beforeEach(function (): void {
    $this->org = $this->createOrg('Circolo Kappa');
    $this->orgContext()->run($this->org->id, function (): void {
        app(AuditLog::class)->record('privacy.exported', 'app.people', null, ['campo' => 'prova']);
        app(AuditLog::class)->record('booking.released', 'app.activities', null, ['hours' => 24]);
    });
});

it('chi può vedere il registro legge le azioni, le più recenti per prime, e le filtra per tipo', function (): void {
    $user = $this->createUser('titolare-kappa@example.com', twoFactor: true);
    $this->addOperator($this->org, $user, OrgRole::Owner);
    $this->actingAs($user);

    $this->get('/gestionale/registro')->assertOk()->assertInertia(fn (Assert $page) => $page->component('Registro/Elenco')->has('rows'));
    $this->get('/gestionale/registro?tipo=booking.')->assertInertia(fn (Assert $page) => $page->has('rows', 1)
        ->where('rows.0.action', 'booking.released')->where('rows.0.details', 'hours: 24')->where('rows.0.who', 'sistema'));
    $this->get('/gestionale/registro?tipo=privacy.')->assertInertia(fn (Assert $page) => $page->has('rows', 1)->where('rows.0.action', 'privacy.exported'));
});

it('chi non ha il permesso del registro non lo vede', function (): void {
    $user = $this->createUser('operatore-kappa@example.com', twoFactor: true);
    $this->addOperator($this->org, $user, OrgRole::Operator);

    $this->actingAs($user)->get('/gestionale/registro')->assertForbidden();
});
