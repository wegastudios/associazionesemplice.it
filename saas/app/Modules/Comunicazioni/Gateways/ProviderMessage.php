<?php

declare(strict_types=1);

namespace App\Modules\Comunicazioni\Gateways;

use SensitiveParameter;

/**
 * Il testo d'errore di un fornitore esterno prima che finisca nel database o a schermo: il testo non è nostro e non si
 * controlla, quindi la chiave configurata si toglie sempre («***») e si taglia a 160 caratteri. I rifiuti di accesso e
 * i limiti si dicono con parole nostre (come fa Ai\Vendors\Failures), senza ripetere il suo testo.
 */
final class ProviderMessage
{
    public const MAX = 160;

    /**
     * @param  string  $name  nome del fornitore («Brevo»)
     * @param  string|null  $text  il testo del fornitore, se c'è
     * @param  list<string>  $secrets  le chiavi configurate (anche solo in parte nel testo)
     */
    public static function of(string $name, int $status, ?string $text, #[SensitiveParameter] array $secrets): string
    {
        if (in_array($status, [401, 403], true)) {
            return $name.': la chiave non è stata accettata.';
        }
        if ($status === 429) {
            return $name.': troppe richieste, riprova più tardi.';
        }

        return $name.': '.self::clean($text === null || trim($text) === '' ? 'risposta '.$status : $text, $secrets);
    }

    /**
     * @param  list<string>  $secrets
     */
    public static function clean(string $text, #[SensitiveParameter] array $secrets): string
    {
        foreach ($secrets as $secret) {
            $secret = trim($secret);
            if ($secret !== '') {
                $text = str_replace([$secret, rawurlencode($secret)], '***', $text);
            }
        }

        return mb_substr($text, 0, self::MAX);
    }
}
