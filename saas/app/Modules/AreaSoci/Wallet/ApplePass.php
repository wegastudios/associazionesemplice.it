<?php

declare(strict_types=1);

namespace App\Modules\AreaSoci\Wallet;

use InvalidArgumentException;
use SensitiveParameter;
use ZipArchive;

/**
 * Tessera per Apple Wallet (.pkpass, dal plugin): zip con pass.json, icone, manifesto con gli hash e firma PKCS#7 staccata
 * fatta con il certificato «Pass Type ID» dell'associazione e il certificato intermedio WWDR di Apple.
 *
 * @phpstan-type Cfg array{pass_type: string, team: string, cert: string, key: string, wwdr: string}
 * @phpstan-type Card array{serial: string, name: string, type: string, card_number: string, until_text: string, expires_iso: string|null, org: string, color: string, url: string, description: string, id: string}
 */
final class ApplePass
{
    /**
     * @param  Cfg  $cfg
     * @param  Card  $card
     */
    public static function build(array $cfg, array $card): string
    {
        if (! WalletCredentials::supported()) {
            throw new InvalidArgumentException('Questo server non può creare le tessere per Apple Wallet (servono le estensioni zip e openssl di PHP).');
        }
        $rgb = Png::rgb($card['color']);
        $fg = Png::isLight($rgb) ? 'rgb(0, 0, 0)' : 'rgb(255, 255, 255)';
        $pass = [
            'formatVersion' => 1,
            'passTypeIdentifier' => $cfg['pass_type'],
            'teamIdentifier' => $cfg['team'],
            'organizationName' => $card['org'],
            'serialNumber' => $card['serial'],
            'description' => $card['description'],
            'logoText' => $card['org'],
            'foregroundColor' => $fg,
            'labelColor' => $fg,
            'backgroundColor' => sprintf('rgb(%d, %d, %d)', $rgb[0], $rgb[1], $rgb[2]),
            'generic' => [
                'primaryFields' => [['key' => 'name', 'label' => 'SOCIO', 'value' => $card['name']]],
                'secondaryFields' => [
                    ['key' => 'card', 'label' => 'TESSERA N.', 'value' => $card['card_number']],
                    ['key' => 'type', 'label' => 'TIPO', 'value' => $card['type']],
                ],
                'auxiliaryFields' => [['key' => 'valid', 'label' => 'VALIDA FINO AL', 'value' => $card['until_text']]],
                'backFields' => [['key' => 'info', 'label' => 'Informazioni', 'value' => 'Il periodo indicato è quello di quando la tessera è stata emessa: la validità si controlla ogni volta in quel momento.']],
            ],
        ];
        if ($card['url'] !== '') {
            $code = ['format' => 'PKBarcodeFormatQR', 'message' => $card['url'], 'messageEncoding' => 'iso-8859-1'];
            $pass['barcodes'] = [$code];
            $pass['barcode'] = $code; // iOS precedenti alla 9
        }
        if ($card['expires_iso'] !== null) {
            $pass['expirationDate'] = $card['expires_iso'];
        }
        $files = [
            'pass.json' => json_encode($pass, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            'icon.png' => Png::solid(29, 29, $rgb[0], $rgb[1], $rgb[2]),
            'icon@2x.png' => Png::solid(58, 58, $rgb[0], $rgb[1], $rgb[2]),
            'icon@3x.png' => Png::solid(87, 87, $rgb[0], $rgb[1], $rgb[2]),
        ];
        $manifest = [];
        foreach ($files as $name => $bytes) {
            $manifest[$name] = hash('sha1', $bytes); // SHA-1 lo chiede Apple per il manifesto del pass (non è un uso di sicurezza: la firma copre il manifesto)
        }
        $manifestJson = json_encode($manifest, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $signature = self::sign($manifestJson, $cfg);

        // File temporanei con tmpfile(): spariscono da soli alla chiusura, senza nomi da pulire.
        $handle = self::temp();
        $zip = new ZipArchive;
        if ($zip->open(self::path($handle), ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new InvalidArgumentException('Impossibile creare il file della tessera.');
        }
        foreach ($files as $name => $bytes) {
            $zip->addFromString($name, $bytes);
        }
        $zip->addFromString('manifest.json', $manifestJson);
        $zip->addFromString('signature', $signature);
        $zip->close();
        $bytes = (string) file_get_contents(self::path($handle));
        fclose($handle);

        return $bytes;
    }

    /** @return resource */
    private static function temp()
    {
        return tmpfile() ?: throw new InvalidArgumentException('Impossibile creare un file temporaneo.');
    }

    /** @param  resource  $handle */
    private static function path($handle): string
    {
        $uri = stream_get_meta_data($handle)['uri'] ?? '';

        return is_string($uri) ? $uri : '';
    }

    /** @param  Cfg  $cfg */
    public static function sign(string $manifestJson, #[SensitiveParameter] array $cfg): string
    {
        $cert = @openssl_x509_read($cfg['cert']);
        $key = @openssl_pkey_get_private($cfg['key']);
        if ($cert === false || $key === false) {
            throw new InvalidArgumentException('Certificato o chiave per Apple Wallet non validi: ricaricali dal gestionale.');
        }
        $in = self::temp();
        $out = self::temp();
        $wwdr = self::temp();
        try {
            file_put_contents(self::path($in), $manifestJson);
            file_put_contents(self::path($wwdr), $cfg['wwdr']);
            if (! openssl_pkcs7_sign(self::path($in), self::path($out), $cert, $key, [], PKCS7_BINARY | PKCS7_DETACHED, self::path($wwdr))) {
                throw new InvalidArgumentException('Firma della tessera non riuscita: controlla il certificato e il certificato intermedio WWDR.');
            }

            return self::smimeToDer((string) file_get_contents(self::path($out)));
        } finally {
            fclose($in);
            fclose($out);
            fclose($wwdr);
        }
    }

    /** Estrae la firma (base64) dal messaggio S/MIME di OpenSSL e la restituisce in binario. */
    public static function smimeToDer(string $smime): string
    {
        $s = str_replace("\r\n", "\n", $smime);
        if (preg_match('/filename="smime\.p7s"\n\n(.+?)\n+------/s', $s, $m) !== 1) {
            throw new InvalidArgumentException('Firma della tessera non leggibile.');
        }
        $der = base64_decode($m[1], false);
        if ($der === false || $der === '') {
            throw new InvalidArgumentException('Firma della tessera non leggibile.');
        }

        return $der;
    }
}
