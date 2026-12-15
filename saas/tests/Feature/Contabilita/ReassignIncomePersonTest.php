<?php

declare(strict_types=1);

use App\Modules\Contabilita\Contracts\AnnualStatements;
use App\Modules\Contabilita\Contracts\CategoryKind;
use App\Modules\Contabilita\Contracts\Income;
use App\Modules\Contabilita\Contracts\IncomeLine;
use App\Modules\Contabilita\Contracts\Ledger;
use App\Modules\Contabilita\Contracts\LedgerError;
use App\Modules\Contabilita\Contracts\MemberReceipts;
use App\Modules\Contabilita\Ledger\FiscalYearService;
use App\Modules\Contabilita\Models\Account;
use App\Modules\Contabilita\Models\Category;
use App\Modules\Contabilita\Models\Receipt;
use App\Modules\Contabilita\Models\Transaction;
use App\Modules\Contabilita\Receipts\ReceiptFiles;
use App\Modules\Soci\Models\Person;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/*
 * Posto ceduto (dal plugin, transfer_booking): gli incassi vivi passano a chi riceve il posto, con la nota in coda alla
 * descrizione. Chi ha pagato resta chi ha pagato (scelta di Luca del 15/12/2026). Dati inventati.
 */

beforeEach(function (): void {
    $this->travelTo(new DateTimeImmutable('2027-05-20 10:00:00'));
    $this->org = $this->createOrg('APS Prova');
    $this->orgContext()->enter($this->org->id);
    $this->ledger = app(Ledger::class);
    $this->cash = Account::query()->where('type', 'cash')->sole()->id;
    $this->fee = Category::query()->where('kind', CategoryKind::ActivityFee)->sole()->id;
    $this->anna = Person::create(['first_name' => 'Anna', 'last_name' => 'Verdi'])->id;
    $this->leo = Person::create(['first_name' => 'Leo', 'last_name' => 'Bianchi'])->id;
    $this->note = '[posto ceduto da Anna Verdi a Leo Bianchi]';
    $this->pay = fn (string $date = '2027-05-20', string $what = 'Gita al lago'): array => $this->ledger->recordIncome(
        new Income($date, $this->cash, [new IncomeLine($this->fee, 500, $what)], null, $this->anna));
});

it('sposta persona e descrizione, salta gli annullati e lascia tutto il resto com\'era', function (): void {
    $live = ($this->pay)();
    $void = ($this->pay)();
    $this->ledger->void($void['transactions'][0], 'Errore');
    $before = Transaction::query()->findOrFail($live['transactions'][0])->getAttributes();
    $file = app(ReceiptFiles::class)->document($live['receipt_id']);

    $this->ledger->reassignIncomePerson([$live['transactions'][0], $void['transactions'][0]], $this->leo, $this->note);

    $after = Transaction::query()->findOrFail($live['transactions'][0])->getAttributes();
    expect($after['person_id'])->toBe($this->leo)->and($after['payer_person_id'])->toBe($this->anna)
        ->and($after['description'])->toBe('Gita al lago '.$this->note)
        ->and(array_diff_key($after, ['person_id' => 1, 'payer_person_id' => 1, 'description' => 1]))->toBe(array_diff_key($before, ['person_id' => 1, 'payer_person_id' => 1, 'description' => 1]))
        ->and(Transaction::query()->findOrFail($void['transactions'][0])->person_id)->toBe($this->anna)
        ->and($this->ledger->balances()[$this->cash])->toBe(500)
        // La ricevuta emessa resta intestata a chi ha pagato, con lo stesso PDF.
        ->and(Receipt::query()->findOrFail($live['receipt_id'])->payer_person_id)->toBe($this->anna)
        ->and(app(ReceiptFiles::class)->document($live['receipt_id'])['pdf'])->toBe($file['pdf'])
        ->and(DB::table('audit.log')->where('action', 'ledger.person')->count())->toBe(1);

    // La stessa persona due volte: niente da fare, la nota non si ripete.
    $this->ledger->reassignIncomePerson($live['transactions'], $this->leo, $this->note);
    expect(Transaction::query()->findOrFail($live['transactions'][0])->description)->toBe('Gita al lago '.$this->note);
});

it('ricevuta e attestazione restano a chi ha pagato: chi riceve il posto non le vede', function (): void {
    $r = ($this->pay)();
    $this->ledger->reassignIncomePerson($r['transactions'], $this->leo, $this->note);
    $receipts = app(MemberReceipts::class);
    $statements = app(AnnualStatements::class);

    expect($receipts->pdf($r['receipt_id'], [$this->leo]))->toBeNull()->and($receipts->forPeople([$this->leo]))->toBe([])
        ->and($receipts->pdf($r['receipt_id'], [$this->anna]))->not->toBeNull()->and($receipts->forPeople([$this->anna]))->toHaveCount(1)
        ->and($statements->years($this->leo))->toBe([])->and($statements->years($this->anna))->toBe([2027])
        ->and($statements->pdf($this->anna, 2027)['total'])->toBe(500)
        ->and(fn () => $statements->pdf($this->leo, 2027))->toThrow(LedgerError::class);
});

it('un pagante già scritto resta, anche se il posto passa ancora di mano', function (): void {
    $mum = Person::create(['first_name' => 'Rita', 'last_name' => 'Verdi'])->id;
    $r = $this->ledger->recordIncome(new Income('2027-05-20', $this->cash, [new IncomeLine($this->fee, 500, 'Gita')], null, $this->anna, payerId: $mum));
    $other = ($this->pay)();
    $third = Person::create(['first_name' => 'Ugo', 'last_name' => 'Neri'])->id;
    foreach ([$this->leo, $third] as $to) {
        $this->ledger->reassignIncomePerson([$r['transactions'][0], $other['transactions'][0]], $to, $this->note);
    }

    expect(Transaction::query()->findOrFail($r['transactions'][0])->payer_person_id)->toBe($mum)
        ->and(Transaction::query()->findOrFail($other['transactions'][0])->payer_person_id)->toBe($this->anna)
        ->and(Transaction::query()->where('person_id', $third)->count())->toBe(2);

    // Il posto torna a chi aveva pagato: il pagante torna vuoto, come in ogni incasso pagato per sé.
    $this->ledger->reassignIncomePerson([$other['transactions'][0]], $this->anna, $this->note);
    expect(Transaction::query()->findOrFail($other['transactions'][0])->payer_person_id)->toBeNull();
});

it('taglia la descrizione a 255 caratteri', function (): void {
    $r = ($this->pay)('2027-05-20', str_repeat('è', 240));
    $this->ledger->reassignIncomePerson($r['transactions'], $this->leo, $this->note);

    expect(Transaction::query()->findOrFail($r['transactions'][0])->description)->toBe(mb_substr(str_repeat('è', 240).' '.$this->note, 0, 255));
});

it('con un incasso in un anno chiuso non cambia niente', function (): void {
    $old = ($this->pay)('2026-05-20');
    $new = ($this->pay)();
    app(FiscalYearService::class)->close(2026);

    expect(fn () => $this->ledger->reassignIncomePerson([$new['transactions'][0], $old['transactions'][0]], $this->leo, $this->note))->toThrow(LedgerError::class, 'chiuso')
        ->and(Transaction::query()->where('person_id', $this->anna)->count())->toBe(2)
        ->and(Transaction::query()->where('description', 'Gita al lago')->count())->toBe(2);
});

it('rifiuta persone sconosciute e note vuote; fuori da qui la persona di un movimento non si cambia', function (): void {
    $r = ($this->pay)();

    expect(fn () => $this->ledger->reassignIncomePerson($r['transactions'], '00000000-0000-0000-0000-000000000000', $this->note))->toThrow(LedgerError::class, 'Persona non trovata')
        ->and(fn () => $this->ledger->reassignIncomePerson($r['transactions'], $this->leo, ' '))->toThrow(LedgerError::class, 'Manca la nota')
        ->and(fn () => DB::transaction(fn () => DB::table('app.transactions')->where('id', $r['transactions'][0])->update(['person_id' => $this->leo])))->toThrow(QueryException::class)
        ->and(Transaction::query()->findOrFail($r['transactions'][0])->person_id)->toBe($this->anna);
});

it('non tocca gli incassi di un\'altra associazione', function (): void {
    $r = ($this->pay)();
    $this->orgContext()->leave();
    $other = $this->createOrg('ASD Altra');
    $this->orgContext()->run($other->id, function () use ($r): void {
        $person = Person::create(['first_name' => 'Ugo', 'last_name' => 'Neri'])->id;
        app(Ledger::class)->reassignIncomePerson($r['transactions'], $person, $this->note);
    });

    $this->orgContext()->run($this->org->id, fn () => expect(Transaction::query()->findOrFail($r['transactions'][0])->person_id)->toBe($this->anna));
});
