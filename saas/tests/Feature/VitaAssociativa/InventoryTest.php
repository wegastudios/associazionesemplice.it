<?php

declare(strict_types=1);

use App\Modules\Core\Contracts\OrgRole;
use App\Modules\Portale\Contracts\Entitlements;
use App\Modules\Portale\Contracts\OrgEntitlements;
use App\Modules\Soci\Contracts\MemberType;
use App\Modules\Soci\Contracts\PersonDeletionCheck;
use App\Modules\Soci\Models\Person;
use App\Modules\VitaAssociativa\Models\InventoryItem;
use App\Modules\VitaAssociativa\Services\InventoryDeletionBlocks;
use App\Modules\VitaAssociativa\Services\InventoryService;
use Inertia\Testing\AssertableInertia as Assert;

// Inventario e prestiti (add-on Vita associativa). Dati inventati.

beforeEach(function (): void {
    config(['saas.association_life.enabled' => true]);
    app()->instance(Entitlements::class, new class implements Entitlements
    {
        public function for(string $orgId): OrgEntitlements
        {
            return new OrgEntitlements(1, 'active', null, null, 150, 3, 5, ['association_life' => []], null, null, 'media');
        }
    });
    $this->org = $this->createOrg('Circolo Alfa');
    $this->anna = $this->createUser('anna@example.com', twoFactor: true);
    $this->addOperator($this->org, $this->anna, OrgRole::Owner);
});

function inventory(): InventoryService
{
    return app(InventoryService::class);
}

/** @param  array<string, mixed>  $extra */
function itemForm(array $extra = []): array
{
    return $extra + ['name' => 'Gazebo', 'category' => 'Eventi', 'code' => 'G-1', 'quantity' => 3, 'state' => 'good', 'location' => 'Magazzino', 'value' => '120,50'];
}

it('registra un bene, rifiuta codici doppi e dati non validi', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $i = inventory()->saveItem(null, itemForm());
        expect($i->value_cents)->toBe(12050)->and(inventory()->items()[0]['value'])->toBe('120,50')->and(inventory()->categories())->toBe(['Eventi']);

        expect(fn () => inventory()->saveItem(null, itemForm()))->toThrow(InvalidArgumentException::class, 'codice')
            ->and(fn () => inventory()->saveItem(null, itemForm(['name' => '', 'code' => 'X'])))->toThrow(InvalidArgumentException::class, 'nome')
            ->and(fn () => inventory()->saveItem(null, itemForm(['quantity' => 0, 'code' => 'X'])))->toThrow(InvalidArgumentException::class, 'quantità')
            ->and(fn () => inventory()->saveItem(null, itemForm(['value' => 'abc', 'code' => 'X'])))->toThrow(InvalidArgumentException::class, 'valore')
            ->and(fn () => inventory()->saveItem(null, itemForm(['state' => 'boh', 'code' => 'X'])))->toThrow(InvalidArgumentException::class, 'stato');
        // Lo stesso codice di un bene tolto si può riusare.
        inventory()->deleteItem($i->id);
        expect(inventory()->saveItem(null, itemForm())->code)->toBe('G-1');
    });
});

it('presta solo pezzi disponibili a soci e volontari e registra il rientro', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $anna = Person::create(['first_name' => 'Anna', 'last_name' => 'Verdi', 'email' => 'anna@example.com', 'type' => MemberType::Ordinary]);
        $ospite = Person::create(['first_name' => 'Ugo', 'last_name' => 'Esterno', 'email' => 'ugo@example.com', 'type' => MemberType::Guest]);
        $item = inventory()->saveItem(null, itemForm());
        $today = now('Europe/Rome')->toDateString();

        expect(fn () => inventory()->lend($item->id, $ospite->id, 1, $today, $today))->toThrow(InvalidArgumentException::class, 'socio o volontario')
            ->and(fn () => inventory()->lend($item->id, $anna->id, 4, $today, $today))->toThrow(InvalidArgumentException::class, 'solo 3')
            ->and(fn () => inventory()->lend($item->id, $anna->id, 1, $today, now()->subDay()->toDateString()))->toThrow(InvalidArgumentException::class, 'prima dell\'uscita');

        $loan = inventory()->lend($item->id, $anna->id, 2, $today, $today);
        expect(inventory()->items()[0]['out'])->toBe(2)->and(inventory()->items()[0]['available'])->toBe(1)
            ->and(inventory()->openLoansOf($anna->id))->toBe(1)
            ->and(fn () => inventory()->lend($item->id, $anna->id, 2, $today, $today))->toThrow(InvalidArgumentException::class, 'solo 1')
            ->and(fn () => inventory()->saveItem($item->id, itemForm(['quantity' => 1])))->toThrow(InvalidArgumentException::class, '2 pezzi in prestito')
            ->and(fn () => inventory()->deleteItem($item->id))->toThrow(InvalidArgumentException::class, 'in prestito')
            ->and(app(InventoryDeletionBlocks::class)->blockers($anna->id))->toBe([InventoryDeletionBlocks::OPEN_LOANS]);

        inventory()->returnLoan($loan->id, $today, 'Tutto ok', 'worn');
        expect(inventory()->items()[0]['out'])->toBe(0)->and(inventory()->items()[0]['state'])->toBe('worn')
            ->and(inventory()->loans()[0]['status'])->toBe('returned')->and(app(InventoryDeletionBlocks::class)->blockers($anna->id))->toBe([])
            ->and(fn () => inventory()->returnLoan($loan->id, $today))->toThrow(InvalidArgumentException::class, 'già registrato');
    });
});

it('segnala il rientro scaduto con i giorni di ritardo e non presta un bene rotto', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $anna = Person::create(['first_name' => 'Anna', 'last_name' => 'Verdi', 'email' => 'anna@example.com', 'type' => MemberType::Volunteer]);
        $item = inventory()->saveItem(null, itemForm());
        $out = now('Europe/Rome')->subDays(10)->toDateString();
        $due = now('Europe/Rome')->subDays(4)->toDateString();
        inventory()->lend($item->id, $anna->id, 1, $out, $due);

        $late = inventory()->overdue();
        expect($late)->toHaveCount(1)->and($late[0]['days_late'])->toBe(4)->and($late[0]['person_name'])->toBe('Anna Verdi');

        InventoryItem::query()->whereKey($item->id)->update(['state' => 'broken']);
        expect(fn () => inventory()->lend($item->id, $anna->id, 1, $out, $due))->toThrow(InvalidArgumentException::class, 'da riparare');
    });
});

it('le pagine: senza pacchetto non esistono, con il pacchetto elenco, prestito e CSV', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $this->anna2 = Person::create(['first_name' => 'Bruno', 'last_name' => 'Neri', 'email' => 'bruno@example.com', 'type' => MemberType::Ordinary]);
    });
    $this->actingAs($this->anna)->post('/gestionale/vita-associativa/inventario', itemForm())->assertRedirect();
    $id = $this->orgContext()->run($this->org->id, fn (): string => InventoryItem::query()->sole()->id);
    $today = now('Europe/Rome')->toDateString();

    $this->actingAs($this->anna)->post("/gestionale/vita-associativa/inventario/{$id}/prestito", ['person_id' => $this->anna2->id, 'quantity' => 1, 'lent_on' => $today, 'due_on' => $today])->assertRedirect();
    $this->actingAs($this->anna)->get('/gestionale/vita-associativa/inventario')->assertOk()
        ->assertInertia(fn (Assert $p) => $p->component('VitaAssociativa/Inventario')->has('items', 1)->has('loans', 1)->has('people', 1));
    $this->actingAs($this->anna)->get('/gestionale/vita-associativa/inventario/beni.csv')->assertOk()->assertSee('Gazebo');
    $this->actingAs($this->anna)->get('/gestionale/vita-associativa/inventario/prestiti.csv')->assertOk()->assertSee('Bruno Neri');
    $this->actingAs($this->anna)->post("/gestionale/vita-associativa/inventario/{$id}/prestito", ['person_id' => $this->anna2->id, 'quantity' => 9, 'lent_on' => $today, 'due_on' => $today])->assertSessionHasErrors('form');

    app()->instance(Entitlements::class, new class implements Entitlements
    {
        public function for(string $orgId): OrgEntitlements
        {
            return new OrgEntitlements(1, 'active', null, null, 150, 3, 5, [], null, null, 'media');
        }
    });
    $this->actingAs($this->anna)->get('/gestionale/vita-associativa/inventario')->assertNotFound();
});
