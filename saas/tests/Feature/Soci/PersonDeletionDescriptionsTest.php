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

// «Elimina persona», D2 (sì del titolare del 1/12/2026): il nome esce dalle descrizioni dei suoi movimenti degli anni
// fiscali aperti, senza ricevuta emessa. La guardia del database lo ammette solo così. Dati inventati.

beforeEach(function (): void {
    $this->travelTo(new DateTimeImmutable('2026-11-10 10:00:00'));
    config(['saas.person_delete.enabled' => true]);
    $this->org = $this->createOrg('Circolo Epsilon');
    [$this->anna, $this->bruno] = $this->orgContext()->run($this->org->id, fn (): array => [
        Person::create(['first_name' => 'Anna Maria', 'last_name' => 'Verdi', 'joined_on' => '2020-09-01']),
        Person::create(['first_name' => 'Bruno', 'last_name' => 'Neri', 'joined_on' => '2021-09-01']),
    ]);
});

/** Una spesa di oggi in cassa, con descrizione e persona. */
function descriptionsExpense(string $description, ?string $personId): string
{
    $ledger = app(Ledger::class);

    return $ledger->recordExpense(new Expense(now()->toDateString(), Account::query()->sole()->id, (string) $ledger->categoryFor(CategoryKind::GeneralCost), 1000, null, $description, $personId));
}

/** La descrizione di un movimento. */
function descriptionOf(string $id): string
{
    return (string) DB::table('app.transactions')->where('id', $id)->value('description');
}

/** Cambia a mano la descrizione, nella stessa transazione di app.anonymizing (null = non impostato). */
function descriptionsUpdate(string $id, ?string $anonymizing, array $values): void
{
    DB::transaction(static function () use ($id, $anonymizing, $values): void {
        if ($anonymizing !== null) {
            DB::select("SELECT set_config('app.anonymizing', ?, true)", [$anonymizing]);
        }
        DB::table('app.transactions')->where('id', $id)->update($values);
    });
}

it('negli anni aperti toglie il nome dalle descrizioni dei suoi movimenti, anche pagati da lei o annullati; con la ricevuta resta', function (): void {
    $orgId = $this->org->id;
    $ids = $this->orgContext()->run($orgId, function (): array {
        $ledger = app(Ledger::class);
        $anna = $this->anna->id;
        $voided = descriptionsExpense('Anticipo ad Anna Maria Verdi', $anna);
        $ledger->void($voided, 'errore');
        $paid = $ledger->recordIncome(new Income(now()->toDateString(), Account::query()->sole()->id,
            [new IncomeLine((string) $ledger->categoryFor(CategoryKind::Donation), 500, 'Offerta di anna maria verdi per Bruno')], null, $this->bruno->id, false, null, null, true, $anna));
        $receipt = $ledger->recordIncome(new Income(now()->toDateString(), Account::query()->sole()->id,
            [new IncomeLine((string) $ledger->categoryFor(CategoryKind::Donation), 700, 'Offerta di Anna Maria Verdi')], null, $anna, true));

        return [
            'own' => descriptionsExpense('Rimborso treno ANNA MARIA VERDI, gara', $anna),
            'reversed' => descriptionsExpense('Verdi  Anna Maria: trasferta', $anna),
            'voided' => $voided,
            'paid' => $paid['transactions'][0],
            'receipt' => $receipt['transactions'][0],
            'other' => descriptionsExpense('Rimborso a Bruno Neri per Anna Maria Verdi', $this->bruno->id),
            'plain' => descriptionsExpense('Materiale', $anna),
        ];
    });

    $message = $this->orgContext()->run($orgId, fn (): string => app(PersonDeletion::class)->delete($this->anna->id));

    expect($message)->toBe(PersonDeletion::DELETED.' Attenzione: 1 movimento con ricevuta emessa ha una descrizione che non si può più modificare: se contiene il nome della persona, resta.');
    $this->orgContext()->run($orgId, function () use ($ids): void {
        expect(descriptionOf($ids['own']))->toBe('Rimborso treno [anonimizzato], gara')
            ->and(descriptionOf($ids['reversed']))->toBe('[anonimizzato]: trasferta')
            ->and(descriptionOf($ids['voided']))->toBe('Anticipo ad [anonimizzato]')
            ->and(descriptionOf($ids['paid']))->toBe('Offerta di [anonimizzato] per Bruno')
            ->and(descriptionOf($ids['receipt']))->toBe('Offerta di Anna Maria Verdi')
            ->and(descriptionOf($ids['other']))->toBe('Rimborso a Bruno Neri per [anonimizzato]')
            ->and(descriptionOf($ids['plain']))->toBe('Materiale')
            ->and((int) DB::table('app.transactions')->where('id', $ids['own'])->value('amount_cents'))->toBe(1000);

        // Nel registro solo il conteggio, nessun testo.
        $details = json_decode((string) DB::table('audit.log')->where('action', 'ledger.descriptions_anonymized')->where('subject_id', $this->anna->id)->value('details'), true);
        unset($details['action_at']);
        expect($details)->toEqual(['count' => 5, 'own' => 4, 'others' => 1]);
        $all = DB::table('audit.log')->pluck('details')->map(static fn ($d): string => (string) $d)->implode(' ');
        expect($all)->not->toContain('Verdi')->not->toContain('trasferta');
    });
});

it('negli anni chiusi la descrizione resta e la nota lo dice, con la riapertura', function (): void {
    $orgId = $this->org->id;
    $id = $this->orgContext()->run($orgId, function (): string {
        $id = descriptionsExpense('Rimborso Anna Maria Verdi', $this->anna->id);
        $years = app(FiscalYearService::class);
        $years->close($years->yearFor(now()->format('Y-m-d')));

        return $id;
    });

    $message = $this->orgContext()->run($orgId, fn (): string => app(PersonDeletion::class)->delete($this->anna->id));

    expect($message)->toBe(PersonDeletion::DELETED.' Attenzione: 1 movimento di anni fiscali già chiusi ha una descrizione che non si può più modificare: se contiene il nome della persona, resta. Per toglierlo devi riaprire l\'anno fiscale.');
    $this->orgContext()->run($orgId, function () use ($id): void {
        expect(descriptionOf($id))->toBe('Rimborso Anna Maria Verdi')
            ->and(DB::table('audit.log')->where('action', 'ledger.descriptions_anonymized')->exists())->toBeFalse()
            // Anche a mano, con app.anonymizing: l'anno chiuso non cambia.
            ->and(fn () => descriptionsUpdate($id, $this->anna->id, ['description' => 'x']))->toThrow(QueryException::class, 'è chiuso');
    });
});

it('la guardia ammette solo la descrizione, solo con app.anonymizing della persona e senza ricevuta', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $ledger = app(Ledger::class);
        $anna = $this->anna->id;
        $id = descriptionsExpense('Rimborso Anna Maria Verdi', $anna);
        $receipt = $ledger->recordIncome(new Income(now()->toDateString(), Account::query()->sole()->id,
            [new IncomeLine((string) $ledger->categoryFor(CategoryKind::Donation), 700, 'Offerta di Anna Maria Verdi')], null, $anna, true))['transactions'][0];

        expect(fn () => descriptionsUpdate($id, null, ['description' => 'x']))->toThrow(QueryException::class, 'non si modificano')
            ->and(fn () => descriptionsUpdate($id, '', ['description' => 'x']))->toThrow(QueryException::class, 'non si modificano')
            ->and(fn () => descriptionsUpdate($id, $this->bruno->id, ['description' => 'x']))->toThrow(QueryException::class, 'non si modificano')
            // Insieme a un'altra colonna con il permesso (il centro di costo): la guardia rifiuta.
            ->and(fn () => descriptionsUpdate($id, $anna, ['description' => 'x', 'activity_id' => (string) Str::uuid7()]))->toThrow(QueryException::class, 'non si modificano')
            // Le altre colonne non hanno il permesso.
            ->and(fn () => descriptionsUpdate($id, $anna, ['description' => 'x', 'amount_cents' => 1]))->toThrow(QueryException::class, 'permission denied')
            ->and(fn () => descriptionsUpdate($id, $anna, ['amount_cents' => 1]))->toThrow(QueryException::class, 'permission denied')
            ->and(fn () => descriptionsUpdate($receipt, $anna, ['description' => 'x']))->toThrow(QueryException::class, 'non si modificano')
            ->and(descriptionOf($id))->toBe('Rimborso Anna Maria Verdi');

        descriptionsUpdate($id, $anna, ['description' => 'Rimborso [anonimizzato]']);
        expect(descriptionOf($id))->toBe('Rimborso [anonimizzato]');

        // Il gestionale azzera l'impostazione appena ha finito (le prove girano dentro una transazione che non si chiude).
        $other = descriptionsExpense('Rimborso Anna Maria Verdi', $anna);
        DB::transaction(static fn (): int => $ledger->anonymizeDescriptions($anna, 'Anna Maria', 'Verdi'));
        expect(descriptionOf($other))->toBe('Rimborso [anonimizzato]')
            ->and(DB::selectOne("SELECT coalesce(current_setting('app.anonymizing', true), '') AS v")->v)->toBe('')
            ->and(DB::selectOne("SELECT coalesce(current_setting('app.anonymizing_name', true), '') AS v")->v)->toBe('')
            ->and(fn () => descriptionsUpdate($other, null, ['description' => 'y']))->toThrow(QueryException::class, 'non si modificano');
    });
});

it('la rete di sicurezza notturna toglie il nome anche a chi era già eliminato', function (): void {
    $orgId = $this->org->id;
    $id = $this->orgContext()->run($orgId, function (): string {
        $id = descriptionsExpense('Rimborso Anna Maria Verdi', $this->anna->id);
        Person::query()->findOrFail($this->anna->id)->delete();

        return $id;
    });

    $this->artisan('saas:people:purge')->assertSuccessful();

    $this->orgContext()->run($orgId, fn () => expect(descriptionOf($id))->toBe('Rimborso [anonimizzato]'));
});
