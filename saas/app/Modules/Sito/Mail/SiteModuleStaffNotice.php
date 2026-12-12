<?php

declare(strict_types=1);

namespace App\Modules\Sito\Mail;

use App\Modules\Core\Contracts\MailText;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** Ripiego per lo staff quando il ticket di assistenza non si apre: c'è uno script da approvare. */
final class SiteModuleStaffNotice extends Notification
{
    public function __construct(public readonly string $org, public readonly string $module, public readonly string $url) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)->subject('Script di un sito da approvare · '.MailText::plain($this->org))->greeting('Ciao,')
            ->line('L\'associazione «'.MailText::plain($this->org).'» ha inviato lo script «'.MailText::plain($this->module).'» per il suo sito. Il ticket di assistenza non è stato aperto.')
            ->action('Script dei siti', $this->url);
    }
}
