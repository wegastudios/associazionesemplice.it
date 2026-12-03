<?php

declare(strict_types=1);

use App\Modules\AreaSoci\Push\WebPushCrypto as W;

// Casi portati dal plugin (WebPushTest): esempio dell'appendice A di RFC 8291, cifratura e decifratura, firma VAPID. Dati inventati.

beforeEach(function (): void {
    if (! W::supported()) {
        $this->markTestSkipped('openssl non disponibile');
    }
});

it('RFC 8291, appendice A: stessi valori dell\'esempio', function (): void {
    $d = W::unb64u('yfWPiYE-n46HLnH0KqZOF1fJJU3MYrct3AELtAQ-oRw');
    $asPub = W::unb64u('BP4z9KsN6nGRTbVYI_c7VJSPQTBtkgcy27mlmlMoZIIgDll6e3vCYLocInmYWAmS6TlzAC8wEqKK6PBru3jl7A8');
    $uaPub = W::unb64u('BCVxsr7N_eNgVRqvHtD0zTZsEc6-VV-JvLexhqUzORcxaOzi6-AYWXvTBHm4bjyPjs7Vd8pZGH6SRpkNtoIAiw4');
    $auth = W::unb64u('BTBZMqHH6r4Tts7J_aSIgg');
    $salt = W::unb64u('DGv6ra1nlYgDCS1FRnbzlw');
    $plain = 'When I grow up, I want to be a watermelon';
    $p = W::parts($plain, $uaPub, $auth, ['pem' => W::privatePem($d, $asPub), 'public' => $asPub], $salt);

    expect(W::b64u($p['ecdh']))->toBe('kyrL1jIIOHEzg3sM2ZWRHDRB62YACZhhSlknJ672kSs')
        ->and(W::b64u($p['prk_key']))->toBe('Snr3JMxaHVDXHWJn5wdC52WjpCtd2EIEGBykDcZW32k')
        ->and(W::b64u($p['ikm']))->toBe('S4lYMb_L0FxCeq0WhDx813KgSYqU26kOyzWUdsXYyrg')
        ->and(W::b64u($p['cek']))->toBe('oIhVW04MRdy2XN9CiKLxTg')
        ->and(W::b64u($p['nonce']))->toBe('4h_95klXJ5E_qnoN')
        ->and(W::b64u($p['header']))->toBe('DGv6ra1nlYgDCS1FRnbzlwAAEABBBP4z9KsN6nGRTbVYI_c7VJSPQTBtkgcy27mlmlMoZIIgDll6e3vCYLocInmYWAmS6TlzAC8wEqKK6PBru3jl7A8')
        ->and(strlen($p['ciphertext']))->toBe(strlen($plain) + 1 + 16)
        ->and(substr(W::b64u($p['ciphertext']), 0, 15))->toBe('8pfeW0KbunFT06S')
        ->and(openssl_decrypt(substr($p['ciphertext'], 0, -16), 'aes-128-gcm', $p['cek'], OPENSSL_RAW_DATA, $p['nonce'], substr($p['ciphertext'], -16)))->toBe($plain."\x02");
});

it('cifra con chiavi nuove e si decifra come farebbe il browser', function (): void {
    $ua = W::newKeypair();
    $auth = random_bytes(16);
    $body = W::encrypt('{"title":"Ciao","body":"Prova àèì"}', $ua['public'], $auth);
    $salt = substr($body, 0, 16);
    $asPub = substr($body, 21, 65);
    $ct = substr($body, 86);
    $ecdh = openssl_pkey_derive(openssl_pkey_get_public(W::publicPem($asPub)), openssl_pkey_get_private($ua['pem']), 32);
    $prkKey = hash_hmac('sha256', $ecdh, $auth, true);
    $ikm = substr(hash_hmac('sha256', "WebPush: info\0".$ua['public'].$asPub."\x01", $prkKey, true), 0, 32);
    $prk = hash_hmac('sha256', $ikm, $salt, true);
    $cek = substr(hash_hmac('sha256', "Content-Encoding: aes128gcm\0\x01", $prk, true), 0, 16);
    $nonce = substr(hash_hmac('sha256', "Content-Encoding: nonce\0\x01", $prk, true), 0, 12);

    expect(unpack('N', substr($body, 16, 4))[1])->toBe(4096)->and(ord($body[20]))->toBe(65)
        ->and(openssl_decrypt(substr($ct, 0, -16), 'aes-128-gcm', $cek, OPENSSL_RAW_DATA, $nonce, substr($ct, -16)))->toBe('{"title":"Ciao","body":"Prova àèì"}'."\x02");
});

it('rifiuta chiavi della sottoscrizione non valide', function (): void {
    expect(fn () => W::encrypt('x', 'corta', 'auth-troppo-corta'))->toThrow(InvalidArgumentException::class);
});

it('la firma VAPID si verifica e non regge se il testo cambia', function (): void {
    $k = W::newKeypair();
    $jwt = W::jwt('https://fcm.googleapis.com', 'mailto:info@example.org', $k['pem'], 2000000000);
    [$h, $c, $s] = explode('.', $jwt);
    $claims = json_decode(W::unb64u($c), true);

    expect(json_decode(W::unb64u($h), true))->toBe(['typ' => 'JWT', 'alg' => 'ES256'])->and($claims['aud'])->toBe('https://fcm.googleapis.com')->and($claims['exp'])->toBe(2000000000)
        ->and(strlen(W::unb64u($s)))->toBe(64)
        ->and(openssl_verify($h.'.'.$c, W::rawToDer(W::unb64u($s)), W::publicPem($k['public']), OPENSSL_ALGO_SHA256))->toBe(1)
        ->and(openssl_verify($h.'.'.$c.'x', W::rawToDer(W::unb64u($s)), W::publicPem($k['public']), OPENSSL_ALGO_SHA256))->toBe(0);
    $raw = str_repeat("\x80", 32).str_repeat("\x01", 31)."\x00";
    expect(W::derToRaw(W::rawToDer($raw)))->toBe($raw);
});

it('accetta solo gli indirizzi dei servizi di push noti', function (): void {
    foreach (['https://fcm.googleapis.com/fcm/send/abc', 'https://updates.push.services.mozilla.com/wpush/v2/abc', 'https://web.push.apple.com/abc', 'https://wns2-par02p.notify.windows.com/w/?token=x'] as $ok) {
        expect(W::allowedEndpoint($ok))->toBeTrue($ok);
    }
    foreach (['http://fcm.googleapis.com/x', 'https://evil.example.com/x', 'https://fcm.googleapis.com.evil.com/x', 'https://evilgoogleapis.com/x', 'https://127.0.0.1/x',
        'https://user:pw@fcm.googleapis.com/x', 'https://fcm.googleapis.com:8443/x', 'javascript:alert(1)',
        'https://storage.googleapis.com/x', 'https://push.services.mozilla.org/x', 'https://notify.windows.com/x', 'https://push.apple.com/x'] as $bad) {
        expect(W::allowedEndpoint($bad))->toBeFalse($bad);
    }
});
