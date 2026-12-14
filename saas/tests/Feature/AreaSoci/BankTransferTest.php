<?php

declare(strict_types=1);

use App\Modules\AreaSoci\Http\Controllers\StaffLinkController;
use App\Modules\AreaSoci\Mail\BankMail;
use App\Modules\Core\Contracts\BankTransfer;
use App\Modules\Core\Contracts\OrgRole;
use App\Modules\Portale\Contracts\Entitlements;
use App\Modules\Portale\Contracts\OrgEntitlements;
use App\Modules\Soci\Models\Person;
use Illuminate\Support\Facades\Mail;
use Inertia\Testing\AssertableInertia as Assert;

// Il bonifico dell'area soci (dal plugin): IBAN inventato di prova.

beforeEach(function (): void {
    app()->instance(Entitlements::class, new class implements Entitlements
    {
        public function for(string $orgId): OrgEntitlements
        {
            return new OrgEntitlements(1, 'active', null, null, 150, 3, 5, ['member_area' => [], 'treasury' => [], 'fiscal' => []], null);
        }
    });
    $this->org = $this->createOrg('Circolo Bonifico');
    $this->owner = $this->createUser('own@example.com', twoFactor: true);
    $this->addOperator($this->org, $this->owner, OrgRole::Owner);
});

function bankSave(object $test, array $data): object
{
    return $test->actingAs($test->owner)->withSession(['auth.password_confirmed_at' => time()])
        ->put('/gestionale/pagamenti-online/bonifico', $data);
}

it('salva solo IBAN validi, di partenza è spento e un cambio avvisa gli amministratori', function (): void {
    Mail::fake();
    $this->orgContext()->run($this->org->id, fn () => expect(app(BankTransfer::class)->enabled())->toBeFalse());

    bankSave($this, ['enabled' => true, 'accounts' => [['iban' => 'IT60X0542811101000000123457']]])->assertSessionHasErrors('accounts.0.iban');
    bankSave($this, ['enabled' => true, 'accounts' => [['iban' => '']]])->assertSessionHasErrors('accounts.0.iban');
    Mail::assertNothingSent();
    Mail::assertNothingQueued();

    bankSave($this, ['enabled' => true, 'in_reminders' => true, 'accounts' => [['iban' => 'it60 x054 2811 1010 0000 0123 456', 'holder' => 'Circolo <b>Bonifico</b>']]])
        ->assertSessionHas('status');
    $this->orgContext()->run($this->org->id, function (): void {
        $fake = app(Entitlements::class);
        app()->forgetScopedInstances();
        app()->instance(Entitlements::class, $fake);
        $bank = app(BankTransfer::class);
        expect($bank->enabled())->toBeTrue()->and($bank->inReminders())->toBeTrue()
            ->and($bank->accounts()[0]['iban'])->toBe('IT60X0542811101000000123456')->and($bank->accounts()[0]['holder'])->toBe('Circolo Bonifico')
            ->and(implode("\n", $bank->lines(BankTransfer::reason('Verdi', 'Anna', ['Quota 2026']))))
            ->toContain('IBAN: IT60 X054 2811 1010 0000 0123 456')->toContain('Causale: Verdi Anna - Quota 2026');
    });
    $sent = Mail::queued(BankMail::class)->concat(Mail::sent(BankMail::class));
    expect($sent)->not->toBeEmpty()->and($sent->first()->body)->toContain('IT** **** 3456')->not->toContain('IT60X0542811101000000123456');

    $this->actingAs($this->owner)->get('/gestionale/pagamenti-online')->assertInertia(fn (Assert $p) => $p->where('bank.enabled', true)->where('bank.accounts.0.iban', 'IT60X0542811101000000123456'));
});

it('chi non può cambiare le impostazioni non cambia l\'IBAN', function (): void {
    $op = $this->createUser('seg@example.com', twoFactor: true);
    $this->addOperator($this->org, $op, OrgRole::Operator);
    $this->actingAs($op)->withSession(['auth.password_confirmed_at' => time()])
        ->put('/gestionale/pagamenti-online/bonifico', ['enabled' => true, 'accounts' => [['iban' => 'IT60X0542811101000000123456']]])->assertForbidden();
});

it('il socio vede le coordinate e se le fa mandare solo al proprio indirizzo', function (): void {
    Mail::fake();
    $anna = $this->orgContext()->run($this->org->id, fn () => Person::create(['first_name' => 'Anna', 'last_name' => 'Verdi', 'email' => 'anna@example.com']));
    bankSave($this, ['enabled' => true, 'accounts' => [['iban' => 'IT60X0542811101000000123456']]])->assertSessionHas('status');

    $host = 'http://'.$this->org->slug.'.associazionesemplice.it';
    $link = (string) $this->actingAs($this->owner)->postJson("/gestionale/soci/{$anna->id}/area-soci/link")->json('link');
    $cookie = (string) $this->post($host.substr($link, strlen(StaffLinkController::baseUrl($this->org->slug))))->getCookie('as_socio', false)?->getValue();

    $this->withUnencryptedCookie('as_socio', $cookie)->get($host.'/area/paga')
        ->assertInertia(fn (Assert $p) => $p->where('bank.accounts.0.iban_text', 'IT60 X054 2811 1010 0000 0123 456'));
    $this->withUnencryptedCookie('as_socio', $cookie)->post($host.'/area/bonifico/email')->assertSessionHas('status');
    $mails = Mail::queued(BankMail::class)->concat(Mail::sent(BankMail::class))->filter(fn (BankMail $m): bool => $m->hasTo('anna@example.com'));
    expect($mails)->toHaveCount(1)->and($mails->first()->body)->toContain('Causale: Verdi Anna')->toContain('IBAN: IT60 X054 2811 1010 0000 0123 456');
});
