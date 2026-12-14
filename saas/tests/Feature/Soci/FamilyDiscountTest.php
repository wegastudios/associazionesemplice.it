<?php

declare(strict_types=1);

use App\Modules\Core\Contracts\OrgSettings;
use App\Modules\Soci\Contracts\PeopleError;
use App\Modules\Soci\Services\MembershipService;
use App\Modules\Soci\Services\PeopleService;

// Nucleo familiare con lo sconto sulla quota (come il plugin: Levels::fee_for e set_level_and_family). Dati inventati.
beforeEach(function (): void {
    $this->org = $this->createOrg('Polisportiva Eta');
    $this->orgContext()->enter($this->org->id);
    app(OrgSettings::class)->set(MembershipService::DEFAULT_FEE, 3000);
});

it('il familiare di un capofamiglia socio paga la quota con lo sconto familiare', function (): void {
    $people = app(PeopleService::class);
    $anna = $people->create(['type' => 'ordinary', 'first_name' => 'Anna', 'last_name' => 'Bianchi']);
    $marco = $people->create(['type' => 'ordinary', 'first_name' => 'Marco', 'last_name' => 'Bianchi', 'family_head_id' => $anna->id]);
    $fees = app(MembershipService::class);

    expect($fees->feeFor($marco))->toBe(3000); // sconto ancora a 0
    app(OrgSettings::class)->set(MembershipService::FAMILY_DISCOUNT, 20);
    expect($fees->feeFor($marco->refresh()))->toBe(2400)
        ->and($fees->feeFor($anna->refresh()))->toBe(3000);
});

it('rifiuta un capofamiglia non valido, come il plugin', function (): void {
    $people = app(PeopleService::class);
    $anna = $people->create(['type' => 'ordinary', 'first_name' => 'Anna', 'last_name' => 'Bianchi']);
    $marco = $people->create(['type' => 'ordinary', 'first_name' => 'Marco', 'last_name' => 'Bianchi', 'family_head_id' => $anna->id]);
    $guest = $people->create(['type' => 'guest', 'first_name' => 'Ugo', 'last_name' => 'Neri', 'phone' => '333 1234567', 'host_person_id' => $anna->id]);

    expect(fn () => $people->create(['type' => 'ordinary', 'first_name' => 'Sara', 'last_name' => 'Bianchi', 'family_head_id' => $marco->id]))
        ->toThrow(PeopleError::class)
        ->and(fn () => $people->create(['type' => 'ordinary', 'first_name' => 'Ivo', 'last_name' => 'Neri', 'family_head_id' => $guest->id]))
        ->toThrow(PeopleError::class)
        ->and(fn () => $people->update($anna, ['family_head_id' => $marco->id]))
        ->toThrow(PeopleError::class);
});

it('un ospite non ha nucleo familiare', function (): void {
    $people = app(PeopleService::class);
    $anna = $people->create(['type' => 'ordinary', 'first_name' => 'Anna', 'last_name' => 'Bianchi']);
    $guest = $people->create(['type' => 'guest', 'first_name' => 'Ugo', 'last_name' => 'Neri', 'phone' => '333 1234567', 'host_person_id' => $anna->id, 'family_head_id' => $anna->id]);

    expect($guest->refresh()->family_head_id)->toBeNull();
});
