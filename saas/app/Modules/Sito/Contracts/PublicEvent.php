<?php

declare(strict_types=1);

namespace App\Modules\Sito\Contracts;

/** Un evento pubblico da mostrare sul sito. Mai dati di persone (nemmeno l'istruttore). */
final readonly class PublicEvent
{
    public function __construct(
        public string $id,
        public string $name,
        public string $description,
        /** Inizio, ora dell'associazione: «Y-m-d H:i». */
        public string $startsAt,
        public ?string $endsAt,
        public ?string $place,
        public int $feeCents,
        /** Posti liberi; null se senza limite. */
        public ?int $seatsFree,
        public ?string $posterUrl,
        /** «Y-m-d H:i:s»: serve a sapere se la pagina è cambiata. */
        public string $updatedAt,
    ) {}
}
