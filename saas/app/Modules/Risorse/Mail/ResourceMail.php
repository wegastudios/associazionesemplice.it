<?php

declare(strict_types=1);

namespace App\Modules\Risorse\Mail;

use App\Modules\Core\Contracts\MailText;
use App\Modules\Core\Contracts\OrgTexts;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** Email delle risorse (promemoria della prenotazione, «si è liberata»): oggetto e testo del plugin, una riga per paragrafo. */
final class ResourceMail extends Notification
{
    /** @param  list<string>  $lines */
    public function __construct(
        public readonly string $subject,
        public readonly string $greeting,
        public readonly array $lines,
        public readonly string $orgName,
    ) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $org = MailText::plain($this->orgName);
        $mail = (new MailMessage)->subject(($org !== '' ? $org.' · ' : '').$this->subject)->greeting($this->greeting);
        foreach ($this->lines as $l) {
            $mail->line(MailText::plain($l));
        }

        return $mail->salutation($org !== '' ? OrgTexts::say('A presto, {associazione}', ['associazione' => $org]) : 'A presto');
    }
}
