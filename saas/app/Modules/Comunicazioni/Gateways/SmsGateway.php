<?php

declare(strict_types=1);

namespace App\Modules\Comunicazioni\Gateways;

/**
 * Un fornitore di SMS (dal SmsProvider del plugin). La configurazione è un array di chiavi (le stesse del plugin:
 * «sms_brevo_key», «sms_twilio_sid»…); le chiavi segrete le custodisce chi salva la configurazione (cifrate, mai mostrate).
 *
 * @phpstan-type SendResult array{ok: bool, ref: string, error: string, permanent: bool, parts: int}
 * @phpstan-type CheckResult array{ok: bool, message: string, credits: string|null}
 */
interface SmsGateway
{
    /** Identificativo breve («brevo», «twilio»). */
    public function id(): string;

    public function label(): string;

    /** @return array<string, string> campi di impostazione: chiave => etichetta */
    public static function fields(): array;

    /** @return list<string> chiavi di fields() che sono segreti */
    public static function secretFields(): array;

    /** Cosa manca per usarlo; vuoto se la configurazione è completa. */
    public function missing(): string;

    /**
     * Invia un SMS. «permanent» = inutile riprovare (numero non valido, chiave rifiutata).
     *
     * @param  string  $to  numero E.164 (+393331234567)
     * @return SendResult
     */
    public function send(string $to, string $text, string $sender): array;

    /**
     * Prova di collegamento, con i crediti (o il saldo) se il fornitore li dà. Non invia messaggi.
     *
     * @return CheckResult
     */
    public function check(): array;
}
