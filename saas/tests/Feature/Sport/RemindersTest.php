<?php

declare(strict_types=1);

use App\Modules\Core\Contracts\OrgRole;
use App\Modules\Core\Contracts\OrgSettings;
use App\Modules\Soci\Models\Person;
use App\Modules\Sport\Jobs\SendCardReminder;
use App\Modules\Sport\Services\ReminderService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;

// Promemoria email di scadenza di affiliazioni e tessere (add-on Sport). Dati inventati.

beforeEach(function (): void {
    config(['saas.sport.enabled' => true]);
    $this->alfa = $this->createOrg('Polisportiva Alfa');
    $this->anna = $this->createUser('anna@example.com', twoFactor: true);
    $this->addOperator($this->alfa, $this->anna, OrgRole::Owner);
    workPackages([$this->alfa->id => ['sport']]);
});

it('si accende e si spegne dalla pagina delle affiliazioni', function (): void {
    $this->actingAs($this->anna)->get('/gestionale/sport/affiliazioni')->assertInertia(fn (Assert $page) => $page->where('reminders', false));
    $this->actingAs($this->anna)->post('/gestionale/sport/promemoria', ['on' => 1])->assertRedirect();
    $this->actingAs($this->anna)->get('/gestionale/sport/affiliazioni')->assertInertia(fn (Assert $page) => $page->where('reminders', true));
    $this->actingAs($this->anna)->post('/gestionale/sport/promemoria', ['on' => 0])->assertRedirect();
    $this->actingAs($this->anna)->get('/gestionale/sport/affiliazioni')->assertInertia(fn (Assert $page) => $page->where('reminders', false));
});

it('spento di partenza non manda nulla, acceso manda una volta sola per scadenza', function (): void {
    $this->actingAs($this->anna)->post('/gestionale/sport/affiliazioni', ['body' => 'uisp', 'code' => 'UI-1', 'season' => '2025/26', 'expires_on' => '2026-06-20'])->assertRedirect();
    $this->orgContext()->run($this->alfa->id, function (): void {
        app(OrgSettings::class)->set('ente.email', 'segreteria@alfa.example');
        $service = app(ReminderService::class);
        expect($service->run('2026-06-10'))->toBe(0);          // spento
        $service->setEnabled(true);
        expect($service->run('2026-06-10'))->toBe(1)           // in scadenza: una voce
            ->and($service->run('2026-06-11'))->toBe(0)        // già segnalata
            ->and($service->run('2026-06-25'))->toBe(1)        // scaduta da poco: avviso nuovo
            ->and($service->run('2026-06-26'))->toBe(0)
            ->and($service->run('2026-12-01'))->toBe(0);       // scaduta da troppo: niente
    });
});

it('senza email della segreteria non parte nulla', function (): void {
    $this->actingAs($this->anna)->post('/gestionale/sport/affiliazioni', ['body' => 'uisp', 'code' => 'UI-1', 'season' => '2025/26', 'expires_on' => '2026-06-20'])->assertRedirect();
    $this->orgContext()->run($this->alfa->id, function (): void {
        $service = app(ReminderService::class);
        $service->setEnabled(true);
        expect($service->run('2026-06-10'))->toBe(0);
    });
});

it('scrive anche al socio per la sua tessera, una volta sola, anche senza email della segreteria', function (): void {
    Queue::fake();
    $person = $this->orgContext()->run($this->alfa->id, fn (): string => Person::create(['type' => 'founder', 'first_name' => 'Franca', 'last_name' => 'Fondi', 'email' => 'franca@example.com'])->id);
    $nomail = $this->orgContext()->run($this->alfa->id, fn (): string => Person::create(['type' => 'founder', 'first_name' => 'Nino', 'last_name' => 'Senza'])->id);
    foreach ([$person, $nomail] as $i => $id) {
        $this->actingAs($this->anna)->post('/gestionale/sport/tessere', ['person_id' => $id, 'body' => 'uisp', 'season' => '2025/26', 'card_number' => 'T-'.$i, 'expires_on' => '2026-06-20'])->assertRedirect();
    }
    $this->orgContext()->run($this->alfa->id, function () use ($person): void {
        $service = app(ReminderService::class);
        $service->setEnabled(true);
        expect($service->run('2026-06-10'))->toBe(1)       // un solo socio con indirizzo; la segreteria non ha email
            ->and($service->run('2026-06-11'))->toBe(0);   // già avvisato per questa scadenza
        expect(DB::table('app.reminders')->where('person_id', $person)->where('kind', 'card_soon')->count())->toBe(1);
    });
    Queue::assertPushed(SendCardReminder::class, 1);
});
