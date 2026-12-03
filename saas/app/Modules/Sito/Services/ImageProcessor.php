<?php

declare(strict_types=1);

namespace App\Modules\Sito\Services;

use GdImage;

/**
 * Immagini caricate per il sito: il tipo si riconosce dai byte (mai dall'estensione), si rifiutano file troppo grandi o con
 * troppi pixel, e ogni immagine si ricodifica in WebP ridimensionata: così sparisce tutto ciò che non è pixel (dati EXIF,
 * posizione GPS, codice nascosto). Niente SVG.
 */
final class ImageProcessor
{
    public const MAX_BYTES = 8 * 1024 * 1024;

    public const MAX_PIXELS = 40_000_000;

    public const MAX_SIDE = 1920;

    private const QUALITY = 82;

    /**
     * @return array{bytes: string, mime: string, width: int, height: int}
     *
     * @throws SiteError
     */
    public static function process(string $raw): array
    {
        if ($raw === '' || strlen($raw) > self::MAX_BYTES) {
            throw new SiteError('L\'immagine è vuota o supera gli 8 MB.');
        }
        $info = @getimagesizefromstring($raw);
        if ($info === false || ! in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_GIF, IMAGETYPE_WEBP], true)) {
            throw new SiteError('Il file non è un\'immagine ammessa: usa JPEG, PNG, GIF o WebP.');
        }
        if ($info[0] < 1 || $info[1] < 1 || $info[0] * $info[1] > self::MAX_PIXELS) {
            throw new SiteError('L\'immagine ha troppi pixel: riducila e riprova.');
        }
        if (! function_exists('imagecreatefromstring') || ! function_exists('imagewebp')) {
            throw new SiteError('In questo momento il server non può elaborare le immagini: riprova più tardi.');
        }
        $img = @imagecreatefromstring($raw);
        if ($img === false) {
            throw new SiteError('L\'immagine è danneggiata o non si legge.');
        }
        $img = self::upright($img, $info[2] === IMAGETYPE_JPEG ? self::orientation($raw) : 1);
        $img = self::fit($img);
        imagepalettetotruecolor($img);
        imagealphablending($img, false);
        imagesavealpha($img, true);
        ob_start();
        $ok = imagewebp($img, null, self::QUALITY);
        $bytes = (string) ob_get_clean();
        $width = imagesx($img);
        $height = imagesy($img);
        if (! $ok || $bytes === '') {
            throw new SiteError('Non è stato possibile preparare l\'immagine.');
        }

        return ['bytes' => $bytes, 'mime' => 'image/webp', 'width' => $width, 'height' => $height];
    }

    /** Orientamento EXIF di un JPEG (1 = dritta); senza l'estensione exif resta 1. */
    private static function orientation(string $raw): int
    {
        if (! function_exists('exif_read_data')) {
            return 1;
        }
        $exif = @exif_read_data('data://image/jpeg;base64,'.base64_encode($raw));
        $o = is_array($exif) ? ($exif['Orientation'] ?? 1) : 1;

        return is_int($o) ? $o : 1;
    }

    private static function upright(GdImage $img, int $orientation): GdImage
    {
        $angle = match ($orientation) {
            3 => 180.0,
            6 => -90.0,
            8 => 90.0,
            default => 0.0,
        };
        if ($angle === 0.0) {
            return $img;
        }
        $rotated = imagerotate($img, $angle, 0);

        return $rotated !== false ? $rotated : $img;
    }

    private static function fit(GdImage $img): GdImage
    {
        $w = imagesx($img);
        $h = imagesy($img);
        $longest = max($w, $h);
        if ($longest <= self::MAX_SIDE) {
            return $img;
        }
        $scale = self::MAX_SIDE / $longest;
        $scaled = imagescale($img, max(1, (int) round($w * $scale)), max(1, (int) round($h * $scale)));

        return $scaled !== false ? $scaled : $img;
    }
}
