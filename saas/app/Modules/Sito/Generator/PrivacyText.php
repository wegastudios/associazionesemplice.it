<?php

declare(strict_types=1);

namespace App\Modules\Sito\Generator;

use App\Modules\Sito\Consent\ConsentBundle;

/**
 * Informativa estesa del sito (artt. 13-14 del Regolamento UE 2016/679). Il titolare è l'ente; Associazione Semplice è
 * responsabile del trattamento per l'ospitalità del sito (art. 28, condizioni del gestionale). Il testo è fisso e viene
 * rivisto dal commercialista dell'ente / dal consulente: i numeri (giorni dei log) arrivano da qui, mai dall'AI.
 *
 * Sezioni per i servizi collegati dall'ente: si aggiungono in un secondo momento (nessun servizio oggi: lo dice il testo).
 */
final class PrivacyText
{
    /** Conservazione dei log di accesso sul server dell'hosting (decisione di Luca, 10/12/2026): «fino a» questi giorni. */
    public const LOG_DAYS = 90;

    /** Pagina delle condizioni con l'accordo art. 28 (art. 18 e Allegato A). */
    public const TERMS_URL = 'https://associazionesemplice.it/condizioni-gestionale';

    /** @param  list<string>  $contact  recapiti già nel formato «email x», «telefono y» */
    public static function body(SiteIdentity $i, array $contact, bool $stats, ConsentBundle $consent = new ConsentBundle, bool $booking = false): string
    {
        $e = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $owner = $e($i->name).($i->address !== null && $i->address !== '' ? ', '.$e($i->address) : '').($i->taxCode !== null && $i->taxCode !== '' ? ', codice fiscale '.$e($i->taxCode) : '');
        $contactText = $contact !== [] ? ': scrivi o chiama a '.$e(implode(', ', $contact)) : '';
        $days = (string) self::LOG_DAYS;

        $out = '<h1>Privacy e note legali</h1>'
            .'<p>Informativa sul trattamento dei dati personali di chi visita questo sito (artt. 13 e 14 del Regolamento UE 2016/679, «GDPR»).</p>'
            .'<h2>Chi gestisce il sito</h2><p>Il titolare del trattamento è '.$owner.'.</p>'
            .'<h2>Quali dati trattiamo e perché</h2>'
            .'<h3>Dati tecnici di navigazione</h3><p>Il server che ospita il sito registra i dati tecnici di ogni visita (indirizzo di rete, pagina richiesta, data e ora, tipo di browser). Servono a far funzionare il sito, a proteggerlo da abusi e a risolvere guasti. Base giuridica: legittimo interesse del titolare alla sicurezza e al funzionamento del servizio (art. 6, par. 1, lett. f). Il conferimento è necessario per visitare il sito.</p>'
            .($stats ? '<h3>Statistiche anonime</h3><p>Per sapere quante persone visitano le pagine contiamo le visite in forma anonima: per ogni pagina e giorno conserviamo solo un numero, senza cookie e senza dati che identificano chi visita. Base giuridica: '.($consent->ownStats ? 'il tuo consenso (art. 6, par. 1, lett. a): il conteggio parte solo se lo accetti.' : 'legittimo interesse a conoscere l\'uso del sito.').'</p>' : '')
            .'<h3>Contatti e segnalazioni</h3><p>Se ci scrivi o telefoni usiamo i dati che ci dai (per esempio nome, email, il contenuto del messaggio) solo per risponderti. Base giuridica: la tua richiesta (art. 6, par. 1, lett. b o f). Se invii una segnalazione sui contenuti del sito dalla pagina apposita, conserviamo il testo e la pagina segnalata per valutarla e gestirla; non ti chiediamo i tuoi dati.</p>'
            .($booking ? '<h3>Richieste di prenotazione o iscrizione</h3><p>Se chiedi di partecipare a un evento o a un corso raccogliamo i dati del modulo (nome, cognome, email, telefono e, quando servono, codice fiscale e data di nascita) per gestire la richiesta, contattarti e adempiere agli obblighi di legge. Base giuridica: la tua richiesta (art. 6, par. 1, lett. b). Senza questi dati non possiamo registrarla. Le richieste non confermate dal collegamento ricevuto per email si cancellano dopo 30 giorni.</p>' : '')
            .'<h2>Cookie e servizi di altri</h2>'.($consent->isEmpty() ? '<p>Questo sito non usa cookie, non ti profila e non carica script o servizi di altri. '.($booking ? '' : 'Non ha moduli che raccolgono i tuoi dati.').'</p>' : $consent->privacyHtml())
            .'<h2>A chi comunichiamo i dati</h2><p>I dati non sono diffusi né venduti. Il sito è ospitato da Associazione Semplice, che li tratta per nostro conto come responsabile del trattamento ai sensi dell\'art. 28 del GDPR (<a href="'.self::TERMS_URL.'">condizioni del servizio</a>, art. 18 e Allegato A, con l\'elenco dei fornitori che possono trattare i dati). Possono ricevere i dati solo le persone dell\'associazione autorizzate a rispondere e le autorità competenti, quando la legge lo impone.</p>'
            .'<h2>Per quanto tempo li conserviamo</h2><p>I registri tecnici del server di ospitalità (compresi i registri di accesso e di errore) si conservano fino a '.$days.' giorni e poi si cancellano. Il sistema di sicurezza dell\'hosting segue le politiche del suo fornitore. I messaggi che ci invii si conservano per il tempo necessario a risponderti e a gestire la tua richiesta, e poi per i termini di legge che l\'associazione deve rispettare.</p>'
            .'<h2>I tuoi diritti</h2><p>Puoi chiedere di accedere ai dati che ti riguardano, correggerli, cancellarli o limitarne l\'uso, opporti al trattamento e, dove previsto, chiedere la portabilità (artt. 15-22 del GDPR)'.$contactText.'. Puoi anche presentare reclamo al Garante per la protezione dei dati personali (garanteprivacy.it).</p>'
            .'<h2>Minori e decisioni automatizzate</h2><p>Il sito non è rivolto a raccogliere dati dei minori e non usa processi decisionali automatizzati'.($consent->needsBanner() ? '; eventuali profilazioni dei servizi di altri partono solo con il tuo consenso' : ' né profilazione').'.</p>';

        return '<article class="section"><div class="wrap">'.$out.'</div></article>';
    }
}
