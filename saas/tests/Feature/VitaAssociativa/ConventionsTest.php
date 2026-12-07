<?php

declare(strict_types=1);

use App\Modules\Core\Contracts\OrgRole;
use App\Modules\Portale\Contracts\Entitlements;
use App\Modules\Portale\Contracts\OrgEntitlements;
use App\Modules\VitaAssociativa\Models\Convention;
use App\Modules\VitaAssociativa\Services\ConventionService;
use Inertia\Testing\AssertableInertia as Assert;

// Convenzioni per i soci (add-on Vita associativa). Dati inventati.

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

function conventions(): ConventionService
{
    return app(ConventionService::class);
}

/** @param  array<string, mixed>  $extra */
function conventionForm(array $extra = []): array
{
    return $extra + ['name' => 'Bar Centrale', 'category' => 'Ristorazione', 'benefit' => 'Sconto del 10%', 'audience' => 'all'];
}

it('registra una convenzione e rifiuta dati non validi', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $c = conventions()->save(null, conventionForm(['website' => 'bar.example.com', 'valid_to' => now('Europe/Rome')->addDays(10)->toDateString()]));
        expect($c->website)->toStartWith('https://')->and(conventions()->valid())->toHaveCount(1)->and(conventions()->expiring())->toHaveCount(1);

        expect(fn () => conventions()->save(null, conventionForm(['name' => ''])))->toThrow(InvalidArgumentException::class, 'nome')
            ->and(fn () => conventions()->save(null, conventionForm(['benefit' => ''])))->toThrow(InvalidArgumentException::class, 'vantaggio')
            ->and(fn () => conventions()->save(null, conventionForm(['valid_from' => '2030-02-01', 'valid_to' => '2030-01-01'])))->toThrow(InvalidArgumentException::class, 'finire prima')
            ->and(fn () => conventions()->save(null, conventionForm(['audience' => 'types', 'types' => []])))->toThrow(InvalidArgumentException::class, 'tipo di socio')
            ->and(fn () => conventions()->save(null, conventionForm(['email' => 'no'])))->toThrow(InvalidArgumentException::class, 'email');
    });
});

it('scadute e archiviate non sono valide; si riportano in elenco; le categorie si salvano', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $old = conventions()->save(null, conventionForm(['name' => 'Vecchia', 'valid_from' => '2020-01-01', 'valid_to' => '2020-12-31']));
        $soon = conventions()->save(null, conventionForm(['name' => 'Futura', 'valid_from' => now('Europe/Rome')->addYear()->toDateString()]));
        $ok = conventions()->save(null, conventionForm(['name' => 'Attiva']));

        expect(conventions()->all())->toHaveCount(3)->and(array_column(conventions()->valid(), 'name'))->toBe(['Attiva']);
        conventions()->setArchived($ok->id, true);
        expect(conventions()->valid())->toBe([]);
        conventions()->setArchived($ok->id, false);
        expect(conventions()->valid())->toHaveCount(1);
        conventions()->delete($old->id);
        expect(conventions()->all())->toHaveCount(2)->and($soon->id)->not->toBe('');

        conventions()->saveCategories("Cinema\nPalestre\nCinema");
        expect(conventions()->categories())->toContain('Cinema', 'Palestre', 'Ristorazione');
    });
});

it('le pagine: senza pacchetto non esistono, con il pacchetto elenco, scrittura e CSV', function (): void {
    $this->actingAs($this->anna)->post('/gestionale/vita-associativa/convenzioni', conventionForm())->assertRedirect();
    $id = $this->orgContext()->run($this->org->id, fn (): string => Convention::query()->sole()->id);

    $this->actingAs($this->anna)->put("/gestionale/vita-associativa/convenzioni/{$id}", conventionForm(['benefit' => 'Caffè gratis']))->assertRedirect();
    $this->actingAs($this->anna)->get('/gestionale/vita-associativa/convenzioni')->assertOk()
        ->assertInertia(fn (Assert $p) => $p->component('VitaAssociativa/Convenzioni')->has('conventions', 1)->where('conventions.0.benefit', 'Caffè gratis'));
    $this->actingAs($this->anna)->get('/gestionale/vita-associativa/convenzioni.csv')->assertOk()->assertSee('Bar Centrale');
    $this->actingAs($this->anna)->post('/gestionale/vita-associativa/convenzioni', conventionForm(['name' => '']))->assertSessionHasErrors('form');
    $this->actingAs($this->anna)->post("/gestionale/vita-associativa/convenzioni/{$id}/archivia")->assertRedirect();
    $this->actingAs($this->anna)->post('/gestionale/vita-associativa/convenzioni/categorie', ['categories' => "Cinema\nPalestre"])->assertRedirect();

    app()->forgetScopedInstances();
    app()->instance(Entitlements::class, new class implements Entitlements
    {
        public function for(string $orgId): OrgEntitlements
        {
            return new OrgEntitlements(1, 'active', null, null, 150, 3, 5, [], null, null, 'media');
        }
    });
    $this->actingAs($this->anna)->get('/gestionale/vita-associativa/convenzioni')->assertNotFound();
});
