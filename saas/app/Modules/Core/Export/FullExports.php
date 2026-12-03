<?php

declare(strict_types=1);

namespace App\Modules\Core\Export;

use App\Modules\Audit\Contracts\AuditLog;
use App\Modules\Cifratura\Contracts\EncryptedFiles;
use App\Modules\Cifratura\Contracts\StoredFile;
use App\Modules\Core\Access\Memberships;
use App\Modules\Core\Contracts\Ability;
use App\Modules\Core\Contracts\JobQueues;
use App\Modules\Core\Contracts\Operator;
use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Core\Contracts\OrgRole;
use App\Modules\Core\Contracts\OwnerExportFailed;
use App\Modules\Core\Contracts\OwnerExports;
use App\Modules\Core\Jobs\BuildFullExport;
use App\Modules\Core\Jobs\PrepareAllOwnerExports;
use App\Modules\Core\Models\User;
use Closure;
use Illuminate\Auth\SessionGuard;
use Illuminate\Contracts\Auth\Factory as Auth;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * Copie di sicurezza complete chieste dagli operatori (tabella app.full_exports). La richiesta mette in coda il lavoro e
 * risponde subito; il lavoro (BuildFullExport) costruisce l'archivio su disco con i permessi di chi l'ha chiesta, lo
 * cifra con la chiave dell'associazione (come gli allegati) e aggiorna l'avanzamento. Pronta, la copia la scarica solo
 * chi l'ha chiesta, decifrata da PHP mentre la manda, fino alla scadenza (keepHours()); poi il file si cancella
 * (saas:tmp:purge). Una copia in preparazione per associazione alla volta.
 */
final readonly class FullExports implements OwnerExports
{
    /** Secondi massimi del lavoro in coda: quelli di un lavoro lungo. */
    public const TIMEOUT = JobQueues::LONG_TIMEOUT;

    /** Oltre questo tempo una copia «in preparazione» non finirà più (lavoro interrotto): risulta non riuscita. */
    public const STALE_AFTER = self::TIMEOUT + 300;

    public const BUSY = 'C\'è già una copia di sicurezza in preparazione per questa associazione: aspetta che sia pronta.';

    public const GONE = 'Questa copia non è più disponibile: preparane una nuova.';

    public const RETRY_FROM_ORG = 'Errore nel preparare la copia: riprova dalla scheda dell\'associazione.';

    public const FAILED = 'La copia non è riuscita. Riprova; se succede ancora, scrivi all\'assistenza di Associazione Semplice.';

    public function __construct(
        private DatabaseManager $db,
        private OrgContext $context,
        private FullExport $export,
        private Memberships $memberships,
        private AuditLog $audit,
        private Auth $auth,
        private EncryptedFiles $files,
        private OwnerExportRegister $register,
    ) {}

    /** Ore in cui una copia pronta resta scaricabile (config saas.export.keep_hours, almeno una). */
    public static function keepHours(): int
    {
        return max(1, config()->integer('saas.export.keep_hours', 6));
    }

    /**
     * Mette in coda una copia per l'operatore. I file delle copie pronte che aveva chiesto prima si cancellano.
     *
     * @throws ExportTooLarge
     * @throws ExportUnavailable
     */
    public function request(Operator $operator, bool $withCertificates, ?int $year): string
    {
        return $this->queue($operator, $withCertificates, $year, null, null);
    }

    public function prepareForOwner(string $orgId, int $days, ?string $staffId, ?string $batchId = null): string
    {
        $days = max(1, min(OwnerExports::MAX_DAYS, $days));

        try {
            return $this->context->run($orgId, function () use ($orgId, $days, $staffId, $batchId): string {
                // Il titolare attivo più vecchio: è lui che scarica, dal gestionale, con la sua password.
                $owner = $this->db->connection('pgsql')->table('core.org_users')->where('org_id', $orgId)->where('role', OrgRole::Owner->value)
                    ->orderBy('created_at')->value('user_id');
                $operator = is_string($owner) ? $this->memberships->find($owner, $orgId) : null;
                if ($operator === null || ! $operator->can(Ability::ManageSettings)) {
                    throw new OwnerExportFailed('L\'associazione non ha un titolare attivo a cui preparare la copia.');
                }
                try {
                    $id = $this->queue($operator, true, null, $days, $staffId);
                } catch (ExportUnavailable|ExportTooLarge $e) {
                    throw new OwnerExportFailed($e->getMessage());
                }
                $this->register->queued($orgId, $id, $batchId, $days, $staffId);
                $this->audit->record('backup.prepared_for_owner', null, null, ['export' => $id, 'days' => $days, 'staff' => $staffId]);

                return $id;
            });
        } catch (OwnerExportFailed $e) {
            // Anche una copia che non si è potuta preparare resta nel registro dello staff, con il motivo.
            $this->register->notPrepared($orgId, $batchId, $days, $staffId, $e->getMessage());

            throw $e;
        }
    }

    public function prepareForAll(int $days, ?string $staffId): string
    {
        $id = $this->register->newBatch(max(1, min(OwnerExports::MAX_DAYS, $days)), $staffId);
        PrepareAllOwnerExports::dispatch($id);

        return $id;
    }

    /** Il lavoro della richiesta «per tutte»: chiede la copia di ogni associazione attiva; ognuna va in coda per conto suo. */
    public function runBatch(string $batchId): void
    {
        $batch = $this->register->startBatch($batchId);
        if ($batch === null) {
            return;
        }
        $ids = array_values(array_filter($this->db->connection('pgsql')->table('core.orgs')->where('status', 'active')->whereNull('deleted_at')
            ->orderBy('created_at')->pluck('id')->all(), is_string(...)));
        $queued = 0;
        $failed = 0;
        foreach ($ids as $orgId) {
            try {
                $this->prepareForOwner($orgId, $batch['days'], $batch['staff'], $batchId);
                $queued++;
            } catch (OwnerExportFailed) {
                $failed++;
            } catch (Throwable $e) {
                // Un database che non risponde non ferma le altre: la riga dice che questa non si è preparata.
                report($e);
                $this->register->notPrepared($orgId, $batchId, $batch['days'], $batch['staff'], self::RETRY_FROM_ORG);
                $failed++;
            }
        }
        $this->register->finishBatch($batchId, count($ids), $queued, $failed);
    }

    /** Il lavoro della richiesta «per tutte» è uscito dalla coda con un errore. */
    public function batchFailed(string $batchId): void
    {
        $this->register->finishBatch($batchId, 0, 0, 0, true);
    }

    public function batches(int $limit = 20): array
    {
        return $this->register->batches($limit);
    }

    public function copies(?string $batchId = null, int $limit = 500): array
    {
        return $this->register->copies($batchId, $limit);
    }

    /**
     * @throws ExportTooLarge
     * @throws ExportUnavailable
     */
    private function queue(Operator $operator, bool $withCertificates, ?int $year, ?int $keepDays, ?string $staffId): string
    {
        if ($year === null) {
            $this->export->assertFits($operator, $withCertificates);
        }
        $this->fail($this->table()->where('status', 'running')->where('started_at', '<', now()->subSeconds(self::STALE_AFTER)));
        if ($this->table()->whereIn('status', ['queued', 'running'])->exists()) {
            throw new ExportUnavailable(self::BUSY);
        }
        $orgId = $this->context->require()->id;
        foreach ($this->table()->where('user_id', $operator->userId)->where('status', 'ready')->whereNotNull('file_path')->get(['id', 'file_path']) as $old) {
            if (is_string($old->id ?? null) && is_string($old->file_path ?? null)) {
                $this->forget($orgId, $old->id, $old->file_path);
            }
        }
        $this->table()->where('user_id', $operator->userId)->where('status', 'ready')->update(['file_path' => null]);

        $id = (string) Str::uuid7();
        $this->table()->insert(['id' => $id, 'org_id' => $orgId, 'user_id' => $operator->userId, 'status' => 'queued', 'year' => $year, 'with_certificates' => $withCertificates,
            'keep_days' => $keepDays, 'requested_by_staff' => $staffId]);
        BuildFullExport::dispatch($orgId, $id);

        return $id;
    }

    /**
     * L'ultima copia chiesta dall'utente, per la pagina.
     *
     * @return array{id: string, status: string, year: int|null, with_certificates: bool, done: int, total: int, files: int, error: string|null, created_at: string, expires_at: string|null, available: bool}|null
     */
    public function latest(string $userId): ?array
    {
        $row = $this->table()->where('user_id', $userId)->orderByDesc('created_at')->orderByDesc('id')->first();
        if ($row === null) {
            return null;
        }
        $id = self::str($row->id ?? null) ?? '';
        $status = self::str($row->status ?? null) ?? 'failed';
        $started = self::str($row->started_at ?? null);
        if ($status === 'running' && $started !== null && Carbon::parse($started)->lt(now()->subSeconds(self::STALE_AFTER))) {
            $this->fail($this->table()->where('id', $id));
            $status = 'failed';
        }
        $expires = self::iso($row->expires_at ?? null);

        return [
            'id' => $id,
            'status' => $status,
            'year' => self::int($row->year ?? null),
            'with_certificates' => ($row->with_certificates ?? false) === true,
            'done' => self::int($row->done ?? null) ?? 0,
            'total' => self::int($row->total ?? null) ?? 0,
            'files' => self::int($row->files ?? null) ?? 0,
            'error' => $status === 'failed' ? self::FAILED : null,
            'created_at' => self::iso($row->created_at ?? null) ?? '',
            'expires_at' => $expires,
            'available' => $status === 'ready' && $expires !== null && now()->lt($expires) && ($row->file_path ?? null) !== null,
        ];
    }

    /** Il lavoro in coda: prende la copia (una volta sola), la costruisce e ne segna l'esito. */
    public function run(string $id): void
    {
        if ($this->table()->where('id', $id)->where('status', 'queued')->update(['status' => 'running', 'started_at' => now()]) !== 1) {
            return;
        }
        $this->register->mark([$id], 'running');
        $row = $this->table()->where('id', $id)->first();
        $userId = self::str($row->user_id ?? null) ?? '';
        $orgId = $this->context->require()->id;
        $operator = $this->memberships->find($userId, $orgId);
        $path = self::path($orgId, $id);
        if ($row === null || $operator === null || ! $operator->can(Ability::ManageSettings)
            || (! is_dir(dirname($path)) && ! @mkdir(dirname($path), 0700, true) && ! is_dir(dirname($path)))) {
            $this->fail($this->table()->where('id', $id));

            return;
        }
        $last = 0;
        $progress = function (int $done, int $total) use ($id, &$last): void {
            // Al massimo un aggiornamento ogni due secondi: la pagina lo rilegge ogni pochi secondi.
            if ($done < $total && hrtime(true) - $last < 2_000_000_000) {
                return;
            }
            $last = hrtime(true);
            $this->table()->where('id', $id)->update(['done' => $done, 'total' => $total]);
        };
        try {
            $result = $this->asUser($userId, fn (): array => $this->context->withLongTimeouts(
                fn (): array => $this->export->build($operator, $operator->orgName, $path, ($row->with_certificates ?? false) === true, self::int($row->year ?? null), $progress),
            ));
            // A riposo la copia è cifrata con la chiave dell'associazione, come gli allegati; l'archivio in chiaro si toglie.
            $stored = $this->files->store($orgId, $path, 'copia-di-sicurezza.zip', 'application/zip');
            $keepDays = self::int($row->keep_days ?? null);
            $expires = $keepDays !== null ? now()->addDays($keepDays) : now()->addHours(self::keepHours());
            // Promemoria: percorso del file cifrato. Solo le copie per il titolare (giorni) hanno sulla seconda riga la
            // scadenza (secondi dal 1970); le altre scadono con l'età del promemoria, come sempre.
            $marker = $keepDays !== null ? $stored->path."\n".$expires->getTimestamp() : $stored->path;
            if (file_put_contents(self::marker($orgId, $id), $marker) === false) {
                $this->files->delete($orgId, $stored);

                throw new RuntimeException('Promemoria della scadenza non scritto.');
            }
        } catch (Throwable $e) {
            report($e);
            $this->fail($this->table()->where('id', $id));

            return;
        } finally {
            @unlink($path);
        }
        $this->table()->where('id', $id)->update([
            'status' => 'ready', 'files' => $result['files'], 'certificates' => $result['certificates'],
            'file_path' => $stored->path, 'file_size' => $stored->size, 'file_sha256' => $stored->sha256,
            'finished_at' => now(), 'expires_at' => $expires,
        ]);
        $this->register->mark([$id], 'ready', $expires);
        // Chiesta dalla piattaforma: il titolare riceve un'email (non è lui ad aspettare sulla pagina).
        if (self::int($row->keep_days ?? null) !== null) {
            $user = User::query()->find($userId);
            $user?->notify(new OwnerExportReadyNotification($operator->orgName, $expires->format('d/m/Y')));
        }
    }

    /**
     * Toglie le copie cifrate scadute: ognuna ha accanto, nella cartella privata, un promemoria con il percorso del file
     * cifrato; scaduto il promemoria (keepHours()), via il file e il promemoria. Nessuna query. Ritorna quante ne ha tolte.
     */
    public function purgeExpired(): int
    {
        $limit = time() - self::keepHours() * 3600;
        $removed = 0;
        foreach (glob(self::directory().'/*/*.cifrata') ?: [] as $marker) {
            [$stored, $until] = array_pad(explode("\n", (string) @file_get_contents($marker), 2), 2, '');
            // Con la scadenza scritta (copie per il titolare, giorni) vale quella; senza, l'età del promemoria (ore).
            $expired = is_numeric($until) ? time() >= (int) $until : (int) @filemtime($marker) < $limit;
            if (! $expired) {
                continue;
            }
            $this->forget(basename(dirname($marker)), basename($marker, '.cifrata'), $stored);
            $removed++;
        }
        // Archivi in chiaro e file di lavoro di un lavoro interrotto: oltre il tempo massimo del lavoro non servono più.
        $stale = time() - self::STALE_AFTER;
        foreach ([...(glob(self::directory().'/*/*.zip') ?: []), ...(glob(self::directory().'/*/*.zip.parti/*') ?: [])] as $file) {
            if ((int) @filemtime($file) < $stale) {
                @unlink($file);
                @rmdir(dirname($file));
            }
        }

        return $removed;
    }

    /** Il lavoro è uscito dalla coda con un errore: la copia risulta non riuscita (se non è già pronta). */
    public function failedInQueue(string $orgId, string $id): void
    {
        $this->context->run($orgId, fn () => $this->fail($this->table()->where('id', $id)));
    }

    /**
     * Lo scarico, per chi ha chiesto la copia: PHP decifra a blocchi mentre manda (il file in chiaro non esiste su disco).
     * Resta traccia di ogni scarico.
     *
     * @throws ExportUnavailable
     */
    public function download(string $id, Operator $operator): StreamedResponse
    {
        $row = Str::isUuid($id) ? $this->table()->where('id', $id)->where('user_id', $operator->userId)->where('status', 'ready')->first() : null;
        $expires = self::str($row->expires_at ?? null);
        $stored = self::str($row->file_path ?? null);
        if ($row === null || $expires === null || $stored === null || now()->gte($expires) || ! is_file(self::marker($operator->orgId, $id))) {
            throw new ExportUnavailable(self::GONE);
        }
        $year = self::int($row->year ?? null);
        $name = 'copia-di-sicurezza-'.preg_replace('/[^a-z0-9]+/', '-', strtolower($operator->orgName)).($year !== null ? '-'.$year : '').'-'.substr(self::str($row->created_at ?? null) ?? '', 0, 10).'.zip';
        $response = $this->files->download($operator->orgId, new StoredFile($stored, $name, 'application/zip', self::int($row->file_size ?? null) ?? 0, self::str($row->file_sha256 ?? null) ?? ''));
        $this->audit->record('backup.downloaded', null, null, ['files' => self::int($row->files ?? null) ?? 0, 'certificates' => self::int($row->certificates ?? null) ?? 0]);

        return $response;
    }

    /** Cartella privata di lavoro (archivio in chiaro mentre si costruisce) e dei promemoria delle scadenze. */
    public static function directory(): string
    {
        return storage_path('app/exports');
    }

    /** L'archivio in chiaro mentre il lavoro lo costruisce; finito, si cifra e si toglie. */
    public static function path(string $orgId, string $id): string
    {
        return self::directory().'/'.$orgId.'/'.$id.'.zip';
    }

    /** Promemoria della copia cifrata pronta: contiene il percorso del file cifrato; la sua età decide la scadenza. */
    public static function marker(string $orgId, string $id): string
    {
        return self::directory().'/'.$orgId.'/'.$id.'.cifrata';
    }

    /** Cancella la copia cifrata e il suo promemoria. */
    private function forget(string $orgId, string $id, string $stored): void
    {
        if ($stored !== '') {
            $this->files->delete($orgId, new StoredFile($stored, '', 'application/zip', 0, ''));
        }
        @unlink(self::marker($orgId, $id));
    }

    /** Segna come non riuscite le copie della query ancora in coda o in preparazione. */
    private function fail(Builder $query): void
    {
        $query->whereIn('status', ['queued', 'running']);
        $ids = array_values(array_filter((clone $query)->pluck('id')->all(), is_string(...)));
        $query->update(['status' => 'failed', 'finished_at' => now()]);
        // Nel registro dello staff hanno la riga solo le copie chieste dalla piattaforma: per le altre non cambia nulla.
        $this->register->mark($ids, 'failed');
    }

    /**
     * Nel lavoro in coda non c'è nessuno collegato: il registro delle azioni (letture dei certificati, esportazioni)
     * annota chi ha chiesto la copia. Nella richiesta stessa (coda «sync») l'utente c'è già.
     *
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    private function asUser(string $userId, Closure $callback): mixed
    {
        $guard = $this->auth->guard();
        $user = $guard instanceof SessionGuard && $guard->id() === null ? User::query()->find($userId) : null;
        if (! $guard instanceof SessionGuard || ! $user instanceof User) {
            return $callback();
        }
        $guard->setUser($user);
        try {
            return $callback();
        } finally {
            $guard->forgetUser();
        }
    }

    private static function str(mixed $value): ?string
    {
        return is_string($value) ? $value : null;
    }

    private static function int(mixed $value): ?int
    {
        return is_numeric($value) ? (int) $value : null;
    }

    /** Data e ora dal database in formato ISO 8601, che il browser legge sempre. */
    private static function iso(mixed $value): ?string
    {
        return is_string($value) ? Carbon::parse($value)->toIso8601String() : null;
    }

    private function table(): Builder
    {
        return $this->db->connection($this->context->require()->connection)->table('app.full_exports');
    }
}
