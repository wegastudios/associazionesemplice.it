<?php

declare(strict_types=1);

namespace App\Modules\Comunicazioni\Rules;

/** SMS ai soci: regole pure (numeri, lunghezza, mittente, nuovi tentativi), senza rete. Dal SmsRules del plugin. */
final class SmsRules
{
    public const MAX_CHARS = 480; // tre messaggi concatenati da 160 caratteri

    public const MAX_ATTEMPTS = 3;

    public const CHANNEL = 'sms';

    /** Alfabeto GSM a 7 bit: ogni carattere conta 1; quelli di estensione contano 2. */
    private const GSM_BASIC = "@£\$¥èéùìòÇ\nØø\rÅåΔ_ΦΓΛΩΠΨΣΘΞÆæßÉ !\"#¤%&'()*+,-./0123456789:;<=>?¡ABCDEFGHIJKLMNOPQRSTUVWXYZÄÖÑÜ§¿abcdefghijklmnopqrstuvwxyzäöñüà";

    private const GSM_EXT = "^{}\\[~]|€\f";

    /** Numero in formato internazionale E.164 («+393331234567»); senza prefisso si assume l'Italia. Vuoto se non valido. */
    public static function e164(string $raw): string
    {
        $digits = (string) preg_replace('/\D+/', '', $raw);
        $national = $digits;
        if (str_starts_with($national, '00')) {
            $national = substr($national, 2);
        }
        if (str_starts_with($national, '39') && strlen($national) >= 11 && strlen($national) <= 13) {
            $national = substr($national, 2);
        }
        if (strlen($national) < 8 || strlen($national) > 15) {
            return '';
        }
        if (str_starts_with(trim($raw), '+')) {
            return '+'.$digits;
        }
        if (str_starts_with($digits, '00')) {
            return '+'.substr($digits, 2);
        }

        return '+39'.$national;
    }

    /** «+39 ••• 567»: il numero in parte nascosto, per i registri. */
    public static function mask(string $e164): string
    {
        $d = (string) preg_replace('/\D+/', '', $e164);
        if (strlen($d) < 6) {
            return '***';
        }

        return '+'.substr($d, 0, 2).' ••• '.substr($d, -3);
    }

    /**
     * Lunghezza del messaggio e numero di SMS che occuperà.
     *
     * @return array{encoding: string, units: int, parts: int}
     */
    public static function measure(string $text): array
    {
        $chars = preg_split('//u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $units = 0;
        $gsm = true;
        foreach ($chars as $ch) {
            if (mb_strpos(self::GSM_BASIC, $ch, 0, 'UTF-8') !== false) {
                $units++;
            } elseif (mb_strpos(self::GSM_EXT, $ch, 0, 'UTF-8') !== false) {
                $units += 2;
            } else {
                $gsm = false;
                break;
            }
        }
        if (! $gsm) { // basta un carattere fuori dall'alfabeto GSM (un'emoji) e il messaggio passa a UCS-2
            $units = 0;
            foreach ($chars as $ch) {
                $units += strlen($ch) >= 4 ? 2 : 1;
            }
            $single = 70;
            $multi = 67;
        } else {
            $single = 160;
            $multi = 153;
        }
        $parts = $units === 0 ? 0 : ($units <= $single ? 1 : (int) ceil($units / $multi));

        return ['encoding' => $gsm ? 'GSM-7' : 'UCS-2', 'units' => $units, 'parts' => $parts];
    }

    /** Testo pronto: segnaposto sostituiti, a capo uniformi, spazi in eccesso tolti. */
    public static function personalize(string $body, string $firstName, string $association): string
    {
        $text = strtr($body, ['{nome}' => $firstName, '{associazione}' => $association]);
        $text = str_replace(["\r\n", "\r"], "\n", $text);

        return trim((string) preg_replace("/[ \t]+/", ' ', $text));
    }

    /** Promemoria in forma breve: associazione, oggetto e l'inizio del messaggio. */
    public static function reminderText(string $association, string $subject, string $body): string
    {
        $text = ($association !== '' ? $association.': ' : '').trim($subject).'. '.trim((string) preg_replace('/\s+/', ' ', $body));

        return self::truncate($text, 300);
    }

    /** Accorcia a un massimo di caratteri, mettendo i puntini se serve. */
    public static function truncate(string $text, int $max): string
    {
        return mb_strlen($text, 'UTF-8') <= $max ? $text : rtrim(mb_substr($text, 0, $max - 1, 'UTF-8')).'…';
    }

    /** Mittente: fino a 11 caratteri tra lettere e cifre, oppure un numero (fino a 15 cifre). Vuoto se non valido. */
    public static function cleanSender(string $raw): string
    {
        $raw = trim($raw);
        if (preg_match('/^\+?\d{6,15}$/', $raw) === 1) {
            return $raw;
        }
        $alnum = trim((string) preg_replace('/[^A-Za-z0-9 ]/', '', $raw));

        return strlen($alnum) > 11 ? substr($alnum, 0, 11) : $alnum;
    }

    /** Dopo quanti minuti riprovare dopo il tentativo n (1, 2…); null = basta così. */
    public static function retryAfterMinutes(int $attemptsDone, bool $permanent): ?int
    {
        if ($permanent || $attemptsDone >= self::MAX_ATTEMPTS) {
            return null;
        }

        return [1 => 15, 2 => 120][$attemptsDone] ?? 120;
    }

    /** Controllo del testo di una comunicazione; il motivo del rifiuto, o null. */
    public static function checkText(string $text): ?string
    {
        if (trim($text) === '') {
            return "Scrivi il testo dell'SMS.";
        }
        if (mb_strlen($text, 'UTF-8') > self::MAX_CHARS) {
            return 'SMS troppo lungo: al massimo '.self::MAX_CHARS.' caratteri.';
        }

        return null;
    }
}
