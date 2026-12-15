<?php

declare(strict_types=1);

use App\Modules\Core\Demo\DemoLimits;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;

/*
 * Ogni rotta POST del gestionale è o coperta da un tetto della demo (DemoLimits::CAPS) o esentata qui, con il motivo.
 * Una rotta nuova non classificata fa fallire la prova: chi la aggiunge decide se serve un tetto o scrive il motivo.
 * Il limite per indirizzo IP (creazioni e scritture) vale comunque per tutte.
 */

const DEMO_OFF = 'spenta nella demo: non è in DemoRestrictions::ALLOWED';
const DEMO_ACTION = 'azione su un dato già esistente: non aggiunge righe che pesano';
const DEMO_CHILD = 'aggiunge poche righe figlie di un dato già contato (e limitato) dal suo tetto';
const DEMO_FILES = 'carica file: nella demo lo ferma DemoFileBarrier (DemoScale::uploadsOff), quindi non aggiunge righe';

/** @return array<string, string> uri => motivo */
function demoExemptions(): array
{
    $off = [
        // Scelta sui promemoria per SMS: un'impostazione, niente si accumula; nella demo non si manda nulla.
        'gestionale/comunicazioni/sms/promemoria',
        // Raccolte di donazioni: al massimo 20 per associazione.
        'gestionale/pagamenti-online/raccolte',
        'gestionale/prima-nota/importa', 'gestionale/prima-nota/importa/{import}/annulla', 'gestionale/prima-nota/importa/{import}/riprendi',
        'gestionale/soci/importa', 'gestionale/soci/importa/{import}/annulla', 'gestionale/soci/importa/{import}/riprendi',
        'gestionale/soci/{person}/certificati', 'gestionale/ricevute/{receipt}/invia', 'gestionale/attivita/{activity}/attestati/{attestato}/invia',
        'gestionale/verifica-ricevute/fissa', 'gestionale/verifica-ricevute/{receipt}/rifai',
        'gestionale/vita-associativa/verbali/{minute}/firmato/togli',
        'gestionale/esercizi/{year}/chiudi', 'gestionale/esercizi/{year}/riapri',
        'gestionale/configurazione', 'gestionale/esportazione.zip',
        'gestionale/fondi/impostazioni', 'gestionale/fondi/spese/impostazioni',
        'gestionale/rimborsi/impostazioni',
        'gestionale/archivio/{year}', 'gestionale/archivio/{year}/rimetti', 'gestionale/archivio/{year}/ricostruisci',
        // Copia nel cloud: non è in DemoRestrictions::ALLOWED, nella demo non si collega nessun account.
        'gestionale/copia-nel-cloud/collega',
        'gestionale/operatori', 'gestionale/ruoli', 'gestionale/profilo/dispositivi',
        'gestionale/pagamenti-online/prova/{provider}', 'gestionale/pagamenti-online/satispay/collega', 'gestionale/pagamenti-online/{payment}/controllato', 'gestionale/pagamenti-online/{payment}/rimborso',
        // Tessera nel telefono (chiave di Google, add-on a parte): chiusa nella demo, la chiave è dell'associazione. Il certificato di Apple è della piattaforma.
        'gestionale/area-soci/wallet/google',
        // Aspetto della tessera e nuovo codice QR di un socio: nella demo non si caricano immagini; una sola riga di impostazioni, niente si accumula.
        'gestionale/area-soci/tessera', 'gestionale/soci/{person}/tessera/rigenera',
        'gestionale/conti/{account}/commissione', 'gestionale/conti/{account}/chiudi', 'gestionale/conti/{account}/riapri',
        // Regole fiscali (9/12/2026): non sono in DemoRestrictions::ALLOWED, nella demo si leggono soltanto.
        'gestionale/regole-fiscali',
        // Testi personalizzati: non sono in DemoRestrictions::ALLOWED, nella demo si leggono soltanto (se la funzione è accesa).
        'gestionale/testi/importa',
        // «Elimina persona»: chiusa nella demo (DemoRestrictions::CLOSED), il socio d'esempio è di tutti.
        'gestionale/soci/{person}/elimina',
        // Bilancio preventivo (add-on Tesoreria): non è tra i percorsi aperti della demo.
        'gestionale/preventivo', 'gestionale/preventivo/{budget}/copia', 'gestionale/preventivo/{budget}/approva', 'gestionale/preventivo/{budget}/riapri',
        // Sito: file, immagini generate e script restano spenti. Add-on Sport: nella demo si legge soltanto.
        'gestionale/sito/{site}/immagini', 'gestionale/sito/{site}/logo', 'gestionale/sito/{site}/immagini/genera', 'gestionale/sito/{site}/moduli', 'gestionale/ai/prova', 'gestionale/domande-sui-dati', 'gestionale/sport/discipline', 'gestionale/sport/discipline/togli', 'gestionale/sport/discipline/base',
        'gestionale/sport/promemoria', 'gestionale/sport/affiliazioni', 'gestionale/sport/affiliazioni/{affiliation}/togli', 'gestionale/sport/tessere', 'gestionale/sport/tessere/tutti', 'gestionale/sport/tessere/attivita', 'gestionale/sport/tessere/{card}/togli',
        // Add-on Vita associativa: non è in DemoRestrictions::ALLOWED, quindi nella demo si legge soltanto.
        'gestionale/vita-associativa/direttivo', 'gestionale/vita-associativa/direttivo/posti', 'gestionale/vita-associativa/direttivo/{person}/togli',
        'gestionale/vita-associativa/verbali', 'gestionale/vita-associativa/verbali/{minute}/togli',
        'gestionale/vita-associativa/assemblee', 'gestionale/vita-associativa/assemblee/{assembly}/togli', 'gestionale/vita-associativa/assemblee/{assembly}/convoca', 'gestionale/vita-associativa/assemblee/{assembly}/stato', 'gestionale/vita-associativa/assemblee/{assembly}/presenze', 'gestionale/vita-associativa/assemblee/{assembly}/deleghe', 'gestionale/vita-associativa/assemblee/{assembly}/deleghe/togli', 'gestionale/vita-associativa/assemblee/{assembly}/chiudi', 'gestionale/vita-associativa/assemblee/{assembly}/verbale', 'gestionale/vita-associativa/votazioni', 'gestionale/vita-associativa/votazioni/{poll}/togli', 'gestionale/vita-associativa/inventario', 'gestionale/vita-associativa/inventario/{item}/togli', 'gestionale/vita-associativa/inventario/{item}/prestito', 'gestionale/vita-associativa/prestiti/{loan}/rientro', 'gestionale/vita-associativa/convenzioni', 'gestionale/vita-associativa/convenzioni/categorie', 'gestionale/vita-associativa/convenzioni/{convention}/archivia', 'gestionale/vita-associativa/convenzioni/{convention}/ripristina', 'gestionale/vita-associativa/convenzioni/{convention}/avvisa', 'gestionale/vita-associativa/convenzioni/{convention}/togli', 'gestionale/vita-associativa/documenti', 'gestionale/vita-associativa/documenti/{document}', 'gestionale/vita-associativa/documenti/{document}/togli', 'gestionale/vita-associativa/inventario/{item}/foto', 'gestionale/vita-associativa/inventario/{item}/foto/togli', 'gestionale/vita-associativa/convenzioni/{convention}/logo', 'gestionale/vita-associativa/convenzioni/{convention}/logo/togli',
        'gestionale/sport/assicurazioni', 'gestionale/sport/assicurazioni/{policy}/togli',
        'gestionale/sport/lavoro/rapporti', 'gestionale/sport/lavoro/rapporti/{contract}/togli', 'gestionale/sport/lavoro/rapporti/{contract}/comunicazione', 'gestionale/sport/lavoro/compensi', 'gestionale/sport/lavoro/compensi/{payment}/togli', 'gestionale/sport/lavoro/altri-compensi', 'gestionale/sport/rimborsi', 'gestionale/sport/rimborsi/{reimbursement}/togli',
        // 5 per mille (add-on Fiscale): non è tra i percorsi aperti della demo.
        'gestionale/cinque-per-mille', 'gestionale/cinque-per-mille/{contribution}/rendiconto', 'gestionale/cinque-per-mille/{contribution}/{what}',
        // Registri e liquidazione IVA (add-on Fiscale): non sono tra i percorsi aperti della demo.
        'gestionale/registri-iva/{year}/{period}/chiudi', 'gestionale/registri-iva/{year}/{period}/riapri',
        // Partita doppia (add-on Contabilità avanzata): non è tra i percorsi aperti della demo; al massimo 999 sottoconti per conto.
        'gestionale/partita-doppia/sottoconti', 'gestionale/partita-doppia/{year}/scritture', 'gestionale/partita-doppia/{year}/assestamento',
        'gestionale/partita-doppia/cespiti', 'gestionale/partita-doppia/{year}/quote-da-incassare',
    ];
    $actions = [
        // Sito: un solo sito nel piano della demo, al massimo 30 pagine da 25 blocchi, testi dal generatore finto; l'azzeramento lo elimina.
        'gestionale/sito', 'gestionale/sito/{site}/rigenera', 'gestionale/sito/{site}/percorso/proposte', 'gestionale/sito/{site}/percorso/scelta', 'gestionale/sito/{site}/blocchi', 'gestionale/sito/{site}/immagini/abbina',
        'gestionale/configurazione/rimanda', 'gestionale/attivita/{activity}/archivia', 'gestionale/risorse/{resource}/archivia',
        'gestionale/attivita/{activity}/presenze', 'gestionale/attivita/{activity}/orario/cambia', 'gestionale/attivita/{activity}/date/orario', 'gestionale/attivita/{activity}/date/dividi-in-turni', 'gestionale/attivita/{activity}/iscrizioni/{person}/chiudi', 'gestionale/attivita/ospiti-da-invitare/{person}/fatto', 'gestionale/calendario/collegamento', 'gestionale/calendario/collegamento/rigenera', 'gestionale/attivita/{activity}/iscrizioni/{person}/contributo', 'gestionale/attivita/{activity}/iscrizioni/{person}/turno', 'gestionale/attivita/{activity}/iscrizioni/{person}/turno/lezione',
        'gestionale/attivita/date/{session}/annulla', 'gestionale/attivita/prenotazioni/{booking}/annulla', 'gestionale/attivita/prenotazioni/{booking}/sposta', 'gestionale/prenotazioni/{reservation}/annulla',
        'gestionale/prima-nota/{transaction}/attivita', 'gestionale/prima-nota/{transaction}/storno', 'gestionale/prima-nota/allegati/{attachment}/togli',
        'gestionale/rimborsi/{refund}/approva', 'gestionale/rimborsi/{refund}/rifiuta', 'gestionale/rimborsi/{refund}/annulla',
        'gestionale/risorse/{resource}/preventivo',
        // Staff dell'evento: ingresso sul posto acceso o spento, socio tolto dallo staff.
        'gestionale/attivita/{activity}/staff/{person}/cassa', 'gestionale/attivita/{activity}/staff/{person}/togli',
        // Spese ai fondi (E9b-E9c): annullare un'attribuzione, togliere un'approvazione.
        'gestionale/fondi/spese/{transaction}/annulla', 'gestionale/fondi/spese/approvazioni/{approval}/togli',
        'gestionale/soci/{person}/uscita', 'gestionale/soci/{person}/sospendi', 'gestionale/soci/{person}/riattiva', 'gestionale/soci/{person}/tessera-manuale', 'gestionale/tessere/{membership}/togli',
        'gestionale/soci/{person}/consensi', 'gestionale/domande/{application}/respingi',
        'gestionale/soci/{person}/area-soci/link', 'gestionale/soci/{person}/area-soci/esci', 'gestionale/soci/{person}/area-soci/verifica-spegni',
        'gestionale/soci/impostazioni', 'gestionale/domande/impostazioni', 'gestionale/soci/livelli', 'gestionale/certificati/{certificate}/tieni',
        'gestionale/soci/{person}/tutori', 'gestionale/soci/{person}/tutori/{guardian}/operativo',
        'gestionale/attivita/{activity}/richieste/{enrollmentRequest}/approva', 'gestionale/attivita/{activity}/richieste/gruppo/{group}/approva',
        'gestionale/attivita/{activity}/richieste/{enrollmentRequest}/rifiuta', 'gestionale/attivita/richieste-dal-sito/{publicRequest}/approva', 'gestionale/attivita/richieste-dal-sito/{publicRequest}/rifiuta', 'gestionale/crediti/incasso/{charge}/annulla', 'gestionale/attivita/{activity}/a-favore/{credit}/recupero', 'gestionale/attivita/{activity}/mesi/{month}/ricalcola', 'gestionale/attivita/a-favore/scaduti/chiudi', 'gestionale/attivita/{activity}/iscrizioni/{person}/cancella', 'gestionale/attivita/prenotazioni/{booking}/cancella', 'gestionale/attivita/{activity}/annulla-attivita', 'gestionale/crediti/mese', 'gestionale/crediti/restituzioni/{refund}', 'gestionale/crediti/restituzioni/{refund}/sistemata',
        // Comunicazioni: al più 20 al giorno (BroadcastService::MAX_PER_DAY), una riga per destinatario, la demo si azzera ogni notte e la sua posta è scartata.
        'gestionale/comunicazioni', 'gestionale/comunicazioni/prova', 'gestionale/comunicazioni/{broadcast}/riprova', 'gestionale/comunicazioni/sms', 'gestionale/comunicazioni/sms/impostazioni', 'gestionale/comunicazioni/sms/collegamento', 'gestionale/comunicazioni/newsletter/impostazioni', 'gestionale/comunicazioni/newsletter/lista', 'gestionale/comunicazioni/newsletter/collegamento',
        // Fattura elettronica: azioni su una fattura esistente, ponte finto nella demo.
        'gestionale/fatture/{invoice}/emetti', 'gestionale/fatture/{invoice}/invia', 'gestionale/fatture/{invoice}/stato', 'gestionale/fatture/{invoice}/prima-nota/togli',
        // Fatture ricevute: scarico dal ponte finto e azioni su righe che ci sono già.
        'gestionale/fatture-ricevute/scarica', 'gestionale/fatture-ricevute/{item}/prima-nota/togli', 'gestionale/fatture-ricevute/{item}/metti-da-parte', 'gestionale/fatture-ricevute/{item}/ripristina',
    ];
    $children = [
        'gestionale/attivita/{activity}/date', 'gestionale/attivita/{activity}/prove', 'gestionale/attivita/{activity}/lezioni/annulla', 'gestionale/attivita/{activity}/lezioni/sposta', 'gestionale/attivita/{activity}/lezioni/tieni', 'gestionale/attivita/date/{session}/attesa', 'gestionale/attivita/date/{session}/attesa/{person}/esci',
        'gestionale/risorse/{resource}/attesa', 'gestionale/risorse/{resource}/attesa/{person}/esci',
        // Attestati: una riga per persona, attività e periodo, e solo a chi ha diritto (presenze registrate).
        'gestionale/attivita/{activity}/attestati/rilascia', 'gestionale/attivita/ingresso', 'gestionale/attivita/ingresso/sul-posto',
        // Staff dell'evento: una riga per socio ed evento già esistenti, niente doppioni.
        'gestionale/attivita/{activity}/staff',
        'gestionale/conti', 'gestionale/crediti/rettifica', 'gestionale/crediti/incasso', 'gestionale/crediti/scaduti/{entry}/riattiva',
        // Spese ai fondi (E9b-E9c): righe di attribuzione di una spesa già contata; approvazione di una discrepanza.
        'gestionale/fondi/spese/attribuisci', 'gestionale/fondi/spese/approvazioni',
    ];

    // Allegati della prima nota (E9a).
    // Attività sul sito (add-on Sito): scelta e descrizione su un'attività che c'è già, più la locandina (un file).
    $files = ['gestionale/prima-nota/{transaction}/allegati', 'gestionale/attivita/{activity}/sito', 'gestionale/vita-associativa/verbali/{minute}/firmato'];

    return array_fill_keys($off, DEMO_OFF) + array_fill_keys($actions, DEMO_ACTION) + array_fill_keys($children, DEMO_CHILD) + array_fill_keys($files, DEMO_FILES);
}

/** @return list<string> uri delle rotte POST del gestionale */
function gestionalePostRoutes(): array
{
    $uris = [];
    foreach (Route::getRoutes()->getRoutes() as $route) {
        if (in_array('POST', $route->methods(), true) && str_starts_with($route->uri(), 'gestionale/')) {
            $uris[] = $route->uri();
        }
    }

    return array_values(array_unique($uris));
}

function demoCovered(string $uri): bool
{
    return Str::is(DemoLimits::capPaths(), (string) preg_replace('/\{[^}]+\}/', 'x', $uri));
}

it('ogni rotta POST del gestionale ha un tetto nella demo o un\'esenzione scritta con il motivo', function (): void {
    $exempt = demoExemptions();
    $unclassified = array_values(array_filter(gestionalePostRoutes(), static fn (string $uri): bool => ! demoCovered($uri) && ! isset($exempt[$uri])));

    expect(gestionalePostRoutes())->not->toBeEmpty()->and($unclassified)->toBe([]);
});

it('le esenzioni sono rotte che esistono e non hanno già un tetto', function (): void {
    $routes = gestionalePostRoutes();
    $stale = array_values(array_filter(array_keys(demoExemptions()), static fn (string $uri): bool => ! in_array($uri, $routes, true)));
    $covered = array_values(array_filter(array_keys(demoExemptions()), static fn (string $uri): bool => demoCovered($uri)));

    expect($stale)->toBe([])->and($covered)->toBe([]);
});
