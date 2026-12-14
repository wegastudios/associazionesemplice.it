<?php

declare(strict_types=1);

use App\Modules\Portale\Contracts\Entitlements;
use App\Modules\Portale\Contracts\OrgEntitlements;
use App\Modules\Risorse\Contracts\MemberResources;
use App\Modules\Risorse\Contracts\ResourceError;
use App\Modules\Risorse\Services\ReservationService;
use App\Modules\Risorse\Services\ResourceService;
use App\Modules\Soci\Models\Person;

// Risorse stagionali dall'area soci: il socio le chiede o entra in lista d'attesa (come ResourcesFront del plugin). Dati inventati.
function seasonalPackage(bool $web): void
{
    app()->instance(Entitlements::class, new class($web) implements Entitlements
    {
        public function __construct(private bool $web) {}

        public function for(string $orgId): OrgEntitlements
        {
            return new OrgEntitlements(1, 'active', null, null, 150, 3, 5, ['resources' => ['seasonal' => ['tier' => 5, 'web' => $this->web]]], null);
        }
    });
}

beforeEach(function (): void {
    $this->travelTo(new DateTimeImmutable('2026-05-13 10:00:00'));
    seasonalPackage(true);
    $this->org = $this->createOrg('Circolo Nautico Nu');
});

it('il socio chiede una risorsa libera o entra in lista per una occupata, e ne esce', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $free = app(ResourceService::class)->save(null, ['name' => 'Armadietto 1', 'typology' => 'seasonal', 'category' => 'locker', 'fee_cents' => 3000]);
        $taken = app(ResourceService::class)->save(null, ['name' => 'Posto barca 1', 'typology' => 'seasonal', 'category' => 'berth', 'fee_cents' => 90000]);
        $anna = Person::create(['first_name' => 'Anna', 'last_name' => 'Rossi']);
        $bruno = Person::create(['first_name' => 'Bruno', 'last_name' => 'Verdi']);
        app(ReservationService::class)->book($taken->id, ['person_id' => $anna->id, 'date' => '2026-05-01', 'to' => '2026-09-30'], null);
        $m = app(MemberResources::class);

        expect(collect($m->seasonal($anna->id))->firstWhere('id', $taken->id))->toMatchArray(['holds' => true, 'free' => false])
            ->and(fn () => $m->waitlistJoin($taken->id, $anna->id))->toThrow(ResourceError::class, 'Hai già questa risorsa')
            ->and($m->waitlistJoin($free->id, $bruno->id))->toStartWith('Richiesta inviata')
            ->and($m->waitlistJoin($taken->id, $bruno->id))->toStartWith('Sei in lista d\'attesa')
            ->and(fn () => $m->waitlistJoin($taken->id, $bruno->id))->toThrow(ResourceError::class, 'già in lista')
            ->and(collect($m->seasonal($bruno->id))->firstWhere('id', $taken->id)['position'])->toBe(1);

        $m->waitlistLeave($taken->id, $bruno->id);
        expect(collect($m->seasonal($bruno->id))->firstWhere('id', $taken->id)['position'])->toBeNull();
    });
});

it('senza la versione Web delle stagionali il socio non le vede né le chiede', function (): void {
    seasonalPackage(false);
    $this->orgContext()->run($this->org->id, function (): void {
        $berth = app(ResourceService::class)->save(null, ['name' => 'Posto barca 2', 'typology' => 'seasonal', 'category' => 'berth', 'fee_cents' => 90000]);
        $anna = Person::create(['first_name' => 'Anna', 'last_name' => 'Rossi']);
        expect(app(MemberResources::class)->seasonal($anna->id))->toBe([])
            ->and(fn () => app(MemberResources::class)->waitlistJoin($berth->id, $anna->id))->toThrow(ResourceError::class, 'non disponibile');
    });
});
