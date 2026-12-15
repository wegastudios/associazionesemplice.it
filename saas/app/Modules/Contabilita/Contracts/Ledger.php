<?php

declare(strict_types=1);

namespace App\Modules\Contabilita\Contracts;

/**
 * Prima nota dell'associazione corrente. Ogni operazione è una transazione: o va tutta o non va niente.
 * Gli errori per l'operatore sono LedgerError.
 */
interface Ledger
{
    /** @return array{receipt_id: string|null, receipt: string|null, transactions: list<string>} */
    public function recordIncome(Income $income): array;

    /**
     * Emette la ricevuta (una sola) per incassi già registrati senza ricevuta (vedi ReceiptHold). Ripetuta non emette una seconda ricevuta.
     *
     * @param  list<string>  $transactionIds
     * @return string|null «numero/anno», o null se non c'era niente da emettere
     */
    public function issueReceipt(array $transactionIds): ?string;

    /** @return string id del movimento */
    public function recordExpense(Expense $expense): string;

    /**
     * Incassi e spese di un import (H11), in blocco: stessi controlli di recordIncome e recordExpense, senza ricevuta né
     * commissione, un solo inserimento per tutte. Una voce rifiutata non ferma le altre. Nel registro non va una riga per
     * movimento: la riga riassuntiva la scrive chi importa. Va chiamato dentro la transazione di chi importa.
     *
     * @param  list<Income|Expense>  $entries
     * @param  string|null  $importId  l'importazione, salvata su ogni movimento (transactions.import_id)
     * @return list<list<string>|LedgerError> per ogni voce, nello stesso ordine: gli id dei movimenti o l'errore
     */
    public function recordImported(array $entries, ?string $importId = null): array;

    /**
     * @param  string|null  $importId  l'importazione che registra il giroconto (transactions.import_id), o null
     * @return string identificativo del giroconto
     */
    public function recordTransfer(string $date, string $fromAccountId, string $toAccountId, int $cents, string $description = '', ?string $importId = null): string;

    /**
     * Verifica del saldo di un conto alla data (dal plugin): confronta il saldo reale con quello del gestionale e, con
     * $adjust, registra la rettifica di cassa che li riallinea. Se c'è una differenza, la si vede sempre.
     *
     * @return int la differenza, saldo reale meno saldo del gestionale, in centesimi
     *
     * @throws LedgerError
     */
    public function recordCashCount(string $accountId, string $date, int $countedCents, bool $adjust, ?string $notes = null): int;

    /**
     * Gli ultimi movimenti non stornati a nome della persona, dal più recente (dal plugin, rows_of_person): per gli «Ultimi
     * movimenti» della scheda. Importi in centesimi, sempre positivi: «type» dice se è un'entrata o un'uscita.
     *
     * @return list<array{id: string, date: string, type: string, category: string, activity_id: string|null, activity: string|null, cents: int}>
     */
    public function personRows(string $personId, int $limit = 15): array;

    /**
     * Perché non si può emettere la ricevuta sostitutiva di una ricevuta (stringa vuota = si può). Come il plugin: la ricevuta
     * dev'essere annullata e senza sostitutiva, devono restare righe non annullate, e le righe e la data di oggi devono stare in
     * anni fiscali aperti.
     */
    public function replacementProblem(string $receiptId): string;

    /**
     * Emette la ricevuta sostitutiva per le righe rimaste di una ricevuta annullata: numero nuovo, data di oggi, legata a quella
     * annullata. Le righe passano alla sostitutiva.
     *
     * @return string «numero/anno» della sostitutiva
     *
     * @throws LedgerError
     */
    public function issueReplacementReceipt(string $receiptId): string;

    /** Annulla il movimento (e le altre gambe di un giroconto); la ricevuta emessa risulta annullata. @return int righe annullate */
    public function void(string $transactionId, string $reason): int;

    /** Cambia il centro di costo (l'attività) di un incasso o di una spesa non stornati; null lo toglie. */
    public function assignActivity(string $transactionId, ?string $activityId): void;

    /**
     * Posto ceduto (dal plugin, transfer_booking): gli incassi passano alla persona che riceve il posto, con la nota in coda
     * alla descrizione (per esempio «[posto ceduto da X a Y]», tagliata a 255 caratteri). Gli annullati e ciò che non è un
     * incasso si saltano. Se anche uno solo è in un anno fiscale chiuso non cambia niente. Chi ha pagato resta
     * chi ha pagato: se il pagante è vuoto si scrive la persona di prima, così ricevuta e attestazione annuale restano a lei e chi
     * riceve il posto è solo partecipante. Si chiama dentro la transazione di chi la usa.
     *
     * @param  list<string>  $transactionIds
     *
     * @throws LedgerError
     */
    public function reassignIncomePerson(array $transactionIds, string $toPersonId, string $note): void;

    /**
     * Entrate (al netto degli storni) e uscite (senza gli storni) non annullate per attività.
     *
     * @param  list<string>  $activityIds
     * @return array<string, array{income: int, expense: int}>
     */
    public function activityTotals(array $activityIds): array;

    /**
     * Entrate (al netto degli storni) e uscite (senza gli storni) non annullate delle attività, un blocco per ogni anno fiscale in cui cadono i movimenti.
     *
     * @param  list<string>  $activityIds
     * @return list<array{year: int, starts_on: string, ends_on: string, income: int, expense: int}>
     */
    public function activityTotalsByFiscalYear(array $activityIds): array;

    /** Anno fiscale che contiene la data (Y-m-d), senza creare niente: quello registrato o, se non c'è ancora, quello del mese di inizio scelto. */
    public function fiscalYearOf(string $date): int;

    /**
     * Movimenti di un'attività, dal più recente. reversal: storno dell'entrata (uscita sulla voce d'entrata dell'incasso).
     *
     * @return list<array{id: string, date: string, type: string, cents: int, category: string, person_id: string|null, description: string, receipt: string|null, receipt_id: string|null, voided: bool, reversal: bool}>
     */
    public function activityMovements(string $activityId): array;

    /**
     * Incassi non stornati di un'attività, uno per riga, con quanto è già stato restituito (uscite con refund_of). Con
     * $personId solo quelli della persona; con $transactionIds solo quelli.
     *
     * @param  list<string>|null  $transactionIds
     * @return list<array{id: string, date: string, fiscal_year: int, cents: int, refunded: int, person_id: string|null, payer_id: string|null, month: string|null, account_id: string, method: string, vat_rate: int|null, receipt_id: string|null}>
     */
    public function activityIncomes(string $activityId, ?string $personId = null, ?array $transactionIds = null): array;

    /**
     * Uscite non stornate di un'attività, con l'incasso che restituiscono (refund_of) se è una restituzione e se sono uno
     * storno dell'entrata (reversal: restituzioni, anche senza un incasso preciso).
     *
     * @return list<array{id: string, fiscal_year: int, cents: int, refund_of: string|null, reversal: bool}>
     */
    public function activityExpenses(string $activityId): array;

    /**
     * I movimenti non stornati di una ricevuta (per sapere se annullarne uno annulla anche altri).
     *
     * @return list<string>
     */
    public function receiptTransactions(string $receiptId): array;

    /**
     * Incassi non stornati di un'attività per persona e mese di competenza (o mese del movimento).
     *
     * @return array<string, array<string, int>> persona => mese «AAAA-MM» => centesimi
     */
    public function activityPayments(string $activityId): array;

    /**
     * Importi dei movimenti indicati che non sono stornati (per sapere quanto è stato pagato davvero).
     *
     * @param  list<string>  $transactionIds
     * @return array<string, int> id del movimento => centesimi
     */
    public function liveAmounts(array $transactionIds): array;

    /**
     * Come liveAmounts, ma con lo sconto (come il plugin): quanto la voce conta come pagata, cioè incassato + sconto. Per il
     * dovuto («quanto resta»); per restituire denaro vale solo liveAmounts, l'incassato.
     *
     * @param  list<string>  $transactionIds
     * @return array<string, int> id del movimento => centesimi
     */
    public function settledAmounts(array $transactionIds): array;

    /** @return list<array{id: string, name: string}> categorie attive per gli incassi (senza la rettifica di cassa) */
    public function incomeCategories(): array;

    /** @return array<string, int> id del conto => saldo in centesimi */
    public function balances(): array;

    /**
     * La categoria attiva con questo nome e questa natura; se manca si crea,
     * nello stesso raggruppamento fiscale della prima categoria di quella natura.
     */
    public function namedCategory(string $name, CategoryKind $kind): string;

    /** Prima categoria attiva di quella natura (per esempio la quota associativa), o null. */
    public function categoryFor(CategoryKind $kind): ?string;

    /**
     * Voce dello storno di un incasso (decisione del titolare 1/12/2026, «storno dell'entrata»): la voce d'entrata
     * dell'incasso; se non c'è più, «Contributo attività / corso» (creata se manca).
     */
    public function reversalCategory(string $incomeId): string;

    /**
     * Voce dello storno quando l'incasso restituito non è uno solo (lezioni annullate, mesi pagati in moneta): la voce
     * dell'ultimo incasso della persona per l'attività nel mese «AAAA-MM» indicato, poi in generale; senza incassi,
     * «Contributo attività / corso» (creata se manca).
     */
    public function reversalCategoryFor(string $activityId, ?string $personId, ?string $month = null): string;

    /** @return list<array{id: string, name: string}> conti aperti, nell'ordine scelto dall'associazione */
    public function openAccounts(): array;

    /**
     * I conti aperti dove si incassa sul posto (dal plugin): cassa contanti e POS, le casse contanti per prime, poi
     * nell'ordine scelto dall'associazione.
     *
     * @return list<array{id: string, name: string, kind: 'cash'|'pos'}>
     */
    public function cashAccounts(): array;

    /**
     * Movimenti della persona (intestati a lei o pagati da lei) con una descrizione che {@see anonymizeDescriptions} non
     * può cambiare: quelli degli anni fiscali chiusi e, negli anni aperti, quelli con una ricevuta emessa (nota dopo
     * l'eliminazione, dal plugin: Privacy::closed_descriptions_note).
     *
     * @return array{closed: int, receipts: int}
     */
    public function lockedDescriptionsOf(string $personId): array;

    /**
     * Persona eliminata (dal plugin, Privacy::anonymize): nelle descrizioni dei suoi movimenti (intestati a lei o pagati
     * da lei) degli anni fiscali aperti e senza ricevuta emessa, il nome («Nome Cognome» o «Cognome Nome», senza
     * distinguere maiuscole e minuscole) diventa «[anonimizzato]». Dal plugin (PR 1413) anche nei movimenti di altre
     * persone (la restituzione intestata al genitore con il nome del figlio), alle stesse condizioni, se il nome è lungo
     * almeno 5 caratteri. Va chiamato dentro la transazione dell'eliminazione, prima che la scheda perda il nome. Nel
     * registro solo i conteggi. @return int movimenti cambiati
     */
    public function anonymizeDescriptions(string $personId, string $firstName, string $lastName): int;
}
