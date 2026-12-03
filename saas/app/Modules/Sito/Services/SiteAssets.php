<?php

declare(strict_types=1);

namespace App\Modules\Sito\Services;

use App\Modules\Cifratura\Contracts\EncryptedFiles;
use App\Modules\Cifratura\Contracts\StorageFull;
use App\Modules\Cifratura\Contracts\StorageQuota;
use App\Modules\Cifratura\Contracts\StoredFile;
use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Sito\Models\Site;
use App\Modules\Sito\Models\SiteAsset;
use App\Modules\Sito\Models\SiteVersion;
use Throwable;

/**
 * Le immagini di un sito: ricodificate (ImageProcessor), contate nello spazio del piano e salvate cifrate come ogni altro
 * file dell'associazione. Si mostrano sul sito da /media/<id>.webp, letto e decifrato dall'applicazione.
 */
final readonly class SiteAssets
{
    /** Quante immagini al massimo per sito. */
    public const MAX_PER_SITE = 200;

    public function __construct(private OrgContext $context, private EncryptedFiles $files, private StorageQuota $quota) {}

    /** @throws SiteError */
    public function add(Site $site, string $raw, string $alt = ''): SiteAsset
    {
        $alt = trim($alt);
        if (mb_strlen($alt) > 200) {
            throw new SiteError('Il testo alternativo può avere al massimo 200 caratteri.');
        }
        if (SiteAsset::query()->where('site_id', $site->id)->count() >= self::MAX_PER_SITE) {
            throw new SiteError('Hai raggiunto il limite di '.self::MAX_PER_SITE.' immagini per questo sito: toglierne qualcuna per aggiungerne altre.');
        }
        $image = ImageProcessor::process($raw);
        $orgId = $this->context->require()->id;
        try {
            $this->quota->assertRoom($orgId, strlen($image['bytes']));
        } catch (StorageFull $e) {
            throw new SiteError($e->getMessage());
        }
        $dir = storage_path('app/tmp');
        if (! is_dir($dir) && ! mkdir($dir, 0700, true) && ! is_dir($dir)) {
            throw new SiteError('Non è stato possibile salvare l\'immagine.');
        }
        $tmp = $dir.'/sito-'.bin2hex(random_bytes(16));
        if (file_put_contents($tmp, $image['bytes']) === false) {
            throw new SiteError('Non è stato possibile salvare l\'immagine.');
        }
        try {
            $stored = $this->files->store($orgId, $tmp, 'immagine.webp', $image['mime']);
        } finally {
            @unlink($tmp);
        }
        $asset = new SiteAsset([
            'site_id' => $site->id, 'path' => $stored->path, 'mime' => $stored->mime, 'bytes' => $stored->size, 'sha256' => $stored->sha256,
            'width' => $image['width'], 'height' => $image['height'], 'alt' => $alt !== '' ? $alt : null,
        ]);
        $asset->save();

        return $asset;
    }

    /** Una riga immagine del sito, se c'è. */
    public function find(Site $site, string $assetId): ?SiteAsset
    {
        return SiteAsset::query()->where('site_id', $site->id)->where('id', $assetId)->first();
    }

    /** Il contenuto decifrato, o null se il file non si legge. */
    public function bytes(SiteAsset $asset): ?string
    {
        try {
            return $this->files->read($this->context->require()->id, $this->stored($asset));
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Toglie un'immagine, solo se nessuna bozza né versione la usa.
     *
     * @throws SiteError
     */
    public function remove(Site $site, string $assetId): void
    {
        $asset = $this->find($site, $assetId);
        if ($asset === null) {
            throw new SiteError('Immagine non trovata.');
        }
        $specs = [json_encode($site->draft_spec)];
        foreach (SiteVersion::query()->where('site_id', $site->id)->get() as $v) {
            $specs[] = json_encode($v->spec);
        }
        foreach ($specs as $spec) {
            if (is_string($spec) && str_contains($spec, $asset->id)) {
                throw new SiteError('L\'immagine è usata nel sito o in una sua versione: toglila prima da lì.');
            }
        }
        $this->purge($asset);
    }

    /** Cancella il file e la riga (senza controlli: per il ritiro dell'add-on e la cancellazione del sito). */
    public function purge(SiteAsset $asset): void
    {
        $this->files->delete($this->context->require()->id, $this->stored($asset));
        $asset->delete();
    }

    private function stored(SiteAsset $asset): StoredFile
    {
        return new StoredFile($asset->path, 'immagine.webp', $asset->mime, $asset->bytes, $asset->sha256);
    }
}
