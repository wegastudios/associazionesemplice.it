<?php

declare(strict_types=1);

use App\Modules\Portale\Contracts\Entitlements;
use App\Modules\Portale\Contracts\OrgEntitlements;
use App\Modules\Risorse\Mail\ResourceMail;
use App\Modules\Risorse\Services\ReservationService;
use App\Modules\Risorse\Services\ResourceMails;
use App\Modules\Risorse\Services\ResourceService;
use App\Modules\Soci\Models\Person;
use Illuminate\Support\Facades\Notification;

// Email delle risorse: promemoria della prenotazione e «si è liberata» (come Resources del plugin). Dati inventati.
beforeEach(function (): void {
    $this->travelTo(new DateTimeImmutable('2026-05-13 08:00:00'));
    config(['saas.resource_mails.enabled' => true]);
    app()->instance(Entitlements::class, new class implements Entitlements
    {
        public function for(string $orgId): OrgEntitlements
        {
            return new OrgEntitlements(1, 'active', null, null, 150, 3, 5, ['resources' => ['hourly' => ['tier' => 2, 'web' => false], 'seasonal' => ['tier' => 5, 'web' => false]]], null);
        }
    });
    $this->org = $this->createOrg('Circolo Mu');
});

it('manda il promemoria una volta sola, alle ore scelte prima della prenotazione', function (): void {
    Notification::fake();
    $this->orgContext()->run($this->org->id, function (): void {
        $court = app(ResourceService::class)->save(null, ['name' => 'Campo 1', 'category' => 'court', 'typology' => 'hourly', 'open_time' => '08:00', 'close_time' => '22:00',
            'slot_minutes' => 60, 'min_slots' => 1, 'max_slots' => 2, 'fee_cents' => 1000, 'remind_hours' => 24]);
        $anna = Person::create(['first_name' => 'Anna', 'last_name' => 'Rossi', 'email' => 'anna@example.org']);
        app(ReservationService::class)->book($court->id, ['person_id' => $anna->id, 'date' => '2026-05-15', 'start' => '18:00', 'units' => 1], null);

        $mails = app(ResourceMails::class);
        expect($mails->sendReminders())->toBe(0); // mancano più di 24 ore
        $this->travelTo(new DateTimeImmutable('2026-05-14 19:00:00'));
        expect($mails->sendReminders(dry: true))->toBe(1)
            ->and($mails->sendReminders())->toBe(1)
            ->and($mails->sendReminders())->toBe(0);
    });
    Notification::assertSentOnDemand(ResourceMail::class, fn (ResourceMail $m): bool => str_starts_with($m->subject, 'Promemoria: Campo 1') && str_contains($m->lines[1], 'Da pagare'));
});

it('quando una risorsa stagionale si libera avvisa il primo della lista d\'attesa', function (): void {
    Notification::fake();
    $this->orgContext()->run($this->org->id, function (): void {
        $berth = app(ResourceService::class)->save(null, ['name' => 'Posto barca 1', 'typology' => 'seasonal', 'category' => 'berth', 'fee_cents' => 90000]);
        $s = app(ReservationService::class);
        $a = Person::create(['first_name' => 'Anna', 'last_name' => 'Rossi']);
        $b = Person::create(['first_name' => 'Bruno', 'last_name' => 'Verdi', 'email' => 'bruno@example.org']);
        $id = $s->book($berth->id, ['person_id' => $a->id, 'date' => '2026-06-01', 'to' => '2026-09-30'], null)[0];
        $s->waitlistJoin($berth->id, $b->id, null);
        $s->cancel($id);
    });
    Notification::assertSentOnDemand(ResourceMail::class, fn (ResourceMail $m): bool => $m->subject === 'Si è liberata: Posto barca 1');
});
