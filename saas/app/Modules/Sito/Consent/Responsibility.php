<?php

declare(strict_types=1);

namespace App\Modules\Sito\Consent;

/**
 * Testo fisso che l'amministratore dell'ente accetta prima di collegare un servizio di terzi (BOZZA da far rivedere dal
 * consulente). Se il testo cambia si alza la versione: il registro dice quale ha accettato.
 */
final class Responsibility
{
    public const VERSION = 1;

    public const TEXT = 'Stai collegando al sito dell\'associazione un servizio di terze parti che non è fornito né controllato da Associazione Semplice. '
        .'Per questo servizio l\'associazione è titolare del trattamento dei dati dei visitatori: deve avere un accordo con il fornitore, indicarlo nell\'informativa '
        .'e usare la tipologia corretta. Associazione Semplice non risponde dei dati che il servizio raccoglie né del suo funzionamento, e può sospendere il sito o '
        .'disattivare il servizio in caso di segnalazioni o rischi per la sicurezza. Confermo di avere titolo per collegarlo e di aver letto queste condizioni.';
}
