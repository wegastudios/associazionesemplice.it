<?php

declare(strict_types=1);

namespace App\Services\Backup;

use Carbon\CarbonImmutable;
use RuntimeException;

/**
 * Copia cifrata del database del supporto: mysqldump → cifratura (stesso formato del gestionale) → file.
 * Nessun file in chiaro su disco; password solo nell'ambiente del processo, mai nella riga di comando né nei log;
 * se il dump fallisce il file parziale si cancella. Percorso: supporto/AAAA/MM/supporto-AAAAMMGGTHHMMSSZ.dump.enc (+ .json).
 */
final class SupportBackup
{
    public const NAME = 'supporto';

    /**
     * @param  array{host: string, port: string, database: string, username: string, password: string, socket?: string}  $db
     * @return array{path: string, size: int, sha256: string}
     */
    public function dump(array $db, string $publicKey, string $root, string $mysqldump, CarbonImmutable $at, string $env = 'production'): array
    {
        $key = base64_decode($publicKey, true);
        if ($key === false || strlen($key) !== SODIUM_CRYPTO_BOX_PUBLICKEYBYTES) {
            throw new RuntimeException('Chiave pubblica dei backup mancante o non valida.');
        }

        $rel = sprintf('%s/%s/%s-%s.dump.enc', self::NAME, $at->utc()->format('Y/m'), self::NAME, $at->utc()->format('Ymd\THis\Z'));
        $final = rtrim($root, '/\\').'/'.$rel;
        $part = $final.'.part';
        if (! is_dir(dirname($final)) && ! mkdir(dirname($final), 0700, true) && ! is_dir(dirname($final))) {
            throw new RuntimeException('Cartella dei backup non scrivibile.');
        }

        $args = [$mysqldump, '--single-transaction', '--quick', '--no-tablespaces', '--triggers', '--default-character-set=utf8mb4',
            '--host='.$db['host'], '--port='.$db['port'], '--user='.$db['username']];
        if (($db['socket'] ?? '') !== '') {
            $args[] = '--socket='.$db['socket'];
        }
        $args[] = $db['database'];

        $errFile = tempnam(sys_get_temp_dir(), 'supbk');
        $process = proc_open($args, [1 => ['pipe', 'w'], 2 => ['file', $errFile, 'w']], $pipes, null, ['MYSQL_PWD' => $db['password'], 'PATH' => getenv('PATH') ?: '/usr/bin:/bin']);
        if (! is_resource($process)) {
            throw new RuntimeException('mysqldump non avviabile.');
        }

        $out = fopen($part, 'wb');
        if ($out === false) {
            proc_terminate($process);
            throw new RuntimeException('File di backup non scrivibile.');
        }
        chmod($part, 0600);
        $enc = new BackupEncryptor($key, ['created_at' => $at->utc()->format('Y-m-d\TH:i:s\Z'), 'database' => self::NAME, 'env' => $env]);
        $hash = hash_init('sha256');
        $size = 0;
        $ok = false;
        try {
            while (! feof($pipes[1])) {
                $chunk = fread($pipes[1], 65536);
                if ($chunk === false) {
                    break;
                }
                if ($chunk !== '') {
                    $this->put($out, $hash, $size, $enc->write($chunk));
                }
            }
            $code = proc_close($process);
            $process = null;
            if ($code !== 0) {
                throw new RuntimeException('mysqldump non riuscito (codice '.$code.')'.$this->firstError($errFile, $db['password']));
            }
            $this->put($out, $hash, $size, $enc->finish());
            $ok = true;
        } finally {
            if (is_resource($pipes[1])) {
                fclose($pipes[1]);
            }
            if (is_resource($process)) {
                proc_terminate($process);
                proc_close($process);
            }
            fclose($out);
            @unlink($errFile);
            if (! $ok) {
                @unlink($part);
            }
        }
        if (! rename($part, $final)) {
            @unlink($part);
            throw new RuntimeException('File di backup non spostabile.');
        }

        $sha = hash_final($hash);
        $json = json_encode(['database' => self::NAME, 'created_at' => $at->utc()->toIso8601String(), 'size' => $size, 'sha256' => $sha,
            'engine' => 'mysqldump', 'tables' => (object) [], 'estimated' => []], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);
        // Il .json per ultimo: il PC considera completa la copia solo quando c'è.
        if (file_put_contents($final.'.json', $json) === false) {
            @unlink($final);
            throw new RuntimeException('Descrizione del backup (.json) non scrivibile.');
        }

        return ['path' => $rel, 'size' => $size, 'sha256' => $sha];
    }

    /** Toglie le copie più vecchie di $days giorni (ora UTC del nome del file). */
    public function prune(string $root, int $days, CarbonImmutable $now): int
    {
        $removed = 0;
        $limit = $now->utc()->subDays($days)->format('Ymd\THis\Z');
        foreach (glob(rtrim($root, '/\\').'/'.self::NAME.'/*/*/'.self::NAME.'-*.dump.enc') ?: [] as $file) {
            if (preg_match('/-(\d{8}T\d{6}Z)\.dump\.enc$/', $file, $m) === 1 && $m[1] < $limit) {
                @unlink($file.'.json');
                $removed += @unlink($file) ? 1 : 0;
            }
        }

        return $removed;
    }

    /** Prima riga utile dell'errore di mysqldump, senza password e accorciata. */
    private function firstError(string $file, string $password): string
    {
        foreach (@file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            $line = trim((string) preg_replace('/[^\P{C}]+/u', ' ', $line));
            if ($line !== '' && stripos($line, 'Using a password') === false) {
                return ': '.mb_substr($password === '' ? $line : str_replace($password, '***', $line), 0, 200);
            }
        }

        return '';
    }

    /** @param  \HashContext  $hash */
    private function put($out, $hash, int &$size, string $bytes): void
    {
        if ($bytes === '') {
            return;
        }
        if (fwrite($out, $bytes) !== strlen($bytes)) {
            throw new RuntimeException('Scrittura del backup non riuscita.');
        }
        hash_update($hash, $bytes);
        $size += strlen($bytes);
    }
}
