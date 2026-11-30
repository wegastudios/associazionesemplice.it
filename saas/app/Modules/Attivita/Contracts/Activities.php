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

    /**
     * Un mese di un corso mensile con un prezzo nella moneta interna, per pagarlo in moneta: il dovuto del mese, quanto è
     * già versato in euro, la quota intera, il prezzo in moneta e chi paga il mese (se non è la persona). Null se non c'è.
     *
     * @return array{activity_id: string, activity: string, person_id: string, person: string, month: string, due: int, euro_paid: int, fee: int, credit_price: int, payer: string|null}|null
     */
    public function coinMonth(string $activityId, string $personId, string $month): ?array;

    /**
     * I mesi da pagare (dovuti, senza euro versati) dei corsi con un prezzo in moneta: delle persone indicate e di chi
     * $payerId paga al posto di altri.
     *
     * @param  list<string>  $personIds
     * @return list<array{activity_id: string, activity: string, person_id: string, person: string, month: string, due: int, euro_paid: int, fee: int, credit_price: int, payer: string|null}>
     */
    public function coinMonths(array $personIds, string $payerId): array;
}
