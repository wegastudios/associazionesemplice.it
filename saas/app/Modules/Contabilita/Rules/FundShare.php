<?php

declare(strict_types=1);

namespace App\Modules\Contabilita\Rules;

use App\Modules\Contabilita\Contracts\Money;

/**
 * La parte di un pagamento che va nel fondo del referente (dal plugin, FundShare, passo E1): importo fisso in centesimi
 * oppure percentuale in centesimi di punto (2550 = 25,50%). Mai oltre il pagamento; la percentuale si arrotonda per
 * difetto (33,33% di 10,00 € = 3,33 €).
 */
final class FundShare
{
    public const FIXED = 'fixed';

    public const PERCENT = 'percent';

    /** 100% in centesimi di punto. */
    public const MAX_PERCENT = 10000;

    /** @return array<string, string> */
    public static function modes(): array
    {
        return ['' => 'Nessun accantonamento', self::FIXED => 'Importo fisso per ogni pagamento', self::PERCENT => 'Percentuale di ogni pagamento'];
    }

    /** Centesimi da accantonare per un pagamento di $lineCents. */
    public static function cents(?string $mode, ?int $value, int $lineCents): int
    {
        if ($lineCents <= 0 || $value === null || $value <= 0) {
            return 0;
        }

        return match ($mode) {
            self::FIXED => min($value, $lineCents),
            self::PERCENT => min($lineCents, intdiv($lineCents * min($value, self::MAX_PERCENT), self::MAX_PERCENT)),
            default => 0,
        };
    }

    /** @return list<string> gli errori di una configurazione (vuoto se valida) */
    public static function validate(?string $mode, ?int $value, bool $hasVolunteer): array
    {
        if ($mode === null || $mode === '') {
            return [];
        }
        $errors = [];
        if (! in_array($mode, [self::FIXED, self::PERCENT], true)) {
            $errors[] = 'Valore per il rimborso non valido.';
        } elseif ($value === null || $value <= 0) {
            $errors[] = 'Indica quanto accantonare per il rimborso (importo o percentuale maggiori di zero).';
        } elseif ($mode === self::PERCENT && $value > self::MAX_PERCENT) {
            $errors[] = 'La percentuale per il rimborso non può superare il 100%.';
        }
        if (! $hasVolunteer) {
            $errors[] = 'Per accantonare il rimborso indica il referente (il volontario da rimborsare).';
        }

        return $errors;
    }

    /** «25% di ogni pagamento», «2,00 € per ogni pagamento». */
    public static function label(?string $mode, ?int $value): string
    {
        if ($value === null || $value <= 0) {
            return '';
        }

        return match ($mode) {
            self::FIXED => Money::format($value).' per ogni pagamento',
            self::PERCENT => rtrim(rtrim(number_format($value / 100, 2, ',', ''), '0'), ',').'% di ogni pagamento',
            default => '',
        };
    }
}
