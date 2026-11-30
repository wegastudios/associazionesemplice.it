<?php

declare(strict_types=1);

namespace App\Modules\Attivita\Contracts;

/** Le attività dell'associazione corrente, per chi le usa come centri di costo (la prima nota). */
interface Activities
{
    /** @return list<array{id: string, name: string}> attività non archiviate, dalla più recente */
    public function options(): array;

    /**
     * @param  list<string>  $ids
     * @return array<string, string> id => nome
     */
    public function names(array $ids): array;

    /** @return list<int> le aliquote IVA (1–30) usate da attività (anche archiviate), per non toglierle da «Aspetto fiscale» */
    public function vatRatesInUse(): array;

    /** Attività non archiviate con «Con IVA» (anche «IVA esente»): serve ad avvisare chi toglie la partita IVA. */
    public function withVatCount(): int;

    /** @return list<array{id: string, name: string, credits: int}> attività non archiviate con un prezzo nella moneta interna */
    public function creditPrices(): array;
}
