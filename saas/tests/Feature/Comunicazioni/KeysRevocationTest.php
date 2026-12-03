<?php

declare(strict_types=1);

use App\Modules\Comunicazioni\Gateways\BrevoNewsletter;
use App\Modules\Comunicazioni\Gateways\BrevoSms;
use App\Modules\Comunicazioni\Gateways\MailchimpNewsletter;
use App\Modules\Comunicazioni\Gateways\TwilioSms;
use App\Modules\Comunicazioni\Models\Broadcast;
use App\Modules\Comunicazioni\Models\CommunicationSettings;
use App\Modules\Comunicazioni\Models\NewsletterSync;
use App\Modules\Comunicazioni\Services\ComunicazioniAddOnData;
use App\Modules\Comunicazioni\Services\NewsletterService;
use App\Modules\Comunicazioni\Services\SmsService;
use App\Modules\Core\Contracts\AddOnData;
use App\Modules\Core\Contracts\Feature;
use App\Modules\Core\Contracts\OrgRole;
use App\Modules\Portale\Contracts\Entitlements;
use App\Modules\Portale\Contracts\OrgEntitlements;
use App\Modules\Soci\Models\Person;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

// Chiavi dei fornitori (SMS, newsletter): si tolgono su richiesta e con l'add-on, non compaiono negli errori. Dati inventati.

beforeEach(function (): void {
    config(['saas.communications.enabled' => true]);
    $this->alfa = $this->createOrg('Polisportiva Alfa');
    $this->anna = $this->createUser('anna@example.com', twoFactor: true);
    $this->addOperator($this->alfa, $this->anna, OrgRole::Owner);
    keyrRights(['communications' => []]);
});

/** @param  array<string, mixed>  $packages */
function keyrRights(array $packages, int $rev = 1): void
{
    app()->forgetScopedInstances();
    app()->instance(Entitlements::class, new readonly class($packages, $rev) implements Entitlements
    {
        /** @param  array<string, mixed>  $packages */
        public function __construct(private array $packages, private int $rev) {}

        public function for(string $orgId): OrgEntitlements
        {
            return new OrgEntitlements($this->rev, 'active', null, null, 150, 3, 5, $this->packages, null, null, 'media');
        }
    });
}

function keyrFake(array $stubs): void
{
    Http::swap(new Illuminate\Http\Client\Factory);
    Http::preventStrayRequests();
    Http::fake($stubs);
}

/** Configura SMS (Twilio) e newsletter (Brevo, lista scelta) con chiavi finte, dentro l'associazione. */
function keyrConfigure(): void
{
    app(SmsService::class)->saveSettings('twilio', 'Alfa', ['sms_twilio_sid' => 'AC-sid-finto', 'sms_twilio_token' => 'token-segreto-finto', 'sms_twilio_from' => '+390000000000']);
    $news = app(NewsletterService::class);
    $news->saveSettings('brevo', ['newsletter_brevo_key' => 'chiave-newsletter-finta']);
    keyrFake(['*api.brevo.com/v3/contacts/lists?*' => Http::response(['lists' => [['id' => 7, 'name' => 'Soci']]], 200)]);
    $news->chooseList('7');
}

function keyrRaw(string $column): ?string
{
    $v = DB::table('app.communication_settings')->value($column);

    return $v === null ? null : bin2hex((string) (is_resource($v) ? stream_get_contents($v) : $v));
}

it('cifra il token degli SMS e quello della newsletter: niente in chiaro nel database', function (): void {
    $this->orgContext()->run($this->alfa->id, function (): void {
        keyrConfigure();
        expect(keyrRaw('sms_config_enc'))->not->toBeNull()->not->toContain(bin2hex('token-segreto-finto'))->not->toContain(bin2hex('AC-sid-finto'))
            ->and(keyrRaw('newsletter_config_enc'))->not->toContain(bin2hex('chiave-newsletter-finta'));
    });
});

it('«togli le chiavi» chiede la conferma della password, poi cancella le chiavi e lascia una riga nel registro', function (): void {
    $this->orgContext()->run($this->alfa->id, fn () => keyrConfigure());

    // Senza la conferma della password le chiavi restano.
    $this->actingAs($this->anna)->delete('/gestionale/comunicazioni/sms/impostazioni');
    $this->actingAs($this->anna)->delete('/gestionale/comunicazioni/newsletter/impostazioni');
    $this->orgContext()->run($this->alfa->id, fn () => expect(keyrRaw('sms_config_enc'))->not->toBeNull()->and(keyrRaw('newsletter_config_enc'))->not->toBeNull());

    $this->actingAs($this->anna)->withSession(['auth.password_confirmed_at' => time()])->delete('/gestionale/comunicazioni/sms/impostazioni')->assertSessionHas('status');
    $this->actingAs($this->anna)->withSession(['auth.password_confirmed_at' => time()])->delete('/gestionale/comunicazioni/newsletter/impostazioni')->assertSessionHas('status');
    $this->orgContext()->run($this->alfa->id, function (): void {
        $s = CommunicationSettings::query()->sole();
        expect($s->sms_config)->toBeNull()->and($s->sms_provider)->toBeNull()->and($s->newsletter_config)->toBeNull()->and($s->newsletter_provider)->toBeNull()->and($s->newsletter_list)->toBeNull()
            ->and(keyrRaw('sms_config_enc'))->toBeNull()->and(keyrRaw('newsletter_config_enc'))->toBeNull()
            ->and(app(SmsService::class)->gateway())->toBeNull()->and(app(NewsletterService::class)->gateway())->toBeNull()
            ->and(DB::table('audit.log')->whereIn('action', ['sms.cleared', 'newsletter.cleared'])->count())->toBe(2)
            ->and((string) json_encode(DB::table('audit.log')->get()))->not->toContain('token-segreto-finto');
    });
});

it('salvare le chiavi chiede la conferma della password', function (): void {
    $this->actingAs($this->anna)->post('/gestionale/comunicazioni/sms/impostazioni', ['provider' => 'brevo', 'sender' => 'Alfa', 'keys' => ['sms_brevo_key' => 'k']]);
    $this->actingAs($this->anna)->post('/gestionale/comunicazioni/newsletter/impostazioni', ['provider' => 'brevo', 'keys' => ['newsletter_brevo_key' => 'k']]);
    $this->orgContext()->run($this->alfa->id, fn () => expect(CommunicationSettings::query()->count())->toBe(0));
});

it('togliendo l\'add-on le chiavi spariscono subito e il resto dei dati dopo, con purge()', function (): void {
    $this->orgContext()->run($this->alfa->id, function (): void {
        keyrConfigure();
        Broadcast::query()->create(['subject' => 'Avviso', 'body' => 'Testo', 'audience' => 'active', 'status' => 'done']);
        expect(app(ComunicazioniAddOnData::class)->feature())->toBe(Feature::Communications)->and(app(ComunicazioniAddOnData::class)->count())->toBeGreaterThanOrEqual(2)
            ->and(array_map(static fn (object $o): string => $o::class, iterator_to_array(app()->tagged(AddOnData::TAG), false)))->toContain(ComunicazioniAddOnData::class);
    });

    // Abbonamento letto dal portale senza il pacchetto: il passaggio notturno toglie le chiavi, lascia il resto.
    keyrRights([]);
    $this->artisan('saas:communications:revoke-keys')->assertSuccessful();
    $this->orgContext()->run($this->alfa->id, fn () => expect(CommunicationSettings::query()->sole()->sms_config)->toBeNull()
        ->and(keyrRaw('newsletter_config_enc'))->toBeNull()->and(Broadcast::query()->count())->toBe(1));

    // I 12 mesi dopo: cancella anche comunicazioni e stato della newsletter.
    $this->orgContext()->run($this->alfa->id, function (): void {
        NewsletterSync::query()->create(['person_id' => Person::create(['first_name' => 'Anna', 'last_name' => 'Rossi'])->id, 'status' => 'subscribed', 'hash' => 'x']);
        app(ComunicazioniAddOnData::class)->purge();
        expect(Broadcast::query()->count())->toBe(0)->and(NewsletterSync::query()->count())->toBe(0)->and(keyrRaw('sms_config_enc'))->toBeNull();
    });
});

it('il passaggio notturno non tocca chi ha il pacchetto né chi non ha un abbonamento letto', function (): void {
    $this->orgContext()->run($this->alfa->id, fn () => keyrConfigure());

    $this->artisan('saas:communications:revoke-keys')->assertSuccessful(); // con il pacchetto
    keyrRights([], 0);
    $this->artisan('saas:communications:revoke-keys')->assertSuccessful(); // senza abbonamento (prova, demo)
    $this->orgContext()->run($this->alfa->id, fn () => expect(keyrRaw('sms_config_enc'))->not->toBeNull()->and(keyrRaw('newsletter_config_enc'))->not->toBeNull());
});

it('gli errori dei fornitori non riportano la chiave e sono corti', function (): void {
    $long = 'invalid key chiave-segreta-xyz '.str_repeat('x', 400);
    keyrFake(['*' => Http::response(['message' => $long, 'detail' => $long, 'code' => 20003], 400)]);

    $brevo = (new BrevoSms(['sms_brevo_key' => 'chiave-segreta-xyz']))->send('+393331234567', 'ciao', 'Alfa');
    $twilio = (new TwilioSms(['sms_twilio_sid' => 'ACfinto', 'sms_twilio_token' => 'chiave-segreta-xyz', 'sms_twilio_from' => '+390000000000']))->send('+393331234567', 'ciao', 'Alfa');
    foreach ([$brevo, $twilio] as $r) {
        expect($r['error'])->not->toContain('chiave-segreta-xyz')->and($r['error'])->toContain('***')->and(mb_strlen($r['error']))->toBeLessThanOrEqual(175);
    }

    foreach ([new BrevoNewsletter(['newsletter_brevo_key' => 'chiave-segreta-xyz']), new MailchimpNewsletter(['newsletter_mailchimp_key' => 'chiave-segreta-xyz'])] as $gateway) {
        try {
            $gateway->lists();
            $message = '';
        } catch (RuntimeException $e) {
            $message = $e->getMessage();
        }
        expect($message)->not->toBe('')->and($message)->not->toContain('chiave-segreta-xyz')->and(mb_strlen($message))->toBeLessThanOrEqual(175);
    }
});

it('i rifiuti di accesso e i limiti si dicono con parole nostre, senza il testo del fornitore', function (): void {
    keyrFake(['*' => Http::response(['message' => 'testo del fornitore da non ripetere'], 401)]);
    $r = (new BrevoSms(['sms_brevo_key' => 'k']))->send('+393331234567', 'ciao', 'Alfa');
    expect($r['error'])->toBe('Brevo: la chiave non è stata accettata.')->and($r['permanent'])->toBeTrue();

    keyrFake(['*' => Http::response(['message' => 'testo del fornitore da non ripetere'], 429)]);
    $r = (new BrevoSms(['sms_brevo_key' => 'k']))->send('+393331234567', 'ciao', 'Alfa');
    expect($r['error'])->toBe('Brevo: troppe richieste, riprova più tardi.');
});
