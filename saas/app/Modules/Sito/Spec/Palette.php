<?php

declare(strict_types=1);

namespace App\Modules\Sito\Spec;

/**
 * Palette già verificate per il contrasto (WCAG AA: 4,5 per il testo). L'AI sceglie il nome, mai i colori.
 * Il test controlla ogni coppia.
 */
enum Palette: string
{
    case Mare = 'mare';
    case Bosco = 'bosco';
    case Terra = 'terra';
    case Viola = 'viola';

    /** @return array{bg: string, surface: string, text: string, muted: string, primary: string, on_primary: string} */
    public function colors(): array
    {
        $primary = match ($this) {
            self::Mare => '#0b5c8a',
            self::Bosco => '#1f6b3a',
            self::Terra => '#9a3b12',
            self::Viola => '#5b2a86',
        };

        return ['bg' => '#ffffff', 'surface' => '#f3f6f8', 'text' => '#1b2733', 'muted' => '#4a5563', 'primary' => $primary, 'on_primary' => '#ffffff'];
    }

    /** Rapporto di contrasto WCAG tra due colori «#rrggbb». */
    public static function contrast(string $a, string $b): float
    {
        $la = self::luminance($a);
        $lb = self::luminance($b);

        return (max($la, $lb) + 0.05) / (min($la, $lb) + 0.05);
    }

    private static function luminance(string $hex): float
    {
        $channels = [];
        foreach ([1, 3, 5] as $i) {
            $v = hexdec(substr($hex, $i, 2)) / 255;
            $channels[] = $v <= 0.03928 ? $v / 12.92 : (($v + 0.055) / 1.055) ** 2.4;
        }

        return 0.2126 * $channels[0] + 0.7152 * $channels[1] + 0.0722 * $channels[2];
    }
}
