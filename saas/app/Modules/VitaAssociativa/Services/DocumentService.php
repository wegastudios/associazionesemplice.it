<?php

declare(strict_types=1);

namespace App\Modules\VitaAssociativa\Services;

use App\Modules\Audit\Contracts\AuditLog;
use App\Modules\Cifratura\Contracts\EncryptedFiles;
use App\Modules\Cifratura\Contracts\StorageFull;
use App\Modules\Cifratura\Contracts\StorageQuota;
use App\Modules\Cifratura\Contracts\StoredFile;
use App\Modules\Core\Contracts\OrgContext;
use App\Modules\VitaAssociativa\Models\Document;
use App\Modules\VitaAssociativa\Rules\ConventionRules;
use App\Modules\VitaAssociativa\Rules\DocumentRules;
use Illuminate\Contracts\Auth\Factory as Auth;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * Archivio documenti (dal plugin, Documents): statuto, regolamenti, verbali firmati, moduli. I file si controllano prima di
 * registrare qualsiasi cosa, si salvano cifrati e si aprono solo da download() (con la riga nel registro delle azioni).
 * Togliere un documento cancella il file e lascia la riga. La visibilità «soci» e «pubblico» vale per l'area soci e per il
 * sito, quando saranno attivi: da qui li legge solo la segreteria.
 *
 * @phpstan-type DocRow array{id: string, title: string, category: string, doc_date: string, visibility: string, visibility_label: string, description: string, file_name: string, size: string, inline: bool}
 */
final readonly class DocumentService
{
    public function __construct(private OrgContext $context, private AuditLog $audit, private EncryptedFiles $files, private StorageQuota $quota, private Auth $auth) {}

    /**
     * @param  array<string, mixed>  $in
     *
     * @throws InvalidArgumentException
     */
    public function save(?string $id, array $in, ?UploadedFile $file): Document
    {
        $title = mb_substr(self::text($in, 'title'), 0, 190);
        if ($title === '') {
            throw new InvalidArgumentException('Scrivi il titolo del documento.');
        }
        $vis = self::text($in, 'visibility');
        if (! DocumentRules::isVisibility($vis)) {
            throw new InvalidArgumentException('Scegli chi può vedere il documento.');
        }
        $date = self::text($in, 'doc_date');
        if ($date !== '' && ! ConventionRules::isDate($date)) {
            throw new InvalidArgumentException('Data del documento non valida.');
        }
        $data = [
            'title' => $title, 'category' => mb_substr(self::text($in, 'category'), 0, 80), 'doc_date' => $date === '' ? null : $date,
            'visibility' => $vis, 'description' => mb_substr(self::text($in, 'description'), 0, 255),
        ];
        $doc = $id === null ? null : $this->need($id);
        if ($doc === null && $file === null) {
            throw new InvalidArgumentException('Scegli il file da caricare.');
        }
        $checked = $file === null ? null : $this->check($file);

        $orgId = $this->context->require()->id;
        $stored = null;
        if ($file !== null && $checked !== null) {
            try {
                $this->quota->assertRoom($orgId, $checked['size']);
            } catch (StorageFull) {
                throw new InvalidArgumentException('Lo spazio del piano è esaurito: il file non è stato salvato.');
            }
            $stored = $this->files->store($orgId, (string) $file->getRealPath(), $checked['name'], $checked['mime']);
            $data += ['file_path' => $stored->path, 'file_name' => $checked['name'], 'file_mime' => $stored->mime, 'file_size' => $stored->size, 'file_sha256' => $stored->sha256];
        }
        try {
            if ($doc === null) {
                $doc = Document::query()->create($data + ['uploaded_by' => $this->userId()]);
                $this->audit->record('document.created', 'app.documents', $doc->id, ['visibility' => $vis]);

                return $doc;
            }
            $old = $stored !== null && $doc->file_path !== null ? self::stored($doc, $doc->file_path) : null;
            $doc->update($data);
            $this->audit->record('document.updated', 'app.documents', $doc->id, ['visibility' => $vis, 'file_replaced' => $stored !== null]);
            if ($old !== null) {
                $this->files->delete($orgId, $old); // il file sostituito non resta sul disco
            }

            return $doc;
        } catch (Throwable $e) {
            if ($stored !== null) {
                $this->files->delete($orgId, $stored);
            }
            throw $e;
        }
    }

    /** @throws InvalidArgumentException */
    public function delete(string $id): void
    {
        $doc = $this->need($id);
        $file = $doc->file_path === null ? null : self::stored($doc, $doc->file_path);
        $doc->update(['file_path' => null, 'deleted_at' => now()]);
        $this->audit->record('document.deleted', 'app.documents', $doc->id);
        if ($file !== null) {
            $this->files->delete($this->context->require()->id, $file);
        }
    }

    /** @throws InvalidArgumentException */
    public function download(string $id): StreamedResponse
    {
        $doc = $this->need($id);
        $this->audit->record('document.read', 'app.documents', $doc->id);

        return $this->files->download($this->context->require()->id, self::stored($doc, (string) $doc->file_path));
    }

    public function find(string $id): ?Document
    {
        return Str::isUuid($id) ? Document::query()->whereNull('deleted_at')->find($id) : null;
    }

    /**
     * @return list<DocRow>
     */
    public function all(string $category = '', string $visibility = ''): array
    {
        $q = Document::query()->whereNull('deleted_at');
        if ($category !== '') {
            $q->where('category', $category);
        }
        if ($visibility !== '' && DocumentRules::isVisibility($visibility)) {
            $q->where('visibility', $visibility);
        }

        return array_values($q->orderBy('category')->orderByRaw('COALESCE(doc_date, created_at::date) DESC')->orderBy('id')->get()->map(fn (Document $d): array => $this->row($d))->all());
    }

    /** @return DocRow */
    public function row(Document $d): array
    {
        return [
            'id' => $d->id, 'title' => $d->title, 'category' => $d->category, 'doc_date' => $d->doc_date?->format('Y-m-d') ?? '', 'visibility' => $d->visibility,
            'visibility_label' => DocumentRules::visibilities()[$d->visibility] ?? $d->visibility, 'description' => $d->description,
            'file_name' => $d->file_name, 'size' => DocumentRules::formatSize($d->file_size), 'inline' => DocumentRules::isInline(DocumentRules::extension($d->file_name)),
        ];
    }

    /**
     * Le categorie proposte più quelle in uso.
     *
     * @return list<string>
     */
    public function categories(): array
    {
        $used = array_values(array_filter(Document::query()->whereNull('deleted_at')->where('category', '<>', '')->distinct()->pluck('category')->all(), is_string(...)));

        return array_values(array_unique([...DocumentRules::defaultCategories(), ...$used]));
    }

    /**
     * @return array{name: string, mime: string, size: int}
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
        $size = (int) $file->getSize();
        $mime = (string) $file->getMimeType();
        $head = (string) file_get_contents($path, false, null, 0, 8);
        $error = DocumentRules::check($original, $size, $mime, $head);
        if ($error !== null) {
            throw new InvalidArgumentException($error);
        }

        return ['name' => DocumentRules::displayName($original), 'mime' => $mime, 'size' => $size];
    }

    /** @throws InvalidArgumentException */
    private function need(string $id): Document
    {
        return $this->find($id) ?? throw new InvalidArgumentException('Documento non trovato.');
    }

    private static function stored(Document $d, string $path): StoredFile
    {
        return new StoredFile($path, $d->file_name, $d->file_mime, $d->file_size, $d->file_sha256);
    }

    /** @param  array<string, mixed>  $in */
    private static function text(array $in, string $key): string
    {
        $v = $in[$key] ?? '';

        return is_string($v) ? trim($v) : '';
    }

    private function userId(): ?string
    {
        $id = $this->auth->guard()->id();

        return is_string($id) ? $id : null;
    }
}
