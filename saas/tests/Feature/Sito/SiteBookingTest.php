<?php

declare(strict_types=1);

use App\Modules\Attivita\Contracts\PublicActivities;
use App\Modules\Attivita\Contracts\PublicRequests;
use App\Modules\Portale\Contracts\Entitlements;
use App\Modules\Portale\Contracts\OrgEntitlements;
use App\Modules\Sito\Mail\SiteBookingConfirm;
use App\Modules\Sito\Services\PublishService;
use App\Modules\Sito\Services\SiteService;
use App\Modules\Sito\Spec\Profile;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Notification;

// Richiesta dal sito di chi non è socio: modulo sull'indirizzo dell'applicazione, email di conferma, conferma con un pulsante.
beforeEach(function (): void {
    config(['saas.site.enabled' => true, 'saas.members_domain' => 'associazionesemplice.it']);
    Cache::flush();
    Notification::fake();
    $this->alfa = $this->createOrg('Circolo Alfa');
    app()->forgetScopedInstances();
    app()->instance(Entitlements::class, new readonly class implements Entitlements
    {
        public function for(string $orgId): OrgEntitlements
        {
            return new OrgEntitlements(1, 'active', null, null, 150, 3, 5, ['site' => ['sites' => 1]], null, null, 'media');
        }
    });
    $this->activity = '0f0e0d0c-0000-4000-8000-000000000001';
    app()->instance(PublicActivities::class, new readonly class($this->activity) implements PublicActivities
    {
        public function __construct(private string $id) {}

        public function all(): array
        {
            return [['id' => $this->id, 'name' => 'Festa d\'estate', 'kind' => 'event', 'description' => null, 'location' => null, 'price_cents' => 0, 'guest_price_cents' => 500,
                'weekdays' => [], 'starts_on' => null, 'ends_on' => null, 'has_poster' => false, 'updated_at' => '2027-01-01T10:00:00+00:00',
                'sessions' => [['date' => '2027-06-12', 'start' => '18:30', 'end' => null, 'location' => null, 'free_seats' => 10]]]];
        }

        public function poster(string $activityId): ?array
        {
            return null;
        }

        public function changedSince(DateTimeInterface $since): array
        {
            return [];
        }
    });
    $this->requests = new class implements PublicRequests
    {
        /** @var list<array<string, mixed>> */
        public array $received = [];

        /** @var array<string, mixed> cambi all'apertura, per le prove di corsi e più persone */
        public array $changes = [];

        public function open(string $activityId): array
        {
            return $this->changes + ['open' => true, 'reason' => null, 'kind' => 'event', 'name' => 'Festa d\'estate', 'fee_cents' => 500, 'prepay' => true, 'approval' => false, 'fields' => [],
                'dates' => [['session_id' => 's1', 'date' => '2027-06-12', 'start' => '18:30', 'end' => null, 'free' => 10]]];
        }

        public function request(string $activityId, ?string $sessionId, array $person): string
        {
            $this->received[] = ['session' => $sessionId] + $person;

            return 'token-di-prova-0123456789';
        }

        public function confirm(string $token): string
        {
            return $token === 'token-di-prova-0123456789' ? self::BOOKED : self::INVALID;
        }
    };
    $this->orgContext()->enter($this->alfa->id);
    $this->site = app(SiteService::class)->create('Sito', Profile::Aps, 'alfa-richieste');
    app(PublishService::class)->publish($this->site, 'Circolo Alfa');
    $this->url = "/prenota/alfa-richieste/{$this->activity}";
    $this->form = ['session_id' => 's1', 'first_name' => 'Ada', 'last_name' => 'Rossi', 'email' => 'ada@example.org', 'phone' => '333 1234567', 'privacy' => '1'];
});

it('finché Attività non offre le richieste non c\'è né la pagina né il pulsante', function (): void {
    app()->offsetUnset(PublicRequests::class); // Attività ora le offre: qui si prova il caso senza
    $this->get($this->url)->assertNotFound();
    expect($this->get('http://alfa-richieste.associazionesemplice.it/eventi')->assertOk()->getContent())->not->toContain('/prenota/');
});

it('raccoglie la richiesta, manda l\'email e conferma solo con il pulsante', function (): void {
    app()->instance(PublicRequests::class, $this->requests);

    $this->get($this->url)->assertOk()->assertSee('€ 5,00')->assertSee('bonifico');
    $this->post($this->url, ['privacy' => null] + $this->form)->assertStatus(422);
    $this->post($this->url, $this->form)->assertOk()->assertSee('Controlla la posta');

    expect($this->requests->received)->toHaveCount(1)->and($this->requests->received[0]['session'])->toBe('s1');
    Notification::assertSentOnDemand(SiteBookingConfirm::class, static fn (SiteBookingConfirm $mail, array $channels, AnonymousNotifiable $to): bool => $to->routes['mail'] === 'ada@example.org'
        && str_ends_with($mail->url, '/prenota/alfa-richieste/conferma/token-di-prova-0123456789'));

    $confirm = '/prenota/alfa-richieste/conferma/token-di-prova-0123456789';
    $this->get($confirm)->assertOk()->assertSee('Confermo la richiesta');
    $this->post($confirm)->assertOk()->assertSee('ti aspettiamo');
    $this->post('/prenota/alfa-richieste/conferma/un-altro-token-qualunque')->assertOk()->assertSee('non valido');
});

it('allo stesso indirizzo partono al massimo tre email l\'ora', function (): void {
    app()->instance(PublicRequests::class, $this->requests);

    foreach (range(1, 3) as $i) {
        $this->post($this->url, $this->form)->assertOk();
    }
    $this->post($this->url, $this->form)->assertStatus(429);
});

it('con più posti chiede le altre persone, il tutore e l\'indirizzo; per un corso niente data né 24 ore', function (): void {
    app()->instance(PublicRequests::class, $this->requests);
    $this->requests->changes = ['kind' => 'course', 'dates' => [], 'max_seats' => 3, 'fee_unit' => 'al mese', 'approval' => true, 'slots' => [['key' => 'mar-18', 'label' => 'Martedì 18:00', 'left' => 4]]];

    $this->get($this->url)->assertOk()->assertSee('al mese')->assertSee('Martedì 18:00')->assertSee('companions[1][first_name]', false)
        ->assertDontSee('companions[2]', false)->assertDontSee('24 ore')->assertDontSee('name="session_id"', false)->assertSee('genitore o tutore')->assertSee('altri adulti indicati')->assertSee('name="birth_place"', false)->assertDontSee('name="adults_ok" value="1" checked', false);

    $body = ['session_id' => null, 'slot' => 'mar-18', 'guardian_ok' => '1', 'adults_ok' => '1', 'city' => 'Roma', 'birth_place' => 'Lecce', 'companions' => [
        ['first_name' => 'Lia', 'last_name' => 'Rossi', 'birth_date' => '2015-04-02', 'tax_code' => 'RSSLIA15D42H501X'],
        ['first_name' => '', 'last_name' => '', 'birth_date' => '', 'tax_code' => ''],
    ]] + $this->form;
    $this->post($this->url, ['slot' => 'altro'] + $body)->assertStatus(422);
    $this->post($this->url, ['companions' => [['first_name' => 'Solo nome']]] + $body)->assertStatus(422)->assertSee('nome, cognome, data di nascita e codice fiscale');
    $this->post($this->url, $body)->assertOk()->assertSee('Controlla la posta');

    $sent = $this->requests->received[0];
    expect($this->requests->received)->toHaveCount(1)
        ->and($sent['session'])->toBeNull()->and($sent['slot'])->toBe('mar-18')->and($sent['guardian_ok'])->toBeTrue()->and($sent['adults_ok'])->toBeTrue()->and($sent['city'])->toBe('Roma')->and($sent['birth_place'])->toBe('Lecce')->and($sent['address'])->toBeNull()
        ->and($sent['companions'])->toHaveCount(1)->and($sent['companions'][0]['first_name'])->toBe('Lia')->and($sent['ip'])->toBeString();
});
