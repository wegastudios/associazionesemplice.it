<?php

declare(strict_types=1);

use App\Modules\Portale\Contracts\Entitlements;
use App\Modules\Portale\Contracts\OrgEntitlements;
use App\Modules\Soci\Contracts\VotingMembers;
use App\Modules\Soci\Models\Person;
use App\Modules\VitaAssociativa\Models\Assembly;
use App\Modules\VitaAssociativa\Models\Minute;
use App\Modules\VitaAssociativa\Services\AssemblyCallMail;
use App\Modules\VitaAssociativa\Services\AssemblyService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

// Servizio delle assemblee: convocazione, presenze, deleghe, numero legale, chiusura e verbale. Dati inventati.

/** Un elenco di votanti che il test può cambiare (la regola vera sta in Soci). */
final class FakeVoters implements VotingMembers
{
    /** @param  list<string>  $ids */
    public function __construct(public array $ids = []) {}

    public function ids(?string $date = null): array
    {
        return $this->ids;
    }

    public function isVoter(string $personId, ?string $date = null): bool
    {
        return in_array($personId, $this->ids, true);
    }
}

beforeEach(function (): void {
    Notification::fake();
    config(['saas.association_life.enabled' => true]);
    app()->instance(Entitlements::class, new class implements Entitlements
    {
        public function for(string $orgId): OrgEntitlements
        {
            return new OrgEntitlements(1, 'active', null, null, 150, 3, 5, ['association_life' => []], null, null, 'media');
        }
    });
    $this->org = $this->createOrg('Circolo Alfa');
    $this->voters = new FakeVoters;
    app()->instance(VotingMembers::class, $this->voters);
});

/** @return list<Person> cinque soci, tutti votanti */
function fiveVoters(FakeVoters $voters): array
{
    $people = [];
    foreach ([['Anna', 'Verdi'], ['Bruno', 'Neri'], ['Carla', 'Gialli'], ['Dario', 'Rossi'], ['Elena', 'Blu']] as [$f, $l]) {
        $people[] = Person::create(['first_name' => $f, 'last_name' => $l, 'email' => strtolower($f).'@example.com']);
    }
    $voters->ids = array_map(static fn (Person $p): string => $p->id, $people);

    return $people;
}

/** @param  array<string, mixed>  $extra */
function assemblyForm(array $extra = []): array
{
    return $extra + ['title' => 'Assemblea di primavera', 'kind' => 'ordinary', 'first_call_at' => '2099-04-10T18:00', 'second_call_at' => '2099-04-11T18:00', 'place' => 'Sede', 'agenda' => '1. Rendiconto'];
}

function assemblies(): AssemblyService
{
    return app(AssemblyService::class);
}

it('crea l\'assemblea in bozza con il numero legale di partenza e non la fa convocare senza ordine del giorno', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $a = assemblies()->save(null, assemblyForm());
        expect($a->status)->toBe('draft')->and($a->quorum_first)->toBe(50)->and($a->quorum_second)->toBe(0)
            ->and(AssemblyService::row($a)['first_call_at'])->toBe('2099-04-10T18:00');

        $x = assemblies()->save(null, assemblyForm(['kind' => 'extraordinary', 'agenda' => '']));
        expect($x->quorum_first)->toBe(75)->and($x->quorum_second)->toBe(50)
            ->and(fn () => assemblies()->convene($x->id))->toThrow(InvalidArgumentException::class, 'ordine del giorno');

        expect(fn () => assemblies()->save(null, assemblyForm(['second_call_at' => '2099-04-09T18:00'])))->toThrow(InvalidArgumentException::class, 'seconda convocazione')
            ->and(fn () => assemblies()->save(null, assemblyForm(['title' => ''])))->toThrow(InvalidArgumentException::class, 'titolo');
    });
});

it('convoca una volta sola per socio, avvisa se il preavviso è breve e segnala chi non ha email', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $people = fiveVoters($this->voters);
        $people[4]->update(['email' => null]);
        $a = assemblies()->save(null, assemblyForm(['first_call_at' => now('Europe/Rome')->addDays(3)->format('Y-m-d\T18:00'), 'second_call_at' => '']));

        $r = assemblies()->convene($a->id);
        expect($r['sent'])->toBe(4)->and($r['no_email'])->toBe(1)->and($r['warning'])->toContain('meno di 8 giorni')
            ->and($a->fresh()?->status)->toBe('convened');
        Notification::assertSentOnDemandTimes(AssemblyCallMail::class, 4);

        // Richiamandola non si rimanda a chi è già stato avvisato.
        expect(assemblies()->convene($a->id)['sent'])->toBe(0);
        Notification::assertSentOnDemandTimes(AssemblyCallMail::class, 4);
    });
});

it('registra come presenti solo chi ha diritto di intervenire', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $people = fiveVoters($this->voters);
        $ospite = Person::create(['first_name' => 'Ugo', 'last_name' => 'Esterno', 'email' => 'ugo@example.com']);
        $a = assemblies()->save(null, assemblyForm());

        expect(assemblies()->setAttendance($a->id, [$people[0]->id, $people[1]->id, $ospite->id, $people[0]->id]))->toBe(2)
            ->and(array_column(assemblies()->presentPeople($a->id), 'name'))->toBe(['Bruno Neri', 'Anna Verdi']);
        // L'elenco si sostituisce.
        expect(assemblies()->setAttendance($a->id, [$people[2]->id]))->toBe(1)->and(assemblies()->presentIds($a->id))->toBe([$people[2]->id]);
    });
});

it('le deleghe seguono le regole: solo soci in regola, nessuna catena, massimo tre, revocabili', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        [$anna, $bruno, $carla, $dario, $elena] = fiveVoters($this->voters);
        $ospite = Person::create(['first_name' => 'Ugo', 'last_name' => 'Esterno', 'email' => 'ugo@example.com']);
        $a = assemblies()->save(null, assemblyForm());
        $id = $a->id;

        // Sulla bozza solo la segreteria; il socio solo a convocata.
        expect(fn () => assemblies()->addProxy($id, $bruno->id, $anna->id, false))->toThrow(InvalidArgumentException::class, 'convocata');
        assemblies()->addProxy($id, $bruno->id, $anna->id);
        expect(fn () => assemblies()->addProxy($id, $bruno->id, $carla->id))->toThrow(InvalidArgumentException::class, 'già dato una delega')
            ->and(fn () => assemblies()->addProxy($id, $anna->id, $carla->id))->toThrow(InvalidArgumentException::class, 'già ricevuto')
            ->and(fn () => assemblies()->addProxy($id, $carla->id, $bruno->id))->toThrow(InvalidArgumentException::class, 'già delegato')
            ->and(fn () => assemblies()->addProxy($id, $carla->id, $ospite->id))->toThrow(InvalidArgumentException::class, 'non ha diritto di voto')
            ->and(fn () => assemblies()->addProxy($id, $carla->id, $carla->id))->toThrow(InvalidArgumentException::class, 'sé stessi');

        assemblies()->addProxy($id, $carla->id, $anna->id);
        assemblies()->addProxy($id, $dario->id, $anna->id);
        // Con cinque soci il massimo è tre per delegato: la quarta non c'è, ma con 2 deleghe già date lo si prova con un sesto.
        expect(count(assemblies()->proxies($id)))->toBe(3);
        $sesto = Person::create(['first_name' => 'Fabio', 'last_name' => 'Viola', 'email' => 'fabio@example.com']);
        $this->voters->ids[] = $sesto->id;
        expect(fn () => assemblies()->addProxy($id, $sesto->id, $anna->id))->toThrow(InvalidArgumentException::class, 'massimo');

        assemblies()->revokeProxy($id, $bruno->id);
        expect(count(assemblies()->proxies($id)))->toBe(2);
    });
});

it('il numero legale conta presenti e deleghe dei presenti; la chiusura fotografa gli aventi diritto', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        [$anna, $bruno, $carla, $dario, $elena] = fiveVoters($this->voters);
        $a = assemblies()->save(null, assemblyForm());
        assemblies()->convene($a->id, false);
        assemblies()->addProxy($a->id, $carla->id, $anna->id);
        assemblies()->addProxy($a->id, $elena->id, $bruno->id); // il delegato non c'è: non conta

        assemblies()->setAttendance($a->id, [$anna->id]);
        $t = assemblies()->tally($a->id);
        expect($t['eligible'])->toBe(5)->and($t['present'])->toBe(1)->and($t['proxies'])->toBe(1)
            ->and($t['quorum'])->toBe(['counted' => 2, 'required' => 3, 'reached' => false]);
        expect(fn () => assemblies()->hold($a->id, 1))->toThrow(InvalidArgumentException::class, 'numero legale');

        assemblies()->setAttendance($a->id, [$anna->id, $dario->id]);
        $t = assemblies()->hold($a->id, 1);
        expect($t['quorum']['reached'])->toBeTrue()->and($t['quorum']['counted'])->toBe(3);

        // Dopo la chiusura i soci che cambiano non spostano il risultato.
        $this->voters->ids = [$anna->id];
        $held = assemblies()->tally($a->id);
        expect($held['eligible'])->toBe(5)->and($held['proxies'])->toBe(1);
        expect(fn () => assemblies()->setAttendance($a->id, []))->toThrow(InvalidArgumentException::class, 'finché')
            ->and(fn () => assemblies()->save($a->id, assemblyForm()))->toThrow(InvalidArgumentException::class, 'già stata svolta')
            ->and(fn () => assemblies()->delete($a->id))->toThrow(InvalidArgumentException::class, 'resta nel registro');
    });
});

it('crea il verbale collegato una sola volta, già compilato e numerato', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        [$anna, $bruno, $carla] = fiveVoters($this->voters);
        $a = assemblies()->save(null, assemblyForm());
        assemblies()->convene($a->id, false);
        assemblies()->addProxy($a->id, $carla->id, $anna->id);
        assemblies()->setAttendance($a->id, [$anna->id, $bruno->id]);
        expect(fn () => assemblies()->createMinutes($a->id))->toThrow(InvalidArgumentException::class, 'Svolta');
        DB::table('app.assemblies')->where('id', $a->id)->update(['quorum_first' => 0]); // numero legale non richiesto: si prova solo il verbale
        assemblies()->hold($a->id, 1);

        $m = assemblies()->createMinutes($a->id);
        expect($m->number())->toBe('1/2099')->and($m->kind)->toBe('assembly')->and($m->attendees)->toContain('Anna Verdi')->toContain('Carla Gialli (delega a Anna Verdi)')
            ->and($m->body)->toContain('Aventi diritto al voto: 5')->toContain('1. Rendiconto')
            ->and($a->fresh()?->minutes_id)->toBe($m->id)
            ->and(Minute::query()->count())->toBe(1);
        expect(fn () => assemblies()->createMinutes($a->id))->toThrow(InvalidArgumentException::class, 'già un verbale');
    });
});

it('il foglio presenze dice presente, delegato o assente', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        [$anna, $bruno, $carla] = fiveVoters($this->voters);
        $a = assemblies()->save(null, assemblyForm());
        assemblies()->addProxy($a->id, $carla->id, $anna->id);
        assemblies()->setAttendance($a->id, [$anna->id]);
        $rows = assemblies()->sheet($a->id);
        expect($rows[0])->toBe(['Cognome', 'Nome', 'Presenza', 'Delegato a'])
            ->and($rows)->toContain(['Verdi', 'Anna', 'Presente', ''])->toContain(['Gialli', 'Carla', 'Delegato', 'Anna Verdi'])->toContain(['Neri', 'Bruno', 'Assente', '']);
    });
});

it('l\'anno fiscale chiuso blocca creazione, modifica, convocazione, presenze, deleghe e cancellazione', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        [$anna, $bruno] = fiveVoters($this->voters);
        $a = assemblies()->save(null, assemblyForm());
        DB::table('app.fiscal_years')->insert(['org_id' => $this->org->id, 'year' => 2099, 'starts_on' => '2099-01-01', 'ends_on' => '2099-12-31', 'status' => 'closed', 'closed_at' => now()]);

        foreach ([
            fn () => assemblies()->save(null, assemblyForm()),
            fn () => assemblies()->save($a->id, assemblyForm(['title' => 'Altro'])),
            fn () => assemblies()->convene($a->id),
            fn () => assemblies()->setAttendance($a->id, [$anna->id]),
            fn () => assemblies()->addProxy($a->id, $anna->id, $bruno->id),
            fn () => assemblies()->delete($a->id),
        ] as $try) {
            expect($try)->toThrow(InvalidArgumentException::class, 'è chiuso');
        }
        expect(Assembly::query()->count())->toBe(1);
    });
});

it('un\'associazione non vede le assemblee di un\'altra', function (): void {
    $this->orgContext()->run($this->org->id, fn () => assemblies()->save(null, assemblyForm()));
    $altra = $this->createOrg('Circolo Beta');
    $this->orgContext()->run($altra->id, function (): void {
        expect(assemblies()->all())->toBe([]);
    });
});
