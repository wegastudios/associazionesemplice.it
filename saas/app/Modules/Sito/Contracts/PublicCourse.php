<?php

declare(strict_types=1);

namespace App\Modules\Sito\Contracts;

/** Un corso pubblico da mostrare sul sito, con i suoi orari settimanali. Mai dati di persone (nemmeno l'istruttore). */
final readonly class PublicCourse
{
    /**
     * @param  list<array{weekday: int, from: string, to: string}>  $schedule  giorno 1 (lunedì) – 7 (domenica), orari «HH:MM»
     */
    public function __construct(
        public string $id,
        public string $name,
        public string $description,
        public array $schedule,
        public ?string $place,
        public int $feeCents,
        public ?int $seatsFree,
        public ?string $posterUrl,
        public string $updatedAt,
    ) {}
}
