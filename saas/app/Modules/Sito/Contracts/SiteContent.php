<?php

declare(strict_types=1);

namespace App\Modules\Sito\Contracts;

/** I contenuti vivi del gestionale che il generatore mette nelle pagine: eventi e corsi «sul sito», area soci. */
final readonly class SiteContent
{
    /**
     * @param  list<PublicEvent>  $events  futuri, dal più vicino
     * @param  list<PublicCourse>  $courses
     * @param  list<array{id: string, title: string, category: string, date: string|null, description: string, extension: string, size: int}>  $documents  i documenti pubblici
     * @param  list<array{name: string, category: string, benefit: string, terms: string, address: string, phone: string, email: string, website: string, valid_to: string|null}>  $conventions
     * @param  array<string, string>  $booking  attività (id) => indirizzo del modulo di richiesta per chi non è socio
     * @param  string|null  $memberAreaUrl  indirizzo dell'area soci, se l'associazione ha quell'add-on; senza, «iscriviti»,
     *                                      «prenota» e «paga» diventano «chiedi informazioni»
     */
    public function __construct(public array $events = [], public array $courses = [], public ?string $memberAreaUrl = null, public array $documents = [], public array $conventions = [], public array $booking = []) {}
}
