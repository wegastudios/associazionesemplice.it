<?php

declare(strict_types=1);

namespace App\Modules\AreaSoci\Services;

use Illuminate\Support\Facades\URL;

/** L'indirizzo firmato che sta dentro il codice QR della tessera: chi lo legge vede se la tessera è valida. */
final class MemberCardLink
{
    public static function verify(string $slug, string $personId, int $version): string
    {
        return URL::signedRoute('member.verify', ['org' => $slug, 'person' => $personId, 'v' => $version]);
    }
}
