<?php

declare(strict_types=1);

use App\Modules\Attivita\Services\ActivityService;
use App\Modules\Contabilita\Models\Account;
use App\Modules\Core\Contracts\OrgRole;
use App\Modules\Soci\Models\Person;
use App\Modules\Soci\Services\MembershipService;
use Illuminate\Support\Facades\DB;

// Richiesta di accesso ai dati (art. 15 GDPR, come il Privacy::export del plugin). Dati di prova inventati.
beforeEach(function (): void {
    $this->travelTo(new DateTimeImmutable('2026-03-16 10:00:00'));
    $this->org = $this->createOrg('Polisportiva Zeta');
    $this->anna = $this->orgContext()->run($this->org->id, function (): string {
        $cash = Account::query()->sole()->id;
        $year = app(MembershipService::class)->socialYearLabel();
        $anna = Person::create(['first_name' => 'Anna', 'last_name' => 'Rossi', 'email' => 'anna@example.com', 'card_number' => '11', 'birth_date' => '1980-01-01', 'tax_code' => 'RSSNNA80A41F205X']);
        Person::create(['first_name' => 'Ugo', 'last_name' => 'Neri', 'type' => 'guest', 'host_person_id' => $anna->id, 'phone' => '3330000000']);
        app(MembershipService::class)->renewWithPayment($anna->id, $cash, 3000);
        $acts = app(ActivityService::class);
        $course = $acts->save(null, ['name' => 'Ceramica', 'kind' => 'course', 'social_year' => $year, 'billing' => 'monthly', 'fee_cents' => 4000, 'weekdays' => [1, 3], 'first_month' => 'full']);
        $acts->enroll($course->id, $anna->id, '2026-03');

        return $anna->id;
    });
});

it('chi può esportare l\'anagrafica scarica il fascicolo JSON della persona, e lo scarico va nel registro', function (): void {
    $user = $this->createUser('admin@example.com', twoFactor: true);
    $this->addOperator($this->org, $user, OrgRole::Admin);

    $res = $this->actingAs($user)->get("/gestionale/soci/{$this->anna}/dati-personali.json")->assertOk()
        ->assertHeader('Content-Type', 'application/json; charset=UTF-8');
    $data = json_decode((string) $res->getContent(), true);

    expect($data['associazione'])->toBe('Polisportiva Zeta')
        ->and($data['anagrafica']['codice_fiscale'])->toBe('RSSNNA80A41F205X')
        ->and($data['iscrizioni_tessera'])->toHaveCount(1)
        ->and($data['ospiti_inseriti'][0]['nome'])->toBe('Ugo Neri')
        ->and($data['corsi'][0]['corso'])->toBe('Ceramica')
        ->and($data)->toHaveKeys(['prenotazioni', 'prenotazioni_fatte_per_altri', 'consensi', 'presenze']);

    $logged = $this->orgContext()->run($this->org->id, fn (): int => DB::table('audit.log')->where('action', 'privacy.exported')->count());
    expect($logged)->toBe(1);
});

it('il commercialista non scarica il fascicolo, che contiene i certificati medici', function (): void {
    $user = $this->createUser('commercialista@example.com', twoFactor: true);
    $this->addOperator($this->org, $user, OrgRole::Accountant);

    $this->actingAs($user)->get("/gestionale/soci/{$this->anna}/dati-personali.json")->assertForbidden();
});
