<?php

declare(strict_types=1);

namespace App\Modules\Core\Contracts;

use Closure;
use Illuminate\Support\Facades\Cache;

/**
 * Registro della posta in uscita dell'associazione (dal plugin): gli ultimi messaggi, con il destinatario in parte
 * nascosto, l'oggetto e l'esito. Mai il testo né l'indirizzo completo.
 */
final class MailLog
{
    public const SETTING = 'mail.log';

    public const KEEP = 50;

    /** L'associazione del messaggio che sta partendo, quando il lavoro in coda non è dentro il suo contesto. */
    private static ?string $sendingFor = null;

    /** @param  Closure(): void  $send */
    public static function sendingFor(?string $orgId, Closure $send): void
    {
        $before = self::$sendingFor;
        self::$sendingFor = $orgId ?? $before;
        try {
            $send();
        } finally {
            self::$sendingFor = $before;
        }
    }

    /** Annota un messaggio. Non fa mai fallire la spedizione. */
    public static function record(string $to, string $subject, bool $ok, ?string $orgId = null): void
    {
        rescue(static function () use ($to, $subject, $ok, $orgId): void {
            $context = app(OrgContext::class);
            $org = $orgId ?? self::$sendingFor ?? $context->current()?->id;
            if ($org === null || $to === '') {
                return;
            }
            $write = static fn (): mixed => Cache::lock('mail-log:'.$org, 10)->block(3, static function () use ($to, $subject, $ok): void {
                $settings = app(OrgSettings::class);
                $rows = self::decode($settings->get(self::SETTING));
                array_unshift($rows, ['at' => now()->toIso8601String(), 'to' => self::mask($to), 'subject' => mb_substr(trim($subject), 0, 80), 'ok' => $ok]);
                $settings->set(self::SETTING, json_encode(array_slice($rows, 0, self::KEEP), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
            });
            $context->current()?->id === $org ? $write() : $context->run($org, $write);
        });
    }

    /** @return list<array{at: string, to: string, subject: string, ok: bool}> dal più recente */
    public static function recent(): array
    {
        $rows = self::decode(app(OrgSettings::class)->get(self::SETTING));
        $out = [];
        foreach ($rows as $r) {
            if (is_array($r) && is_string($r['at'] ?? null) && is_string($r['to'] ?? null) && is_string($r['subject'] ?? null)) {
                $out[] = ['at' => $r['at'], 'to' => $r['to'], 'subject' => $r['subject'], 'ok' => ($r['ok'] ?? false) === true];
            }
        }

        return $out;
    }

    /** @return list<mixed> le righe salvate: le impostazioni tengono solo valori semplici, quindi sono in un testo */
    private static function decode(mixed $raw): array
    {
        $rows = is_string($raw) ? json_decode($raw, true) : null;

        return is_array($rows) ? array_values($rows) : [];
    }

    /** «mario.rossi@example.com» → «ma…@example.com». */
    public static function mask(string $address): string
    {
        [$name, $domain] = array_pad(explode('@', $address, 2), 2, '');

        return mb_substr($name, 0, 2).'…'.($domain === '' ? '' : '@'.$domain);
    }
}
