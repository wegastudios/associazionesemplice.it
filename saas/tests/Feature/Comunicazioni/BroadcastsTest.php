<?php

declare(strict_types=1);

use App\Modules\Comunicazioni\Contracts\BroadcastError;
use App\Modules\Comunicazioni\Jobs\SendBroadcastEmail;
use App\Modules\Comunicazioni\Mail\BroadcastMail;
use App\Modules\Comunicazioni\Models\Broadcast;
use App\Modules\Comunicazioni\Services\BroadcastService;
use App\Modules\Core\Contracts\FiscalYearCalendar;
use App\Modules\Core\Contracts\OrgSettings;
use App\Modules\Soci\Models\Person;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;

// Dati di prova inventati. Casi portati da Broadcasts del plugin: una email per persona, senza doppioni di indirizzo,
// invii manuali fermi senza i contatti della segreteria, 20 al giorno, testo e destinatari cancellati a fine conservazione (nel plugin i destinatari restano 24).
beforeEach(function (): void {
    $this->org = $this->createOrg('Polisportiva Alfa');
});

function withContacts(bool $on = true): void
{
    $s = app(OrgSettings::class);
    $s->set('ente.email', $on ? 'segreteria@alfa.example' : null);
    $s->set('ente.phone', $on ? '06 1234567' : null);
}

it('crea la comunicazione con una email per persona, senza doppioni né chi non ha l\'indirizzo', function (): void {
    Queue::fake();
    $this->orgContext()->run($this->org->id, function (): void {
        withContacts();
        $anna = Person::create(['first_name' => 'Anna', 'last_name' => 'Rossi', 'email' => 'anna@example.test']);
        Person::create(['first_name' => 'Annetta', 'last_name' => 'Rossi', 'email' => 'ANNA@example.test']); // stesso indirizzo
        Person::create(['first_name' => 'Gino', 'last_name' => 'Bianchi']); // senza email
        $s = app(BroadcastService::class);

        $id = $s->create("Assemblea\ndel 12", 'Ciao {nome}, ti aspettiamo.', 'all');
        $b = Broadcast::query()->findOrFail($id);

        expect($b->subject)->toBe('Assemblea del 12')
            ->and($b->total)->toBe(1)
            ->and($b->no_email)->toBe(1)
            ->and($b->status)->toBe('sending')
            ->and(DB::table('app.broadcast_recipients')->where('broadcast_id', $id)->pluck('person_id')->all())->toBe([$anna->id]);
        Queue::assertPushed(SendBroadcastEmail::class, 1);
    });
});

it('manda la email personalizzata, segna chi l\'ha ricevuta e chiude la comunicazione', function (): void {
    Queue::fake();
    Mail::fake();
    $this->orgContext()->run($this->org->id, function (): void {
        withContacts();
        $anna = Person::create(['first_name' => 'Anna', 'last_name' => 'Rossi', 'email' => 'anna@example.test']);
        $s = app(BroadcastService::class);
        $id = $s->create('Avviso', 'Ciao {nome}, da {associazione}.', 'all');

        $s->sendOne($id, $anna->id);
        $s->sendOne($id, $anna->id); // un secondo lavoro per la stessa persona non manda due volte

        Mail::assertSent(BroadcastMail::class, 1);
        Mail::assertSent(BroadcastMail::class, static fn (BroadcastMail $m): bool => $m->hasTo('anna@example.test') && $m->text === 'Ciao Anna, da Polisportiva Alfa.' && $m->subjectLine === 'Avviso');
        $b = Broadcast::query()->findOrFail($id);
        expect($b->sent)->toBe(1)->and($b->status)->toBe('done')->and($b->finished_at)->not->toBeNull();
        expect($s->recipientsOf($id))->toBe([['person_id' => $anna->id, 'name' => 'Anna Rossi', 'status' => 'sent', 'error' => null]]);
    });
});

it('segna non partita la email che la coda non riesce a mandare e la rimette in coda su richiesta', function (): void {
    Queue::fake();
    $this->orgContext()->run($this->org->id, function (): void {
        withContacts();
        $anna = Person::create(['first_name' => 'Anna', 'last_name' => 'Rossi', 'email' => 'anna@example.test']);
        $s = app(BroadcastService::class);
        $id = $s->create('Avviso', 'Ciao', 'all');

        $s->markFailed($id, $anna->id);
        $b = Broadcast::query()->findOrFail($id);
        expect($b->failed)->toBe(1)->and($b->status)->toBe('done');

        expect($s->retryFailed($id))->toBe(1)
            ->and(Broadcast::query()->findOrFail($id)->status)->toBe('sending')
            ->and(Broadcast::query()->findOrFail($id)->failed)->toBe(0);
        Queue::assertPushed(SendBroadcastEmail::class, 2);
    });
});

it('senza i contatti della segreteria non parte nessun invio manuale', function (): void {
    Queue::fake();
    Mail::fake();
    $this->orgContext()->run($this->org->id, function (): void {
        withContacts(false);
        Person::create(['first_name' => 'Anna', 'last_name' => 'Rossi', 'email' => 'anna@example.test']);
        $s = app(BroadcastService::class);

        expect(fn () => $s->create('Avviso', 'Ciao', 'all'))->toThrow(BroadcastError::class, 'email e telefono della segreteria')
            ->and(fn () => $s->sendTest('Avviso', 'Ciao', 'io@example.test'))->toThrow(BroadcastError::class);
        Queue::assertNothingPushed();
        Mail::assertNothingSent();
    });
});

it('rifiuta testi vuoti o troppo lunghi, gruppi sbagliati e più di 20 comunicazioni in 24 ore', function (): void {
    Queue::fake();
    $this->orgContext()->run($this->org->id, function (): void {
        withContacts();
        Person::create(['first_name' => 'Anna', 'last_name' => 'Rossi', 'email' => 'anna@example.test']);
        $s = app(BroadcastService::class);

        expect(fn () => $s->create(' ', 'Ciao', 'all'))->toThrow(BroadcastError::class, 'Scrivi l\'oggetto')
            ->and(fn () => $s->create(str_repeat('a', 121), 'Ciao', 'all'))->toThrow(BroadcastError::class, 'troppo lungo')
            ->and(fn () => $s->create('Avviso', 'Ciao', 'inventato'))->toThrow(BroadcastError::class, 'non valido')
            ->and(fn () => $s->create('Avviso', 'Ciao', 'enrolled'))->toThrow(BroadcastError::class, 'Scegli il corso');

        for ($i = 0; $i < BroadcastService::MAX_PER_DAY; $i++) {
            $s->create("Avviso {$i}", 'Ciao', 'all');
        }
        expect(fn () => $s->create('Uno di troppo', 'Ciao', 'all'))->toThrow(BroadcastError::class, 'nelle ultime 24 ore');
    });
});

it('cancella i destinatari delle comunicazioni scadute e lascia i totali', function (): void {
    Queue::fake();
    $this->orgContext()->run($this->org->id, function (): void {
        withContacts();
        $anna = Person::create(['first_name' => 'Anna', 'last_name' => 'Rossi', 'email' => 'anna@example.test']);
        $s = app(BroadcastService::class);
        $old = $s->create('Vecchia', 'Ciao', 'all');
        $recent = $s->create('Recente', 'Ciao', 'all');
        $running = $s->create('In corso', 'Ciao', 'all');
        $s->markFailed($old, $anna->id);
        $s->markFailed($recent, $anna->id);
        Broadcast::query()->whereKey($old)->update(['finished_at' => now()->subMonths(25)]);
        Broadcast::query()->whereKey($recent)->update(['finished_at' => now()->subMonths(23)]);
        Broadcast::query()->whereKey($running)->update(['created_at' => now()->subMonths(40)]);

        expect($s->purgeRecipients())->toBe(1)
            ->and(DB::table('app.broadcast_recipients')->where('broadcast_id', $old)->count())->toBe(0)
            ->and(DB::table('app.broadcast_recipients')->where('broadcast_id', $recent)->count())->toBe(1)
            ->and(DB::table('app.broadcast_recipients')->where('broadcast_id', $running)->count())->toBe(1)
            ->and(Broadcast::query()->findOrFail($old)->total)->toBe(1);
    });
});

it('non rimanda lo stesso messaggio allo stesso gruppo a distanza di pochi minuti (doppio clic)', function (): void {
    Queue::fake();
    $this->orgContext()->run($this->org->id, function (): void {
        withContacts();
        Person::create(['first_name' => 'Anna', 'last_name' => 'Rossi', 'email' => 'anna@example.test']);
        $s = app(BroadcastService::class);

        $s->create('Avviso', 'Ciao a tutti', 'all');
        expect(fn () => $s->create('Avviso', 'Ciao a tutti', 'all'))->toThrow(BroadcastError::class, 'stesso messaggio')
            ->and(fn () => $s->create('Avviso', 'Ciao a tutti', 'all', '', ''))->toThrow(BroadcastError::class, 'stesso messaggio');

        // Un testo diverso, o lo stesso testo dopo l'intervallo, parte.
        $s->create('Avviso', 'Ciao a tutti, nuovo orario', 'all');
        $this->travel(BroadcastService::DUPLICATE_MINUTES + 1)->minutes();
        $s->create('Avviso', 'Ciao a tutti', 'all');
        expect(Broadcast::query()->count())->toBe(3);
    });
});

it('senza chiusura dell\'anno cancella testo e destinatari a 24 mesi dall\'invio; i totali restano', function (): void {
    Queue::fake();
    $ids = $this->orgContext()->run($this->org->id, function (): array {
        withContacts();
        $anna = Person::create(['first_name' => 'Anna', 'last_name' => 'Rossi', 'email' => 'anna@example.test']);
        $s = app(BroadcastService::class);
        $ids = [$s->create('Vecchia', 'Ciao Anna', 'all'), $s->create('Recente', 'Ciao', 'all'), $s->create('In corso', 'Ciao', 'all')];
        $s->markFailed($ids[0], $anna->id);
        $s->markFailed($ids[1], $anna->id);
        Broadcast::query()->whereKey($ids[0])->update(['finished_at' => now()->subMonths(25)]);
        Broadcast::query()->whereKey($ids[1])->update(['finished_at' => now()->subMonths(23)]);
        Broadcast::query()->whereKey($ids[2])->update(['created_at' => now()->subMonths(40)]);

        return $ids;
    });

    $this->artisan('saas:broadcasts:purge')->expectsOutputToContain('1 testi e 1 destinatari cancellati')->assertSuccessful();
    $this->orgContext()->run($this->org->id, function () use ($ids): void {
        $old = Broadcast::query()->findOrFail($ids[0]);
        expect([$old->subject, $old->body, $old->total])->toBe([BroadcastService::TEXT_REMOVED, BroadcastService::TEXT_REMOVED, 1])
            ->and(DB::table('app.broadcast_recipients')->where('broadcast_id', $ids[0])->count())->toBe(0)
            ->and(DB::table('app.broadcast_recipients')->where('broadcast_id', $ids[1])->count())->toBe(1)
            ->and(Broadcast::query()->findOrFail($ids[1])->subject)->toBe('Recente')
            ->and(Broadcast::query()->findOrFail($ids[2])->body)->toBe('Ciao')
            ->and(app(BroadcastService::class)->purgeTexts())->toBe(0);
    });
});

it('la scadenza conta dalla chiusura dell\'anno fiscale dell\'invio, o dall\'invio se l\'anno non è chiuso', function (string $sent, string $expires): void {
    $d = static fn (string $s): CarbonImmutable => CarbonImmutable::parse($s);
    $years = [
        ['starts' => $d('2024-01-01'), 'ends' => $d('2024-12-31'), 'closed' => $d('2025-04-20')],
        ['starts' => $d('2025-01-01'), 'ends' => $d('2025-12-31'), 'closed' => $d('2025-12-20')],
        ['starts' => $d('2026-01-01'), 'ends' => $d('2026-12-31'), 'closed' => null],
    ];
    expect(BroadcastService::expiry($d($sent), $years)->toDateString())->toBe($expires);
})->with([
    'anno chiuso dopo la fine' => ['2024-03-10', '2026-04-20'],
    'ultimo giorno dell\'anno' => ['2024-12-31 23:30', '2026-04-20'],
    'anno chiuso prima della fine' => ['2025-06-01', '2026-12-31'],
    'anno aperto' => ['2026-02-15', '2028-02-15'],
    'senza anno fiscale' => ['2023-05-05', '2025-05-05'],
]);

it('con l\'anno chiuso da oltre 12 mesi cancella, con l\'anno chiuso da meno tiene anche oltre 24 mesi dall\'invio', function (int $closedMonthsAgo, int $purged): void {
    Queue::fake();
    $sent = CarbonImmutable::now()->subMonths(26);
    app()->instance(FiscalYearCalendar::class, new readonly class($sent, CarbonImmutable::now()->subMonths($closedMonthsAgo)) implements FiscalYearCalendar
    {
        public function __construct(private CarbonImmutable $sent, private CarbonImmutable $closed) {}

        public function years(): array
        {
            return [['starts' => $this->sent->subMonths(6), 'ends' => $this->sent->addMonths(5), 'closed' => $this->closed]];
        }
    });
    $this->orgContext()->run($this->org->id, function () use ($sent, $purged): void {
        withContacts();
        $anna = Person::create(['first_name' => 'Anna', 'last_name' => 'Rossi', 'email' => 'anna@example.test']);
        $s = app(BroadcastService::class);
        $id = $s->create('Avviso', 'Ciao', 'all');
        $s->markFailed($id, $anna->id);
        Broadcast::query()->whereKey($id)->update(['finished_at' => $sent]);
        expect([$s->purgeTexts(), $s->purgeRecipients()])->toBe([$purged, $purged]);
    });
})->with([[13, 1], [11, 0]]);
