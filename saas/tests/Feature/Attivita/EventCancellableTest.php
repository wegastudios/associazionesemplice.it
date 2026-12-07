<?php

declare(strict_types=1);

use App\Modules\Attivita\Contracts\ActivityError;
use App\Modules\Attivita\Contracts\MemberActivities;
use App\Modules\Attivita\Models\ActivitySession;
use App\Modules\Attivita\Rules\CancelPolicy;
use App\Modules\Attivita\Services\ActivityService;
use App\Modules\Attivita\Services\SessionService;
use App\Modules\Contabilita\Models\Account;
use App\Modules\Core\Contracts\OrgSettings;
use App\Modules\Soci\Models\Person;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;

// Eventi «annullabili» (come il plugin, CancelPolicy; decisione del 7/12/2026). Dati di prova inventati; il 4/3/2030 è un lunedì.
beforeEach(function (): void {
    $this->travelTo(new DateTimeImmutable('2030-03-04 10:00:00'));
    Notification::fake();
    Queue::fake();
    $this->org = $this->createOrg('Polisportiva Zeta');
});

it('valuta come il plugin: gratuita fino all\'inizio, a pagamento solo se annullabile ed entro il termine', function (): void {
    $tz = new DateTimeZone('Europe/Rome');
    $now = new DateTimeImmutable('2030-03-04 10:00:00', $tz);

    expect(CancelPolicy::evaluate(0, false, null, '2030-03-04', '18:00', $now)['reason'])->toBe(CancelPolicy::FREE)
        ->and(CancelPolicy::evaluate(0, false, null, '2030-03-04', '09:00', $now)['reason'])->toBe(CancelPolicy::STARTED)
        ->and(CancelPolicy::evaluate(0, false, null, '2030-03-04', null, $now)['reason'])->toBe(CancelPolicy::STARTED)
        ->and(CancelPolicy::evaluate(1500, false, null, '2030-03-20', '18:00', $now)['reason'])->toBe(CancelPolicy::NOT_CANCELLABLE)
        ->and(CancelPolicy::evaluate(1500, true, null, '2030-03-06', '10:00', $now)['reason'])->toBe(CancelPolicy::OK)
        ->and(CancelPolicy::evaluate(1500, true, null, '2030-03-06', '09:59', $now)['reason'])->toBe(CancelPolicy::DEADLINE)
        ->and(CancelPolicy::evaluate(1500, true, null, '2030-03-05', '18:00', $now)['reason'])->toBe(CancelPolicy::DEADLINE)
        ->and(CancelPolicy::evaluate(1500, true, '24h', '2030-03-05', '18:00', $now)['reason'])->toBe(CancelPolicy::OK)
        ->and(CancelPolicy::evaluate(1500, true, '7d', '2030-03-10', '18:00', $now)['reason'])->toBe(CancelPolicy::DEADLINE)
        ->and(CancelPolicy::message(CancelPolicy::evaluate(1500, true, '24h', '2030-03-05', '18:00', $now)))->toBe('Puoi annullare o cambiare data fino al 04/03/2030 18:00.');
});

it('l\'opzione si salva con il suo termine; senza opzione il termine non resta', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $acts = app(ActivityService::class);
        $gita = $acts->save(null, ['name' => 'Gita', 'kind' => 'recurring', 'social_year' => '2030', 'fee_cents' => 1500, 'cancellable' => true, 'cancel_policy' => '7d']);
        $senza = $acts->save(null, ['name' => 'Cena', 'kind' => 'recurring', 'social_year' => '2030', 'fee_cents' => 1500, 'cancellable' => false, 'cancel_policy' => '7d']);

        expect([$gita->cancellable, $gita->cancel_policy])->toBe([true, '7d'])
            ->and([$senza->cancellable, $senza->cancel_policy])->toBe([false, null]);
    });
});

it('in un evento annullabile il socio annulla o sposta da solo entro il termine, anche se ha pagato', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $svc = app(SessionService::class);
        $member = app(MemberActivities::class);
        $gita = app(ActivityService::class)->save(null, ['name' => 'Gita al lago', 'kind' => 'recurring', 'social_year' => '2030', 'fee_cents' => 1500, 'cancellable' => true, 'cancel_policy' => '48h']);
        $svc->addDates($gita->id, '2030-03-11', '2030-03-18', true, '08:00', '19:00', null, 10);
        $d = ActivitySession::query()->where('activity_id', $gita->id)->orderBy('session_date')->pluck('id')->all();
        $anna = Person::create(['first_name' => 'Anna', 'last_name' => 'Rossi'])->id;
        $luigi = Person::create(['first_name' => 'Luigi', 'last_name' => 'Bianchi'])->id;
        $a = $svc->book($d[0], $anna);
        $l = $svc->book($d[0], $luigi);
        $svc->collect($a->id, Account::query()->sole()->id, '2030-03-04', null, null);

        $event = collect($member->upcoming($anna))->firstWhere('booking_id', $a->id);
        expect($event['cancellable'])->toBeTrue()
            ->and($event['cancel_note'])->toBe('Puoi annullare o cambiare data fino al 09/03/2030 08:00.')
            ->and(array_column($event['moves'], 'id'))->toBe([$d[1]])
            ->and($member->move($l->id, $luigi, $d[1]))->toBe([])
            ->and($member->cancel($a->id, $anna))->toBe([]);

        // Oltre il termine resta la segreteria.
        $this->travelTo(new DateTimeImmutable('2030-03-16 12:00:00'));
        expect(fn () => $member->cancel($l->id, $luigi))->toThrow(ActivityError::class, 'Il termine per annullare o cambiare data è scaduto (16/03/2030 08:00)');
    });
});

it('senza un termine proprio vale il predefinito dell\'associazione, di partenza 48 ore', function (): void {
    expect(CancelPolicy::orgDefault(null))->toBe('48h')->and(CancelPolicy::orgDefault('3d'))->toBe('48h')->and(CancelPolicy::orgDefault('7d'))->toBe('7d');

    $this->orgContext()->run($this->org->id, function (): void {
        $svc = app(SessionService::class);
        $member = app(MemberActivities::class);
        $gita = app(ActivityService::class)->save(null, ['name' => 'Gita in montagna', 'kind' => 'recurring', 'social_year' => '2030', 'fee_cents' => 1500, 'cancellable' => true]);
        $svc->addDates($gita->id, '2030-03-06', '2030-03-06', true, '08:00', '19:00', null, 10);
        $d = ActivitySession::query()->where('activity_id', $gita->id)->value('id');
        $anna = Person::create(['first_name' => 'Anna', 'last_name' => 'Rossi'])->id;
        $a = $svc->book($d, $anna);

        // Mancano 46 ore: con le 48 ore di partenza il termine è scaduto, con le 24 ore dell'associazione no.
        expect(collect($member->upcoming($anna))->firstWhere('booking_id', $a->id)['cancellable'])->toBeFalse();
        app(OrgSettings::class)->set(CancelPolicy::SETTING, '24h');
        expect(collect($member->upcoming($anna))->firstWhere('booking_id', $a->id)['cancel_note'])->toBe('Puoi annullare o cambiare data fino al 05/03/2030 08:00.');
    });
});
