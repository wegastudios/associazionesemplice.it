<?php

declare(strict_types=1);

namespace App\Modules\Sito\Spec;

/** Abbinamenti di caratteri di sistema (nessun caricamento da servizi esterni: niente dati dei visitatori verso terzi). */
enum FontSet: string
{
    case Moderno = 'moderno';
    case Classico = 'classico';
    case Umanista = 'umanista';

    /** @return array{body: string, heading: string} */
    public function stacks(): array
    {
        $sans = 'system-ui, -apple-system, "Segoe UI", Roboto, sans-serif';
        $serif = 'Georgia, "Times New Roman", serif';

        return match ($this) {
            self::Moderno => ['body' => $sans, 'heading' => $sans],
            self::Classico => ['body' => $serif, 'heading' => $serif],
            self::Umanista => ['body' => '"Trebuchet MS", Verdana, sans-serif', 'heading' => $serif],
        };
    }
}
