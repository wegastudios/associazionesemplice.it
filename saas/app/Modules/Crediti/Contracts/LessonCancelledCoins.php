<?php

declare(strict_types=1);

namespace App\Modules\Crediti\Contracts;

/**
 * Lezione annullata in un mese pagato nella moneta interna (corsi a lezioni, passo C7). Attivita chiede a Crediti di
 * riaccreditare la quota della lezione; se Crediti lo fa (restituzione in moneta accesa) non nasce l'importo a favore in
 * euro, altrimenti sì. Un evento non basta: la decisione deve tornare indietro.
 */
interface LessonCancelledCoins
{
    /** La nota della restituzione («restituiti 3 AssoCrediti»), o null se la quota non è tornata in moneta. */
    public function lessonCancelled(string $activityId, string $personId, string $month, int $priceCents, string $date): ?string;
}
