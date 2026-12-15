<?php

declare(strict_types=1);

namespace App\Modules\Attivita\Services;

use App\Modules\Core\Contracts\OrgTexts;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** Email delle prenotazioni fatte per altre persone (a chi prenota, all'altro socio, alla segreteria). Testi del plugin. */
final class GroupBookingNotification extends Notification
{
    /** @param  list<string>  $lines */
    public function __construct(
        public readonly string $subject,
        public readonly string $greeting,
        public readonly array $lines,
        public readonly ?string $areaUrl,
        public readonly string $orgName,
        public readonly string $actionLabel = 'Apri l\'area soci',
    ) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $mail = (new MailMessage)->subject(($this->orgName !== '' ? $this->orgName.' · ' : '').$this->subject)->greeting($this->greeting);
        foreach ($this->lines as $line) {
            $mail->line($line);
        }
        if ($this->areaUrl !== null) {
            $mail->action(OrgTexts::say($this->actionLabel), $this->areaUrl);
        }

        return $mail->salutation($this->orgName !== '' ? OrgTexts::say('A presto, {associazione}', ['associazione' => $this->orgName]) : 'A presto');
    }
}
