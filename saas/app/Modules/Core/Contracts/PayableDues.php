<?php

declare(strict_types=1);

namespace App\Modules\Core\Contracts;

/**
 * Voci che un socio può pagare online dall'area soci (da PaymentItems del plugin): quota associativa, mensilità dei
 * corsi, prenotazioni di eventi e risorse. Ogni modulo registra la sua parte con il tag PayableDues::TAG.
 *
 * Il browser manda solo le chiavi scelte: importi e descrizioni si ricalcolano sempre qui. All'incasso settle()
 * registra il pagamento in prima nota con la ricevuta, come se lo facesse la segreteria.
 *
 * @phpstan-type Due array{key: string, person_id: string, group: string, label: string, amount_cents: int, donation?: bool, public?: bool}
 */
interface PayableDues
{
    public const TAG = 'saas.payable-dues';

    /**
     * Le voci dovute ora da queste persone.
     *
     * @param  list<string>  $personIds
     * @return list<Due>
     */
    public function dues(array $personIds): array;

    /** Questo modulo riconosce la chiave? */
    public function owns(string $key): bool;

    /**
     * Registra l'incasso di una voce (già pagata online) in prima nota. Con $anyway i soldi sono già arrivati sul conto del gestore: la voce si registra comunque, anche se nel frattempo è stata pagata o annullata (la verifica è di chi chiama).
     *
     * @param  string  $method  valore di Contabilita\Contracts\PaymentMethod (stripe, paypal)
     * @return string|null il numero di ricevuta
     */
    public function settle(string $key, int $cents, string $accountId, string $date, string $method, bool $anyway = false): ?string;

    /**
     * Se la voce è di una persona che non risulta più iscritta (mese di corso), il nome leggibile del corso; altrimenti null. Con $anyway quei soldi si registrano comunque sul contributo del corso.
     */
    public function notEnrolled(string $key): ?string;

    /**
     * La riga d'incasso di una voce, per la cassa della segreteria (incasso dal dovuto e cassa per più persone, dal plugin):
     * ricalcola e controlla la voce, compreso «non oltre il dovuto» con lo sconto (assert_within_due del plugin). Errori per
     * la segreteria come InvalidArgumentException. $date è la data dell'incasso (Y-m-d), anche passata: competenza e fondi
     * si calcolano su quella. vat_rate è l'aliquota IVA della voce (null = fuori campo), come nei collect del modulo.
     *
     * @return array{category_id: string, person_id: string|null, activity_id: string|null, competence_month: string|null, description: string, vat_rate?: int|null}
     */
    public function line(string $key, int $cents, int $discountCents, string $note, string $date): array;

    /** Collega il movimento appena registrato alla voce (nella stessa transazione dell'incasso, alla data dell'incasso). */
    public function attach(string $key, string $transactionId, string $date): void;
}
