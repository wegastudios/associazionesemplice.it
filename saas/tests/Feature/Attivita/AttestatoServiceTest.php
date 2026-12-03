<?php

declare(strict_types=1);

use App\Modules\Attivita\Services\AttestatoService;
use App\Modules\Soci\Contracts\PersonDeleted;
use App\Modules\Soci\Models\Person;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;

// Attestati di partecipazione: impostazioni, numero progressivo e cancellazione con la persona. Dati inventati.

beforeEach(function (): void {
    $this->alfa = $this->createOrg('Polisportiva Alfa');
    $this->beta = $this->createOrg('Circolo Beta');
    $this->activity = (string) Str::uuid7();
    $this->orgContext()->run($this->alfa->id, function (): void {
        DB::table('app.activities')->insert(['org_id' => $this->alfa->id, 'id' => $this->activity, 'kind' => 'course', 'name' => 'Yoga', 'social_year' => '2026', 'created_at' => now(), 'updated_at' => now()]);
    });
    $this->orgContext()->run($this->alfa->id, function (): void {
        $this->p1 = Person::create(['type' => 'founder', 'first_name' => 'Franca', 'last_name' => 'Fondatrice'])->id;
        $this->p2 = Person::create(['type' => 'founder', 'first_name' => 'Gino', 'last_name' => 'Garante'])->id;
    });
});

it('senza riga salvata le impostazioni sono quelle di partenza', function (): void {
    $s = $this->orgContext()->run($this->alfa->id, fn (): array => app(AttestatoService::class)->settings($this->activity));
    expect($s['enabled'])->toBe(0)->and($s['min_pct'])->toBe(75)->and($s['signers'])->toBe('president');
});

it('salva e rilegge le impostazioni, due volte senza duplicare', function (): void {
    $this->orgContext()->run($this->alfa->id, function (): void {
        $svc = app(AttestatoService::class);
        $svc->saveSettings($this->activity, ['enabled' => 1, 'signers' => 'both', 'signer_person_id' => $this->p1, 'min_pct' => 80, 'custom_text' => 'Testo {nome}']);
        $svc->saveSettings($this->activity, ['enabled' => 1, 'signers' => 'staff', 'signer_person_id' => $this->p1, 'min_pct' => 60]);
        $s = $svc->settings($this->activity);
        expect($s['signers'])->toBe('staff')->and($s['min_pct'])->toBe(60)->and($s['custom_text'])->toBe('')
            ->and(DB::table('app.attestato_settings')->count())->toBe(1);
        expect(fn () => $svc->saveSettings((string) Str::uuid7(), ['enabled' => 1]))->toThrow(InvalidArgumentException::class);
    });
});

it('il numero è progressivo per anno e si riusa per lo stesso periodo', function (): void {
    $this->orgContext()->run($this->alfa->id, function (): void {
        $svc = app(AttestatoService::class);
        $a = $svc->issue($this->activity, $this->p1, '2026-01-01', '2026-06-30', '2026-07-01');
        $b = $svc->issue($this->activity, $this->p2, '2026-01-01', '2026-06-30', '2026-07-02');
        $again = $svc->issue($this->activity, $this->p1, '2026-01-01', '2026-06-30', '2026-07-03');
        $next = $svc->issue($this->activity, $this->p1, '2026-07-01', '2026-12-31', '2027-01-05');
        expect($a['numero'])->toBe(1)->and($b['numero'])->toBe(2)->and($again['numero'])->toBe(1)->and($again['reused'])->toBeTrue()
            ->and($again['id'])->toBe($a['id'])->and($next['year'])->toBe(2027)->and($next['numero'])->toBe(1)
            ->and($svc->issuedFor($this->activity))->toHaveCount(3);
        expect(fn () => $svc->issue($this->activity, $this->p1, '2026-06-30', '2026-01-01', '2026-07-01'))->toThrow(InvalidArgumentException::class);
    });
});

it('gli attestati di un\'associazione non si vedono nell\'altra', function (): void {
    $this->orgContext()->run($this->alfa->id, fn () => app(AttestatoService::class)->issue($this->activity, $this->p1, '2026-01-01', '2026-06-30', '2026-07-01'));
    expect($this->orgContext()->run($this->beta->id, fn (): array => app(AttestatoService::class)->issuedFor($this->activity)))->toBe([]);
});

it('quando la persona è eliminata i suoi attestati si cancellano e non firma più', function (): void {
    $this->orgContext()->run($this->alfa->id, function (): void {
        $svc = app(AttestatoService::class);
        $svc->issue($this->activity, $this->p1, '2026-01-01', '2026-06-30', '2026-07-01');
        $svc->issue($this->activity, $this->p2, '2026-01-01', '2026-06-30', '2026-07-01');
        $svc->saveSettings($this->activity, ['enabled' => 1, 'signers' => 'staff', 'signer_person_id' => $this->p1]);
        Event::dispatch(new PersonDeleted($this->p1, 'Franca Fondatrice'));
        expect($svc->issuedFor($this->activity))->toHaveCount(1)->and($svc->settings($this->activity)['signer_person_id'])->toBe('');
    });
});
