<?php

declare(strict_types=1);

namespace App\Modules\VitaAssociativa\Rules;

/** Regole pure dell'archivio documenti (dal plugin, DocumentRules): chi può leggere, quali file si accettano, nomi. */
final class DocumentRules
{
    public const STAFF = 'staff';

    public const MEMBERS = 'members';

    public const PUBLIC = 'public';

    public const MAX_BYTES = 10485760;

    /** @var array<string, list<string>> estensione => tipi reali accettati (letti dal contenuto) */
    public const TYPES = [
        'pdf' => ['application/pdf'],
        'jpg' => ['image/jpeg'],
        'jpeg' => ['image/jpeg'],
        'png' => ['image/png'],
        'webp' => ['image/webp'],
        'txt' => ['text/plain'],
        'doc' => ['application/msword', 'application/CDFV2', 'application/x-ole-storage'],
        'docx' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'application/zip'],
        'odt' => ['application/vnd.oasis.opendocument.text', 'application/zip'],
        'xls' => ['application/vnd.ms-excel', 'application/CDFV2', 'application/x-ole-storage'],
        'xlsx' => ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'application/zip'],
        'ods' => ['application/vnd.oasis.opendocument.spreadsheet', 'application/zip'],
    ];

    /** @var array<string, string> tipo con cui si serve il file: lo decide l'estensione controllata, mai il browser */
    public const SERVE_AS = [
        'pdf' => 'application/pdf',
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'png' => 'image/png',
        'webp' => 'image/webp',
        'txt' => 'text/plain; charset=utf-8',
        'doc' => 'application/msword',
        'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'odt' => 'application/vnd.oasis.opendocument.text',
        'xls' => 'application/vnd.ms-excel',
        'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'ods' => 'application/vnd.oasis.opendocument.spreadsheet',
    ];

    /** @return array<string, string> */
    public static function visibilities(): array
    {
        return [self::STAFF => 'Solo segreteria', self::MEMBERS => 'Soci', self::PUBLIC => 'Pubblico (sul sito)'];
    }

    public static function isVisibility(string $v): bool
    {
        return isset(self::visibilities()[$v]);
    }

    /** @return list<string> le categorie proposte (se ne possono scrivere altre) */
    public static function defaultCategories(): array
    {
        return ['Statuto', 'Regolamenti', 'Verbali firmati', 'Moduli', 'Altro'];
    }

    /** La segreteria legge tutto; il pubblico solo «Pubblico»; i soci in regola anche quelli per i soci. */
    public static function canRead(string $visibility, bool $isStaff, bool $isActiveMember): bool
    {
        if ($isStaff || $visibility === self::PUBLIC) {
            return true;
        }

        return $visibility === self::MEMBERS && $isActiveMember;
    }

    public static function extension(string $name): string
    {
        return strtolower(pathinfo($name, PATHINFO_EXTENSION));
    }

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

    /** Firma d'apertura dei formati a contenitore: ZIP (docx, odt, xlsx, ods) e OLE (doc, xls). */
    public static function signatureOk(string $ext, string $head): bool
    {
        if (in_array($ext, ['docx', 'odt', 'xlsx', 'ods'], true)) {
            return str_starts_with($head, "PK\x03\x04");
        }
        if (in_array($ext, ['doc', 'xls'], true)) {
            return str_starts_with($head, "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1");
        }

        return true;
    }

    /** Il messaggio d'errore, oppure null se il file va bene ($head: i primi byte, per la firma). */
    public static function check(string $name, int $size, string $realMime, ?string $head = null, int $maxBytes = self::MAX_BYTES): ?string
    {
        $shown = self::displayName($name);
        if ($size <= 0) {
            return 'Il file «'.$shown.'» è vuoto.';
        }
        if ($size > $maxBytes) {
            return 'Il file «'.$shown.'» supera i '.intdiv($maxBytes, 1048576).' MB.';
        }
        $ext = self::extension($name);
        if (! isset(self::TYPES[$ext]) || ! in_array($realMime, self::TYPES[$ext], true) || ($head !== null && ! self::signatureOk($ext, $head))) {
            return 'Il file «'.$shown.'» non è ammesso: si accettano PDF, foto (JPG, PNG, WebP), testi e fogli (Word, Excel, LibreOffice).';
        }

        return null;
    }

    /** Il browser può mostrare il file nella pagina (PDF e foto); gli altri si scaricano. */
    public static function isInline(string $ext): bool
    {
        return in_array($ext, ['pdf', 'jpg', 'jpeg', 'png', 'webp'], true);
    }

    /** Nome del file scaricato: titolo del documento più estensione. */
    public static function downloadName(string $title, string $original): string
    {
        $ext = self::extension($original);
        $base = trim((string) preg_replace('/[^\p{L}\p{N}._ -]+/u', '', $title));
        $base = $base === '' ? 'documento' : mb_substr($base, 0, 100);

        return $base.($ext !== '' ? '.'.$ext : '');
    }

    public static function formatSize(int $bytes): string
    {
        if ($bytes >= 1048576) {
            return number_format($bytes / 1048576, 1, ',', '').' MB';
        }

        return max(1, (int) round($bytes / 1024)).' KB';
    }
}
