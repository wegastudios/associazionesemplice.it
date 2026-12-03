<?php

declare(strict_types=1);

use App\Modules\Core\Contracts\OrgRole;
use App\Modules\Soci\Models\Person;
use Inertia\Testing\AssertableInertia as Assert;

// Avvisi dello Sport nella bacheca (add-on Sport). Dati inventati.

beforeEach(function (): void {
    config(['saas.sport.enabled' => true]);
    $this->alfa = $this->createOrg('Polisportiva Alfa');
    $this->anna = $this->createUser('anna@example.com', twoFactor: true);
    $this->addOperator($this->alfa, $this->anna, OrgRole::Owner);
    workPackages([$this->alfa->id => ['sport']]);
    $this->volunteer = $this->orgContext()->run($this->alfa->id, fn (): string => Person::create(['type' => 'volunteer', 'first_name' => 'Vera', 'last_name' => 'Volontaria'])->id);
});

/** Verifica i titoli delle cose da fare in Bacheca: $has devono esserci, $hasNot no (testo contenuto). */
function sportHome(object $t, array $has, array $hasNot = []): void
{
    $t->actingAs($t->anna)->get('/gestionale')->assertInertia(fn (Assert $page) => $page->loadDeferredProps('cruscotto', fn (Assert $reload) => $reload
        ->where('todo', function ($todo) use ($has, $hasNot): bool {
            $titles = collect($todo)->pluck('title')->all();
            foreach ($has as $h) {
                if (! in_array($h, $titles, true)) {
                    return false;
                }
            }
            foreach ($hasNot as $n) {
                if (collect($titles)->contains(fn (string $x): bool => str_contains($x, $n))) {
                    return false;
                }
            }

            return true;
        })));
}

it('avvisa dei volontari senza copertura e delle comunicazioni da fare', function (): void {
    $this->actingAs($this->anna)->post('/gestionale/sport/lavoro/rapporti', ['person_id' => $this->volunteer, 'kind' => 'cococo', 'role' => 'coach', 'starts_on' => '2020-01-10'])->assertRedirect();
    sportHome($this, ['1 volontario senza copertura assicurativa', 'Comunicazioni dei rapporti di lavoro sportivo: 1 scaduta']);
});

it('con la polizza in regola e la comunicazione fatta non resta nessun avviso', function (): void {
    $this->actingAs($this->anna)->post('/gestionale/sport/assicurazioni', ['person_id' => $this->volunteer, 'company' => 'Assicurazioni Prova', 'valid_from' => '2020-01-01', 'valid_to' => '2099-12-31'])->assertRedirect();
    sportHome($this, [], ['assicura', 'lavoro sportivo']);
});

it('senza pacchetto non compare nulla', function (): void {
    workPackages([$this->alfa->id => []]);
    sportHome($this, [], ['assicura', 'lavoro sportivo']);
});
