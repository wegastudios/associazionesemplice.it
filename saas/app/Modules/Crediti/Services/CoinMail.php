<?php

declare(strict_types=1);

namespace App\Modules\Crediti\Services;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** Email della moneta interna al socio (mese pagato, restituzioni). Testi del plugin. */
final class CoinMail extends Notification
{
    /** @param  list<string>  $lines */
    public function __construct(
        public readonly string $subject,
        public readonly string $greeting,
        public readonly array $lines,
    ) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $mail = (new MailMessage)->subject($this->subject)->greeting($this->greeting);
        foreach ($this->lines as $line) {
            $mail->line($line);
        }

        return $mail;
    }
}
