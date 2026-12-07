<?php

declare(strict_types=1);

namespace App\Modules\Attivita\Services;

use Illuminate\Mail\Attachment;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** L'attestato di partecipazione in PDF, per email a chi l'ha ricevuto. */
final class AttestatoMail extends Mailable
{
    public function __construct(
        public readonly string $orgName,
        public readonly string $activity,
        public readonly string $holder,
        private readonly string $pdf,
        private readonly string $filename,
        public readonly string $contactEmail,
        public readonly string $contactPhone,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->orgName.' · Attestato di partecipazione', replyTo: [new Address($this->contactEmail, $this->orgName)]);
    }

    public function content(): Content
    {
        return new Content(htmlString: '<p>Ciao '.e($this->holder).',</p><p>in allegato l\'attestato di partecipazione a «'.e($this->activity).'».</p><p>A presto,<br>'.e($this->orgName).'<br>Segreteria: '.e($this->contactEmail).' · tel. '.e($this->contactPhone).'</p>');
    }

    /** @return list<Attachment> */
    public function attachments(): array
    {
        return [Attachment::fromData(fn (): string => $this->pdf, $this->filename)->withMime('application/pdf')];
    }
}
