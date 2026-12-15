<?php

declare(strict_types=1);

namespace App\Modules\Attivita\Contracts;

/**
 * Prenotazione e iscrizione dal sito per chi non è socio (dal plugin; decisioni del 12/11/2026): solo se l'attività
 * ammette ospiti; approvazione automatica, o «richiesta di partecipazione» da approvare in segreteria; il non socio non
 * disdice. Il Sito mostra il modulo e manda l'email di conferma con il token; il token lo genera e lo conserva (solo
 * l'impronta) il modulo Attività, che tiene anche la coda della segreteria, le scadenze (24 ore senza bonifico, 30 giorni
 * non confermate) e le email di esito e di pagamento alla persona. Tutto dietro un interruttore spento.
 *
 * Errori per chi compila come ActivityError (messaggio da mostrare).
 *
 * Corsi (`kind` = course): nessuna data, si chiama request() con $sessionId null; la richiesta la approva sempre la
 * segreteria. `slots` (corsi a turno fisso) sono i turni da proporre: la chiave scelta va in `slot`, vuota = sceglie la
 * segreteria.
 *
 * Più persone: fino a `max_seats` posti, chi scrive compreso. Le altre persone vanno in `companions` con nome, cognome,
 * data di nascita e codice fiscale; se tra loro c'è un minorenne serve `guardian_ok` (la spunta con GUARDIAN_TEXT), se c'è un adulto
 * serve `adults_ok` (la spunta con ADULTS_TEXT), ogni volta. Tutti o nessuno; il contributo di tutti è a carico di chi ha scritto.
 *
 * Luogo di nascita, indirizzo, CAP, comune e provincia di chi scrive sono facoltativi (OPTIONAL_FIELDS); delle altre persone non si
 * chiedono. Stanno cifrati nella richiesta e vanno nella scheda solo se si crea adesso: una scheda già in anagrafica non cambia.
 *
 * `ip`: l'indirizzo di chi scrive, usato solo (come impronta) per il tetto dei posti per connessione; non si conserva.
 * Chi chiama request() ha già raccolto la presa visione dell'informativa sulla privacy.
 *
 * @phpstan-type OpenDate array{session_id: string, date: string, start: string|null, end: string|null, free: int|null}
 * @phpstan-type Opening array{open: bool, reason: string|null, kind: string, name: string, dates: list<OpenDate>, fee_cents: int, prepay: bool, approval: bool, fields: list<string>, max_seats?: int, fee_unit?: string, slots?: list<array{key: string, label: string, left: int}>}
 * @phpstan-type Companion array{first_name: string, last_name: string, birth_date: string, tax_code: string}
 * @phpstan-type Applicant array{first_name: string, last_name: string, email: string, phone: string, tax_code?: string|null, birth_date?: string|null, birth_place?: string|null, address?: string|null, zip?: string|null, city?: string|null, province?: string|null, note?: string|null, companions?: list<Companion>, guardian_ok?: bool, adults_ok?: bool, slot?: string|null, ip?: string|null}
 */
interface PublicRequests
{
    /** Esiti di confirm(). */
    public const PENDING = 'pending';

    public const BOOKED = 'booked';

    public const INVALID = 'invalid';

    /** Posti al massimo per una richiesta, chi scrive compreso. */
    public const MAX_SEATS = 10;

    /** Dati facoltativi di chi scrive, con i caratteri al massimo (oltre si accorciano), come nel modulo del plugin. */
    public const OPTIONAL_FIELDS = ['birth_place' => 120, 'address' => 190, 'zip' => 12, 'city' => 100, 'province' => 5];

    /** La dichiarazione accanto alla casella `guardian_ok` (testo del plugin). */
    public const GUARDIAN_TEXT = 'Se tra le persone indicate ci sono minorenni, dichiaro di essere genitore o tutore e di rispondere di loro.';

    /**
     * La dichiarazione accanto alla casella `adults_ok`, chiesta a ogni richiesta con altri adulti (titolare, 15/12/2026: «Sì, sempre»).
     * BOZZA: testo legale da far verificare ai consulenti prima di accendere le richieste dal sito.
     */
    public const ADULTS_TEXT = 'Dichiaro che gli altri adulti indicati hanno letto l\'informativa sulla privacy e sanno che comunico i loro dati.';

    /**
     * Si può chiedere? Con le date prenotabili e i posti liberi (eventi; vuoto per i corsi), il prezzo per i non soci,
     * se serve il bonifico anticipato, se la richiesta va approvata e i campi richiesti oltre a nome, cognome, email e
     * telefono (per esempio tax_code, birth_date). Con `open` falso, `reason` dice perché. `max_seats` sono i posti per
     * richiesta (1 = una persona sola), `fee_unit` come si paga un corso («al mese», «a lezione»; vuoto per gli eventi).
     *
     * @return Opening
     */
    public function open(string $activityId): array;

    /**
     * Registra la richiesta, ancora da confermare con il collegamento dell'email: restituisce il token in chiaro, una
     * volta sola (si conserva solo l'impronta). Per gli eventi $sessionId è la data scelta; per i corsi null.
     *
     * @param  Applicant  $person
     *
     * @throws ActivityError
     */
    public function request(string $activityId, ?string $sessionId, array $person): string;

    /**
     * Conferma dal collegamento dell'email: self::PENDING (va approvata o si attende il bonifico), self::BOOKED
     * (prenotata o iscritta), self::INVALID (scaduto, già usato o sconosciuto). Nessun altro dato.
     */
    public function confirm(string $token): string;
}
