<?php

declare(strict_types=1);

use App\Modules\Attivita\Models\ActivitySession;
use App\Modules\Attivita\Services\ActivityService;
use App\Modules\Attivita\Services\SessionService;
use App\Modules\Contabilita\Models\Account;
use App\Modules\Core\Contracts\OrgRole;
use App\Modules\Soci\Models\Person;
use App\Modules\Soci\Services\MembershipService;
use Inertia\Testing\AssertableInertia as Assert;

// Storico nella scheda della persona (come il PeoplePage del plugin): corsi con i mesi, date prenotate, ricevute. Dati inventati.
it('la scheda mostra corsi con i pagamenti, prenotazioni e ricevute della persona', function (): void {
    $this->travelTo(new DateTimeImmutable('2026-03-16 10:00:00'));
    $org = $this->createOrg('Polisportiva Epsilon');
    $user = $this->createUser('storico@example.com', twoFactor: true);
    $this->addOperator($org, $user, OrgRole::Operator);
    $anna = $this->orgContext()->run($org->id, function (): string {
        $cash = Account::query()->sole()->id;
        $year = app(MembershipService::class)->socialYearLabel();
        $anna = Person::create(['first_name' => 'Anna', 'last_name' => 'Rossi', 'email' => 'anna@example.com', 'card_number' => '11', 'birth_date' => '1980-01-01']);
        app(MembershipService::class)->renewWithPayment($anna->id, $cash, 3000);
        $acts = app(ActivityService::class);
        $course = $acts->save(null, ['name' => 'Ceramica', 'kind' => 'course', 'social_year' => $year, 'billing' => 'monthly', 'fee_cents' => 4000, 'weekdays' => [1, 3], 'first_month' => 'full']);
        $acts->enroll($course->id, $anna->id, '2026-03');
        $acts->collect($course->id, $anna->id, $cash, '2026-03-16', ['2026-03']);
        $event = $acts->save(null, ['name' => 'Gita al lago', 'kind' => 'recurring', 'social_year' => $year, 'fee_cents' => 0]);
        app(SessionService::class)->addDates($event->id, '2026-03-28', null, false, '09:00', '18:00', 'Lago', 20);
        app(SessionService::class)->book(ActivitySession::query()->where('activity_id', $event->id)->sole()->id, $anna->id);

        return $anna->id;
    });

    $this->actingAs($user)->get("/gestionale/soci/{$anna}")->assertOk()->assertInertia(fn (Assert $page) => $page->component('Soci/Scheda')
        ->where('person.history.courses.0.name', 'Ceramica')
        ->where('person.history.courses.0.paid', 4000)
        ->where('person.history.courses.0.months.0.month', 'marzo 2026')
        ->where('person.history.courses.0.months.0.state', 'pagato')
        ->where('person.history.bookings.0.name', 'Gita al lago')
        ->where('person.history.bookings.0.date', '28/03/2026')
        ->where('person.history.bookings.0.state', 'prenotato')
        ->has('person.receipts', 2));
});
