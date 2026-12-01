<?php

declare(strict_types=1);

use App\Modules\Contabilita\Contracts\CategoryKind;
use App\Modules\Contabilita\Contracts\Expense;
use App\Modules\Contabilita\Contracts\Income;
use App\Modules\Contabilita\Contracts\IncomeLine;
use App\Modules\Contabilita\Contracts\Ledger;
use App\Modules\Contabilita\Ledger\FiscalYearService;
use App\Modules\Contabilita\Models\Account;
use App\Modules\Soci\Models\Person;
use App\Modules\Soci\Services\PersonDeletion;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

// «Elimina persona», D2 seconda parte (dal plugin, PR 1413): il nome esce anche dalle descrizioni dei movimenti di altre
// persone degli anni fiscali aperti, senza ricevuta emessa, se è lungo almeno 5 caratteri. La guardia del database
// ricalcola il valore atteso e ammette solo quello. Dati inventati.

beforeEach(function (): void {
    $this->travelTo(new DateTimeImmutable('2026-11-10 10:00:00'));
    config(['saas.person_delete.enabled' => true]);
    $this->org = $this->createOrg('Circolo Zeta');
    [$this->anna, $this->bruno] = $this->orgContext()->run($this->org->id, fn (): array => [
        Person::create(['first_name' => 'Anna Maria', 'last_name' => 'Verdi', 'joined_on' => '2020-09-01']),
        Person::create(['first_name' => 'Bruno', 'last_name' => 'Neri', 'joined_on' => '2021-09-01']),
    ]);
});

/** Una spesa di oggi in cassa, con descrizione e persona. */
function othersExpense(string $description, ?string $personId): string
{
    $ledger = app(Ledger::class);

    return $ledger->recordExpense(new Expense(now()->toDateString(), Account::query()->sole()->id, (string) $ledger->categoryFor(CategoryKind::GeneralCost), 1000, null, $description, $personId));
}

/** La descrizione di un movimento. */
function othersDescription(string $id): string
{
    return (string) DB::table('app.transactions')->where('id', $id)->value('description');
}

/**
 * Cambia a mano, come ruolo dell'applicazione, nella stessa transazione delle due impostazioni (null = vuota).
 *
 * @param  array<string, mixed>  $values
 */
function othersUpdate(string $id, ?string $anonymizing, ?string $names, array $values): void
{
    DB::transaction(static function () use ($id, $anonymizing, $names, $values): void {
        DB::select("SELECT set_config('app.anonymizing', ?, true), set_config('app.anonymizing_name', ?, true)", [$anonymizing ?? '', $names ?? '']);
        DB::table('app.transactions')->where('id', $id)->update($values);
    });
}

/** Una persona di prova. */
function othersPerson(string $first, string $last): Person
{
    return Person::create(['first_name' => $first, 'last_name' => $last, 'joined_on' => '2022-09-01']);
}

it('toglie il nome dai movimenti di altre persone e la guardia ammette solo il valore esatto', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $ledger = app(Ledger::class);
        $anna = $this->anna->id;
        $names = json_encode(['Anna Maria Verdi']);
        $id = othersExpense('Rimborso a Bruno per Anna Maria Verdi', $this->bruno->id);
        $receipt = $ledger->recordIncome(new Income(now()->toDateString(), Account::query()->sole()->id,
            [new IncomeLine((string) $ledger->categoryFor(CategoryKind::Donation), 700, 'Offerta per Anna Maria Verdi')], null, $this->bruno->id, true))['transactions'][0];
        $ok = ['description' => 'Rimborso a Bruno per [anonimizzato]'];

        // Cambiato anche altro testo, un altro nome, impostazioni mancanti o sbagliate, un'altra colonna, la ricevuta.
        expect(fn () => othersUpdate($id, $anna, $names, ['description' => 'Rimborso a bruno per [anonimizzato]']))->toThrow(QueryException::class, 'non si modificano')
            ->and(fn () => othersUpdate($id, $anna, $names, ['description' => 'Rimborso a Bruno per [anonimizzato] ']))->toThrow(QueryException::class, 'non si modificano')
            ->and(fn () => othersUpdate($id, $anna, $names, ['description' => '[anonimizzato]']))->toThrow(QueryException::class, 'non si modificano')
            ->and(fn () => othersUpdate($id, $anna, json_encode(['Giulia Rossi']), $ok))->toThrow(QueryException::class, 'non si modificano')
            ->and(fn () => othersUpdate($id, $anna, $names, ['description' => 'Rimborso a [anonimizzato] per Anna Maria Verdi']))->toThrow(QueryException::class, 'non si modificano')
            ->and(fn () => othersUpdate($id, $anna, null, $ok))->toThrow(QueryException::class, 'non si modificano')
            ->and(fn () => othersUpdate($id, null, $names, $ok))->toThrow(QueryException::class, 'non si modificano')
            ->and(fn () => othersUpdate($id, $anna, 'Anna Maria Verdi', $ok))->toThrow(QueryException::class, 'non si modificano')
            ->and(fn () => othersUpdate($id, $anna, '[]', $ok))->toThrow(QueryException::class, 'non si modificano')
            ->and(fn () => othersUpdate($id, $anna, '[1]', $ok))->toThrow(QueryException::class, 'non si modificano')
            ->and(fn () => othersUpdate($id, $anna, json_encode(['Anna  Maria Verdi']), $ok))->toThrow(QueryException::class, 'non si modificano')
            ->and(fn () => othersUpdate($id, $anna, json_encode(['Anna Maria Verdi', 'Al X']), $ok))->toThrow(QueryException::class, 'non si modificano')
            ->and(fn () => othersUpdate($id, $anna, $names, [...$ok, 'activity_id' => (string) Str::uuid7()]))->toThrow(QueryException::class, 'non si modificano')
            ->and(fn () => othersUpdate($receipt, $anna, $names, ['description' => 'Offerta per [anonimizzato]']))->toThrow(QueryException::class, 'non si modificano')
            ->and(othersDescription($id))->toBe('Rimborso a Bruno per Anna Maria Verdi');

        // Le forme devono essere il nome della persona di app.anonymizing, letto dalla sua scheda.
        $giulia = othersExpense('Rimborso per Giulia Rossi', $this->bruno->id);
        $nobody = othersExpense('Materiale per Anna Maria Verdi', null);
        $nobodyOk = ['description' => 'Materiale per [anonimizzato]'];
        expect(fn () => othersUpdate($giulia, $anna, json_encode(['Giulia Rossi']), ['description' => 'Rimborso per [anonimizzato]']))->toThrow(QueryException::class, 'non si modificano')
            ->and(fn () => othersUpdate($nobody, $this->bruno->id, $names, $nobodyOk))->toThrow(QueryException::class, 'non si modificano')
            ->and(fn () => othersUpdate($nobody, 'abc', $names, $nobodyOk))->toThrow(QueryException::class, 'non si modificano')
            ->and(fn () => othersUpdate($nobody, (string) Str::uuid7(), $names, $nobodyOk))->toThrow(QueryException::class, 'non si modificano')
            ->and(othersDescription($giulia))->toBe('Rimborso per Giulia Rossi')
            ->and(othersDescription($nobody))->toBe('Materiale per Anna Maria Verdi');
        othersUpdate($nobody, $anna, json_encode(['anna maria verdi']), $nobodyOk);
        expect(othersDescription($nobody))->toBe('Materiale per [anonimizzato]');

        othersUpdate($id, $anna, $names, $ok);
        expect(othersDescription($id))->toBe('Rimborso a Bruno per [anonimizzato]');

        // Più forme, nell'ordine, senza distinguere maiuscole e minuscole.
        $two = othersExpense('VERDI ANNA MARIA e anna maria verdi', $this->bruno->id);
        othersUpdate($two, $anna, json_encode(['Anna Maria Verdi', 'Verdi Anna Maria']), ['description' => '[anonimizzato] e [anonimizzato]']);
        expect(othersDescription($two))->toBe('[anonimizzato] e [anonimizzato]');
    });
});

it('eliminando la persona: movimenti di altri cambiati, ricevuta e anni chiusi no, registro con i soli conteggi', function (): void {
    $orgId = $this->org->id;
    $ids = $this->orgContext()->run($orgId, function (): array {
        $ledger = app(Ledger::class);
        $receipt = $ledger->recordIncome(new Income(now()->toDateString(), Account::query()->sole()->id,
            [new IncomeLine((string) $ledger->categoryFor(CategoryKind::Donation), 700, 'Offerta per Anna Maria Verdi')], null, $this->bruno->id, true))['transactions'][0];

        return [
            'own' => othersExpense('Rimborso Anna Maria Verdi', $this->anna->id),
            'other' => othersExpense('Restituzione a Bruno Neri per Verdi Anna Maria', $this->bruno->id),
            'nobody' => othersExpense('Materiale per anna maria verdi', null),
            'receipt' => $receipt,
        ];
    });

    $this->orgContext()->run($orgId, fn (): string => app(PersonDeletion::class)->delete($this->anna->id));

    $this->orgContext()->run($orgId, function () use ($ids): void {
        expect(othersDescription($ids['own']))->toBe('Rimborso [anonimizzato]')
            ->and(othersDescription($ids['other']))->toBe('Restituzione a Bruno Neri per [anonimizzato]')
            ->and(othersDescription($ids['nobody']))->toBe('Materiale per [anonimizzato]')
            ->and(othersDescription($ids['receipt']))->toBe('Offerta per Anna Maria Verdi')
            ->and(DB::selectOne("SELECT coalesce(current_setting('app.anonymizing_name', true), '') AS v")->v)->toBe('');
        $details = json_decode((string) DB::table('audit.log')->where('action', 'ledger.descriptions_anonymized')->where('subject_id', $this->anna->id)->value('details'), true);
        unset($details['action_at']);
        expect($details)->toEqual(['count' => 3, 'own' => 1, 'others' => 2]);
    });
});

it('negli anni chiusi i movimenti di altri restano, anche a mano', function (): void {
    $orgId = $this->org->id;
    $id = $this->orgContext()->run($orgId, function (): string {
        $id = othersExpense('Rimborso a Bruno per Anna Maria Verdi', $this->bruno->id);
        $years = app(FiscalYearService::class);
        $years->close($years->yearFor(now()->format('Y-m-d')));

        return $id;
    });

    $this->orgContext()->run($orgId, fn (): string => app(PersonDeletion::class)->delete($this->anna->id));

    $this->orgContext()->run($orgId, function () use ($id): void {
        expect(othersDescription($id))->toBe('Rimborso a Bruno per Anna Maria Verdi')
            ->and(fn () => othersUpdate($id, $this->anna->id, json_encode(['Anna Maria Verdi']), ['description' => 'Rimborso a Bruno per [anonimizzato]']))
            ->toThrow(QueryException::class, 'è chiuso');
    });
});

it('un nome di meno di 5 caratteri si cerca solo nei movimenti della persona', function (): void {
    $orgId = $this->org->id;
    [$short, $ids] = $this->orgContext()->run($orgId, function (): array {
        $short = othersPerson('Al', 'X');

        return [$short->id, [
            'own' => othersExpense('Rimborso Al X', $short->id),
            'other' => othersExpense('Per Al X dal genitore', $this->bruno->id),
        ]];
    });

    $this->orgContext()->run($orgId, fn (): string => app(PersonDeletion::class)->delete($short));

    $this->orgContext()->run($orgId, function () use ($short, $ids): void {
        expect(othersDescription($ids['own']))->toBe('Rimborso [anonimizzato]')
            ->and(othersDescription($ids['other']))->toBe('Per Al X dal genitore')
            ->and(fn () => othersUpdate($ids['other'], $short, json_encode(['Al X']), ['description' => 'Per [anonimizzato] dal genitore']))
            ->toThrow(QueryException::class, 'non si modificano');
    });
});

it('gestionale e guardia danno lo stesso risultato su accenti, spazi, maiuscole, posizioni, ripetizioni, caratteri speciali e taglio', function (): void {
    $orgId = $this->org->id;
    [$people, $ids] = $this->orgContext()->run($orgId, function (): array {
        $people = [othersPerson('Élodie', "Dell'Acqua")->id, othersPerson('Gian.Luca', 'Rossi')->id, othersPerson('Ada', 'Re')->id];
        $b = $this->bruno->id;

        return [$people, [
            'spaces' => othersExpense("Élodie   DELL'ACQUA: quota", $b),
            'reversed' => othersExpense("Dell'Acqua Élodie", $b),
            'end' => othersExpense("Rimborso a Élodie dell'acqua", $b),
            'repeated' => othersExpense("Élodie Dell'Acqua e Dell'Acqua\tÉlodie, ancora Élodie Dell'Acqua", $b),
            'apart' => othersExpense("Élodie DellAcqua, ÉlodieDell'Acqua", $b),
            'dot' => othersExpense('Per GianXLuca Rossi e Gian.Luca Rossi', $b),
            'cut' => othersExpense(str_repeat('Ada Re ', 36).'abc', $b),
        ]];
    });

    foreach ($people as $person) {
        $this->orgContext()->run($orgId, fn (): string => app(PersonDeletion::class)->delete($person));
    }

    $this->orgContext()->run($orgId, function () use ($ids): void {
        expect(othersDescription($ids['spaces']))->toBe('[anonimizzato]: quota')
            ->and(othersDescription($ids['reversed']))->toBe('[anonimizzato]')
            ->and(othersDescription($ids['end']))->toBe('Rimborso a [anonimizzato]')
            ->and(othersDescription($ids['repeated']))->toBe('[anonimizzato] e [anonimizzato], ancora [anonimizzato]')
            ->and(othersDescription($ids['apart']))->toBe("Élodie DellAcqua, ÉlodieDell'Acqua")
            ->and(othersDescription($ids['dot']))->toBe('Per GianXLuca Rossi e [anonimizzato]')
            // La sostituzione allunga: si taglia a 255 caratteri, nello stesso modo nel gestionale e nella guardia.
            ->and(othersDescription($ids['cut']))->toBe(mb_substr(str_repeat('[anonimizzato] ', 36).'abc', 0, 255));
    });
});
