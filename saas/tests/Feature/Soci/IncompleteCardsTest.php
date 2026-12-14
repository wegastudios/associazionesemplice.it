<?php

declare(strict_types=1);

use App\Modules\Core\Contracts\OrgRole;
use App\Modules\Soci\Models\Person;
use App\Modules\Soci\Services\IncompleteCards;
use App\Modules\Soci\Services\PeopleService;
use Inertia\Testing\AssertableInertia as Assert;

// Schede da completare (come IncompleteCards del plugin). Dati inventati.
beforeEach(function (): void {
    $this->org = $this->createOrg('Circolo Zeta');
    $this->user = $this->createUser('titolare-zeta@example.com', twoFactor: true);
    $this->addOperator($this->org, $this->user, OrgRole::Owner);
    $this->orgContext()->run($this->org->id, function (): void {
        $people = app(PeopleService::class);
        $people->create(['type' => 'ordinary', 'first_name' => 'Anna', 'last_name' => 'Rossi', 'tax_code' => 'RSSMRA80A01H501U',
            'birth_date' => '1980-01-01', 'birth_place' => 'Roma', 'address' => ['text' => 'Via Roma 1, Roma'], 'email' => 'anna@example.org']);
        $people->create(['type' => 'ordinary', 'first_name' => 'Bruno', 'last_name' => 'Verdi']);
    });
});

it('elenca cosa manca nelle schede dei soci in carica', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $result = app(IncompleteCards::class)->scan();

        expect($result['count'])->toBe(1)
            ->and($result['items'][0]['name'])->toBe('Verdi Bruno')
            ->and($result['items'][0]['missing'])->toBe(['codice fiscale', 'data di nascita', 'luogo di nascita', 'residenza', 'email o telefono'])
            ->and(app(IncompleteCards::class)->scan(0))->toBe(['count' => 1, 'items' => []]);
    });
});

it('per un minore chiede il genitore o tutore', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $minor = app(PeopleService::class)->create(['type' => 'ordinary', 'first_name' => 'Luigi', 'last_name' => 'Neri', 'tax_code' => 'VRDLGU10A01H501X',
            'birth_date' => '2014-01-01', 'birth_place' => 'Roma', 'address' => ['text' => 'Via 1, Roma']]);

        expect(IncompleteCards::missing(Person::query()->findOrFail($minor->id), [], '2026-12-14'))->toBe(['genitore o tutore']);
    });
});

it('la pagina mostra le schede da completare', function (): void {
    $this->actingAs($this->user);

    $this->get('/gestionale/soci/da-completare')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('Soci/DaCompletare')->where('count', 1)->where('items.0.name', 'Verdi Bruno'));
});
