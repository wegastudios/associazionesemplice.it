<?php

declare(strict_types=1);

use App\Modules\AreaSoci\Payments\KlarnaRules;
use App\Modules\AreaSoci\Payments\SatispayRules;

// Casi portati dal plugin (SatispayRules, KlarnaRules): dati inventati, nessuna rete.

it('Klarna: solo se attivo, in euro, tra 35 e 10.000 euro e con un\'email valida', function (): void {
    expect(KlarnaRules::check(true, 5000, 'anna@example.test'))->toBe(['ok' => true, 'reason' => '']);
    expect(KlarnaRules::check(false, 5000, 'anna@example.test')['ok'])->toBeFalse();
    expect(KlarnaRules::check(true, 5000, 'anna@example.test', 'usd')['reason'])->toContain('euro');
    expect(KlarnaRules::check(true, 3499, 'anna@example.test')['reason'])->toBe('Klarna accetta importi da 35,00 € a 10.000,00 €.');
    expect(KlarnaRules::check(true, 1000001, 'anna@example.test')['ok'])->toBeFalse();
    expect(KlarnaRules::check(true, 3500, 'anna@example.test')['ok'])->toBeTrue();
    expect(KlarnaRules::check(true, 5000, '')['reason'])->toContain('email');
    expect(KlarnaRules::check(true, 5000, 'non-una-email')['ok'])->toBeFalse();
});

it('Klarna: la carta resta sempre, Klarna si aggiunge a mano; una sessione non pagata si aspetta', function (): void {
    expect(KlarnaRules::paymentMethodTypes(false))->toBe(['card'])->and(KlarnaRules::paymentMethodTypes(true))->toBe(['card', 'klarna']);
    expect(KlarnaRules::isDeferred(['payment_status' => 'unpaid', 'status' => 'complete']))->toBeTrue();
    expect(KlarnaRules::isDeferred(['payment_status' => 'unpaid']))->toBeTrue();
    expect(KlarnaRules::isDeferred(['payment_status' => 'paid', 'status' => 'complete']))->toBeFalse();
    expect(KlarnaRules::isDeferred(['payment_status' => 'unpaid', 'status' => 'open']))->toBeFalse();
});

it('Satispay: indirizzi, impronta del corpo, stringa da firmare e intestazione Authorization', function (): void {
    expect(SatispayRules::base('live'))->toBe('https://authservices.satispay.com')
        ->and(SatispayRules::base('altro'))->toBe('https://staging.authservices.satispay.com')
        ->and(SatispayRules::host('https://staging.authservices.satispay.com'))->toBe('staging.authservices.satispay.com');
    expect(SatispayRules::digest(''))->toBe('SHA-256=47DEQpj8HBSa+/TImW+5JCeuQeRkm5NMpJWZG3hSuFU=');
    expect(SatispayRules::httpDate(0))->toBe('Thu, 01 Jan 1970 00:00:00 GMT');
    expect(SatispayRules::signingString('POST', '/g_business/v1/payments', 'h.example', 'D', 'X'))
        ->toBe("(request-target): post /g_business/v1/payments\nhost: h.example\ndate: D\ndigest: X");
    expect(SatispayRules::authorization('k1', 'c2ln'))->toBe('Signature keyId="k1", algorithm="rsa-sha256", headers="(request-target) host date digest", signature="c2ln"');
    expect(SatispayRules::callbackUrl('https://a.example/x'))->toBe('https://a.example/x?payment_id={uuid}')
        ->and(SatispayRules::callbackUrl('https://a.example/x?a=1'))->toBe('https://a.example/x?a=1&payment_id={uuid}');
});

it('Satispay: il corpo del pagamento ha il totale in centesimi e il codice esterno', function (): void {
    $p = SatispayRules::paymentPayload([['label' => 'Tessera 2026', 'amount_cents' => 2500], ['label' => 'Donazione', 'amount_cents' => 500, 'donation' => true]], 'pay-1', 'https://a.example/cb?payment_id={uuid}', 'https://a.example/ok', 'Alfa');
    expect($p)->toMatchArray(['flow' => 'MATCH_CODE', 'amount_unit' => 3000, 'currency' => 'EUR', 'external_code' => 'pay-1', 'description' => 'Alfa: Tessera 2026, Donazione']);
});

it('Satispay: accettato, fallito, importo incassato solo in euro, identificativo pulito', function (): void {
    expect(SatispayRules::isAccepted(['status' => 'accepted']))->toBeTrue()->and(SatispayRules::isAccepted(['status' => 'PENDING']))->toBeFalse();
    foreach (['CANCELED', 'cancelled', 'EXPIRED'] as $s) {
        expect(SatispayRules::isFailed(['status' => $s]))->toBeTrue();
    }
    expect(SatispayRules::isFailed(['status' => 'PENDING']))->toBeFalse();
    expect(SatispayRules::paidEurCents(['amount_unit' => 1250, 'currency' => 'EUR']))->toBe(1250)
        ->and(SatispayRules::paidEurCents(['amount_unit' => 1250]))->toBe(1250)
        ->and(SatispayRules::paidEurCents(['amount_unit' => 1250, 'currency' => 'USD']))->toBe(0)
        ->and(SatispayRules::paidEurCents(['amount_unit' => -5]))->toBe(0);
    expect(SatispayRules::cleanId('ab-12_C/../x y'))->toBe('ab-12_Cxy');
});

it('Satispay: la configurazione chiede il collegamento e l\'https per il reale', function (): void {
    expect(SatispayRules::validate([])['errors'])->toHaveCount(1);
    $ok = ['satispay_key_id' => 'k', 'satispay_private_key' => 'p'];
    expect(SatispayRules::validate($ok))->toBe(['errors' => [], 'warnings' => []]);
    expect(SatispayRules::validate($ok + ['satispay_mode' => 'live'])['warnings'])->toHaveCount(1);
    expect(SatispayRules::validate($ok + ['site_https' => false]))->toMatchArray(['errors' => []])
        ->and(SatispayRules::validate($ok + ['site_https' => false])['warnings'])->toHaveCount(1);
    expect(SatispayRules::validate($ok + ['site_https' => false, 'satispay_mode' => 'live'])['errors'])->toHaveCount(1);
});
