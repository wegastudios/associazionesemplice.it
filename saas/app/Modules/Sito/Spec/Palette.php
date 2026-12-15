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

    public function label(): string
    {
        return ucfirst($this->value);
    }

    /**
     * @param  string|null  $brand  il colore principale scelto dal cliente («#rrggbb», già verificato: vedi brandPrimary)
     * @return array{bg: string, surface: string, text: string, muted: string, primary: string, on_primary: string}
     */
    public function colors(?string $brand = null): array
    {
        $primary = $brand ?? match ($this) {
            self::Mare => '#0b5c8a',
            self::Bosco => '#1f6b3a',
            self::Terra => '#9a3b12',
            self::Viola => '#5b2a86',
        };

        return ['bg' => '#ffffff', 'surface' => '#f3f6f8', 'text' => '#1b2733', 'muted' => '#4a5563', 'primary' => $primary, 'on_primary' => '#ffffff'];
    }

    /**
     * Il colore del marchio scelto dal cliente, pronto per il sito: se non è abbastanza scuro per leggere il testo bianco sul
     * pulsante e il colore stesso sui fondi chiari (contrasto AA, 4,5), si scurisce quanto basta. Null se non è un colore.
     *
     * @return array{color: string, changed: bool}|null
     */
    public static function brandPrimary(string $input): ?array
    {
        $hex = strtolower(trim($input));
        if (preg_match('/^#?([0-9a-f]{3}|[0-9a-f]{6})$/', $hex, $m) !== 1) {
            return null;
        }
        $digits = strlen($m[1]) === 3 ? $m[1][0].$m[1][0].$m[1][1].$m[1][1].$m[1][2].$m[1][2] : $m[1];
        $color = '#'.$digits;
        $original = $color;
        for ($i = 0; $i < 80 && ! self::readable($color); $i++) {
            $color = sprintf('#%02x%02x%02x', (int) (hexdec(substr($color, 1, 2)) * 0.95), (int) (hexdec(substr($color, 3, 2)) * 0.95), (int) (hexdec(substr($color, 5, 2)) * 0.95));
        }

        return ['color' => $color, 'changed' => $color !== $original];
    }

    /** Il colore si legge sul bianco (testo del pulsante) e sui fondi chiari del sito. */
    public static function readable(string $hex): bool
    {
        return self::contrast($hex, '#ffffff') >= 4.5 && self::contrast($hex, '#f3f6f8') >= 4.5;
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
