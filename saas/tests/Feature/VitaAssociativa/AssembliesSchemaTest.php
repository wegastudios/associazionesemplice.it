<?php

declare(strict_types=1);

use App\Modules\Soci\Models\Person;
use App\Modules\VitaAssociativa\Models\Assembly;
use App\Modules\VitaAssociativa\Models\AssemblyAttendee;
use App\Modules\VitaAssociativa\Models\AssemblyProxy;
use App\Modules\VitaAssociativa\Models\Minute;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

// Schema delle assemblee: separazione tra associazioni e vincoli. Dati inventati.

beforeEach(function (): void {
    $this->orgA = $this->createOrg('Circolo Alfa');
    $this->orgB = $this->createOrg('Circolo Beta');
});

/** @return array{assembly: Assembly, anna: Person, bruno: Person} */
function assemblyWithTwoMembers(): array
{
    $assembly = Assembly::create(['title' => 'Assemblea di primavera', 'first_call_at' => '2026-04-10 18:00:00', 'agenda' => 'Rendiconto']);

    return [
        'assembly' => $assembly,
        'anna' => Person::create(['first_name' => 'Anna', 'last_name' => 'Verdi', 'email' => 'anna@example.com']),
        'bruno' => Person::create(['first_name' => 'Bruno', 'last_name' => 'Neri', 'email' => 'bruno@example.com']),
    ];
}

it('ogni associazione vede solo le proprie assemblee, presenze, deleghe e verbali', function (): void {
    $this->orgContext()->run($this->orgA->id, function (): void {
        ['assembly' => $a, 'anna' => $anna, 'bruno' => $bruno] = assemblyWithTwoMembers();
        AssemblyAttendee::create(['assembly_id' => $a->id, 'person_id' => $anna->id, 'marked_at' => now()]);
        AssemblyProxy::create(['assembly_id' => $a->id, 'delegator_id' => $bruno->id, 'delegate_id' => $anna->id]);
        Minute::create(['kind' => 'assembly', 'meeting_date' => '2026-04-10', 'title' => 'Verbale', 'body' => 'Testo', 'number_year' => 2026, 'number_seq' => 1]);
    });

    $this->orgContext()->run($this->orgB->id, function (): void {
        expect(Assembly::query()->count())->toBe(0)
            ->and(AssemblyAttendee::query()->count())->toBe(0)
            ->and(AssemblyProxy::query()->count())->toBe(0)
            ->and(Minute::query()->count())->toBe(0)
            ->and(DB::table('app.assemblies')->count())->toBe(0)
            ->and(DB::table('app.minutes')->count())->toBe(0);
    });

    $this->orgContext()->run($this->orgA->id, function (): void {
        expect(Assembly::query()->count())->toBe(1)->and(Minute::query()->sole()->number())->toBe('1/2026');
    });
});

it('una presenza o una delega non può puntare a un\'assemblea o a una persona di un\'altra associazione', function (): void {
    $assemblyOfA = $this->orgContext()->run($this->orgA->id, fn () => assemblyWithTwoMembers());

    $this->orgContext()->run($this->orgB->id, function () use ($assemblyOfA): void {
        $carla = Person::create(['first_name' => 'Carla', 'last_name' => 'Gialli', 'email' => 'carla@example.com']);
        expect(fn () => DB::transaction(fn () => AssemblyAttendee::create(['assembly_id' => $assemblyOfA['assembly']->id, 'person_id' => $carla->id, 'marked_at' => now()])))
            ->toThrow(QueryException::class);
    });
});

it('il database rifiuta doppioni e deleghe a sé stessi', function (): void {
    $this->orgContext()->run($this->orgA->id, function (): void {
        ['assembly' => $a, 'anna' => $anna, 'bruno' => $bruno] = assemblyWithTwoMembers();
        AssemblyAttendee::create(['assembly_id' => $a->id, 'person_id' => $anna->id, 'marked_at' => now()]);
        AssemblyProxy::create(['assembly_id' => $a->id, 'delegator_id' => $bruno->id, 'delegate_id' => $anna->id]);

        expect(fn () => DB::transaction(fn () => AssemblyAttendee::create(['assembly_id' => $a->id, 'person_id' => $anna->id, 'marked_at' => now()])))->toThrow(QueryException::class);
        expect(fn () => DB::transaction(fn () => AssemblyProxy::create(['assembly_id' => $a->id, 'delegator_id' => $bruno->id, 'delegate_id' => $anna->id])))->toThrow(QueryException::class);
        expect(fn () => DB::transaction(fn () => AssemblyProxy::create(['assembly_id' => $a->id, 'delegator_id' => $anna->id, 'delegate_id' => $anna->id])))->toThrow(QueryException::class);
    });
});

it('il numero di un verbale è unico per tipo e anno', function (): void {
    $this->orgContext()->run($this->orgA->id, function (): void {
        $row = ['kind' => 'assembly', 'meeting_date' => '2026-04-10', 'title' => 'Verbale', 'body' => 'Testo', 'number_year' => 2026, 'number_seq' => 1];
        Minute::create($row);
        Minute::create([...$row, 'kind' => 'board']);
        Minute::create([...$row, 'number_year' => 2027]);

        expect(fn () => DB::transaction(fn () => Minute::create($row)))->toThrow(QueryException::class);
    });
});

it('una seconda convocazione prima della prima è rifiutata dal database', function (): void {
    $this->orgContext()->run($this->orgA->id, function (): void {
        expect(fn () => DB::transaction(fn () => Assembly::create(['title' => 'X', 'first_call_at' => '2026-04-10 18:00:00', 'second_call_at' => '2026-04-10 09:00:00'])))
            ->toThrow(QueryException::class);
    });
});
