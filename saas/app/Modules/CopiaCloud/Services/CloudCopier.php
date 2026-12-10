<?php

declare(strict_types=1);

namespace App\Modules\CopiaCloud\Services;

use App\Modules\Audit\Contracts\AuditLog;
use App\Modules\CopiaCloud\Destinations\CloudDestination;
use App\Modules\CopiaCloud\Destinations\CloudException;
use App\Modules\CopiaCloud\Destinations\CloudFailure;
use App\Modules\CopiaCloud\Destinations\CloudFile;
use App\Modules\CopiaCloud\Models\CloudConnection;
use App\Modules\CopiaCloud\Models\CloudCopy;
use App\Modules\Core\Contracts\CopyableDocument;
use App\Modules\Core\Contracts\CopyableDocuments;
use App\Modules\Core\Contracts\FiscalYearCalendar;
use App\Modules\Core\Contracts\ZipName;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Container\Container;
use RuntimeException;
use Throwable;

/**
 * Motore della copia nel cloud, per l'associazione corrente: confronta i documenti dei moduli con il registro delle copie e
 * carica quelli nuovi o cambiati, uno alla volta, fino al limite del giro. Solo in uscita: non legge e non cancella niente
 * nel cloud. Il file in chiaro sta sul disco di lavoro solo per il tempo del caricamento.
 *
 * @phpstan-type Result array{copied: int, failed: int, stopped: string|null}
 * @phpstan-type Year array{starts: CarbonImmutable, ends: CarbonImmutable, closed: ?CarbonImmutable}
 */
final readonly class CloudCopier
{
    public const ROOT = 'Associazione Semplice';

    public const NO_YEAR = 'Senza anno fiscale';

    /** Documenti caricati al massimo in un giro per associazione: una grande non tiene ferme le altre. */
    public const PER_RUN = 100;

    /** Attesa massima tra due tentativi sullo stesso file, in ore. */
    private const MAX_WAIT_HOURS = 24;

    public function __construct(private Container $app, private AuditLog $audit) {}

    /** @return Result */
    public function run(int $limit = self::PER_RUN): array
    {
        $out = ['copied' => 0, 'failed' => 0, 'stopped' => null];
        $connection = CloudConnection::query()->first();
        if ($connection === null || ! $this->due($connection)) {
            return $out;
        }
        $destination = $this->destination($connection->provider);
        if ($destination === null) {
            return $out;
        }
        $years = $this->app->bound(FiscalYearCalendar::class) ? $this->app->make(FiscalYearCalendar::class)->years() : [];

        foreach ($this->app->tagged(CopyableDocuments::TAG) as $source) {
            if (! $source instanceof CopyableDocuments) {
                continue;
            }
            $known = $this->known($connection->id, $source->key());
            foreach ($source->documents() as $doc) {
                if ($limit <= $out['copied'] + $out['failed']) {
                    break 2;
                }
                $copy = $known[$doc->id] ?? null;
                if (($doc->sensitive && ! $connection->include_sensitive) || ! self::needed($copy, $doc)) {
                    continue;
                }
                try {
                    $ref = $this->upload($destination, $connection, $source, $doc, $years);
                } catch (CloudException $e) {
                    if ($e->failure !== CloudFailure::File) {
                        $out['stopped'] = $e->failure->value;
                        break 2;
                    }
                    $this->failed($connection->id, $source->key(), $doc, $copy);
                    $out['failed']++;

                    continue;
                } catch (Throwable $e) {
                    // Un documento che non si legge (file mancante o alterato) non ferma gli altri.
                    report($e);
                    $this->failed($connection->id, $source->key(), $doc, $copy);
                    $out['failed']++;

                    continue;
                }
                if ($ref !== null) {
                    $this->save($connection->id, $source->key(), $doc, $copy, ['remote_ref' => $ref, 'copied_at' => now(), 'attempts' => 0, 'next_try_at' => null]);
                    $out['copied']++;
                }
            }
        }

        $connection->state = match ($out['stopped']) {
            CloudFailure::Reconnect->value => CloudConnection::RECONNECT,
            CloudFailure::Full->value => CloudConnection::FULL,
            default => CloudConnection::ACTIVE,
        };
        $connection->last_run_at = CarbonImmutable::now();
        $connection->save();
        if ($out['copied'] > 0) {
            $this->audit->record('cloud.documents_copied', 'app.cloud_connections', $connection->id, ['provider' => $connection->provider, 'documents' => $out['copied']]);
        }

        return $out;
    }

    /** Da ricollegare: fermo finché non lo fa l'associazione. Spazio finito: un tentativo al giorno. */
    private function due(CloudConnection $connection): bool
    {
        return match ($connection->state) {
            CloudConnection::RECONNECT => false,
            CloudConnection::FULL => $connection->last_run_at === null || $connection->last_run_at->lte(CarbonImmutable::now()->subDay()),
            default => true,
        };
    }

    private function destination(string $provider): ?CloudDestination
    {
        foreach ($this->app->tagged(CloudDestination::TAG) as $d) {
            if ($d instanceof CloudDestination && $d->provider() === $provider) {
                return $d;
            }
        }

        return null;
    }

    /** @return array<string, CloudCopy> */
    private function known(string $connectionId, string $source): array
    {
        $out = [];
        foreach (CloudCopy::query()->where('connection_id', $connectionId)->where('source', $source)->get() as $copy) {
            $out[$copy->document_id] = $copy;
        }

        return $out;
    }

    private static function needed(?CloudCopy $copy, CopyableDocument $doc): bool
    {
        if ($copy === null || $copy->sha256 !== $doc->sha256) {
            return true;
        }

        return $copy->copied_at === null && ($copy->next_try_at === null || $copy->next_try_at->lte(CarbonImmutable::now()));
    }

    /**
     * L'identificativo nel cloud, o null se il documento è stato tolto nel frattempo.
     *
     * @param  list<Year>  $years
     *
     * @throws CloudException
     */
    private function upload(CloudDestination $destination, CloudConnection $connection, CopyableDocuments $source, CopyableDocument $doc, array $years): ?string
    {
        $tmp = self::tempPath();
        try {
            $name = $source->fetchTo($doc->id, $tmp);
            if ($name === null) {
                return null;
            }

            return $destination->upload($connection, new CloudFile(
                hash('sha256', $source->key().'|'.$doc->id.'|'.$doc->sha256),
                [self::ROOT, self::yearFolder($doc->date, $years), ZipName::clean($source->folder(), 'Documenti')],
                self::fileName($doc, $name),
                $doc->mime,
                $tmp,
                (int) filesize($tmp),
            ));
        } finally {
            if (is_file($tmp)) {
                unlink($tmp);
            }
        }
    }

    /** @param  list<Year>  $years */
    public static function yearFolder(CarbonImmutable $date, array $years): string
    {
        $day = $date->toDateString();
        foreach ($years as $y) {
            if ($day >= $y['starts']->toDateString() && $day <= $y['ends']->toDateString()) {
                return 'Anno fiscale '.($y['starts']->year === $y['ends']->year ? (string) $y['ends']->year : $y['starts']->year.'-'.$y['ends']->year);
            }
        }

        return self::NO_YEAR;
    }

    /** Data, nome e un pezzo dell'impronta: due «scontrino.pdf» dello stesso giorno, o due versioni dello stesso, restano due file. */
    public static function fileName(CopyableDocument $doc, string $name): string
    {
        $name = ZipName::clean($name, 'documento');
        $ext = preg_match('/\.([A-Za-z0-9]{1,5})$/', $name, $m) === 1 ? '.'.$m[1] : '';
        $base = $ext === '' ? $name : mb_substr($name, 0, -mb_strlen($ext));

        return $doc->date->toDateString().' - '.$base.' ('.substr(hash('sha256', $doc->id.'|'.$doc->sha256), 0, 12).')'.$ext;
    }

    private function failed(string $connectionId, string $source, CopyableDocument $doc, ?CloudCopy $copy): void
    {
        $attempts = ($copy !== null && $copy->sha256 === $doc->sha256 ? $copy->attempts : 0) + 1;
        $hours = min(self::MAX_WAIT_HOURS, 1 << min($attempts - 1, 5));
        $this->save($connectionId, $source, $doc, $copy, ['copied_at' => null, 'attempts' => $attempts, 'next_try_at' => now()->addHours($hours)]);
    }

    /** @param  array<string, mixed>  $values */
    private function save(string $connectionId, string $source, CopyableDocument $doc, ?CloudCopy $copy, array $values): void
    {
        $copy ??= new CloudCopy(['connection_id' => $connectionId, 'source' => $source, 'document_id' => $doc->id]);
        $copy->fill(['sha256' => $doc->sha256] + $values)->save();
    }

    private static function tempPath(): string
    {
        $dir = storage_path('app/tmp');
        if (! is_dir($dir) && ! mkdir($dir, 0700, true) && ! is_dir($dir)) {
            throw new RuntimeException('Cartella temporanea non disponibile.');
        }

        return $dir.'/cloud-'.bin2hex(random_bytes(16));
    }
}
