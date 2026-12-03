<?php

declare(strict_types=1);

use App\Modules\Comunicazioni\Contracts\BroadcastError;
use App\Modules\Comunicazioni\Jobs\ForgetNewsletterPerson;
use App\Modules\Comunicazioni\Models\NewsletterSync;
use App\Modules\Comunicazioni\Services\NewsletterService;
use App\Modules\Soci\Contracts\ConsentChannel;
use App\Modules\Soci\Contracts\ConsentSource;
use App\Modules\Soci\Models\Person;
use App\Modules\Soci\Services\ConsentService;
use App\Modules\Soci\Services\PersonDeletion;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

// Dati di prova inventati. Newsletter (dal Newsletter del plugin): si iscrive solo chi ha il consenso e un'email valida,
// non si richiama il servizio per chi non è cambiato, chi revoca o cambia indirizzo esce, l'indirizzo non si conserva.
beforeEach(function (): void {
    $this->org = $this->createOrg('Polisportiva Alfa');
});

function nlsFake(array $stubs): void
{
    Http::swap(new Illuminate\Http\Client\Factory);
    Http::preventStrayRequests();
    Http::fake($stubs);
}

function nlsSetup(): NewsletterService
{
    $s = app(NewsletterService::class);
    $s->saveSettings('brevo', ['newsletter_brevo_key' => 'chiave-segreta']);
    nlsFake(['*api.brevo.com/v3/contacts/lists?*' => Http::response(['lists' => [['id' => 7, 'name' => 'Soci']]], 200)]);
    $s->chooseList('7');

    return $s;
}

function nlsPerson(string $first, ?string $email, bool $consent = true): Person
{
    $p = Person::create(['first_name' => $first, 'last_name' => 'Rossi', 'email' => $email]);
    if ($consent) {
        app(ConsentService::class)->set($p->id, ConsentChannel::Newsletter, true, ConsentSource::Paper);
    }

    return $p;
}

it('salva le chiavi cifrate e sceglie solo una lista che esiste nel suo account', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $s = nlsSetup();
        expect($s->gateway())->not->toBeNull()
            ->and($s->settingsView())->toMatchArray(['provider' => 'brevo', 'list' => '7', 'ready' => true])
            ->and(bin2hex((string) stream_get_contents(DB::table('app.communication_settings')->value('newsletter_config_enc'))))->not->toContain(bin2hex('chiave-segreta'));
        expect(fn () => $s->chooseList('99'))->toThrow(BroadcastError::class);
        expect(fn () => $s->saveSettings('boh', []))->toThrow(BroadcastError::class);
    });
});

it('iscrive chi ha il consenso e un\'email valida, e non richiama il servizio per chi non è cambiato', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $s = nlsSetup();
        nlsPerson('Anna', 'anna@example.test');
        nlsPerson('Gino', null);                          // senza email
        nlsPerson('Pia', 'pia@example.test', consent: false); // senza consenso
        nlsFake(['*api.brevo.com/v3/contacts' => Http::response('', 201)]);

        expect($s->sync('2026-12-02'))->toMatchArray(['subscribed' => 1, 'removed' => 0, 'errors' => 0]);
        expect($s->sync('2026-12-02'))->toMatchArray(['subscribed' => 0, 'kept' => 1]);
        expect(NewsletterSync::query()->count())->toBe(1)->and($s->settingsView()['subscribed'])->toBe(1);
    });
    Http::assertSentCount(1);
    Http::assertSent(fn ($r) => $r->data()['email'] === 'anna@example.test' && $r->data()['listIds'] === [7]);
});

it('chi revoca il consenso esce dalla lista e il suo indirizzo non resta qui', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $s = nlsSetup();
        $anna = nlsPerson('Anna', 'anna@example.test');
        nlsFake(['*api.brevo.com/v3/contacts' => Http::response('', 201), '*api.brevo.com/v3/contacts/lists/7/contacts/remove' => Http::response('', 204)]);
        $s->sync('2026-12-02');

        app(ConsentService::class)->set($anna->id, ConsentChannel::Newsletter, false, ConsentSource::Paper);
        expect($s->sync('2026-12-02'))->toMatchArray(['removed' => 1, 'errors' => 0]);

        $row = NewsletterSync::query()->firstOrFail();
        expect($row->status)->toBe('removed')->and($row->email)->toBeNull()->and(DB::table('app.newsletter_sync')->value('email_enc'))->toBeNull();
        expect($s->sync('2026-12-02'))->toMatchArray(['subscribed' => 0, 'removed' => 0]); // non lo toglie due volte
    });
    Http::assertSent(fn ($r) => str_ends_with($r->url(), '/lists/7/contacts/remove') && $r->data()['emails'] === ['anna@example.test']);
});

it('chi cambia indirizzo esce con il vecchio ed entra con il nuovo', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $s = nlsSetup();
        $anna = nlsPerson('Anna', 'anna@example.test');
        nlsFake(['*api.brevo.com/v3/contacts' => Http::response('', 201), '*api.brevo.com/v3/contacts/lists/7/contacts/remove' => Http::response('', 204)]);
        $s->sync('2026-12-02');

        $anna->update(['email' => 'anna.nuova@example.test']);
        expect($s->sync('2026-12-02'))->toMatchArray(['subscribed' => 1, 'removed' => 1]);
        expect(NewsletterSync::query()->firstOrFail()->email)->toBe('anna.nuova@example.test');
    });
    Http::assertSent(fn ($r) => str_ends_with($r->url(), '/remove') && $r->data()['emails'] === ['anna@example.test']);
});

it('un errore del fornitore su una persona si registra e non ferma le altre; si riprova la notte dopo', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $s = nlsSetup();
        nlsPerson('Anna', 'anna@example.test');
        nlsPerson('Gino', 'gino@example.test');
        nlsFake(['*api.brevo.com/v3/contacts' => Http::sequence()->push(['message' => 'Boom'], 500)->push('', 201)->push('', 201)]);

        expect($s->sync('2026-12-02'))->toMatchArray(['subscribed' => 1, 'errors' => 1]);
        expect($s->settingsView()['errors'])->toBe(1);
        expect($s->sync('2026-12-03'))->toMatchArray(['subscribed' => 1, 'errors' => 0, 'kept' => 1]);
    });
});

it('senza fornitore o lista non fa nulla; cambiando fornitore riparte da zero', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $s = app(NewsletterService::class);
        expect($s->sync())->toBeNull();
        $s = nlsSetup();
        nlsPerson('Anna', 'anna@example.test');
        nlsFake(['*api.brevo.com/v3/contacts' => Http::response('', 201)]);
        $s->sync('2026-12-02');
        expect(NewsletterSync::query()->count())->toBe(1);

        $s->saveSettings('mailchimp', ['newsletter_mailchimp_key' => 'abc-us21']);
        expect(NewsletterSync::query()->count())->toBe(0)->and($s->settingsView()['list'])->toBeNull()->and($s->sync())->toBeNull();
    });
});

it('anonimizzare una persona in lista mette in coda il lavoro che la toglie dal fornitore e cancella la sua riga', function (): void {
    $ids = $this->orgContext()->run($this->org->id, function (): array {
        $s = nlsSetup();
        $anna = nlsPerson('Anna', 'anna@example.test');
        $gino = nlsPerson('Gino', 'gino@example.test', consent: false); // mai in lista
        nlsFake(['*api.brevo.com/v3/contacts' => Http::response('', 201), '*api.brevo.com/v3/contacts/lists/7/contacts/remove' => Http::response('', 204)]);
        $s->sync('2026-12-02');
        expect(NewsletterSync::query()->count())->toBe(1);

        Queue::fake();
        app(PersonDeletion::class)->delete($gino->id);
        Queue::assertNotPushed(ForgetNewsletterPerson::class); // senza riga non c'è nulla da togliere
        app(PersonDeletion::class)->delete($anna->id);
        Queue::assertPushed(ForgetNewsletterPerson::class, fn (ForgetNewsletterPerson $j): bool => $j->personId === $anna->id && $j->orgId === $this->org->id);
        expect(NewsletterSync::query()->count())->toBe(1); // finché il lavoro non gira, la riga c'è

        return [$anna->id];
    });

    (new ForgetNewsletterPerson($this->org->id, $ids[0]))->handle($this->orgContext());

    $this->orgContext()->run($this->org->id, fn () => expect(NewsletterSync::query()->count())->toBe(0)->and(DB::table('app.newsletter_sync')->count())->toBe(0));
    Http::assertSent(fn ($r) => str_ends_with($r->url(), '/lists/7/contacts/remove') && $r->data()['emails'] === ['anna@example.test']);
});

it('se il fornitore non risponde la riga resta da togliere e il passaggio notturno riprova', function (): void {
    $id = $this->orgContext()->run($this->org->id, function (): string {
        $s = nlsSetup();
        $anna = nlsPerson('Anna', 'anna@example.test');
        nlsFake(['*api.brevo.com/v3/contacts' => Http::response('', 201)]);
        $s->sync('2026-12-02');
        Queue::fake();
        app(PersonDeletion::class)->delete($anna->id);
        nlsFake(['*api.brevo.com/v3/contacts/lists/7/contacts/remove' => Http::response('errore', 500)]);

        return $anna->id;
    });

    (new ForgetNewsletterPerson($this->org->id, $id))->handle($this->orgContext());
    $this->orgContext()->run($this->org->id, function (): void {
        $row = NewsletterSync::query()->sole();
        expect($row->status)->toBe('remove_err')->and($row->email)->toBe('anna@example.test');

        // La notte dopo il fornitore risponde: esce e l'indirizzo non resta più.
        nlsFake(['*api.brevo.com/v3/contacts/lists/7/contacts/remove' => Http::response('', 204)]);
        expect(app(NewsletterService::class)->sync('2026-12-03'))->toMatchArray(['removed' => 1, 'errors' => 0]);
        $row = NewsletterSync::query()->sole();
        expect($row->status)->toBe('removed')->and($row->email)->toBeNull();
    });
});

it('senza fornitore pronto (chiavi tolte) la riga si cancella comunque e non parte nessuna richiesta', function (): void {
    $id = $this->orgContext()->run($this->org->id, function (): string {
        $s = nlsSetup();
        $anna = nlsPerson('Anna', 'anna@example.test');
        nlsFake(['*api.brevo.com/v3/contacts' => Http::response('', 201)]);
        $s->sync('2026-12-02');
        $s->clearSettings();
        nlsFake([]);

        return $anna->id;
    });

    $this->orgContext()->run($this->org->id, function () use ($id): void {
        app(NewsletterService::class)->forgetPerson($id);
        expect(NewsletterSync::query()->count())->toBe(0);
    });
    Http::assertNothingSent();
});
