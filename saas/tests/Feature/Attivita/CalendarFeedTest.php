<?php

declare(strict_types=1);

use App\Modules\Attivita\Services\ActivityService;
use App\Modules\Attivita\Services\CalendarFeed;
use App\Modules\Attivita\Services\SessionService;
use App\Modules\Core\Contracts\OrgRole;

// Calendario abbonabile (come Calendar del plugin). Dati inventati, data fissa.
beforeEach(function (): void {
    $this->travelTo(new DateTimeImmutable('2026-05-13 10:00:00'));
    $this->org = $this->createOrg('Circolo Lambda');
    $this->user = $this->createUser('titolare-lambda@example.com', twoFactor: true);
    $this->addOperator($this->org, $this->user, OrgRole::Owner);
    $this->orgContext()->run($this->org->id, function (): void {
        $a = app(ActivityService::class)->save(null, ['name' => 'Gita in montagna', 'kind' => 'recurring', 'social_year' => now()->format('Y'), 'fee_cents' => 0]);
        app(SessionService::class)->addDates($a->id, now()->addDays(3)->toDateString(), null, false, '09:00', '13:00', 'Rifugio', null);
    });
});

it('spento di partenza: l\'indirizzo segreto non risponde finché la segreteria non lo attiva', function (): void {
    $url = $this->orgContext()->run($this->org->id, fn (): ?string => app(CalendarFeed::class)->url());
    expect($url)->toBeString();
    $path = (string) parse_url((string) $url, PHP_URL_PATH);
    $this->get($path)->assertNotFound();

    $this->actingAs($this->user)->post('/gestionale/calendario/collegamento', ['enabled' => true])->assertSessionHasNoErrors();
    $ics = $this->get($path)->assertOk()->assertHeader('Content-Type', 'text/calendar; charset=utf-8')->getContent();
    expect($ics)->toContain('BEGIN:VCALENDAR')->toContain('SUMMARY:Gita in montagna')->toContain('LOCATION:Rifugio');

    $this->get(str_replace(substr($path, -36, 32), str_repeat('0', 32), $path))->assertNotFound();
    $this->post('/gestionale/calendario/collegamento/rigenera')->assertSessionHasNoErrors();
    $this->get($path)->assertNotFound(); // il vecchio indirizzo non funziona più
});
