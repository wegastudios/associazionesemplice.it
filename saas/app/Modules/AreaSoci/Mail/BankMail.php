<?php

declare(strict_types=1);

namespace App\Modules\AreaSoci\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** Email di solo testo sul bonifico: le coordinate al socio, o l'avviso agli amministratori che sono cambiate. */
final class BankMail extends Mailable
{
    use Queueable;

    public function __construct(
        public readonly string $orgName,
        public readonly string $title,
        public readonly string $body,
        public readonly ?string $contactEmail = null,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->orgName.' · '.$this->title, replyTo: $this->contactEmail === null ? [] : [new Address($this->contactEmail, $this->orgName)]);
    }

    public function content(): Content
    {
        return new Content(text: 'mail.area-soci-bonifico');
    }
}
