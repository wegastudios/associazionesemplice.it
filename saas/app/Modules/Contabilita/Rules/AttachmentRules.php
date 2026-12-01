<?php

declare(strict_types=1);

namespace App\Modules\Contabilita\Rules;

/**
 * Regole pure sugli allegati dei movimenti (dal plugin, AttachmentRules): tipi ammessi, dimensione, quanti per movimento,
 * nomi. Il resto sta in TransactionAttachments.
 */
final class AttachmentRules
{
    /** 10 MB per file, come il valore di partenza del plugin (le foto vengono ridotte dal telefono prima dell'invio). */
    public const MAX_BYTES = 10485760;

    /** Allegati attivi al massimo per movimento, come il valore di partenza del plugin. */
    public const MAX_PER_TX = 10;

    /** Tipo reale del file (letto dal contenuto) => estensioni ammesse. */
    public const TYPES = [
        'application/pdf' => ['pdf'],
        'image/jpeg' => ['jpg', 'jpeg'],
        'image/png' => ['png'],
        'image/webp' => ['webp'],
        'image/heic' => ['heic'],
        'image/heif' => ['heif', 'heic'],
    ];

    /** Cosa accetta il campo file nelle pagine. */
    public const ACCEPT = 'application/pdf,image/jpeg,image/png,image/webp,image/heic,image/heif,.heic,.heif';

    public static function extension(string $name): string
    {
        return strtolower(pathinfo($name, PATHINFO_EXTENSION));
    }

    /** Il messaggio d'errore, oppure null se il file va bene. */
    public static function check(string $name, int $size, string $realMime, int $maxBytes = self::MAX_BYTES): ?string
    {
        if ($size <= 0) {
            return 'Il file «'.self::displayName($name).'» è vuoto.';
        }
        if ($size > $maxBytes) {
            return 'Il file «'.self::displayName($name).'» supera i '.intdiv($maxBytes, 1048576).' MB.';
        }
        if (! in_array(self::extension($name), self::TYPES[$realMime] ?? [], true)) {
            return 'Il file «'.self::displayName($name).'» non è ammesso: si accettano PDF e foto (JPG, PNG, WebP, HEIC).';
        }

        return null;
    }

    /** Messaggio per un file arrivato male al server (codice di errore del caricamento di PHP). */
    public static function uploadError(string $name, int $error): string
    {
        return in_array($error, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)
            ? 'Il file «'.self::displayName($name).'» è troppo grande per il server.'
            : 'Caricamento di «'.self::displayName($name).'» non riuscito: riprova.';
    }

    public static function duplicate(string $name): string
    {
        return 'Il file «'.self::displayName($name).'» è già allegato.';
    }

    public static function tooMany(): string
    {
        return 'Al massimo '.self::MAX_PER_TX.' allegati per movimento.';
    }

    /** Nome da mostrare: senza percorsi né caratteri di controllo, lunghezza limitata. */
    public static function displayName(string $name): string
    {
        $name = basename(str_replace('\\', '/', $name));
        $name = trim((string) preg_replace('/[\x00-\x1F\x7F<>:"|?*]+/u', '', $name));
        if ($name === '') {
            return 'documento';
        }
        if (strlen($name) > 120) {
            $ext = self::extension($name);
            $name = mb_strcut($name, 0, 110, 'UTF-8').($ext !== '' ? '.'.$ext : '');
        }

        return $name;
    }

    public static function formatSize(int $bytes): string
    {
        if ($bytes >= 1048576) {
            return number_format($bytes / 1048576, 1, ',', '').' MB';
        }

        return max(1, (int) round($bytes / 1024)).' KB';
    }
}
