<?php

declare(strict_types=1);

use App\Modules\Core\Contracts\OrgRole;
use App\Modules\Core\Contracts\OrgSettings;
use App\Modules\Soci\Services\PrivacyNotice;
use Inertia\Testing\AssertableInertia as Assert;

// Informativa privacy generata dai dati dell'ente (come PrivacyNotice del plugin). Dati inventati.
beforeEach(function (): void {
    $this->org = $this->createOrg('Circolo Pi');
    $user = $this->createUser('titolare-pi@example.com', twoFactor: true);
    $this->addOperator($this->org, $user, OrgRole::Owner);
    $this->actingAs($user);
});

it('con l\'interruttore spento la pagina non c\'è', function (): void {
    config(['saas.privacy_notice.enabled' => false]);
    $this->get('/gestionale/soci/informativa')->assertNotFound();
});

it('si compila con i dati dell\'ente e dice cosa manca', function (): void {
    config(['saas.privacy_notice.enabled' => true]);
    $this->orgContext()->run($this->org->id, function (): void {
        $s = app(OrgSettings::class);
        $s->set('ente.tax_code', '91234560123');
        $s->set('ente.address', 'Via Roma 1');
        $s->set('ente.zip', '00100');
        $s->set('ente.city', 'Roma');
        $s->set('ente.province', 'RM');
        $s->set('ente.email', 'segreteria@pi.example');
        $n = app(PrivacyNotice::class);
        expect($n->missing())->toBe(['legale rappresentante'])
            ->and($n->sections('2026-12-14')[0]['paragraphs'][0])->toContain('codice fiscale 91234560123, con sede legale in Via Roma 1, 00100 Roma (RM)');
    });
    $this->get('/gestionale/soci/informativa')->assertOk()->assertInertia(fn (Assert $page) => $page->component('Soci/Informativa')
        ->where('missing', ['legale rappresentante'])->where('sections.0.title', 'Titolare del trattamento'));
});
