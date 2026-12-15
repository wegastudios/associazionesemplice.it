<?php

declare(strict_types=1);

namespace App\Modules\Soci\Rules;

/** L'indirizzo su una riga, come sta nella scheda: «Via Roma 1, 20121 Milano (MI)», al massimo 190 caratteri; '' se manca tutto. */
final class PostalAddress
{
    public static function line(string $street, string $zip, string $city, string $province): string
    {
        $place = trim($zip.' '.$city).($province !== '' ? ' ('.mb_strtoupper($province).')' : '');

        return mb_substr(implode(', ', array_filter([$street, trim($place)], static fn (string $s): bool => $s !== '')), 0, 190);
    }
}
