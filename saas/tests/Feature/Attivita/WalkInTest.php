<?php

declare(strict_types=1);

use App\Modules\Attivita\Contracts\ActivityError;
use App\Modules\Attivita\Services\ActivityService;
use App\Modules\Attivita\Services\EntryService;
use App\Modules\Attivita\Services\SessionService;
use App\Modules\Contabilita\Models\Account;
use App\Modules\Soci\Models\Person;
use Illuminate\Support\Facades\DB;

// Ingresso sul posto: prenota, incassa e registra l'ingresso in un colpo solo. Dati inventati, data fissa.
beforeEach(function (): void {
    $this->travelTo(new DateTimeImmutable('2026-05-13 19:30:00'));
    $this->org = $this->createOrg('Polisportiva Alfa');
});

function walkInSession(string $day, ?int $capacity): array
{
    $a = app(ActivityService::class)->save(null, ['name' => 'Cena sociale', 'kind' => 'recurring', 'social_year' => '2026', 'fee_cents' => 1500, 'guest_fee_cents' => 2000]);
    app(SessionService::class)->addDates($a->id, $day, null, false, '20:00', '23:00', null, $capacity);

    return [$a, app(SessionService::class)->sessions($a)[0]['id']];
}

it('prenota, incassa e registra l\'ingresso insieme, e non scrive nulla se i posti sono finiti', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        [$a, $session] = walkInSession('2026-05-13', 1);
        $cash = Account::query()->sole()->id;
        $anna = Person::create(['first_name' => 'Anna', 'last_name' => 'Rossi']);
        $gino = Person::create(['first_name' => 'Gino', 'last_name' => 'Bianchi']);
        $entries = app(EntryService::class);

        expect($entries->todaySessions())->toHaveCount(1)->and($entries->todaySessions()[0]['free'])->toBe(1);

        $r = $entries->walkIn($session, $anna->id, $cash, null);
        expect($r['paid'])->toBe(1500)->and($r['receipt'])->not->toBeNull()
            ->and(DB::table('app.attendance')->where('activity_id', $a->id)->where('person_id', $anna->id)->where('present', true)->exists())->toBeTrue()
            ->and($entries->todaySessions()[0]['free'])->toBe(0);

        expect(fn () => $entries->walkIn($session, $gino->id, $cash, null))->toThrow(ActivityError::class, 'Posti esauriti');
        expect(DB::table('app.session_bookings')->where('person_id', $gino->id)->exists())->toBeFalse()
            ->and(DB::table('app.attendance')->where('person_id', $gino->id)->exists())->toBeFalse();
    });
});

it('vale solo nel giorno della data', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        [, $session] = walkInSession('2026-05-20', null);
        $anna = Person::create(['first_name' => 'Anna', 'last_name' => 'Rossi']);

        expect(app(EntryService::class)->todaySessions())->toBe([])
            ->and(fn () => app(EntryService::class)->walkIn($session, $anna->id, Account::query()->sole()->id, null))->toThrow(ActivityError::class, 'solo nel giorno');
    });
});
