<?php

declare(strict_types=1);

use App\Modules\Attivita\Contracts\ActivityError;
use App\Modules\Attivita\Models\Enrollment;
use App\Modules\Attivita\Models\EnrollmentRequest;
use App\Modules\Attivita\Payments\ActivityDues;
use App\Modules\Attivita\Services\ActivityService;
use App\Modules\Attivita\Services\CourseRequestService;
use App\Modules\Attivita\Services\GroupBookingNotification;
use App\Modules\Contabilita\Models\Account;
use App\Modules\Soci\Models\Person;
use App\Modules\Soci\Services\MembershipService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;

// Iscrizione ai corsi per più persone dall'area soci (dal plugin: course_group, enroll_request, approve_group, do_course_leave).
// Chi iscrive un altro socio adulto ne paga il primo mese, poi paga la persona. Dati inventati.

beforeEach(function (): void {
    $this->travelTo(new DateTimeImmutable('2026-03-18 10:00:00'));
    Notification::fake();
    $this->org = $this->createOrg('Polisportiva Alfa');
    [$this->anna, $this->bruno, $this->course] = $this->orgContext()->run($this->org->id, function (): array {
        $cash = Account::query()->sole()->id;
        $anna = Person::create(['first_name' => 'Anna', 'last_name' => 'Rossi', 'email' => 'anna@example.com', 'card_number' => '11', 'birth_date' => '1980-01-01']);
        $bruno = Person::create(['first_name' => 'Bruno', 'last_name' => 'Neri', 'email' => 'bruno@example.com', 'card_number' => '22', 'birth_date' => '1975-05-05']);
        app(MembershipService::class)->renewWithPayment($anna->id, $cash, 3000);
        app(MembershipService::class)->renewWithPayment($bruno->id, $cash, 3000);
        $course = app(ActivityService::class)->save(null, ['name' => 'Yoga', 'kind' => 'course', 'social_year' => app(MembershipService::class)->socialYearLabel(),
            'billing' => 'monthly', 'fee_cents' => 4000, 'guest_fee_cents' => 5000, 'weekdays' => [1, 3], 'first_month' => 'full']);

        return [$anna, $bruno, $course->id];
    });
});

function courseSel(array $over = []): array
{
    return $over + ['me' => true, 'people' => [], 'new_guests' => [], 'others' => []];
}

it('la richiesta per sé, un ospite nuovo e un altro socio arriva alla segreteria come gruppo, e nessuno è ancora iscritto', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $svc = app(CourseRequestService::class);
        $n = $svc->request($this->course, $this->anna->id, courseSel([
            'new_guests' => [['first' => 'Gino', 'last' => 'Verdi', 'phone' => '333 1234567', 'email' => '']],
            'others' => [['last' => 'neri', 'card' => '22']],
        ]), '10.0.1.1');

        expect($n)->toBe(3)
            ->and(EnrollmentRequest::query()->where('status', 'waiting')->count())->toBe(3)
            ->and(EnrollmentRequest::query()->distinct()->pluck('group_key')->all())->toHaveCount(1)
            ->and(EnrollmentRequest::query()->where('person_id', $this->bruno->id)->value('booked_by'))->toBe($this->anna->id)
            ->and(Enrollment::query()->count())->toBe(0);

        $waiting = $svc->waiting($this->course);
        expect($waiting)->toHaveCount(3)->and($waiting[0]['group_size'])->toBe(3);
        $states = collect($svc->courses($this->anna->id)[0]['people'])->keyBy('name');
        expect($states['Io']['state'])->toBe('waiting');

        // Già in attesa: per sé si dice il motivo, per l'altro socio la frase unica.
        expect(fn () => $svc->request($this->course, $this->anna->id, courseSel(), '10.0.1.1'))->toThrow(ActivityError::class, 'c\'è già una richiesta')
            ->and(fn () => $svc->request($this->course, $this->anna->id, courseSel(['me' => false, 'others' => [['last' => 'Neri', 'card' => '22']]]), '10.0.1.1'))
            ->toThrow(ActivityError::class, CourseRequestService::OTHER_FAIL);
    });
});

it('«Approva tutte»: tutti iscritti dal mese corrente; il primo mese dell\'altro socio lo paga chi l\'ha iscritto', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $svc = app(CourseRequestService::class);
        $svc->request($this->course, $this->anna->id, courseSel(['others' => [['last' => 'Neri', 'card' => '22']]]), '10.0.1.2');
        $group = EnrollmentRequest::query()->value('group_key');

        expect($svc->approveGroup($this->course, (string) $group, null))->toBe('Approvate 2 richieste su 2.');
        $e = Enrollment::query()->where('person_id', $this->bruno->id)->sole();
        expect($e->start_month)->toBe('2026-03')->and($e->paid_by)->toBe($this->anna->id)->and($e->paid_by_until)->toBe('2026-03')
            ->and(Enrollment::query()->where('person_id', $this->anna->id)->value('paid_by'))->toBeNull();

        Notification::assertSentOnDemand(GroupBookingNotification::class, fn (GroupBookingNotification $n, array $c, object $to): bool => $to->routes['mail'] === 'bruno@example.com' && $n->subject === 'Sei iscritto al corso: Yoga');
        Notification::assertSentOnDemand(GroupBookingNotification::class, fn (GroupBookingNotification $n, array $c, object $to): bool => $to->routes['mail'] === 'anna@example.com' && $n->subject === 'Iscrizione approvata: Yoga'
            && str_contains($n->lines[0], 'Bruno Neri, socio con tessera n. 22'));

        // Il mese di marzo di Bruno è tra i dovuti di Anna, con nome e tessera; non tra quelli di Bruno.
        $annaDues = collect(app(ActivityDues::class)->dues([$this->anna->id]));
        $forBruno = $annaDues->first(fn (array $d): bool => str_contains($d['label'], 'socio con tessera n. 22'));
        expect($forBruno)->not->toBeNull()
            ->and($forBruno['person_id'])->toBe($this->anna->id)
            ->and($forBruno['key'])->toBe('m:'.$this->course.':'.$this->bruno->id.':2026-03')
            ->and(collect(app(ActivityDues::class)->dues([$this->bruno->id]))->pluck('key')->all())->not->toContain('m:'.$this->course.':'.$this->bruno->id.':2026-03');

        // Incasso: resta di Bruno (conta per il suo mese), la ricevuta è di Anna, con «per socio con tessera n. 22».
        app(ActivityDues::class)->settle($forBruno['key'], 4000, Account::query()->sole()->id, '2026-03-18', 'cash');
        $tx = DB::table('app.transactions')->where('activity_id', $this->course)->sole();
        expect($tx->person_id)->toBe($this->bruno->id)->and($tx->payer_person_id)->toBe($this->anna->id)
            ->and($tx->description)->toContain('per socio con tessera n. 22')
            ->and(DB::table('app.receipts')->where('id', $tx->receipt_id)->value('payer_person_id'))->toBe($this->anna->id);
        $status = collect(app(ActivityService::class)->status(app(ActivityService::class)->find($this->course)))->firstWhere('person_id', $this->bruno->id);
        expect(collect($status['summary']['months'])->firstWhere('month', '2026-03')['missing'])->toBe(0);
    });
});

it('l\'altro socio si ritira: resta fino a fine mese, poi non deve nulla; chi l\'ha iscritto è avvisato', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $svc = app(CourseRequestService::class);
        $svc->request($this->course, $this->anna->id, courseSel(['me' => false, 'others' => [['last' => 'Neri', 'card' => '22']]]), '10.0.1.3');
        $svc->approve($this->course, (string) EnrollmentRequest::query()->value('id'), null);
        expect($svc->enrolledByOthers($this->bruno->id)[0]['month'])->toBe('marzo 2026')
            ->and($svc->paidForOthers($this->anna->id)[0]['who'])->toBe('Bruno Neri, socio con tessera n. 22');

        expect($svc->withdraw($this->course, $this->bruno->id))->toBe('Fatto: resti iscritto fino a marzo 2026, poi non devi più nulla.')
            ->and(Enrollment::query()->where('person_id', $this->bruno->id)->value('end_month'))->toBe('2026-03');
        Notification::assertSentOnDemand(GroupBookingNotification::class, fn (GroupBookingNotification $n, array $c, object $to): bool => $to->routes['mail'] === 'anna@example.com' && $n->subject === 'Ritiro dal corso: Yoga');

        // Ritirarsi vale solo per chi è stato iscritto da un altro socio.
        expect(fn () => $svc->withdraw($this->course, $this->anna->id))->toThrow(ActivityError::class, 'Per ritirarti da questo corso scrivi alla segreteria.');
    });
});

it('la segreteria rifiuta: chi ha fatto la richiesta è avvisato e nessuno è iscritto', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $svc = app(CourseRequestService::class);
        $svc->request($this->course, $this->anna->id, courseSel(['me' => false, 'others' => [['last' => 'Neri', 'card' => '22']]]), '10.0.1.4');
        expect($svc->reject($this->course, (string) EnrollmentRequest::query()->value('id'), null))->toBe('Richiesta rifiutata: chi l\'ha fatta è stato avvisato.')
            ->and(Enrollment::query()->count())->toBe(0)
            ->and(EnrollmentRequest::query()->value('status'))->toBe('rejected');
        Notification::assertSentOnDemand(GroupBookingNotification::class, fn (GroupBookingNotification $n, array $c, object $to): bool => $to->routes['mail'] === 'anna@example.com'
            && str_contains($n->lines[0], 'non è stata accolta'));
    });
});

it('controlli: almeno una persona, al massimo 10, corso non disponibile, altro socio sbagliato con la frase unica', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $svc = app(CourseRequestService::class);
        expect(fn () => $svc->request($this->course, $this->anna->id, courseSel(['me' => false]), '10.0.1.5'))->toThrow(ActivityError::class, 'Scegli almeno una persona da iscrivere.')
            ->and(fn () => $svc->request($this->course, $this->anna->id, courseSel(['others' => array_fill(0, 10, ['last' => 'X', 'card' => '1'])]), '10.0.1.5'))->toThrow(ActivityError::class, 'al massimo 10 persone')
            ->and(fn () => $svc->request((string) Str::uuid(), $this->anna->id, courseSel(), '10.0.1.5'))->toThrow(ActivityError::class, 'Corso non disponibile.')
            ->and(fn () => $svc->request($this->course, $this->anna->id, courseSel(['others' => [['last' => 'Bianchi', 'card' => '22']]]), '10.0.1.5'))
            ->toThrow(ActivityError::class, CourseRequestService::OTHER_FAIL)
            ->and(EnrollmentRequest::query()->count())->toBe(0);
    });
});
