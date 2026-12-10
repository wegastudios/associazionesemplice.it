<?php

declare(strict_types=1);

use App\Modules\Comunicazioni\Contracts\BroadcastError;
use App\Modules\Comunicazioni\Jobs\SendBroadcastSms;
use App\Modules\Comunicazioni\Models\Broadcast;
use App\Modules\Comunicazioni\Services\BroadcastService;
use App\Modules\Comunicazioni\Services\SmsService;
use App\Modules\Core\Contracts\OrgSettings;
use App\Modules\Soci\Contracts\ConsentChannel;
use App\Modules\Soci\Contracts\ConsentSource;
use App\Modules\Soci\Models\Person;
use App\Modules\Soci\Services\ConsentService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

// Dati di prova inventati. SMS a gruppi (dal Sms del plugin): solo con il consenso agli SMS e un cellulare valido,
// un SMS per numero, chiavi cifrate, riprova per gli errori passeggeri, consumo contato a pezzi.
beforeEach(function (): void {
    $this->org = $this->createOrg('Polisportiva Alfa');
});

function smsSetup(): void
{
    $s = app(OrgSettings::class);
    $s->set('ente.email', 'segreteria@alfa.example');
    $s->set('ente.phone', '06 1234567');
    app(SmsService::class)->saveSettings('brevo', 'Alfa', ['sms_brevo_key' => 'chiave-segreta']);
}

function smsPerson(string $first, ?string $phone, bool $consent = true): Person
{
    $p = Person::create(['first_name' => $first, 'last_name' => 'Rossi', 'phone' => $phone]);
    if ($consent) {
        app(ConsentService::class)->set($p->id, ConsentChannel::Sms, true, ConsentSource::Paper);
    }

    return $p;
}

it('salva le chiavi cifrate, le tiene se lasciate vuote e non le scrive in chiaro', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        smsSetup();
        $s = app(SmsService::class);
        $s->saveSettings('brevo', 'Alfa Sport!', []); // chiave vuota: resta quella di prima
        expect($s->gateway())->not->toBeNull()
            ->and(DB::table('app.communication_settings')->value('sms_sender'))->toBe('Alfa Sport')
            ->and(bin2hex((string) stream_get_contents(DB::table('app.communication_settings')->value('sms_config_enc'))))->not->toContain(bin2hex('chiave-segreta'));
        expect(fn () => $s->saveSettings('boh', 'Alfa', []))->toThrow(BroadcastError::class);
        expect(fn () => $s->saveSettings('brevo', '!!', []))->toThrow(BroadcastError::class);
    });
});

it('senza fornitore o senza contatti della segreteria non parte nulla', function (): void {
    Queue::fake();
    $this->orgContext()->run($this->org->id, function (): void {
        smsPerson('Anna', '333 1234567');
        expect(fn () => app(SmsService::class)->create('Ciao', 'all'))->toThrow(BroadcastError::class, 'segreteria');
        $s = app(OrgSettings::class);
        $s->set('ente.email', 'segreteria@alfa.example');
        $s->set('ente.phone', '06 1234567');
        expect(fn () => app(SmsService::class)->create('Ciao', 'all'))->toThrow(BroadcastError::class, 'fornitore');
    });
    Queue::assertNothingPushed();
});

it('sceglie solo chi ha il consenso e un cellulare valido, un SMS per numero', function (): void {
    Queue::fake();
    $this->orgContext()->run($this->org->id, function (): void {
        smsSetup();
        $anna = smsPerson('Anna', '333 1234567');
        smsPerson('Annetta', '+39 333 1234567'); // stesso numero
        smsPerson('Gino', '333 7654321', consent: false); // senza consenso
        smsPerson('Pia', null); // senza cellulare
        smsPerson('Lia', '12'); // numero non valido

        $id = app(SmsService::class)->create('Ciao {nome}', 'all');
        $b = Broadcast::query()->findOrFail($id);

        expect($b->channel)->toBe('sms')->and($b->total)->toBe(1)->and($b->no_email)->toBe(3)
            ->and(DB::table('app.broadcast_recipients')->where('broadcast_id', $id)->pluck('person_id')->all())->toBe([$anna->id]);
        Queue::assertPushed(SendBroadcastSms::class, 1);
        expect(app(BroadcastService::class)->recent())->toHaveCount(0); // l'elenco email non mostra gli SMS
    });
});

it('manda l\'SMS, conta i pezzi e non lo rimanda due volte', function (): void {
    Queue::fake();
    Http::swap(new Illuminate\Http\Client\Factory);
    Http::preventStrayRequests();
    Http::fake(['*api.brevo.com/*' => Http::response(['messageId' => 'm1', 'smsCount' => 2], 201)]);
    $this->orgContext()->run($this->org->id, function (): void {
        smsSetup();
        $anna = smsPerson('Anna', '333 1234567');
        $s = app(SmsService::class);
        $id = $s->create('Ciao {nome}, da {associazione}', 'all');

        expect($s->sendOne($id, $anna->id))->toBeNull()
            ->and($s->sendOne($id, $anna->id))->toBeNull();
        $b = Broadcast::query()->findOrFail($id);
        expect($b->sent)->toBe(1)->and($b->parts)->toBe(2)->and($b->status)->toBe('done')->and($s->partsThisMonth())->toBe(2);
    });
    Http::assertSentCount(1);
    Http::assertSent(fn ($r) => $r->data()['recipient'] === '393331234567' && $r->data()['content'] === 'Ciao Anna, da Polisportiva Alfa' && $r->data()['sender'] === 'Alfa');
});

it('un errore passeggero si riprova dopo l\'attesa, uno permanente no; il consenso tolto ferma l\'invio', function (): void {
    Queue::fake();
    Http::swap(new Illuminate\Http\Client\Factory);
    Http::preventStrayRequests();
    Http::fake(['*api.brevo.com/*' => Http::sequence()->push('', 503)->push(['message' => 'Invalid phone number'], 400)]);
    $this->orgContext()->run($this->org->id, function (): void {
        smsSetup();
        $anna = smsPerson('Anna', '333 1234567');
        $gino = smsPerson('Gino', '333 7654321');
        $s = app(SmsService::class);
        $id = $s->create('Ciao', 'all');

        expect($s->sendOne($id, $anna->id))->toBe(15);        // passeggero: riprova tra 15 minuti
        expect($s->sendOne($id, $anna->id))->toBeNull();      // permanente: basta
        expect(DB::table('app.broadcast_recipients')->where('person_id', $anna->id)->value('status'))->toBe('failed');

        app(ConsentService::class)->set($gino->id, ConsentChannel::Sms, false, ConsentSource::Paper);
        expect($s->sendOne($id, $gino->id))->toBeNull()
            ->and(DB::table('app.broadcast_recipients')->where('person_id', $gino->id)->value('error'))->toBe('senza consenso agli SMS');
        expect(Broadcast::query()->findOrFail($id)->status)->toBe('done');
    });
    Http::assertSentCount(2);
});

it('non rimanda lo stesso SMS allo stesso gruppo in pochi minuti e ha un tetto di comunicazioni al giorno', function (): void {
    Queue::fake();
    $this->orgContext()->run($this->org->id, function (): void {
        smsSetup();
        smsPerson('Anna', '333 1234567');
        $s = app(SmsService::class);

        $s->create('Ciao', 'all');
        expect(fn () => $s->create('Ciao', 'all'))->toThrow(BroadcastError::class, 'stesso SMS')
            ->and(fn () => $s->create('Ciao', 'all', '', ''))->toThrow(BroadcastError::class, 'stesso SMS');
        for ($i = 1; $i < BroadcastService::MAX_PER_DAY; $i++) {
            $s->create("Avviso {$i}", 'all');
        }
        expect(fn () => $s->create('Uno di troppo', 'all'))->toThrow(BroadcastError::class, 'nelle ultime 24 ore');
    });
});
