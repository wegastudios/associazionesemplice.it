<?php

declare(strict_types=1);

namespace App\Modules\Soci\Contracts;

/**
 * Il regolamento dell'ente (dal Regulation del plugin): testo o indirizzo, versione, accettazione. Cambiando la versione
 * tutti devono accettarlo di nuovo. L'accettazione è il consenso «regolamento», con la sua storia.
 */
interface Regulation
{
    /**
     * Il regolamento che la persona deve ancora accettare, o null se non ce n'è uno, non è socia o l'ha già accettato.
     *
     * @return array{version: string, text: string, url: string, blocks: bool}|null
     */
    public function pending(string $personId): ?array;

    /** $givenBy è chi è entrato (il genitore, per un minore). */
    public function accept(string $personId, string $givenBy): void;
}
