<?php

declare(strict_types=1);

use App\Modules\Core\Contracts\OrgRole;
use App\Modules\Portale\Contracts\Entitlements;
use App\Modules\Portale\Contracts\OrgEntitlements;
use App\Modules\Soci\Contracts\Members;
use App\Modules\Soci\Contracts\MemberType;
use App\Modules\Soci\Contracts\PersonDeleted;
use App\Modules\Soci\Models\Person;
use App\Modules\VitaAssociativa\Services\BoardService;

// Cariche del consiglio direttivo (add-on Vita associativa). Dati inventati.

beforeEach(function (): void {
    config(['saas.association_life.enabled' => true]);
    app()->instance(Entitlements::class, new class implements Entitlements
    {
        public function for(string $orgId): OrgEntitlements
        {
            return new OrgEntitlements(1, 'active', null, null, 150, 3, 5, ['association_life' => []], null, null, 'media');
        }
    });
    app()->instance(Members::class, $this->members = Mockery::mock(Members::class));
    $this->inactive = [];
    $this->members->shouldReceive('isActive')->andReturnUsing(fn (string $id): bool => ! in_array($id, $this->inactive, true));
    $this->org = $this->createOrg('Circolo Alfa');
    $this->anna = $this->createUser('anna@example.com', twoFactor: true);
    $this->addOperator($this->org, $this->anna, OrgRole::Owner);
    $this->people = $this->orgContext()->run($this->org->id, function (): array {
        $make = static fn (string $first, MemberType $type): string => Person::create(['first_name' => $first, 'last_name' => 'Verdi', 'email' => strtolower($first).'@example.com', 'type' => $type])->id;

        return ['aldo' => $make('Aldo', MemberType::Founder), 'bice' => $make('Bice', MemberType::Ordinary), 'cino' => $make('Cino', MemberType::Volunteer)];
    });
});

it('assegna le cariche rispettando posti, tipo di socio e tessera', function (): void {
    $url = '/gestionale/vita-associativa/direttivo';
    $this->actingAs($this->anna)->post($url, ['person_id' => $this->people['bice'], 'role' => 'councillor'])->assertSessionHasNoErrors();
    $this->actingAs($this->anna)->post($url, ['person_id' => $this->people['aldo'], 'role' => 'president'])->assertSessionHasNoErrors();
    // Un solo presidente, solo fondatori e ordinari.
    $this->actingAs($this->anna)->post($url, ['person_id' => $this->people['bice'], 'role' => 'president'])->assertSessionHasErrors('form');
    $this->actingAs($this->anna)->post($url, ['person_id' => $this->people['cino'], 'role' => 'councillor'])->assertSessionHasErrors('form');
    $this->inactive = [$this->people['bice']];
    $this->actingAs($this->anna)->post($url, ['person_id' => $this->people['bice'], 'role' => 'vice_president'])->assertSessionHasErrors('form');

    $roster = $this->orgContext()->run($this->org->id, fn (): array => app(BoardService::class)->roster());
    expect(array_column($roster, 'role_label', 'name'))->toBe(['Aldo Verdi' => 'Presidente', 'Bice Verdi' => 'Consigliere'])
        ->and($roster[1]['in_good_standing'])->toBeFalse();

    $this->actingAs($this->anna)->post("{$url}/{$this->people['aldo']}/togli")->assertSessionHasNoErrors();
    expect($this->orgContext()->run($this->org->id, fn (): array => app(BoardService::class)->roster()))->toHaveCount(1);
});

it('il numero dei consiglieri è impostabile', function (): void {
    $url = '/gestionale/vita-associativa/direttivo';
    $this->actingAs($this->anna)->post("{$url}/posti", ['councillors' => 0])->assertSessionHasNoErrors();
    $this->actingAs($this->anna)->post($url, ['person_id' => $this->people['bice'], 'role' => 'councillor'])->assertSessionHasErrors('form');
    $this->actingAs($this->anna)->post("{$url}/posti", ['councillors' => 31])->assertSessionHasErrors('form');
});

it('chi viene eliminato perde la carica', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        app(BoardService::class)->assign($this->people['aldo'], 'president');
        event(new PersonDeleted($this->people['aldo'], 'Aldo Verdi'));
        expect(app(BoardService::class)->roster())->toBe([]);
    });
});
