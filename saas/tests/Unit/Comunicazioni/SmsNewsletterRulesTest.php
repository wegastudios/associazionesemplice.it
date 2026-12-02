<?php

declare(strict_types=1);

use App\Modules\Comunicazioni\Rules\NewsletterRules as N;
use App\Modules\Comunicazioni\Rules\SmsRules as S;

// Casi portati da BlockERulesTest del plugin (SMS e newsletter).

/** @return array<string, mixed> */
function nlPerson(array $over = []): array
{
    return $over + ['type' => 'ordinary', 'email' => 'Anna@Example.it', 'first_name' => 'Anna', 'last_name' => 'Rossi',
        'active_until' => '2026-12-31', 'suspended_at' => null, 'anonymized_at' => null];
}

it('porta i numeri in formato E.164 e li nasconde nei registri', function (): void {
    expect(S::e164('333 123 4567'))->toBe('+393331234567')
        ->and(S::e164('0039 333-1234567'))->toBe('+393331234567')
        ->and(S::e164('+44 7911 123456'))->toBe('+447911123456')
        ->and(S::e164('12'))->toBe('')
        ->and(S::e164(''))->toBe('')
        ->and(S::mask('+393331234567'))->toBe('+39 ••• 567');
});

it('misura gli SMS: GSM-7, estensioni, UCS-2 con le emoji', function (): void {
    expect(S::measure('Ciao'))->toBe(['encoding' => 'GSM-7', 'units' => 4, 'parts' => 1])
        ->and(S::measure(str_repeat('a', 160))['parts'])->toBe(1)
        ->and(S::measure(str_repeat('a', 161))['parts'])->toBe(2)
        ->and(S::measure('€')['units'])->toBe(2)
        ->and(S::measure('èéùìòà')['units'])->toBe(6)
        ->and(S::measure('Ciao 😀')['encoding'])->toBe('UCS-2')
        ->and(S::measure(str_repeat('a', 70).'😀')['parts'])->toBe(2)
        ->and(S::measure('')['parts'])->toBe(0);
});

it('personalizza e controlla il testo', function (): void {
    expect(S::personalize("Ciao {nome},  da {associazione}\r\n", 'Anna', 'Pro Loco'))->toBe('Ciao Anna, da Pro Loco')
        ->and(S::checkText('ok'))->toBeNull()
        ->and(S::checkText('  '))->not->toBeNull()
        ->and(S::checkText(str_repeat('x', S::MAX_CHARS + 1)))->not->toBeNull()
        ->and(S::reminderText('Pro Loco', 'Tessera in scadenza', "La tua tessera\nscade il 31/12."))->toBe('Pro Loco: Tessera in scadenza. La tua tessera scade il 31/12.')
        ->and(mb_strlen(S::truncate(str_repeat('a', 50), 10)))->toBe(10);
});

it('pulisce il mittente e decide i nuovi tentativi', function (): void {
    expect(S::cleanSender('Associazione Semplice APS'))->toBe('Associazion')
        ->and(S::cleanSender('ASSOC-1'))->toBe('ASSOC1')
        ->and(S::cleanSender('+393331234567'))->toBe('+393331234567')
        ->and(S::retryAfterMinutes(1, false))->toBe(15)
        ->and(S::retryAfterMinutes(2, false))->toBe(120)
        ->and(S::retryAfterMinutes(3, false))->toBeNull()
        ->and(S::retryAfterMinutes(1, true))->toBeNull();
});

it('iscrive alla newsletter solo con consenso, email valida e persona non anonimizzata', function (): void {
    $today = '2026-06-15';
    expect(N::action(nlPerson(), false, null, $today, false))->toBe(N::SKIP)
        ->and(N::action(nlPerson(), true, null, $today, false))->toBe(N::SUBSCRIBE)
        ->and(N::action(nlPerson(['email' => 'non-una-email']), true, null, $today, false))->toBe(N::SKIP)
        ->and(N::action(nlPerson(['email' => '']), true, null, $today, false))->toBe(N::SKIP)
        ->and(N::action(nlPerson(['anonymized_at' => '2026-01-01']), true, null, $today, false))->toBe(N::SKIP);
});

it('tiene, toglie o reiscrive in base a ciò che è già nella lista', function (): void {
    $today = '2026-06-15';
    $synced = ['status' => 'subscribed', 'email' => 'anna@example.it', 'hash' => N::hash(N::contact(nlPerson(), $today), false)];
    expect(N::action(nlPerson(), true, $synced, $today, false))->toBe(N::KEEP)
        ->and(N::action(nlPerson(), false, $synced, $today, false))->toBe(N::REMOVE)
        ->and(N::action(nlPerson(['email' => null, 'anonymized_at' => '2026-06-01']), true, $synced, $today, false))->toBe(N::REMOVE)
        ->and(N::action(nlPerson(['email' => 'nuova@example.it']), true, $synced, $today, false))->toBe(N::SUBSCRIBE)
        ->and(N::action(nlPerson(['first_name' => 'Anna Maria']), true, $synced, $today, false))->toBe(N::SUBSCRIBE)
        ->and(N::action(nlPerson(), true, $synced, $today, true))->toBe(N::SUBSCRIBE)
        ->and(N::action(nlPerson(), false, ['status' => 'removed', 'email' => '', 'hash' => null], $today, false))->toBe(N::SKIP)
        ->and(N::action(nlPerson(), false, ['status' => 'remove_err', 'email' => 'anna@example.it', 'hash' => null], $today, false))->toBe(N::REMOVE);
});

it('prepara il contatto e lo stato della tessera', function (): void {
    $today = '2026-06-15';
    $c = N::contact(nlPerson(), $today);
    expect($c['email'])->toBe('anna@example.it')
        ->and($c['type'])->toBe('Socio ordinario')
        ->and($c['card'])->toBe('attiva')
        ->and(N::cardState(nlPerson(['active_until' => '2026-06-14']), $today))->toBe('scaduta')
        ->and(N::cardState(nlPerson(['suspended_at' => '2026-01-01']), $today))->toBe('sospesa')
        ->and(N::cardState(nlPerson(['type' => 'guest']), $today))->toBe('nessuna')
        ->and(N::cardState(nlPerson(['type' => 'founder', 'active_until' => null]), $today))->toBe('attiva')
        ->and(N::mailchimpHash(' Anna@Example.it '))->toBe(hash('md5', 'anna@example.it'))
        ->and(N::mailchimpDc('abcdef-us21'))->toBe('us21')
        ->and(N::mailchimpDc('abcdef'))->toBe('');
});
