<?php

declare(strict_types=1);

use App\Modules\Contabilita\Contracts\CategoryKind;
use App\Modules\Contabilita\Models\Account;
use App\Modules\Contabilita\Models\Category;
use App\Modules\Contabilita\Models\Receipt;
use App\Modules\Contabilita\Models\Transaction;
use App\Modules\Core\Contracts\OrgRole;
use App\Modules\Core\Contracts\PayableDues;
use App\Modules\Soci\Models\Person;
use Inertia\Testing\AssertableInertia as Assert;

/* Pagina della cassa dal dovuto (dal plugin). Un modulo finto: ogni persona deve 40 € (chiave «z:{persona}»). Dati inventati. */

final class CashDuesPageFakeDues implements PayableDues
{
    public function dues(array $personIds): array
    {
        return array_map(static fn (string $p): array => ['key' => "z:{$p}", 'person_id' => $p, 'group' => 'Corsi', 'label' => 'Nuoto · febbraio', 'amount_cents' => 4000], $personIds);
    }

    public function owns(string $key): bool
    {
        return str_starts_with($key, 'z:');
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
        if ($cents + $discountCents > 4000) {
            throw new InvalidArgumentException('oltre il dovuto.');
        }

        return ['category_id' => Category::query()->where('kind', CategoryKind::ActivityFee)->sole()->id, 'person_id' => substr($key, 2), 'activity_id' => null, 'competence_month' => null, 'description' => 'Nuoto · febbraio'];
    }

    public function attach(string $key, string $transactionId, string $date): void {}
}

beforeEach(function (): void {
    app()->tag([CashDuesPageFakeDues::class], PayableDues::TAG);
    $this->org = $this->createOrg('APS Prova');
    $this->user = $this->createUser('cassa@example.com', twoFactor: true);
    $this->addOperator($this->org, $this->user, OrgRole::Operator);
    [$this->cash, $this->mum, $this->kid] = $this->orgContext()->run($this->org->id, fn (): array => [
        Account::query()->where('type', 'cash')->sole()->id,
        Person::create(['first_name' => 'Anna', 'last_name' => 'Bianchi'])->id,
        Person::create(['first_name' => 'Leo', 'last_name' => 'Bianchi'])->id,
    ]);
});

it('mostra le persone scelte, le loro voci e i conti con la cassa per prima', function (): void {
    $this->actingAs($this->user)->get("/gestionale/prima-nota/cassa?persone[]={$this->mum}&persone[]={$this->kid}&persone[]=non-valido")
        ->assertOk()->assertInertia(fn (Assert $page) => $page->component('Contabilita/Cassa')
            ->has('people', 2)->where('people.1.name', 'Leo Bianchi')
            ->has('dues', 2)->where('dues.0.key', "z:{$this->mum}")->where('dues.0.amount', '40,00 €')
            ->where('accounts.0.id', $this->cash)->where('accounts.0.cash', true));
});

it('incassa le voci di due persone con una ricevuta, sconto compreso', function (): void {
    $this->actingAs($this->user)->from('/gestionale/prima-nota/cassa')->post('/gestionale/prima-nota/cassa', [
        'date' => now()->toDateString(), 'account_id' => $this->cash, 'payer_id' => $this->mum, 'receipt' => true,
        'items' => [
            ['key' => "z:{$this->mum}", 'amount' => '40,00'],
            ['key' => "z:{$this->kid}", 'amount' => '30,00', 'discount' => '10,00', 'discount_note' => 'fratelli'],
        ],
    ])->assertRedirect('/gestionale/prima-nota/cassa')->assertSessionHasNoErrors();

    $this->orgContext()->run($this->org->id, function (): void {
        $kid = Transaction::query()->where('person_id', $this->kid)->sole();
        expect(Receipt::query()->sole()->total_cents)->toBe(7000)
            ->and($kid->discount_cents)->toBe(1000)->and($kid->payer_person_id)->toBe($this->mum);
    });
});

it('rifiuta oltre il dovuto e lo zero senza sconto, senza registrare nulla', function (): void {
    $post = fn (array $item) => $this->actingAs($this->user)->from('/gestionale/prima-nota/cassa')->post('/gestionale/prima-nota/cassa', [
        'date' => now()->toDateString(), 'account_id' => $this->cash, 'payer_id' => $this->mum, 'items' => [$item],
    ]);

    $post(['key' => "z:{$this->mum}", 'amount' => '45,00'])->assertSessionHasErrors('ledger');
    $post(['key' => "z:{$this->mum}", 'amount' => '0'])->assertSessionHasErrors('items.0.amount');
    $this->orgContext()->run($this->org->id, fn () => expect(Transaction::query()->count())->toBe(0));
});

it('serve il permesso di registrare incassi', function (): void {
    $reader = $this->createUser('commercialista@example.com', twoFactor: true);
    $this->addOperator($this->org, $reader, OrgRole::Accountant);

    $this->actingAs($reader)->get('/gestionale/prima-nota/cassa')->assertForbidden();
});
