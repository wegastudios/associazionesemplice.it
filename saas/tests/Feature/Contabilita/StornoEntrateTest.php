<?php

declare(strict_types=1);

use App\Modules\Attivita\Services\ActivityCancellation;
use App\Modules\Attivita\Services\ActivityService;
use App\Modules\Attivita\Services\LessonCreditService;
use App\Modules\Attivita\Services\LessonExceptionService;
use App\Modules\Attivita\Services\RegistrationCancellation;
use App\Modules\Contabilita\Contracts\CategoryKind;
use App\Modules\Contabilita\Contracts\Expense;
use App\Modules\Contabilita\Contracts\Income;
use App\Modules\Contabilita\Contracts\IncomeLine;
use App\Modules\Contabilita\Contracts\Ledger;
use App\Modules\Contabilita\Contracts\LedgerError;
use App\Modules\Contabilita\Export\StatementPdf;
use App\Modules\Contabilita\Import\LedgerExport;
use App\Modules\Contabilita\Import\LedgerImportService;
use App\Modules\Contabilita\Ledger\StatementService;
use App\Modules\Contabilita\Models\Account;
use App\Modules\Contabilita\Models\Category;
use App\Modules\Core\Contracts\OrgRole;
use App\Modules\Documenti\Contracts\Csv;
use App\Modules\Soci\Models\Person;
use App\Modules\Soci\Services\MembershipService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;

// Restituzioni = storno dell'entrata (decisione del titolare 1/12/2026, dal plugin PR 1399): l'uscita sta sulla voce
// d'entrata dell'incasso, nel rendiconto si sottrae dall'entrata e non è un costo. Corso mensile lunedì e mercoledì,
// 40,00 € al mese; Anna ha pagato febbraio e marzo; oggi domenica 1 marzo 2026. Dati inventati.

beforeEach(function (): void {
    $this->travelTo(new DateTimeImmutable('2026-02-02 09:00:00', new DateTimeZone('Europe/Rome')));
    Notification::fake();
    config(['saas.refunds.enabled' => true]);
    $this->org = $this->createOrg('Circolo Storni');
    [$this->yoga, $this->anna] = $this->orgContext()->run($this->org->id, function (): array {
        $cash = Account::query()->sole()->id;
        $yoga = app(ActivityService::class)->save(null, ['name' => 'Yoga', 'kind' => 'course', 'social_year' => app(MembershipService::class)->socialYearLabel(),
            'billing' => 'monthly', 'fee_cents' => 4000, 'weekdays' => [1, 3]]);
        $anna = Person::create(['first_name' => 'Anna', 'last_name' => 'Verdi', 'email' => 'anna@example.com']);
        app(MembershipService::class)->renewWithPayment($anna->id, $cash, 3000);
        app(ActivityService::class)->enroll($yoga->id, $anna->id, '2026-02');
        app(ActivityService::class)->collect($yoga->id, $anna->id, $cash, '2026-02-02', ['2026-02'], 4000);
        $this->travelTo(new DateTimeImmutable('2026-03-01 10:00:00', new DateTimeZone('Europe/Rome')));
        app(ActivityService::class)->collect($yoga->id, $anna->id, $cash, '2026-03-01', ['2026-03'], 4000);

        return [$yoga, $anna];
    });
});

/** L'unica uscita della prima nota. */
function stornoRow(): object
{
    $row = DB::table('app.transactions')->where('type', 'expense')->whereNull('voided_at')->sole();
    assert(is_object($row));

    return $row;
}

it('cancellare un\'iscrizione con la restituzione registra uno storno sulla voce dell\'incasso, con la sua IVA', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $march = DB::table('app.transactions')->where('competence_month', '2026-03')->first(['id', 'category_id', 'vat_rate']);
        app(RegistrationCancellation::class)->cancel($this->yoga->id, $this->anna->id, null, RegistrationCancellation::REFUND, false, null);
        $s = stornoRow();
        expect($s->reversal)->toBeTrue()->and($s->category_id)->toBe($march->category_id)->and($s->refund_of)->toBe($march->id)
            ->and($s->vat_rate)->toBe($march->vat_rate)->and($s->amount_cents)->toBe(4000)->and($s->receipt_id)->toBeNull()
            ->and($s->description)->toStartWith('Storno: ')
            ->and(Category::query()->where('name', 'Restituzione quote')->exists())->toBeFalse();
    });
});

it('annullare l\'attività con la restituzione registra lo storno della parte non svolta sulla voce dell\'incasso', function (): void {
    $this->travelTo(new DateTimeImmutable('2026-03-11 18:00:00', new DateTimeZone('Europe/Rome')));
    $this->orgContext()->run($this->org->id, function (): void {
        $march = DB::table('app.transactions')->where('competence_month', '2026-03')->first(['id', 'category_id']);
        app(ActivityCancellation::class)->cancel($this->yoga->id, ActivityCancellation::REFUND, false, false);
        $s = stornoRow();
        expect($s->reversal)->toBeTrue()->and($s->category_id)->toBe($march->category_id)->and($s->refund_of)->toBe($march->id)
            ->and($s->amount_cents)->toBe(2667)->and($s->description)->toStartWith('Storno: ');
    });
});

it('restituire l\'importo di una lezione annullata registra uno storno sulla voce dell\'incasso di quel mese', function (): void {
    $this->travelTo(new DateTimeImmutable('2026-03-02 09:00:00', new DateTimeZone('Europe/Rome')));
    $this->orgContext()->run($this->org->id, function (): void {
        $cash = Account::query()->sole()->id;
        $pilates = app(ActivityService::class)->save(null, ['name' => 'Pilates', 'kind' => 'course', 'social_year' => app(MembershipService::class)->socialYearLabel(),
            'billing' => 'lessons', 'fee_cents' => 1000, 'weekdays' => [1, 3]]);
        app(ActivityService::class)->enroll($pilates->id, $this->anna->id, '2026-03');
        app(ActivityService::class)->collect($pilates->id, $this->anna->id, $cash, '2026-03-02', ['2026-03'], 9000);
        app(LessonExceptionService::class)->cancel($pilates->id, '2026-03-11', false, null, false, null);
        $svc = app(LessonCreditService::class);
        expect($svc->refund($pilates->id, $svc->credits($pilates->id)[0]['id'], $cash, '2026-03-12', null))->toBe(1000);
        $s = stornoRow();
        expect($s->reversal)->toBeTrue()->and($s->activity_id)->toBe($pilates->id)->and($s->amount_cents)->toBe(1000)
            ->and($s->category_id)->toBe(DB::table('app.transactions')->where('activity_id', $pilates->id)->where('type', 'income')->value('category_id'))
            ->and($s->description)->toStartWith('Storno: lezione annullata del 11/03/2026 di Pilates');
    });
});

it('voce dello storno senza un incasso preciso: l\'incasso del mese, poi l\'ultimo del corso, poi «Contributo attività / corso»', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $ledger = app(Ledger::class);
        $cash = Account::query()->sole()->id;
        $other = Category::query()->where('kind', CategoryKind::OtherIncome)->sole()->id;
        $donation = Category::query()->where('kind', CategoryKind::Donation)->sole()->id;
        $fee = Category::query()->where('kind', CategoryKind::ActivityFee)->sole()->id;
        $bea = Person::create(['first_name' => 'Bea', 'last_name' => 'Neri']);
        $ledger->recordIncome(new Income('2026-03-01', $cash, [new IncomeLine($other, 500, 'Gennaio', '2026-01')], null, $bea->id, false, null, $this->yoga->id));
        $ledger->recordIncome(new Income('2026-03-01', $cash, [new IncomeLine($donation, 700, 'Aprile', '2026-04')], null, $bea->id, false, null, $this->yoga->id));

        expect($ledger->reversalCategoryFor($this->yoga->id, $bea->id, '2026-01'))->toBe($other)
            ->and($ledger->reversalCategoryFor($this->yoga->id, $bea->id, '2026-05'))->toBeIn([$other, $donation])
            ->and($ledger->reversalCategoryFor($this->yoga->id, $bea->id, '2026-04'))->toBe($donation)
            ->and($ledger->reversalCategoryFor($this->yoga->id, Person::create(['first_name' => 'Ciro', 'last_name' => 'Blu'])->id, '2026-03'))->toBe($fee)
            ->and($ledger->reversalCategoryFor($this->yoga->id, null))->toBe($fee)
            ->and($ledger->reversalCategory((string) DB::table('app.transactions')->where('competence_month', '2026-01')->value('id')))->toBe($other);
    });
});

it('lo storno va solo su una voce d\'entrata, e una spesa normale solo su una voce d\'uscita', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $ledger = app(Ledger::class);
        $cash = Account::query()->sole()->id;
        $cat = fn (CategoryKind $k): string => Category::query()->where('kind', $k)->sole()->id;
        $day = '2026-03-01';

        expect(fn () => $ledger->recordExpense(new Expense($day, $cash, $cat(CategoryKind::GeneralCost), 100, reversal: true)))->toThrow(LedgerError::class, 'voce d\'entrata')
            ->and(fn () => $ledger->recordExpense(new Expense($day, $cash, $cat(CategoryKind::Adjustment), 100, reversal: true)))->toThrow(LedgerError::class, 'voce d\'entrata')
            ->and(fn () => $ledger->recordExpense(new Expense($day, $cash, $cat(CategoryKind::ActivityFee), 100)))->toThrow(LedgerError::class, 'Voce non valida per una spesa.');

        $id = $ledger->recordExpense(new Expense($day, $cash, $cat(CategoryKind::Membership), 100, description: 'Quota restituita', reversal: true));
        expect(DB::table('app.transactions')->where('id', $id)->value('description'))->toBe('Storno: Quota restituita');
    });
});

it('rendiconto: lo storno si sottrae dalla sua entrata, non è un\'uscita, e la nota lo dice', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $before = app(StatementService::class)->forYear(2026);
        $feeName = (string) Category::query()->whereKey(DB::table('app.transactions')->where('competence_month', '2026-03')->value('category_id'))->value('name');
        app(RegistrationCancellation::class)->cancel($this->yoga->id, $this->anna->id, null, RegistrationCancellation::REFUND, false, null);
        $after = app(StatementService::class)->forYear(2026);
        $line = static fn (array $s, string $side): ?int => collect($s[$side])->firstWhere('category', $feeName)['cents'] ?? null;

        expect($line($before, 'income'))->toBe(8000)->and($line($after, 'income'))->toBe(4000)
            ->and($line($after, 'expense'))->toBeNull()
            ->and($after['totals']['income'])->toBe($before['totals']['income'] - 4000)
            ->and($after['totals']['expense'])->toBe($before['totals']['expense'])
            ->and($after['totals']['result'])->toBe($after['totals']['income'] - $after['totals']['expense'])
            ->and($after['net_of_reversals'] ?? false)->toBeTrue()
            ->and(app(StatementPdf::class)->render($after, 'Circolo Storni'))->toStartWith('%PDF');

        // Corsi ed eventi: incasso netto, nessuna spesa.
        expect(app(Ledger::class)->activityTotals([$this->yoga->id])[$this->yoga->id])->toBe(['income' => 4000, 'expense' => 0])
            ->and(app(Ledger::class)->activityTotalsByFiscalYear([$this->yoga->id])[0])->toMatchArray(['income' => 4000, 'expense' => 0]);
    });
});

it('pagina del rendiconto con la nota; prima nota con «storno» e il filtro per voce che mostra lo storno col meno', function (): void {
    $user = $this->createUser('seg@example.com', twoFactor: true);
    $this->addOperator($this->org, $user, OrgRole::Operator);
    $fee = $this->orgContext()->run($this->org->id, function (): string {
        app(RegistrationCancellation::class)->cancel($this->yoga->id, $this->anna->id, null, RegistrationCancellation::REFUND, false, null);

        return (string) DB::table('app.transactions')->where('competence_month', '2026-03')->value('category_id');
    });

    $this->actingAs($user)->get('/gestionale/rendiconto/2026')->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('Contabilita/Rendiconto')->where('statement.net_note', StatementPdf::NET_OF_REVERSALS));
    $this->get('/gestionale/prima-nota?anno=2026&voce='.$fee)->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('Contabilita/PrimaNota')->where('category', $fee)->has('rows', 3)
            ->where('rows', fn ($rows): bool => collect($rows)->where('reversal', true)->pluck('amount')->all() === ['-40,00 €']
                && collect($rows)->where('reversal', false)->pluck('amount')->sort()->values()->all() === ['40,00 €', '40,00 €']));
});

it('esportazioni: colonna «Storno» nel CSV della prima nota, tipo «Storno» nella copia leggibile', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        app(RegistrationCancellation::class)->cancel($this->yoga->id, $this->anna->id, null, RegistrationCancellation::REFUND, false, null);
        $rows = static fn (string $csv): array => array_map(static fn (string $l): array => str_getcsv($l, ';', '"', ''), array_values(array_filter(explode("\r\n", ltrim($csv, "\xEF\xBB\xBF")), static fn (string $l): bool => $l !== '')));

        $plain = $rows(app(LedgerExport::class)->csv(2026)['csv']);
        $storno = array_values(array_filter($plain, static fn (array $r): bool => str_starts_with((string) ($r[8] ?? ''), 'Storno: ')));
        expect(end($plain[0]))->toBe('Storno')->and($storno)->toHaveCount(1)->and($storno[0][1])->toBe('Uscita')->and(end($storno[0]))->toBe('sì')
            ->and(end($plain[1]))->toBe('no');

        $readable = $rows(app(LedgerExport::class)->csv(2026, true, readable: true)['csv']);
        expect(array_column($readable, 1))->toContain('Storno');
    });
});

/** Nel circolo: cancella l'iscrizione di Anna con la restituzione; il CSV della prima nota e il rendiconto 2026. */
function stornoExport(object $test): array
{
    app(RegistrationCancellation::class)->cancel($test->yoga->id, $test->anna->id, null, RegistrationCancellation::REFUND, false, null);

    return [app(LedgerExport::class)->csv(2026)['csv'], app(StatementService::class)->forYear(2026)];
}

/** Nell'associazione nuova: importa il CSV; esito dell'import, storni registrati, rendiconto 2026 e esiti di un secondo import. */
function importLedgerCsv(string $csv): array
{
    $path = (string) tempnam(sys_get_temp_dir(), 'pn');
    file_put_contents($path, $csv);
    $s = app(LedgerImportService::class);
    $result = $s->apply($s->preview($path, 'prima-nota.csv', null)['plan'] ?? []);
    $again = array_values(array_unique(array_column($s->preview($path, 'prima-nota.csv', null)['plan'] ?? [], 'action')));

    return [$result, DB::table('app.transactions')->where('reversal', true)->get(['description', 'amount_cents'])->all(), app(StatementService::class)->forYear(2026), $again];
}

it('export e import in un\'associazione nuova: lo storno torna storno, stessi totali e stesso avanzo, e il secondo import è tutto doppioni', function (): void {
    [$csv, $statement] = $this->orgContext()->run($this->org->id, fn (): array => stornoExport($this));
    $copyOrg = $this->createOrg('Circolo Copia');
    [$result, $reversals, $copy, $again] = $this->orgContext()->run($copyOrg->id, fn (): array => importLedgerCsv($csv));

    expect($result['failed'])->toBe([])->and($result['expense'])->toBe(1)
        ->and($reversals)->toHaveCount(1)->and($reversals[0]->amount_cents)->toBe(4000)->and($reversals[0]->description)->toStartWith('Storno: ')->not->toStartWith('Storno: Storno: ')
        ->and($copy['totals'])->toBe($statement['totals'])->and($copy['income'])->toBe($statement['income'])->and($copy['expense'])->toBe($statement['expense'])
        ->and($copy['net_of_reversals'] ?? false)->toBeTrue()
        ->and($again)->toBe(['duplicate']);
});

it('un CSV esportato prima della colonna «Storno»: l\'uscita su una voce d\'entrata che comincia con «Storno: » è uno storno', function (): void {
    [$csv, $statement] = $this->orgContext()->run($this->org->id, fn (): array => stornoExport($this));
    $rows = array_map(static fn (string $l): array => str_getcsv($l, ';', '"', ''), array_values(array_filter(explode("\r\n", ltrim($csv, "\xEF\xBB\xBF")), static fn (string $l): bool => $l !== '')));
    expect(end($rows[0]))->toBe('Storno');
    $old = Csv::build(array_slice($rows[0], 0, -1), array_map(static fn (array $r): array => array_slice($r, 0, -1), array_slice($rows, 1)));
    $copyOrg = $this->createOrg('Circolo Copia');
    [$result, $reversals, $copy] = $this->orgContext()->run($copyOrg->id, fn (): array => importLedgerCsv($old));

    expect($result['failed'])->toBe([])->and($reversals)->toHaveCount(1)
        ->and($copy['totals'])->toBe($statement['totals'])->and($copy['net_of_reversals'] ?? false)->toBeTrue();
});

it('import: uno storno su una voce d\'uscita si rifiuta con il suo messaggio', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $cost = (string) Category::query()->where('kind', CategoryKind::GeneralCost)->value('name');
        $path = (string) tempnam(sys_get_temp_dir(), 'pn');
        file_put_contents($path, "Data;Tipo;Conto;Voce;Uscita;Descrizione;Storno\n02/03/2026;Uscita;Cassa;{$cost};10,00;Restituzione;sì\n");
        $plan = app(LedgerImportService::class)->preview($path, 'storni.csv', null)['plan'] ?? [];

        expect(array_column($plan, 'action'))->toBe(['error'])
            ->and($plan[0]['message'])->toBe("Uno storno va su una voce d'entrata: «{$cost}» è una voce d'uscita.");
    });
});

it('pagina del corso: lo storno nei movimenti è segnato, dalla parte delle entrate e col meno', function (): void {
    $user = $this->createUser('seg@example.com', twoFactor: true);
    $this->addOperator($this->org, $user, OrgRole::Operator);
    $this->orgContext()->run($this->org->id, function (): void {
        app(RegistrationCancellation::class)->cancel($this->yoga->id, $this->anna->id, null, RegistrationCancellation::REFUND, false, null);
        $moves = app(Ledger::class)->activityMovements($this->yoga->id);
        expect(collect($moves)->where('reversal', true)->pluck('cents')->all())->toBe([4000])
            ->and(collect($moves)->where('reversal', false)->pluck('type')->unique()->values()->all())->toBe(['income']);
    });

    $this->actingAs($user)->get("/gestionale/attivita/{$this->yoga->id}")->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('Attivita/Scheda')
            ->where('activity.movements', fn ($moves): bool => collect($moves)->where('reversal', true)->map(fn (array $m): array => [$m['amount'], $m['income']])->values()->all() === [['-40,00 €', true]]
                && collect($moves)->where('reversal', false)->pluck('amount')->all() === ['40,00 €', '40,00 €']));
});
