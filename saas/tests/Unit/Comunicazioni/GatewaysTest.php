<?php

declare(strict_types=1);

use App\Modules\Comunicazioni\Gateways\BrevoNewsletter;
use App\Modules\Comunicazioni\Gateways\BrevoSms;
use App\Modules\Comunicazioni\Gateways\MailchimpNewsletter;
use App\Modules\Comunicazioni\Gateways\TwilioSms;
use App\Modules\Comunicazioni\Rules\NewsletterRules;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

// Casi portati da BlockERulesTest del plugin: i fornitori di SMS e di newsletter, con la rete simulata.

/** @return array{email: string, first_name: string, last_name: string, type: string, card: string} */
function gwContact(): array
{
    return NewsletterRules::contact(['type' => 'ordinary', 'email' => 'Anna@Example.it', 'first_name' => 'Anna', 'last_name' => 'Rossi',
        'active_until' => '2026-12-31', 'suspended_at' => null, 'anonymized_at' => null], '2026-06-15');
}

/** @return list<Request> */
function gwRequests(): array
{
    return array_map(static fn (array $pair): Request => $pair[0], Http::recorded()->all());
}

it('manda un SMS con Brevo e legge crediti e errori', function (): void {
    gwFake(['*api.brevo.com/*' => Http::response(['messageId' => 'm1', 'smsCount' => 2, 'remainingCredits' => 40], 201)]);
    $sms = new BrevoSms(['sms_brevo_key' => 'k']);
    $r = $sms->send('+393331234567', 'Ciao', 'ASSOC');
    expect($r)->toMatchArray(['ok' => true, 'ref' => 'm1', 'parts' => 2, 'permanent' => false]);
    $req = gwRequests()[0];
    expect($req->header('api-key')[0])->toBe('k')
        ->and($req->data()['recipient'])->toBe('393331234567')
        ->and($req->data()['sender'])->toBe('ASSOC');

    gwFake(['*api.brevo.com/*' => Http::response(['message' => 'Invalid phone number'], 400)]);
    expect((new BrevoSms(['sms_brevo_key' => 'k']))->send('+39333', 'x', ''))->toMatchArray(['ok' => false, 'permanent' => true]);

    gwFake(['*api.brevo.com/*' => Http::response('', 503)]);
    expect((new BrevoSms(['sms_brevo_key' => 'k']))->send('+39333', 'x', ''))->toMatchArray(['ok' => false, 'permanent' => false]);

    gwFake(['*api.brevo.com/*' => Http::response(['plan' => [['type' => 'free', 'credits' => 10], ['type' => 'sms', 'credits' => 75]]], 200)]);
    expect((new BrevoSms(['sms_brevo_key' => 'k']))->check())->toMatchArray(['ok' => true, 'credits' => '75']);
    expect((new BrevoSms([]))->missing())->not->toBe('');
});

it('manda un SMS con Twilio, con mittente e errori permanenti', function (): void {
    gwFake(['*api.twilio.com/*' => Http::response(['sid' => 'SM1', 'num_segments' => '1'], 201)]);
    $cfg = ['sms_twilio_sid' => 'AC1', 'sms_twilio_token' => 't', 'sms_twilio_from' => '+15005550006'];
    expect((new TwilioSms($cfg))->send('+393331234567', 'Ciao', ''))->toMatchArray(['ok' => true, 'ref' => 'SM1', 'parts' => 1]);
    $req = gwRequests()[0];
    expect($req->url())->toContain('/Accounts/AC1/Messages.json')
        ->and($req->data()['To'])->toBe('+393331234567')
        ->and($req->data()['From'])->toBe('+15005550006');

    gwFake(['*api.twilio.com/*' => Http::response(['code' => 21211, 'message' => 'Invalid To'], 400)]);
    expect((new TwilioSms($cfg))->send('+39', 'x', ''))->toMatchArray(['ok' => false, 'permanent' => true]);

    expect((new TwilioSms(['sms_twilio_sid' => 'AC1', 'sms_twilio_token' => 't']))->send('+39333', 'x', ''))
        ->toMatchArray(['ok' => false, 'permanent' => true]); // senza mittente è inutile riprovare

    gwFake(['*api.twilio.com/*' => Http::response(['balance' => '12.50', 'currency' => 'EUR'], 200)]);
    expect((new TwilioSms($cfg))->check())->toMatchArray(['ok' => true, 'credits' => '12.50 EUR']);
});

it('iscrive e toglie i contatti con Brevo', function (): void {
    gwFake(['*api.brevo.com/*' => Http::response(['id' => 5], 201)]);
    $nl = new BrevoNewsletter(['newsletter_brevo_key' => 'k']);
    $nl->subscribe(gwContact(), '7', false);
    $nl->subscribe(gwContact(), '7', true);
    $nl->remove('anna@example.it', '7');
    $reqs = gwRequests();
    expect($reqs[0]->data()['listIds'])->toBe([7])
        ->and($reqs[0]->data()['email'])->toBe('anna@example.it')
        ->and($reqs[0]->data()['attributes'])->not->toHaveKey('TIPO_SOCIO')
        ->and($reqs[1]->data()['attributes']['STATO_TESSERA'])->toBe('attiva')
        ->and($reqs[2]->url())->toContain('/v3/contacts/lists/7/contacts/remove');

    gwFake(['*api.brevo.com/*' => Http::response(['lists' => [['id' => 7, 'name' => 'Soci']]], 200)]);
    expect((new BrevoNewsletter(['newsletter_brevo_key' => 'k']))->lists())->toBe(['7' => 'Soci']);

    gwFake(['*api.brevo.com/*' => Http::response(['message' => 'bad'], 400)]);
    expect(fn () => (new BrevoNewsletter(['newsletter_brevo_key' => 'k']))->subscribe(gwContact(), '7', false))->toThrow(RuntimeException::class);
});

it('con Mailchimp non reiscrive mai chi si è disiscritto', function (): void {
    gwFake(['*.api.mailchimp.com/*' => Http::response([], 200)]);
    $nl = new MailchimpNewsletter(['newsletter_mailchimp_key' => 'abc-us21']);
    $nl->subscribe(gwContact(), 'LST', false);
    $reqs = gwRequests();
    expect($reqs[0]->method())->toBe('PUT')
        ->and($reqs[0]->url())->toStartWith('https://us21.api.mailchimp.com/3.0/lists/LST/members/'.hash('md5', 'anna@example.it'))
        ->and($reqs[0]->data()['status_if_new'])->toBe('subscribed')
        ->and($reqs[0]->data())->not->toHaveKey('status'); // senza `status` un contatto già disiscritto resta tale

    $nl->subscribe(gwContact(), 'LST', true);
    expect(gwRequests())->toHaveCount(3); // con i dati extra c'è anche la chiamata delle etichette

    $nl->remove('anna@example.it', 'LST');
    $last = gwRequests()[3];
    expect($last->method())->toBe('PATCH')->and($last->data()['status'])->toBe('unsubscribed');
    expect((new MailchimpNewsletter(['newsletter_mailchimp_key' => 'senza-datacenter']))->missing())->not->toBe('');
});

/** Risposte finte per questa prova: una fabbrica nuova a ogni chiamata (le risposte precedenti non pesano) e nessuna chiamata vera. @param array<string, mixed> $stubs */
function gwFake(array $stubs): void
{
    Http::swap(new Illuminate\Http\Client\Factory);
    Http::preventStrayRequests();
    Http::fake($stubs);
}
