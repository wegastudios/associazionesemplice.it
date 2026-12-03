<?php

declare(strict_types=1);

namespace App\Modules\Sito\Services;

use App\Modules\Sito\Spec\Profile;

/**
 * Le domande a cui risponde l'associazione per far scrivere il sito all'AI. Poche e in parole semplici; le risposte sono
 * solo testi scritti dal cliente per il sito (mai dati dei soci) e vanno all'AI insieme alla bozza.
 */
final class Questionnaire
{
    private const MAX_SHORT = 160;

    private const MAX_LONG = 600;

    /** @return list<array{key: string, label: string, long: bool, max: int}> */
    public static function questions(Profile $profile): array
    {
        $common = [
            ['key' => 'slogan', 'label' => 'Una frase che vi descrive (diventa lo slogan)', 'long' => false, 'max' => self::MAX_SHORT],
            ['key' => 'storia', 'label' => 'Come è nata l\'associazione e da quanto esiste', 'long' => true, 'max' => self::MAX_LONG],
            ['key' => 'attivita', 'label' => 'Cosa fate, in concreto', 'long' => true, 'max' => self::MAX_LONG],
            ['key' => 'destinatari', 'label' => 'A chi vi rivolgete', 'long' => false, 'max' => self::MAX_SHORT],
            ['key' => 'tono', 'label' => 'Come vi piace parlare (per esempio: caloroso e semplice, più formale)', 'long' => false, 'max' => self::MAX_SHORT],
        ];
        $own = match ($profile) {
            Profile::Aps => [['key' => 'luogo', 'label' => 'Dove vi trovate e quando', 'long' => false, 'max' => self::MAX_SHORT]],
            Profile::Asd => [['key' => 'discipline', 'label' => 'Discipline e fasce d\'età', 'long' => false, 'max' => self::MAX_SHORT], ['key' => 'impianto', 'label' => 'Dove ci si allena', 'long' => false, 'max' => self::MAX_SHORT]],
            Profile::Odv => [['key' => 'servizi', 'label' => 'Servizi e aiuti che offrite', 'long' => true, 'max' => self::MAX_LONG], ['key' => 'volontari', 'label' => 'Come si diventa volontari', 'long' => false, 'max' => self::MAX_SHORT]],
        };

        return [...$common, ...$own];
    }

    /**
     * Tiene solo le domande del profilo, ripulisce e taglia le risposte; le vuote spariscono.
     *
     * @param  array<array-key, mixed>  $input
     * @return array<string, string>
     */
    public static function clean(Profile $profile, array $input): array
    {
        $out = [];
        foreach (self::questions($profile) as $q) {
            $v = $input[$q['key']] ?? null;
            $v = is_string($v) ? trim(strip_tags($v)) : '';
            if ($v !== '') {
                $out[$q['key']] = mb_substr($v, 0, $q['max']);
            }
        }

        return $out;
    }
}
