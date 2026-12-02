<?php

declare(strict_types=1);

namespace App\Modules\Comunicazioni\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** Una comunicazione a un gruppo: solo testo, una email per persona, con il nome dell'associazione in coda. */
final class BroadcastMail extends Mailable
{
    use Queueable;

    public function __construct(
        public readonly string $orgName,
        public readonly string $subjectLine,
        public readonly string $text,
        public readonly string $contactLine,
        public readonly ?string $replyEmail = null,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->subjectLine, replyTo: $this->replyEmail === null ? [] : [new Address($this->replyEmail, $this->orgName)]);
    }

    public function content(): Content
    {
        return new Content(text: 'comunicazioni::mail.broadcast');
    }
}
