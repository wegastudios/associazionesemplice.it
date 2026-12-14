<?php

declare(strict_types=1);

namespace App\Modules\Comunicazioni\Contracts;

/**
 * Lo stesso promemoria anche per SMS (dal plugin). Spento di default: parte solo con Comunicazioni accese,
 * l'interruttore dell'associazione, un fornitore configurato, il consenso della persona e il tetto mensile non superato.
 */
interface ReminderSms
{
    public const SETTING = 'communications.sms_reminders';

    /** @return bool true se l'SMS è partito */
    public function send(string $personId, string $text): bool;
}
