<?php

declare(strict_types=1);

namespace App\Modules\Backup;

use App\Modules\Backup\Crypto\BackupCipher;
use App\Modules\Backup\Crypto\BackupEncryptor;
use App\Modules\Piattaforma\Contracts\UsageArchive;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Filesystem\Filesystem;
use RuntimeException;

/**
 * I CSV dei conteggi d'uso nella copia esterna (decisione del titolare del 10/12/2026), in una cartella loro: lì la
 * scadenza è di 48 mesi, quella dei dump resta di 30 giorni. Sul server sono cifrati con la chiave dell'applicazione; qui
 * si cifrano con la chiave pubblica dei backup, come i dump, così si aprono anche se il server non c'è più.
 */
final readonly class ExternalUsage
{
    private const DIR = 'conteggi-uso';

    public function __construct(private UsageArchive $archive, private BackupConfig $config) {}

    /** @return array{uploaded: int, deleted: int} */
    public function sync(Filesystem $external, CarbonImmutable $now): array
    {
        $there = [];
        foreach ($external->files($this->dir()) as $file) {
            if (preg_match('/conteggi-(\d{4}-\d{2})\.csv\.enc$/', $file, $m) === 1) {
                $there[$m[1]] = $file;
            }
        }
        $limit = $now->timezone('Europe/Rome')->startOfMonth()->subMonths(UsageArchive::TOTAL_MONTHS)->format('Y-m');

        $uploaded = 0;
        foreach ($this->archive->months() as $month) {
            $csv = $month < $limit ? null : $this->archive->read($month);
            if ($csv === null) {
                continue;
            }
            $cipher = new BackupEncryptor($this->config->publicKey(), ['tipo' => self::DIR, 'mese' => $month]);
            $data = $cipher->write($csv).$cipher->finish();
            // A parità di contenuto la dimensione è sempre la stessa: se è diversa, l'invio di prima si era interrotto.
            if (isset($there[$month]) && $external->size($there[$month]) === strlen($data)) {
                continue;
            }
            $external->put($this->path($month), $data);
            if ($external->size($this->path($month)) !== strlen($data)) {
                throw new RuntimeException('un archivio dei conteggi è arrivato con una dimensione diversa');
            }
            $uploaded++;
        }

        // Si guarda la destinazione, non il server: un mese che sul server è andato perso resta qui fino alla sua scadenza.
        $deleted = 0;
        foreach ($there as $month => $file) {
            if ($month < $limit) {
                $external->delete($file);
                $deleted++;
            }
        }

        return ['uploaded' => $uploaded, 'deleted' => $deleted];
    }

    /** Il CSV in chiaro di un mese della copia esterna: serve la chiave privata dei backup, che sul server non c'è. */
    public function open(Filesystem $external, string $environment, string $month): string
    {
        $data = $external->get($environment.'/'.self::DIR.'/conteggi-'.$month.'.csv.enc') ?? throw new RuntimeException('mese non trovato nella copia esterna');
        $in = fopen('php://temp', 'w+b');
        $out = fopen('php://temp', 'w+b');
        if ($in === false || $out === false) {
            throw new RuntimeException('memoria temporanea non disponibile');
        }
        fwrite($in, $data);
        rewind($in);
        $opened = BackupCipher::decrypt($in, $out, $this->config->keyPair());
        if (($opened['meta']['tipo'] ?? '') !== self::DIR || ($opened['meta']['mese'] ?? '') !== $month) {
            throw new RuntimeException('il file non è quello del mese chiesto');
        }
        rewind($out);

        return (string) stream_get_contents($out);
    }

    private function path(string $month): string
    {
        return $this->dir().'/conteggi-'.$month.'.csv.enc';
    }

    private function dir(): string
    {
        return $this->config->prefix().'/'.self::DIR;
    }
}
