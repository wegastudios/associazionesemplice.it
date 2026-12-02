<?php

declare(strict_types=1);

namespace App\Modules\Sito\Contracts;

/** I contenuti vivi del gestionale che il generatore mette nelle pagine: eventi e corsi «sul sito», area soci. */
final readonly class SiteContent
{
    /**
     * @param  list<PublicEvent>  $events  futuri, dal più vicino
     * @param  list<PublicCourse>  $courses
     * @param  string|null  $memberAreaUrl  indirizzo dell'area soci, se l'associazione ha quell'add-on; senza, «iscriviti»,
     *                                      «prenota» e «paga» diventano «chiedi informazioni»
     */
    public function __construct(public array $events = [], public array $courses = [], public ?string $memberAreaUrl = null) {}
}
