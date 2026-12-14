<?php

declare(strict_types=1);

namespace App\Modules\Contabilita\Contracts;

/**
 * I contributi pubblici dell'anno (L. 124/2017), per gli altri moduli: il Sito ne precompila la bozza della sezione
 * Trasparenza, che pubblica l'associazione. Si chiama dentro il contesto dell'associazione. Importi in centesimi, date
 * «AAAA-MM-GG»; le restituzioni hanno l'importo negativo. Ente erogante e causale stanno nella descrizione dell'incasso.
 */
interface PublicContributions
{
    /** La funzione «transparency» è accesa per l'associazione? */
    public function enabled(): bool;

    /** @return array{year: int, rows: list<array{date: string, description: string, amount: int}>, total: int, threshold: int, must_publish: bool, due: string, published_on: string|null} */
    public function year(int $year): array;
}
