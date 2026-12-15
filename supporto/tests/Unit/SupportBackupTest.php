<?php

namespace Tests\Unit;

use App\Services\Backup\SupportBackup;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\TestCase;

class SupportBackupTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/supbk-'.bin2hex(random_bytes(4));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        exec('rm -rf '.escapeshellarg($this->dir));
    }

    private function fake(string $body): string
    {
        $f = $this->dir.'/mysqldump';
        file_put_contents($f, "#!/bin/sh\n".$body."\n");
        chmod($f, 0755);

        return $f;
    }

    private function db(): array
    {
        return ['host' => '127.0.0.1', 'port' => '3306', 'database' => 'x', 'username' => 'u', 'password' => 'segreta'];
    }

    /** Apre il file con la chiave privata di prova, stesso formato 2 del gestionale. */
    private function decrypt(string $file, string $pair): string
    {
        $in = fopen($file, 'rb');
        $this->assertSame("ASBK\x02", fread($in, 5));
        $len = unpack('n', fread($in, 2))[1];
        $json = fread($in, $len);
        $ad = "ASBK\x02".$json;
        $fileKey = sodium_crypto_box_seal_open(fread($in, 32 + SODIUM_CRYPTO_BOX_SEALBYTES), $pair);
        $state = sodium_crypto_secretstream_xchacha20poly1305_init_pull(fread($in, SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_HEADERBYTES), $fileKey);
        $plain = '';
        do {
            [$p, $tag] = sodium_crypto_secretstream_xchacha20poly1305_pull($state, fread($in, 65536 + SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_ABYTES), $ad);
            $plain .= $p;
        } while ($tag !== SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL);

        return $plain;
    }

    public function test_copia_cifrata_si_apre_con_la_chiave_privata_e_ha_sha256_giusto(): void
    {
        $pair = sodium_crypto_box_keypair();
        $pub = base64_encode(sodium_crypto_box_publickey($pair));
        // Sopra i 64 KiB per provare più blocchi; la password arriva solo nell'ambiente.
        $bin = $this->fake('head -c 200000 /dev/zero | tr "\0" "a"; test "$MYSQL_PWD" = segreta || exit 9');
        $at = CarbonImmutable::parse('2026-12-15 20:30:05', 'UTC');

        $r = (new SupportBackup)->dump($this->db(), $pub, $this->dir.'/b', $bin, $at);

        $this->assertSame('supporto/2026/12/supporto-20261215T203005Z.dump.enc', $r['path']);
        $file = $this->dir.'/b/'.$r['path'];
        $this->assertSame(str_repeat('a', 200000), $this->decrypt($file, $pair));
        $this->assertSame($r['sha256'], hash_file('sha256', $file));
        $json = json_decode(file_get_contents($file.'.json'), true);
        $this->assertSame('supporto', $json['database']);
        $this->assertSame($r['sha256'], $json['sha256']);
        $this->assertSame([], glob($this->dir.'/b/supporto/*/*/*.part'));
        $this->assertStringNotContainsString('segreta', file_get_contents($file));
    }

    public function test_se_il_dump_fallisce_non_resta_nessun_file(): void
    {
        $pub = base64_encode(sodium_crypto_box_publickey(sodium_crypto_box_keypair()));
        $bin = $this->fake('echo dati; echo "errore segreta boom" >&2; exit 2');

        try {
            (new SupportBackup)->dump($this->db(), $pub, $this->dir.'/b', $bin, CarbonImmutable::now('UTC'));
            $this->fail('Doveva fallire');
        } catch (\RuntimeException $e) {
            $this->assertStringNotContainsString('segreta', $e->getMessage());
            $this->assertStringContainsString('boom', $e->getMessage());
        }
        $this->assertSame([], glob($this->dir.'/b/supporto/*/*/*'));
    }

    public function test_senza_chiave_valida_non_parte(): void
    {
        $this->expectException(\RuntimeException::class);
        (new SupportBackup)->dump($this->db(), 'non-valida', $this->dir.'/b', $this->fake('echo x'), CarbonImmutable::now('UTC'));
    }

    public function test_pulizia_toglie_solo_oltre_30_giorni(): void
    {
        $now = CarbonImmutable::parse('2026-12-15 12:00:00', 'UTC');
        foreach (['20261110T020000Z' => '2026/11', '20261120T020000Z' => '2026/11'] as $ts => $ym) {
            @mkdir($this->dir."/b/supporto/$ym", 0700, true);
            touch($this->dir."/b/supporto/$ym/supporto-$ts.dump.enc");
            touch($this->dir."/b/supporto/$ym/supporto-$ts.dump.enc.json");
        }

        $this->assertSame(1, (new SupportBackup)->prune($this->dir.'/b', 30, $now));
        $this->assertFileDoesNotExist($this->dir.'/b/supporto/2026/11/supporto-20261110T020000Z.dump.enc.json');
        $this->assertFileExists($this->dir.'/b/supporto/2026/11/supporto-20261120T020000Z.dump.enc');
    }
}
