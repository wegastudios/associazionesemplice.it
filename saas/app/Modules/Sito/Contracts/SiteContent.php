<?php

declare(strict_types=1);

namespace App\Modules\Sito\Contracts;

/** I contenuti vivi del gestionale che il generatore mette nelle pagine: eventi e corsi «sul sito». */
final readonly class SiteContent
{
    /**
     * @param  list<PublicEvent>  $events  futuri, dal più vicino
     * @param  list<PublicCourse>  $courses
     */
    public function __construct(public array $events = [], public array $courses = []) {}
}
