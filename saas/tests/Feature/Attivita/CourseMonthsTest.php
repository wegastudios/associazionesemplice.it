<?php

declare(strict_types=1);

use App\Modules\Attivita\Contracts\ActivityError;
use App\Modules\Attivita\Payments\ActivityDues;
use App\Modules\Attivita\Services\ActivityService;
use App\Modules\Attivita\Services\CourseMonths;
use App\Modules\Attivita\Services\LessonExceptionService;
use App\Modules\Contabilita\Models\Account;
use App\Modules\Core\Contracts\OrgRole;
use App\Modules\Soci\Models\Person;
use App\Modules\Soci\Services\MembershipService;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;

// Corsi a lezioni effettive (passo C4, dal plugin CourseMonths). Lunedì e mercoledì, 10,00 € a lezione. Dati inventati.

beforeEach(function (): void {
    $this->travelTo(new DateTimeImmutable('2026-03-02 09:00:00'));
    $this->org = $this->createOrg('Circolo Theta');
    [$this->yoga, $this->anna] = $this->orgContext()->run($this->org->id, function (): array {
        $yoga = app(ActivityService::class)->save(null, ['name' => 'Yoga', 'kind' => 'course', 'social_year' => app(MembershipService::class)->socialYearLabel(),
            'billing' => 'lessons', 'fee_cents' => 1000, 'weekdays' => [1, 3]]);
        $anna = Person::create(['first_name' => 'Anna', 'last_name' => 'Verdi', 'email' => 'anna@example.com']);
        app(ActivityService::class)->enroll($yoga->id, $anna->id, '2026-03');

        return [$yoga, $anna];
    });
});

function annaMarch(object $test): array
{
    $status = collect(app(ActivityService::class)->status($test->yoga->fresh()))->firstWhere('person_id', $test->anna->id);

    return collect($status['summary']['months'])->firstWhere('month', '2026-03') ?? [];
}

it('il dovuto del mese è prezzo di una lezione × lezioni del mese, e il mese si fissa alla lettura dal giorno 1', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        expect(annaMarch($this)['due'])->toBe(9000)
            ->and(app(CourseMonths::class)->fixed($this->yoga->fresh(), '2026-03'))->toHaveCount(9)
            ->and(DB::table('app.course_month_dues')->where('month', '2026-03')->value('due_cents'))->toBe(9000);
    });
});

it('a mese fissato la lezione annullata esce dal dovuto; «Ricalcola» rifà il mese senza contarla due volte, finché nessuno ha versato', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        annaMarch($this);
        app(LessonExceptionService::class)->cancel($this->yoga->id, '2026-03-11', false, null, false, null);
        expect(annaMarch($this)['due'])->toBe(8000)
            ->and(app(CourseMonths::class)->recalc($this->yoga->fresh(), '2026-03'))->toBe(8)
            ->and(annaMarch($this)['due'])->toBe(8000)
            ->and(DB::table('app.lesson_credits')->count())->toBe(0);

        app(ActivityService::class)->collect($this->yoga->id, $this->anna->id, Account::query()->sole()->id, '2026-03-02', ['2026-03'], 8000);
        expect(fn () => app(CourseMonths::class)->recalc($this->yoga->fresh(), '2026-03'))->toThrow(ActivityError::class, 'Qualcuno ha già versato per questo mese');
    });
});

it('il mese dopo non è fissato: segue il calendario di adesso', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $cm = app(CourseMonths::class);
        expect($cm->fixed($this->yoga->fresh(), '2026-04'))->toBeNull()->and(count($cm->live($this->yoga->fresh(), '2026-04')))->toBe(9);
        app(LessonExceptionService::class)->cancel($this->yoga->id, '2026-04-01', false, null, false, null);
        expect(count($cm->live($this->yoga->fresh(), '2026-04')))->toBe(8);
    });
});

it('servono i giorni delle lezioni, e con incassi il modo di pagare non cambia', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $base = ['name' => 'Yoga', 'kind' => 'course', 'social_year' => app(MembershipService::class)->socialYearLabel(), 'fee_cents' => 1000];
        expect(fn () => app(ActivityService::class)->save(null, $base + ['billing' => 'lessons', 'weekdays' => []]))->toThrow(ActivityError::class, 'servono i giorni delle lezioni');

        app(ActivityService::class)->collect($this->yoga->id, $this->anna->id, Account::query()->sole()->id, '2026-03-02', ['2026-03'], 1000);
        expect(fn () => app(ActivityService::class)->save($this->yoga->id, $base + ['billing' => 'monthly', 'weekdays' => [1, 3]]))->toThrow(ActivityError::class, 'Ci sono già incassi su questo corso');
        expect(DB::table('app.activities')->where('id', $this->yoga->id)->value('billing'))->toBe('lessons');
    });
});

it('nei dovuti il mese di un corso a lezioni dice quante lezioni', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $label = collect(app(ActivityDues::class)->dues([$this->anna->id]))->firstWhere('key', 'm:'.$this->yoga->id.':'.$this->anna->id.':2026-03')['label'] ?? '';
        expect($label)->toContain('marzo 2026 (9 lezioni)');
    });
});

it('dal giorno 1 il mese in corso risulta fissato anche senza incassi', function (): void {
    $pilates = $this->orgContext()->run($this->org->id, fn () => app(ActivityService::class)->save(null, ['name' => 'Pilates', 'kind' => 'course',
        'social_year' => app(MembershipService::class)->socialYearLabel(), 'billing' => 'lessons', 'fee_cents' => 1000, 'weekdays' => [2, 4]]));
    $op = $this->createUser('op@example.com', twoFactor: true);
    $this->addOperator($this->org, $op, OrgRole::Owner);

    $this->actingAs($op)->get("/gestionale/attivita/{$pilates->id}")->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('activity.months_card.0.month', '2026-03')->where('activity.months_card.0.fixed', true));
});

it('senza importo si incassa quanto manca nel mese, non il prezzo di una lezione', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        app(ActivityService::class)->collect($this->yoga->id, $this->anna->id, Account::query()->sole()->id, '2026-03-02', ['2026-03'], null);
        expect(annaMarch($this)['paid'])->toBe(annaMarch($this)['due'])->and(annaMarch($this)['due'])->toBeGreaterThan(1000);
    });
});
