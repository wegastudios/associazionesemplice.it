<?php

declare(strict_types=1);

use App\Modules\Attivita\Jobs\SendActivityReminder;
use App\Modules\Attivita\Services\ActivityReminders;
use App\Modules\Attivita\Services\ActivityService;
use App\Modules\Attivita\Services\CourseDueReminders;
use App\Modules\Attivita\Services\GroupBookingNotification;
use App\Modules\Contabilita\Models\Account;
use App\Modules\Core\Contracts\Feature;
use App\Modules\Core\Contracts\Features;
use App\Modules\Core\Contracts\FeatureSetting;
use App\Modules\Core\Contracts\OrgSettings;
use App\Modules\Core\Contracts\ReminderKinds;
use App\Modules\Soci\Models\Person;
use App\Modules\Soci\Services\MembershipService;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;

// Promemoria della mensilità non pagata (come il Reminders::dues del plugin). Dati di prova inventati. Marzo 2026: l'ultima
// lezione del lunedì e mercoledì è lunedì 30.
beforeEach(function (): void {
    $this->travelTo(new DateTimeImmutable('2026-03-16 10:00:00'));
    Notification::fake();
    $this->org = $this->createOrg('Polisportiva Delta');
    [$this->anna, $this->luca, $this->course] = $this->orgContext()->run($this->org->id, function (): array {
        $cash = Account::query()->sole()->id;
        $year = app(MembershipService::class)->socialYearLabel();
        $anna = Person::create(['first_name' => 'Anna', 'last_name' => 'Rossi', 'email' => 'anna@example.com', 'card_number' => '11', 'birth_date' => '1980-01-01']);
        $luca = Person::create(['first_name' => 'Luca', 'last_name' => 'Verdi', 'email' => 'luca@example.com', 'card_number' => '33', 'birth_date' => '1985-02-02']);
        app(MembershipService::class)->renewWithPayment($anna->id, $cash, 3000);
        app(MembershipService::class)->renewWithPayment($luca->id, $cash, 3000);
        $acts = app(ActivityService::class);
        $course = $acts->save(null, ['name' => 'Ceramica', 'kind' => 'course', 'social_year' => $year, 'billing' => 'monthly', 'fee_cents' => 4000, 'weekdays' => [1, 3], 'first_month' => 'full']);
        $acts->enroll($course->id, $anna->id, '2026-03');
        $acts->enroll($course->id, $luca->id, '2026-03');
        $acts->collect($course->id, $luca->id, $cash, '2026-03-16', ['2026-04']); // Luca ha già pagato aprile
        app(OrgSettings::class)->set(ActivityReminders::ENABLED, true);

        return [$anna->id, $luca->id, $course->id];
    });
});

it('resta spento senza l\'interruttore', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        expect(app(CourseDueReminders::class)->enabled())->toBeFalse();
    });
});

it('dopo l\'ultima lezione del mese ricorda la mensilità del mese dopo a chi non l\'ha pagata, una volta sola', function (): void {
    Queue::fake();
    app(Features::class)->set($this->org->id, Feature::CourseDues, FeatureSetting::On, null);
    $this->orgContext()->run($this->org->id, function (): void {
        $reminders = app(CourseDueReminders::class);

        expect($reminders->enabled())->toBeTrue()
            ->and($reminders->run('2026-03-30', false))->toBe(0) // l'ultima lezione è oggi: ancora no
            ->and($reminders->run('2026-03-31', false))->toBe(1)
            ->and($reminders->run('2026-03-31'))->toBe(1)
            ->and($reminders->run('2026-03-31'))->toBe(0);
        // Come nel plugin, l'ente può spegnere solo questo promemoria.
        app(OrgSettings::class)->set(ReminderKinds::key(ReminderKinds::DUES), false);
        expect($reminders->enabled())->toBeFalse();
        app(OrgSettings::class)->set(ReminderKinds::key(ReminderKinds::DUES), true);
        expect($reminders->enabled())->toBeTrue();
    });
    Queue::assertPushed(SendActivityReminder::class, fn (SendActivityReminder $j): bool => $j->personId === $this->anna && $j->kind === 'dues' && $j->ref === $this->course.'|2026-04');
    Queue::assertPushed(SendActivityReminder::class, 1);

    $this->orgContext()->run($this->org->id, function (): void {
        app(ActivityReminders::class)->sendQueued($this->anna, 'dues', $this->course.'|2026-04', '2026-03-31');
    });
    Notification::assertSentOnDemand(GroupBookingNotification::class, fn (GroupBookingNotification $n): bool => $n->subject === 'Rinnovo del corso Ceramica'
        && str_starts_with($n->lines[0], 'il corso «Ceramica» si rinnova all\'inizio di aprile 2026: la mensilità è di ')
        && str_contains($n->lines[2], 'Se hai già pagato, ignora questo messaggio.'));
});

it('non scrive se nel frattempo ha pagato', function (): void {
    Queue::fake();
    app(Features::class)->set($this->org->id, Feature::CourseDues, FeatureSetting::On, null);
    $this->orgContext()->run($this->org->id, function (): void {
        expect(app(CourseDueReminders::class)->run('2026-03-31'))->toBe(1);
        $cash = Account::query()->sole()->id;
        app(ActivityService::class)->collect($this->course, $this->anna, $cash, '2026-03-31', ['2026-04']);
        app(ActivityReminders::class)->sendQueued($this->anna, 'dues', $this->course.'|2026-04', '2026-03-31');
    });
    Notification::assertNothingSent();
});
