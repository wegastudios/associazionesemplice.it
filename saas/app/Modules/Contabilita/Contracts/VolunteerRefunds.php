<?php

declare(strict_types=1);

namespace App\Modules\Contabilita\Contracts;

use Illuminate\Http\UploadedFile;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Rimborsi spese dei volontari visti dall'area soci (passo E8b, dal plugin RefundsFront): solo i volontari chiedono un
 * rimborso, vedono le proprie richieste, ritirano quelle ancora da approvare e scaricano il proprio giustificativo.
 * Gli errori sono LedgerError con il testo da mostrare al socio. Spento con SAAS_VOLUNTEER_REFUNDS.
 *
 * @phpstan-type MemberRefund array{id: string, number: int, kind: string, kind_label: string, expense_date: string, description: string, km: int|null, amount_cents: int, status: string, status_label: string, reject_reason: string|null, has_file: bool, can_withdraw: bool}
 */
interface VolunteerRefunds
{
    /** Il rifiuto per chi non è volontario, dal plugin. */
    public const VOLUNTEERS_ONLY = 'I rimborsi spese sono riservati ai volontari: per le altre spese rivolgiti alla segreteria.';

    /** Interruttore SAAS_VOLUNTEER_REFUNDS. */
    public function enabled(): bool;

    /** La persona può chiedere rimborsi dall'area soci: interruttore acceso, volontario, non anonimizzata. */
    public function availableTo(string $personId): bool;

    /** Tariffa al chilometro in centesimi (0 = niente rimborso chilometrico). */
    public function kmRate(): int;

    /** @return array<string, string> tipi proposti, valore => etichetta (il chilometrico solo con la tariffa) */
    public function memberKinds(): array;

    /** @return list<MemberRefund> le richieste della persona, dalla più recente */
    public function mine(string $personId): array;

    /**
     * Richiesta «Da approvare» del volontario stesso.
     *
     * @return array{id: string, number: int}
     *
     * @throws LedgerError
     */
    public function requestAsMember(string $personId, string $kind, string $expenseDate, string $description, ?string $amount, ?int $km, ?UploadedFile $file): array;

    /** Ritira una richiesta ancora da approvare, solo se è della persona. @throws LedgerError */
    public function withdraw(string $refundId, string $personId): void;

    /** Il giustificativo, solo se la richiesta è della persona. @throws LedgerError */
    public function memberFile(string $refundId, string $personId): StreamedResponse;

    /**
     * Persona eliminata (dal plugin, Refunds::anonymize): i giustificativi si cancellano (file e riferimento) e la
     * descrizione diventa «Dato cancellato»; richieste, importi e stati restano, collegati alla prima nota. Vale anche
     * con i rimborsi spenti. Restituisce quante richieste aveva la persona.
     */
    public function forgetPerson(string $personId): int;
}
