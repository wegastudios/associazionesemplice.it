<?php

declare(strict_types=1);

namespace App\Modules\Core\Contracts;

/**
 * La quota associativa pagata online con la domanda di adesione (dal plugin). Chi ha fatto domanda non ha ancora una
 * scheda: il pagamento resta trattenuto finché la segreteria decide. Accolta: la quota entra in prima nota sulla scheda
 * nuova. Respinta: il pagamento passa «da controllare» e va restituito. Lo realizza AreaSoci (pagamenti online).
 */
interface ApplicationPayments
{
    /** Giorni di validità del link per pagare. */
    public const LINK_DAYS = 14;

    /** Ci sono metodi di pagamento online pronti per chi non ha un accesso? */
    public function ready(): bool;

    /** Il link firmato per pagare la quota di questa domanda (vale 14 giorni), o null se non si può. */
    public function link(string $applicationId, string $slug): ?string;

    /**
     * L'ultimo pagamento della quota di questa domanda già incassato, se c'è.
     *
     * @return array{cents: int, status: string, provider: string}|null status: held (in attesa della decisione), settled (registrata), review (da restituire)
     */
    public function paid(string $applicationId): ?array;

    /** Domanda accolta: la quota trattenuta entra in prima nota sulla scheda nuova. @return string|null il numero di ricevuta */
    public function accepted(string $applicationId, string $personId): ?string;

    /** Domanda respinta: i pagamenti trattenuti passano «da controllare» (da restituire). @return int quanti */
    public function rejected(string $applicationId): int;
}
