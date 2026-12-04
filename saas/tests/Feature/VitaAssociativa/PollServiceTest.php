<?php

declare(strict_types=1);

use App\Modules\Soci\Contracts\VotingMembers;
use App\Modules\Soci\Models\Person;
use App\Modules\VitaAssociativa\Models\PollVote;
use App\Modules\VitaAssociativa\Models\PollVoter;
use App\Modules\VitaAssociativa\Services\PollService;
use Illuminate\Support\Facades\DB;

// Servizio delle votazioni e dei sondaggi: finestra, voto unico, segreto e palese, risultati, anno chiuso. Dati inventati.

beforeEach(function (): void {
    $this->org = $this->createOrg('Circolo Alfa');
    $this->voterIds = [];
    app()->instance(VotingMembers::class, new class($this->voterIds) implements VotingMembers
    {
        /** @param  list<string>  $ids */
        public function __construct(public array &$ids) {}

        public function ids(?string $date = null): array
        {
            return $this->ids;
        }

        public function isVoter(string $personId, ?string $date = null): bool
        {
            return in_array($personId, $this->ids, true);
        }
    });
});

/** @return list<Person> tre soci con diritto di voto */
function pollVoters(array &$ids): array
{
    $people = [];
    foreach ([['Anna', 'Verdi'], ['Bruno', 'Neri'], ['Carla', 'Gialli']] as [$f, $l]) {
        $people[] = Person::create(['first_name' => $f, 'last_name' => $l, 'email' => strtolower($f).'@example.com']);
    }
    $ids = array_map(static fn (Person $p): string => $p->id, $people);

    return $people;
}

/** @param  array<string, mixed>  $extra */
function pollForm(array $extra = []): array
{
    return $extra + [
        'kind' => 'vote', 'title' => 'Quota associativa', 'question' => 'Aumentare la quota?',
        'opens_at' => now('Europe/Rome')->subHour()->format('Y-m-d\TH:i'), 'closes_at' => now('Europe/Rome')->addDay()->format('Y-m-d\TH:i'),
        'options' => "Sì\nNo\nAstenuto",
    ];
}

function polls(): PollService
{
    return app(PollService::class);
}

it('crea la votazione con le risposte senza doppioni e rifiuta dati incompleti', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $p = polls()->save(null, pollForm(['options' => "Sì\nsì\nNo\n\n"]));
        expect(array_column(polls()->options($p->id), 'label'))->toBe(['Sì', 'No'])
            ->and(polls()->row($p)['status'])->toBe('open');

        expect(fn () => polls()->save(null, pollForm(['title' => ''])))->toThrow(InvalidArgumentException::class, 'titolo')
            ->and(fn () => polls()->save(null, pollForm(['options' => 'Solo una'])))->toThrow(InvalidArgumentException::class, 'almeno due')
            ->and(fn () => polls()->save(null, pollForm(['audience' => 'activity', 'activity_id' => '00000000-0000-7000-8000-000000000000'])))->toThrow(InvalidArgumentException::class, 'attività');
    });
});

it('un voto per persona, anche palese: la scheda c\'è e il risultato conta', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        [$anna, $bruno] = pollVoters($this->voterIds);
        $p = polls()->save(null, pollForm());
        [$si, $no] = array_column(polls()->options($p->id), 'id');

        polls()->vote($p->id, $anna->id, [$si]);
        polls()->vote($p->id, $bruno->id, [$si]);
        expect(fn () => polls()->vote($p->id, $anna->id, [$no]))->toThrow(InvalidArgumentException::class, 'già votato');

        $r = polls()->results($p->id, true);
        expect($r['voters'])->toBe(2)->and($r['eligible'])->toBe(3)->and($r['options'][0]['count'])->toBe(2)->and($r['options'][0]['percent'])->toBe(100)
            ->and($r['options'][0]['names'])->toBe(['Anna Verdi', 'Bruno Neri'])->and($r['winners'])->toBe([$si]);
        expect(PollVote::query()->count())->toBe(2);
    });
});

it('nel voto segreto resta traccia di chi ha votato ma non di cosa', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        [$anna, $bruno] = pollVoters($this->voterIds);
        $p = polls()->save(null, pollForm(['secret' => true]));
        [$si, $no] = array_column(polls()->options($p->id), 'id');

        polls()->vote($p->id, $anna->id, [$si]);
        polls()->vote($p->id, $bruno->id, [$no]);

        expect(PollVote::query()->count())->toBe(0)->and(PollVoter::query()->count())->toBe(2)
            ->and(polls()->voterNames($p->id))->toBe(['Anna Verdi', 'Bruno Neri']);
        $r = polls()->results($p->id, true);
        expect($r['options'][0]['count'])->toBe(1)->and($r['options'][1]['count'])->toBe(1)->and($r['options'][0]['names'])->toBe([]);
    });
});

it('vota solo chi ha diritto, solo a votazione aperta e con le scelte permesse', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        [$anna, $bruno, $carla] = pollVoters($this->voterIds);
        $ospite = Person::create(['first_name' => 'Ugo', 'last_name' => 'Esterno', 'email' => 'ugo@example.com']);
        $p = polls()->save(null, pollForm());
        [$si, $no] = array_column(polls()->options($p->id), 'id');

        expect(fn () => polls()->vote($p->id, $ospite->id, [$si]))->toThrow(InvalidArgumentException::class, 'diritto')
            ->and(fn () => polls()->vote($p->id, $anna->id, []))->toThrow(InvalidArgumentException::class, 'Scegli')
            ->and(fn () => polls()->vote($p->id, $anna->id, [$si, $no]))->toThrow(InvalidArgumentException::class, 'una sola')
            ->and(fn () => polls()->vote($p->id, $anna->id, ['non-esiste']))->toThrow(InvalidArgumentException::class, 'non è tra');

        $future = polls()->save(null, pollForm(['opens_at' => now('Europe/Rome')->addDay()->format('Y-m-d\TH:i'), 'closes_at' => now('Europe/Rome')->addDays(2)->format('Y-m-d\TH:i')]));
        $any = polls()->options($future->id)[0]['id'];
        expect(fn () => polls()->vote($future->id, $bruno->id, [$any]))->toThrow(InvalidArgumentException::class, 'non è ancora aperta');

        $multi = polls()->save(null, pollForm(['multiple' => true, 'max_choices' => 2]));
        $ids = array_column(polls()->options($multi->id), 'id');
        expect(fn () => polls()->vote($multi->id, $carla->id, $ids))->toThrow(InvalidArgumentException::class, 'al massimo 2');
        polls()->vote($multi->id, $carla->id, [$ids[0], $ids[1]]);
        expect(polls()->results($multi->id)['total'])->toBe(2)->and(polls()->results($multi->id)['voters'])->toBe(1);
    });
});

it('dopo il primo voto restano modificabili solo titolo e testo: risposte e segretezza no', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        [$anna] = pollVoters($this->voterIds);
        $p = polls()->save(null, pollForm());
        $first = polls()->options($p->id)[0]['id'];
        polls()->vote($p->id, $anna->id, [$first]);

        $window = ['opens_at' => polls()->row($p)['opens_at'], 'closes_at' => polls()->row($p)['closes_at']]; // la stessa finestra, al minuto
        polls()->save($p->id, pollForm(['title' => 'Nuovo titolo', 'options' => "A\nB", 'secret' => true] + $window));
        $fresh = polls()->find($p->id);
        expect($fresh?->title)->toBe('Nuovo titolo')->and($fresh?->secret)->toBeFalse()
            ->and(array_column(polls()->options($p->id), 'label'))->toBe(['Sì', 'No', 'Astenuto'])
            ->and(polls()->results($p->id)['options'][0]['count'])->toBe(1);
        // La data di apertura non si sposta a votazione già aperta e con voti.
        expect(fn () => polls()->save($p->id, pollForm(['opens_at' => now('Europe/Rome')->subDay()->format('Y-m-d\TH:i')])))->toThrow(InvalidArgumentException::class, 'apertura');
    });
});

it('una votazione in un anno fiscale chiuso non si crea, non si cambia, non si cancella', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $p = polls()->save(null, pollForm());
        DB::table('app.fiscal_years')->insert(['org_id' => $this->org->id, 'year' => (int) now('Europe/Rome')->format('Y'), 'starts_on' => now('Europe/Rome')->format('Y').'-01-01', 'ends_on' => now('Europe/Rome')->format('Y').'-12-31', 'status' => 'closed', 'closed_at' => now()]);

        expect(fn () => polls()->save(null, pollForm()))->toThrow(InvalidArgumentException::class, 'chiuso')
            ->and(fn () => polls()->save($p->id, pollForm(['title' => 'Cambiato'])))->toThrow(InvalidArgumentException::class, 'chiuso')
            ->and(fn () => polls()->delete($p->id))->toThrow(InvalidArgumentException::class, 'chiuso');
    });
});
