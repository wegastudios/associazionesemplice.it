<?php

declare(strict_types=1);

namespace App\Modules\Sport\Services;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** Email al socio per la tessera dell'ente in scadenza o scaduta (testi del plugin, Affiliations::run_reminders). */
final class CardNotification extends Notification
{
    public function __construct(public readonly string $subject, public readonly string $greeting, public readonly string $line, public readonly string $orgName) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)->subject(($this->orgName !== '' ? $this->orgName.' · ' : '').$this->subject)->greeting($this->greeting)->line($this->line)
            ->salutation($this->orgName !== '' ? 'A presto, '.$this->orgName : 'A presto');
    }
}
