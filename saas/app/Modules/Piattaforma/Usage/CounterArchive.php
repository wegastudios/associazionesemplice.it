<?php

declare(strict_types=1);

namespace App\Modules\Piattaforma\Usage;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Encryption\StringEncrypter;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use RuntimeException;

/**
 * Conservazione dei conteggi d'uso (decisione del titolare del 10/12/2026): 24 mesi nel database, altri 24 in CSV, poi si
 * cancellano. Un CSV cifrato per mese, fuori dalla cartella pubblica. Se la tabella supera il tetto, i mesi più vecchi
 * passano prima nel CSV; la scadenza dei 48 mesi non cambia.
 *
 * Cancella con la connessione del proprietario: il ruolo dell'applicazione sui conteggi aggiunge e incrementa soltanto.
 */
final readonly class CounterArchive
{
    public const DB_MONTHS = 24;

    public const TOTAL_MONTHS = 48;

    public const HEADER = 'giorno;evento;dettaglio;conteggio';

    public function __construct(private DatabaseManager $db, private Repository $config, private StringEncrypter $crypt) {}

    /** @return array{archived: int, early: int, deleted: int} mesi passati in CSV, di cui per il tetto, e CSV cancellati */
    public function run(CarbonImmutable $today): array
    {
        $month = $today->startOfMonth();
        $archived = 0;
        $early = 0;
        while (($oldest = $this->oldestMonth()) !== null && $oldest->lt($month)) {
            $expired = $oldest->lt($month->subMonths(self::DB_MONTHS));
            if (! $expired && $this->bytes() <= $this->maxBytes()) {
                break;
            }
            $this->archive($oldest);
            $archived++;
            $early += $expired ? 0 : 1;
        }

        $deleted = 0;
        $limit = $month->subMonths(self::TOTAL_MONTHS)->format('Y-m');
        foreach ($this->months() as $m) {
            if ($m < $limit) {
                if (! unlink($this->path($m))) {
                    throw new RuntimeException('Archivio dei conteggi scaduto non cancellato.');
                }
                $deleted++;
            }
        }

        return ['archived' => $archived, 'early' => $early, 'deleted' => $deleted];
    }

    /** @return list<string> mesi in archivio (AAAA-MM), dal più recente */
    public function months(): array
    {
        $out = [];
        foreach (glob($this->dir().'/conteggi-*.csv.enc') ?: [] as $file) {
            if (preg_match('/conteggi-(\d{4}-\d{2})\.csv\.enc$/', $file, $m) === 1) {
                $out[] = $m[1];
            }
        }
        rsort($out);

        return $out;
    }

    /** Il CSV in chiaro di un mese, o null se non c'è. */
    public function read(string $month): ?string
    {
        if (preg_match('/^\d{4}-\d{2}$/', $month) !== 1 || ! is_file($this->path($month))) {
            return null;
        }

        return $this->crypt->decryptString((string) file_get_contents($this->path($month)));
    }

    /**
     * Peso stimato della tabella: le righe vive, raddoppiate per indice e intestazioni. Non la dimensione del file, che dopo
     * una cancellazione non si riduce e farebbe passare in CSV tutto.
     */
    public function bytes(): int
    {
        $v = $this->owner()->table('core.product_counters as c')->selectRaw('coalesce(sum(pg_column_size(c.*)), 0) * 2 as bytes')->value('bytes');

        return is_numeric($v) ? (int) $v : 0;
    }

    private function maxBytes(): int
    {
        $mb = $this->config->get('saas.product_counters.max_mb');

        return (is_numeric($mb) ? max(0, (int) $mb) : 20) * 1024 * 1024;
    }

    private function oldestMonth(): ?CarbonImmutable
    {
        $day = $this->owner()->table('core.product_counters')->min('day');

        return is_string($day) ? CarbonImmutable::parse($day)->startOfMonth() : null;
    }

    /** Scrive il CSV, lo rilegge e solo allora cancella le righe. Ripetibile: se si era fermato a metà, riscrive il mese. */
    private function archive(CarbonImmutable $month): void
    {
        $this->owner()->transaction(function () use ($month): void {
            $range = [$month->toDateString(), $month->endOfMonth()->toDateString()];
            $lines = [self::HEADER];
            foreach ($this->owner()->table('core.product_counters')->whereBetween('day', $range)->orderBy('day')->orderBy('event')->orderBy('detail')->lockForUpdate()->get() as $r) {
                $cells = [];
                foreach ([$r->day ?? '', $r->event ?? '', $r->detail ?? '', $r->count ?? 0] as $v) {
                    $cells[] = '"'.str_replace('"', '""', is_scalar($v) ? (string) $v : '').'"';
                }
                $lines[] = implode(';', $cells);
            }
            $csv = implode("\r\n", $lines)."\r\n";
            $this->write($month->format('Y-m'), $csv);
            $deleted = $this->owner()->table('core.product_counters')->whereBetween('day', $range)->delete();
            if ($deleted !== count($lines) - 1) {
                throw new RuntimeException('Conteggi cambiati durante l\'archiviazione: si riprova al prossimo giro.');
            }
        });
    }

    private function write(string $month, string $csv): void
    {
        $dir = $this->dir();
        if (! is_dir($dir) && ! mkdir($dir, 0700, true) && ! is_dir($dir)) {
            throw new RuntimeException('Cartella dell\'archivio dei conteggi non disponibile.');
        }
        $tmp = $this->path($month).'.tmp';
        $data = $this->crypt->encryptString($csv);
        if (file_put_contents($tmp, $data) !== strlen($data) || ! chmod($tmp, 0600) || ! rename($tmp, $this->path($month)) || $this->read($month) !== $csv) {
            throw new RuntimeException('Archivio dei conteggi non scritto: le righe restano nel database.');
        }
    }

    private function path(string $month): string
    {
        return $this->dir().'/conteggi-'.$month.'.csv.enc';
    }

    private function dir(): string
    {
        $dir = $this->config->get('saas.product_counters.archive_dir');

        return is_string($dir) && $dir !== '' ? $dir : storage_path('app/usage-archive');
    }

    private function owner(): Connection
    {
        return $this->db->connection('pgsql_owner');
    }
}
