<?php

declare(strict_types=1);

namespace App\Modules\Comunicazioni\Contracts;

/**
 * Gli avvisi agli iscritti visti dall'area soci (dal Notices del plugin): la bacheca di chi li riceve e l'invio da parte
 * del referente di un corso o di un evento. Con Comunicazioni spente non c'è né l'una né l'altro.
 */
interface MemberNotices
{
    public const BOARD_DAYS = 45;

    public const MAX_PER_DAY = 5;

    public const MAX_SUBJECT = 120;

    public const MAX_BODY = 2000;

    public function enabled(): bool;

    /**
     * Gli avvisi recenti di corsi ed eventi arrivati a queste persone, dal più nuovo.
     *
     * @param  list<string>  $personIds
     * @return list<array{id: string, subject: string, body: string, date: string}>
     */
    public function board(array $personIds, int $limit = 20): array;

    /**
     * Le attività di cui la persona è referente, a cui può scrivere.
     *
     * @return list<array{id: string, name: string}>
     */
    public function leading(string $personId): array;

    /**
     * Il referente scrive agli iscritti (o ai prenotati) di una sua attività. Errori come BroadcastError.
     *
     * @return int destinatari
     */
    public function sendAsLeader(string $personId, string $activityId, string $subject, string $body): int;
}
