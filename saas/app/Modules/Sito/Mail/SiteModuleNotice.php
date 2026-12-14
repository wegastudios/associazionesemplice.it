<?php

declare(strict_types=1);

namespace App\Modules\Sito\Mail;

use App\Modules\Core\Contracts\MailText;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** Avviso a titolare e amministratori a ogni cambio di uno script personalizzato del sito (decisione di Luca, 10/12/2026). */
final class SiteModuleNotice extends Notification
{
    private const TEXTS = [
        'submitted' => ['Script del sito in attesa di approvazione', 'È stato inviato per l\'approvazione lo script «%s». Va sul sito solo se il nostro staff lo approva.'],
        'approved' => ['Script del sito approvato', 'Lo script «%s» è stato approvato ed è sul sito.'],
        'rejected' => ['Script del sito non approvato', 'Lo script «%s» non è stato approvato. Sul sito non cambia nulla.'],
        'withdrawn' => ['Richiesta per uno script del sito ritirata', 'La richiesta di approvazione dello script «%s» è stata ritirata.'],
        'enabled' => ['Script del sito riacceso', 'Lo script «%s» è stato riacceso ed è di nuovo sul sito.'],
        'disabled' => ['Script del sito spento', 'Lo script «%s» è stato spento e non è più sul sito.'],
        'disabled_by_staff' => ['Script del sito spento dal nostro staff', 'Lo script «%s» è stato spento dal nostro staff e non è più sul sito.'],
    ];

    public function __construct(public readonly string $action, public readonly string $module, public readonly string $org, public readonly ?string $reason = null) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        [$subject, $line] = self::TEXTS[$this->action];
        $mail = (new MailMessage)->subject($subject.' · '.MailText::plain($this->org))->greeting('Ciao,')
            ->line(sprintf($line, MailText::plain($this->module)));
        if ($this->reason !== null) {
            $mail->line('Motivo: '.MailText::plain($this->reason));
        }

        return $mail->line('Ricevi questo avviso perché sei titolare o amministratore di «'.MailText::plain($this->org).'». I dettagli sono nel gestionale, alla pagina del sito, sotto «Script personalizzati».');
    }
}
