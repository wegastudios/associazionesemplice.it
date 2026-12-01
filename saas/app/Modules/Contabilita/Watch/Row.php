<?php

declare(strict_types=1);

namespace App\Modules\Contabilita\Watch;

/** Lettura tipizzata delle righe delle query delle spese ai fondi. */
final class Row
{
    /** @return array<string, mixed> */
    public static function of(mixed $row): array
    {
        if (! is_object($row)) {
            return [];
        }
        /** @var array<string, mixed> $v */
        $v = get_object_vars($row);

        return $v;
    }

    /** @param  array<string, mixed>  $v */
    public static function str(array $v, string $key): ?string
    {
        $x = $v[$key] ?? null;

        return is_string($x) ? $x : (is_int($x) ? (string) $x : null);
    }

    /** @param  array<string, mixed>  $v */
    public static function text(array $v, string $key): string
    {
        return self::str($v, $key) ?? '';
    }

    /** @param  array<string, mixed>  $v */
    public static function int(array $v, string $key): int
    {
        $x = $v[$key] ?? null;

        return is_numeric($x) ? (int) $x : 0;
    }

    /** Nome e cognome della persona; «Persona eliminata» se non c'è più. */
    public static function person(?string $first, ?string $last): string
    {
        $name = trim(($first ?? '').' '.($last ?? ''));

        return $name !== '' ? $name : 'Persona eliminata';
    }

    /** Il nome da mostrare di un fondo, come FundService::label: per il fondo di un'attività «Rimborso <Nome Cognome> — <attività>». */
    public static function fund(string $name, ?string $activityId, ?string $first, ?string $last): string
    {
        if ($activityId === null) {
            return $name;
        }
        $who = trim(($first ?? '').' '.($last ?? ''));

        return 'Rimborso '.($who !== '' ? $who.' ' : '').'— '.$name;
    }
}
