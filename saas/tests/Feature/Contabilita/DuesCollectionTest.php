<?php

declare(strict_types=1);

use App\Modules\Contabilita\Contracts\CategoryKind;
use App\Modules\Contabilita\Contracts\LedgerError;
use App\Modules\Contabilita\Ledger\DuesCollection;
use App\Modules\Contabilita\Models\Account;
use App\Modules\Contabilita\Models\Category;
use App\Modules\Contabilita\Models\Receipt;
use App\Modules\Contabilita\Models\Transaction;
use App\Modules\Core\Contracts\PayableDues;
use App\Modules\Soci\Models\Person;

/*
 * Cassa dal dovuto (come il plugin): più voci di più persone, un incasso e una ricevuta; ogni modulo controlla e collega la
 * sua voce. Qui un modulo finto per le voci «t:…». Dati inventati.
 */

final class DuesCollectionFakeDues implements PayableDues
{
    /** @var list<array{0: string, 1: string, 2: string}> */
    public static array $attached = [];

    public function dues(array $personIds): array
    {
        return [];
    }

    public function owns(string $key): bool
    {
        return str_starts_with($key, 't:');
    }

    public function settle(string $key, int $cents, string $accountId, string $date, string $method, bool $anyway = false): ?string
    {
        return null;
    }

    public function notEnrolled(string $key): ?string
    {
        return null;
    }

    public function line(string $key, int $cents, int $discountCents, string $note, string $date): array
    {
        [, $person, $due] = explode(':', $key);
        if ($cents + $discountCents > (int) $due) {
            throw new InvalidArgumentException('oltre il dovuto.');
        }

        return ['category_id' => Category::query()->where('kind', CategoryKind::ActivityFee)->sole()->id, 'person_id' => $person, 'activity_id' => null, 'competence_month' => substr($date, 0, 7), 'description' => 'Corso', 'vat_rate' => null];
    }

    public function attach(string $key, string $transactionId, string $date): void
    {
        self::$attached[] = [$key, $transactionId, $date];
    }
}

beforeEach(function (): void {
    $this->travelTo(new DateTimeImmutable('2027-02-10 10:00:00'));
    app()->tag([DuesCollectionFakeDues::class], PayableDues::TAG);
    DuesCollectionFakeDues::$attached = [];
    $this->org = $this->createOrg('APS Prova');
    $this->orgContext()->enter($this->org->id);
    $this->cash = Account::query()->where('type', 'cash')->sole()->id;
    $this->mum = Person::create(['first_name' => 'Anna', 'last_name' => 'Bianchi'])->id;
    $this->kid = Person::create(['first_name' => 'Leo', 'last_name' => 'Bianchi'])->id;
});

it('incassa più voci di più persone con una ricevuta, sconto compreso, e collega ogni voce al suo movimento', function (): void {
    $r = app(DuesCollection::class)->collect([
        ['key' => "t:{$this->mum}:4000", 'cents' => 4000],
        ['key' => "t:{$this->kid}:4000", 'cents' => 3000, 'discount_cents' => 1000, 'note' => 'fratelli'],
        ['key' => "d:{$this->mum}", 'cents' => 500],
    ], $this->cash, '2027-02-10', null, $this->mum);

    $rows = Transaction::query()->whereIn('id', $r['transactions'])->get()->keyBy('id');
    $kidRow = $rows[$r['transactions'][1]];
    expect(Receipt::query()->count())->toBe(1)
        ->and(Receipt::query()->sole()->total_cents)->toBe(7500)
        ->and($rows[$r['transactions'][0]]->person_id)->toBe($this->mum)->and($rows[$r['transactions'][0]]->payer_person_id)->toBeNull()
        ->and($kidRow->person_id)->toBe($this->kid)->and($kidRow->payer_person_id)->toBe($this->mum)
        ->and($kidRow->discount_cents)->toBe(1000)->and($kidRow->competence_month)->toBe('2027-02')
        ->and($kidRow->description)->toBe('Corso · sconto 10,00 € (fratelli)')
        ->and($rows[$r['transactions'][2]]->description)->toBe('Erogazione liberale')
        ->and(DuesCollectionFakeDues::$attached)->toBe([["t:{$this->mum}:4000", $r['transactions'][0], '2027-02-10'], ["t:{$this->kid}:4000", $r['transactions'][1], '2027-02-10']]);
});

it('se una voce non va non registra niente', function (): void {
    $collect = fn (array $items) => app(DuesCollection::class)->collect($items, $this->cash, '2027-02-10', null, $this->mum);

    expect(fn () => $collect([['key' => "t:{$this->mum}:4000", 'cents' => 4000], ['key' => "t:{$this->kid}:4000", 'cents' => 4000, 'discount_cents' => 1]]))
        ->toThrow(LedgerError::class, 'Voce 2: oltre il dovuto.')
        ->and(fn () => $collect([['key' => 'x:boh', 'cents' => 100]]))->toThrow(LedgerError::class, 'Voce non riconosciuta')
        ->and(fn () => $collect([['key' => "d:{$this->mum}", 'cents' => 100], ['key' => "d:{$this->mum}", 'cents' => 100]]))->toThrow(LedgerError::class, 'due volte')
        ->and(fn () => $collect([]))->toThrow(LedgerError::class, 'almeno una voce')
        ->and(Transaction::query()->count())->toBe(0)->and(Receipt::query()->count())->toBe(0);
});

it('una voce che il suo modulo rifiuta non registra niente', function (): void {
    expect(fn () => app(DuesCollection::class)->collect([['key' => 'r:00000000-0000-0000-0000-000000000000', 'cents' => 100]], $this->cash, '2027-02-10', null, $this->mum))
        ->toThrow(LedgerError::class);
});
