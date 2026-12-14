<?php

declare(strict_types=1);

use App\Modules\Comunicazioni\Services\SmsService;
use App\Modules\Portale\Contracts\Entitlements;
use App\Modules\Portale\Contracts\OrgEntitlements;
use Illuminate\Support\Facades\Http;

// saas:communications:status: sola lettura, dice cosa è spento, pronto o incompleto. Dati inventati.

beforeEach(function (): void {
    $this->org = $this->createOrg('Polisportiva Alfa');
    config(['wallet.apple' => ['p12_path' => null, 'p12_password' => null, 'cert_path' => null, 'key_path' => null, 'wwdr_path' => null]]);
    app()->instance(Entitlements::class, new class implements Entitlements
    {
        public function for(string $orgId): OrgEntitlements
        {
            return new OrgEntitlements(1, 'active', null, null, 150, 3, 5, ['communications' => [], 'member_area' => [], 'member_app' => []], null);
        }
    });
    Http::fake();
});

it('di partenza è tutto spento e non chiama nessuno', function (): void {
    config(['saas.communications.enabled' => false, 'saas.member_app.enabled' => false, 'saas.sumup.enabled' => false]);
    $this->artisan('saas:communications:status')
        ->expectsOutputToContain('App dei soci: SPENTA')
        ->expectsOutputToContain('SMS: SPENTA')
        ->expectsOutputToContain('Pagamenti SumUp: SPENTA')
        ->assertSuccessful();
    Http::assertNothingSent();
});

it('per un\'associazione dice cosa manca, e non mostra mai le chiavi', function (): void {
    config(['saas.communications.enabled' => true, 'saas.member_app.enabled' => true]);
    $this->artisan('saas:communications:status', ['--org' => $this->org->slug])
        ->expectsOutputToContain('App dei soci: PRONTA')
        ->expectsOutputToContain('SMS: DA COMPLETARE · manca: fornitore SMS non scelto; chiave SMS non salvata')
        ->expectsOutputToContain('Tessera nel Wallet: SPENTA')
        ->assertSuccessful();

    $this->orgContext()->run($this->org->id, fn () => app(SmsService::class)->saveSettings('brevo', 'Alfa', ['sms_brevo_key' => 'chiave-segreta']));
    $this->artisan('saas:communications:status', ['--org' => $this->org->slug])
        ->expectsOutputToContain('SMS: PRONTA')
        ->doesntExpectOutputToContain('chiave-segreta')
        ->assertSuccessful();
    Http::assertNothingSent();
});

it('con un indirizzo che non esiste si ferma', function (): void {
    $this->artisan('saas:communications:status', ['--org' => 'non-esiste'])->assertFailed();
});
