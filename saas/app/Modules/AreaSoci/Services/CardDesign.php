<?php

declare(strict_types=1);

namespace App\Modules\AreaSoci\Services;

use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Core\Contracts\OrgSettings;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;

/**
 * L'aspetto della tessera scelto dall'associazione (dal plugin): colore, logo e immagine di sfondo. Le immagini sono
 * riscritte da noi (niente file originali conservati) nella cartella dell'associazione.
 */
final readonly class CardDesign
{
    public const DEFAULT_COLOR = '#2e2a6e';

    /** Lato più lungo, in pixel, delle immagini conservate: basta per la stampa a 300 punti per pollice. */
    private const KINDS = ['logo' => 600, 'background' => 1200];

    public function __construct(private OrgSettings $settings, private OrgContext $context) {}

    public function color(): string
    {
        $color = $this->settings->get('card.color');

        return is_string($color) && preg_match('/^#[0-9a-f]{6}$/i', $color) === 1 ? $color : self::DEFAULT_COLOR;
    }

    public function setColor(string $color): void
    {
        if (preg_match('/^#[0-9a-f]{6}$/i', $color) !== 1) {
            throw new InvalidArgumentException('Colore non valido.');
        }
        $this->settings->set('card.color', strtolower($color));
    }

    public function has(string $kind): bool
    {
        return isset(self::KINDS[$kind]) && Storage::disk('org_files')->exists($this->path($kind));
    }

    /** Salva un'immagine caricata, ridotta e riscritta in PNG. */
    public function store(string $kind, string $bytes): void
    {
        $max = self::KINDS[$kind] ?? throw new InvalidArgumentException('Immagine sconosciuta.');
        $size = @getimagesizefromstring($bytes);
        // Il controllo sulle misure viene prima di aprire l'immagine: una enorme esaurirebbe la memoria.
        if ($size === false || ! in_array($size[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true) || $size[0] * $size[1] > 25_000_000) {
            throw new InvalidArgumentException('Carica un\'immagine JPG, PNG o WebP fino a 25 milioni di pixel.');
        }
        $source = @imagecreatefromstring($bytes);
        if ($source === false) {
            throw new InvalidArgumentException('L\'immagine è rovinata: prova a salvarla di nuovo.');
        }
        $ratio = min(1, $max / max($size[0], $size[1]));
        $w = max(1, (int) round($size[0] * $ratio));
        $h = max(1, (int) round($size[1] * $ratio));
        $image = imagecreatetruecolor($w, $h);
        imagealphablending($image, false);
        imagesavealpha($image, true);
        imagecopyresampled($image, $source, 0, 0, 0, 0, $w, $h, $size[0], $size[1]);
        ob_start();
        imagepng($image);
        Storage::disk('org_files')->put($this->path($kind), (string) ob_get_clean());
    }

    public function remove(string $kind): void
    {
        if (isset(self::KINDS[$kind])) {
            Storage::disk('org_files')->delete($this->path($kind));
        }
    }

    /**
     * L'immagine pronta per il PDF: JPEG con le trasparenze riempite dal colore $under. Con $ratio (base/altezza) è
     * ritagliata al centro per coprire quello spazio.
     */
    public function jpeg(string $kind, string $under = '#ffffff', ?float $ratio = null): ?string
    {
        if (! $this->has($kind)) {
            return null;
        }
        $source = @imagecreatefromstring((string) Storage::disk('org_files')->get($this->path($kind)));
        if ($source === false) {
            return null;
        }
        $sw = imagesx($source);
        $sh = imagesy($source);
        $w = $ratio !== null && $sw / $sh > $ratio ? max(1, (int) round($sh * $ratio)) : $sw;
        $h = $ratio !== null && $sw / $sh <= $ratio ? max(1, (int) round($sw / $ratio)) : $sh;
        $image = imagecreatetruecolor($w, $h);
        $hex = ltrim($under, '#');
        imagefill($image, 0, 0, (int) imagecolorallocate($image, max(0, min(255, (int) hexdec(substr($hex, 0, 2)))), max(0, min(255, (int) hexdec(substr($hex, 2, 2)))), max(0, min(255, (int) hexdec(substr($hex, 4, 2))))));
        imagecopy($image, $source, 0, 0, intdiv($sw - $w, 2), intdiv($sh - $h, 2), $w, $h);
        ob_start();
        imagejpeg($image, null, 90);

        return (string) ob_get_clean();
    }

    private function path(string $kind): string
    {
        return $this->context->require()->id.'/tessera/'.$kind.'.png';
    }
}
