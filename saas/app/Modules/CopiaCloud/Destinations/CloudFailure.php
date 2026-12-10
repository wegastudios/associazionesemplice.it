<?php

declare(strict_types=1);

namespace App\Modules\CopiaCloud\Destinations;

/** Perché il cloud non ha preso un file: da qui il motore sa se riprovare o fermarsi. */
enum CloudFailure: string
{
    /** Permesso scaduto o revocato: ci si ferma finché l'associazione non ricollega l'account. */
    case Reconnect = 'reconnect';
    /** Spazio finito nel cloud dell'associazione: ci si ferma e si riprova una volta al giorno. */
    case Full = 'full';
    /** Servizio non raggiungibile o troppe richieste: ci si ferma e si riprova al giro dopo. */
    case Unavailable = 'unavailable';
    /** Solo questo file non va: si passa al prossimo e si riprova più tardi. */
    case File = 'file';
}
