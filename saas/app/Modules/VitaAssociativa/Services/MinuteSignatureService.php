<?php

declare(strict_types=1);

namespace App\Modules\VitaAssociativa\Services;

use App\Modules\Audit\Contracts\AuditLog;
use App\Modules\Cifratura\Contracts\EncryptedFiles;
use App\Modules\Cifratura\Contracts\StorageFull;
use App\Modules\Cifratura\Contracts\StorageQuota;
use App\Modules\Cifratura\Contracts\StoredFile;
use App\Modules\Core\Contracts\OrgContext;
use App\Modules\VitaAssociativa\Models\Minute;
use App\Modules\VitaAssociativa\Rules\DocumentRules;
use App\Modules\VitaAssociativa\Rules\MinuteSignRules;
use Illuminate\Contracts\Auth\Factory as Auth;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * Verbale firmato (dal plugin, MinuteSignatures): l'ente stampa il PDF del verbale, lo firma con lo strumento che ha
 * (firma digitale, CIE, oppure a penna e poi scansione) e lo ricarica. Il file è riservato come i documenti (cifrato,
 * con impronta SHA-256). In un anno fiscale chiuso si carica la prima volta, poi non si cambia e non si toglie.
 */
final readonly class MinuteSignatureService
{
    private const COLUMNS = ['signed_kind', 'signed_path', 'signed_name', 'signed_mime', 'signed_size', 'signed_sha256', 'signed_info', 'signed_at', 'signed_by'];

    public function __construct(
        private OrgContext $context,
        private DatabaseManager $db,
        private YearLock $lock,
        private AuditLog $audit,
        private EncryptedFiles $files,
        private StorageQuota $quota,
        private Auth $auth,
    ) {}

    /**
     * @return string stato salvato: MinuteSignRules::DIGITAL o HAND
     *
     * @throws InvalidArgumentException
     */
    public function attach(string $id, UploadedFile $file): string
    {
        $this->assertChangeable($this->need($id)); // prima di salvare qualsiasi cosa

        [$name, $mime, $size, $path] = $this->check($file);
        $ext = DocumentRules::extension($name);
        $pades = $ext === 'pdf' ? MinuteSignRules::pades((string) file_get_contents($path)) : ['signed' => false, 'names' => [], 'dates' => []];
        $kind = MinuteSignRules::kindFor($ext, $pades['signed']);
        $dates = array_map(static fn (string $d): string => implode('/', array_reverse(explode('-', $d))), $pades['dates']);
        $info = implode(', ', $pades['names']).($dates === [] ? '' : ' · '.implode(', ', $dates));

        $orgId = $this->context->require()->id;
        try {
            $this->quota->assertRoom($orgId, $size);
        } catch (StorageFull) {
            throw new InvalidArgumentException('Lo spazio del piano è esaurito: il file non è stato salvato.');
        }
        $stored = $this->files->store($orgId, $path, $name, $mime);
        $old = null;
        try {
            $this->connection()->transaction(function () use ($id, $stored, $name, $kind, $info, &$old): void {
                $m = $this->need($id, true);
                $this->assertChangeable($m); // di nuovo sotto blocco: due caricamenti insieme non si sovrascrivono
                $old = self::stored($m);
                $m->update([
                    'signed_kind' => $kind, 'signed_path' => $stored->path, 'signed_name' => $name, 'signed_mime' => $stored->mime,
                    'signed_size' => $stored->size, 'signed_sha256' => $stored->sha256, 'signed_info' => mb_substr($info, 0, 255),
                    'signed_at' => now(), 'signed_by' => $this->userId(), 'signed_expired_at' => null,
                ]);
                $this->audit->record('minutes.signed_uploaded', 'app.minutes', $m->id, ['kind' => $kind, 'replaced' => $old !== null]);
            });
        } catch (Throwable $e) {
            $this->files->delete($orgId, $stored);
            throw $e;
        }
        if ($old !== null) {
            $this->files->delete($orgId, $old); // il file sostituito non resta sul disco
        }

        return $kind;
    }

    /**
     * Toglie il file firmato (solo negli anni aperti): il verbale torna «da firmare».
     *
     * @throws InvalidArgumentException
     */
    public function remove(string $id): void
    {
        $old = null;
        $this->connection()->transaction(function () use ($id, &$old): void {
            $m = $this->need($id, true);
            $old = self::stored($m) ?? throw new InvalidArgumentException('Il verbale non ha un file firmato.');
            $this->assertChangeable($m);
            $m->update(array_fill_keys(self::COLUMNS, null));
            $this->audit->record('minutes.signed_removed', 'app.minutes', $m->id);
        });
        if ($old !== null) {
            $this->files->delete($this->context->require()->id, $old);
        }
    }

    /** @throws InvalidArgumentException */
    public function download(string $id): StreamedResponse
    {
        $m = $this->need($id);
        $file = self::stored($m) ?? throw new InvalidArgumentException('Il verbale non ha un file firmato.');
        $this->audit->record('minutes.signed_read', 'app.minutes', $m->id);
        $name = 'verbale-'.$m->number_seq.'-'.$m->number_year.'-firmato.'.DocumentRules::extension($file->originalName);

        return $this->files->download($this->context->require()->id, new StoredFile($file->path, $name, $file->mime, $file->size, $file->sha256));
    }

    /** Il file firmato di un verbale, se c'è. */
    public static function stored(Minute $m): ?StoredFile
    {
        if ($m->signed_path === null) {
            return null;
        }

        return new StoredFile($m->signed_path, (string) $m->signed_name, (string) $m->signed_mime, (int) $m->signed_size, (string) $m->signed_sha256);
    }

    /** @throws InvalidArgumentException */
    private function assertChangeable(Minute $m): void
    {
        if ($m->signed_path !== null && $this->lock->isClosed($m->meeting_date->format('Y-m-d'))) {
            throw new InvalidArgumentException('Il verbale è di un anno fiscale chiuso: il file firmato già caricato non si cambia e non si toglie.');
        }
    }

    /**
     * @return array{string, string, int, string} nome, tipo reale, dimensione, percorso temporaneo
     *
     * @throws InvalidArgumentException
     */
    private function check(UploadedFile $file): array
    {
        $original = $file->getClientOriginalName();
        $path = (string) $file->getRealPath();
        if (! $file->isValid() || $path === '' || ! is_readable($path)) {
            throw new InvalidArgumentException('Caricamento non riuscito: riprova.');
        }
        if (! MinuteSignRules::extensionOk(DocumentRules::extension($original))) {
            throw new InvalidArgumentException('Il verbale firmato va caricato in PDF, oppure come foto JPG o PNG.');
        }
        $size = (int) $file->getSize();
        $mime = (string) $file->getMimeType();
        $error = DocumentRules::check($original, $size, $mime, (string) file_get_contents($path, false, null, 0, 8));
        if ($error !== null) {
            throw new InvalidArgumentException($error);
        }

        return [DocumentRules::displayName($original), $mime, $size, $path];
    }

    /** @throws InvalidArgumentException */
    private function need(string $id, bool $lock = false): Minute
    {
        $q = Minute::query()->whereNull('deleted_at');
        if ($lock) {
            $q->lockForUpdate();
        }
        $m = Str::isUuid($id) ? $q->find($id) : null;

        return $m ?? throw new InvalidArgumentException('Verbale non trovato.');
    }

    private function userId(): ?string
    {
        $id = $this->auth->guard()->id();

        return is_string($id) ? $id : null;
    }

    private function connection(): ConnectionInterface
    {
        return $this->db->connection($this->context->require()->connection);
    }
}
