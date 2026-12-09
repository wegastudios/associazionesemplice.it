<?php

declare(strict_types=1);

namespace App\Modules\VitaAssociativa\Services;

use App\Modules\Audit\Contracts\AuditLog;
use App\Modules\Cifratura\Contracts\EncryptedFiles;
use App\Modules\Cifratura\Contracts\StorageFull;
use App\Modules\Cifratura\Contracts\StorageQuota;
use App\Modules\Cifratura\Contracts\StoredFile;
use App\Modules\Core\Contracts\OrgContext;
use App\Modules\VitaAssociativa\Models\Convention;
use App\Modules\VitaAssociativa\Models\InventoryItem;
use App\Modules\VitaAssociativa\Rules\DocumentRules;
use Illuminate\Http\UploadedFile;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * Immagini di beni e convenzioni (foto, logo): solo JPG, PNG, WebP, controllate dal contenuto, fino a 5 MB, cifrate fuori
 * dal database. Lo usano InventoryService e ConventionService, che tengono le colonne image_*.
 *
 * @phpstan-type ImageCols array{image_path: string, image_name: string, image_mime: string, image_size: int, image_sha256: string}
 */
final readonly class ImageStore
{
    public const MAX_BYTES = 5242880;

    private const EXT = ['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp'];

    public function __construct(private OrgContext $context, private EncryptedFiles $files, private StorageQuota $quota, private AuditLog $audit) {}

    /** Il messaggio d'errore, oppure null se va bene. */
    public static function check(string $name, int $size, string $realMime): ?string
    {
        $shown = DocumentRules::displayName($name);
        if ($size <= 0) {
            return 'L\'immagine «'.$shown.'» è vuota.';
        }
        if ($size > self::MAX_BYTES) {
            return 'L\'immagine «'.$shown.'» supera i 5 MB.';
        }
        if ((self::EXT[DocumentRules::extension($name)] ?? null) !== $realMime) {
            return 'L\'immagine «'.$shown.'» non è ammessa: si accettano JPG, PNG e WebP.';
        }

        return null;
    }

    /**
     * Controlla e salva l'immagine cifrata; restituisce le colonne da scrivere.
     *
     * @return ImageCols
     *
     * @throws InvalidArgumentException
     */
    public function put(UploadedFile $file): array
    {
        $path = (string) $file->getRealPath();
        if (! $file->isValid() || $path === '' || ! is_readable($path)) {
            throw new InvalidArgumentException('Caricamento non riuscito: riprova.');
        }
        $name = $file->getClientOriginalName();
        $size = (int) $file->getSize();
        $mime = (string) $file->getMimeType();
        $error = self::check($name, $size, $mime);
        if ($error !== null) {
            throw new InvalidArgumentException($error);
        }
        $orgId = $this->context->require()->id;
        try {
            $this->quota->assertRoom($orgId, $size);
        } catch (StorageFull) {
            throw new InvalidArgumentException('Lo spazio del piano è esaurito: l\'immagine non è stata salvata.');
        }
        $shown = DocumentRules::displayName($name);
        $s = $this->files->store($orgId, $path, $shown, $mime);

        return ['image_path' => $s->path, 'image_name' => $shown, 'image_mime' => $s->mime, 'image_size' => $s->size, 'image_sha256' => $s->sha256];
    }

    /**
     * Mette (o sostituisce) l'immagine di un bene o di una convenzione; il vecchio file sparisce dal disco.
     *
     * @throws InvalidArgumentException
     */
    public function replace(InventoryItem|Convention $row, UploadedFile $file): void
    {
        $cols = $this->put($file);
        $old = self::stored($row);
        try {
            $row->update($cols);
        } catch (Throwable $e) {
            $this->files->delete($this->context->require()->id, new StoredFile($cols['image_path'], $cols['image_name'], $cols['image_mime'], $cols['image_size'], $cols['image_sha256']));
            throw $e;
        }
        $this->audit->record('image.set', $row->getTable(), $row->id, ['bytes' => $cols['image_size']]);
        if ($old !== null) {
            $this->files->delete($this->context->require()->id, $old);
        }
    }

    public function remove(InventoryItem|Convention $row): void
    {
        $old = self::stored($row);
        if ($old === null) {
            return;
        }
        $row->update(['image_path' => null, 'image_name' => null, 'image_mime' => null, 'image_size' => null, 'image_sha256' => null]);
        $this->audit->record('image.removed', $row->getTable(), $row->id);
        $this->files->delete($this->context->require()->id, $old);
    }

    /** @throws InvalidArgumentException */
    public function open(InventoryItem|Convention $row): StreamedResponse
    {
        $s = self::stored($row) ?? throw new InvalidArgumentException('Immagine non trovata.');

        return $this->files->download($this->context->require()->id, $s);
    }

    private static function stored(InventoryItem|Convention $row): ?StoredFile
    {
        if ($row->image_path === null || $row->image_name === null || $row->image_mime === null || $row->image_size === null || $row->image_sha256 === null) {
            return null;
        }

        return new StoredFile($row->image_path, $row->image_name, $row->image_mime, $row->image_size, $row->image_sha256);
    }
}
