<?php

declare(strict_types=1);

namespace App\Modules\Sito\Mail;

use App\Modules\Core\Contracts\MailText;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Email con il collegamento per confermare una richiesta fatta dal sito. Niente di ciò che ha scritto chi ha compilato:
 * l'indirizzo potrebbe non essere il suo.
 */
final class SiteBookingConfirm extends Notification
{
    public function __construct(public readonly string $org, public readonly string $activity, public readonly string $url) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)->subject('Conferma la tua richiesta · '.MailText::plain($this->org))->greeting('Ciao,')
            ->line('Qualcuno, dal sito di «'.MailText::plain($this->org).'», ha chiesto di partecipare a «'.MailText::plain($this->activity).'» indicando questo indirizzo.')
            ->action('Conferma la richiesta', $this->url)
            ->line('Se non sei stato tu, non fare nulla: senza conferma la richiesta non vale e viene cancellata.');
    }
}
