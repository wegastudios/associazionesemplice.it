<?php

declare(strict_types=1);

namespace App\Modules\Soci\Services;

use App\Modules\Core\Contracts\OrgContacts;
use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Core\Contracts\OrgDonations;
use App\Modules\Core\Contracts\OrgSettings;
use Illuminate\Database\DatabaseManager;

/**
 * Informativa sul trattamento dei dati personali (artt. 13 e 14 GDPR), dal PrivacyNotice del plugin: si compila con i dati
 * dell'ente (Dati dell'ente). Stesso testo del plugin, adattato dove il gestionale funziona diversamente: il referente è
 * il legale rappresentante; l'area soci si apre con link e codice via email (niente password); i dati non si rendono
 * anonimi da soli dopo anni di inattività ma quando l'ente elimina la persona. È un modello: va verificato dal consulente.
 *
 * @phpstan-type Paragraph string|array{ul: list<string>}
 * @phpstan-type Section array{title: string, paragraphs: list<Paragraph>}
 */
final readonly class PrivacyNotice
{
    public const TODO = '[da completare]';

    public const ACCOUNTING_YEARS = 10;

    public function __construct(
        private DatabaseManager $db,
        private OrgContext $context,
        private OrgSettings $settings,
        private OrgContacts $contacts,
        private OrgDonations $donations,
    ) {}

    public static function title(): string
    {
        return 'Informativa sul trattamento dei dati personali';
    }

    public static function subtitle(): string
    {
        return 'ai sensi degli artt. 13 e 14 del Regolamento (UE) 2016/679';
    }

    /** @return array{name: string, tax: string, seat: string, pec: string, email: string, contact: string, rep: string} */
    public function entity(): array
    {
        $province = $this->text('province');
        $zipCity = trim(trim($this->text('zip').' '.$this->text('city')).($province !== '' ? ' ('.$province.')' : ''));
        $address = $this->text('address');
        $seat = trim($address.($address !== '' && $zipCity !== '' ? ', ' : '').$zipCity);
        $pec = $this->text('pec');
        $mail = $this->contacts->email() ?? '';
        $name = $this->db->connection('pgsql')->table('core.orgs')->where('id', $this->context->require()->id)->value('name');

        return ['name' => self::orTodo(is_string($name) ? $name : ''), 'tax' => self::orTodo($this->text('tax_code')), 'seat' => self::orTodo($seat),
            'pec' => $pec, 'email' => $mail, 'contact' => self::orTodo($mail !== '' ? $mail : $pec), 'rep' => self::orTodo($this->text('legal_rep'))];
    }

    /** @return list<string> i dati dell'ente che mancano all'informativa */
    public function missing(): array
    {
        $e = $this->entity();
        $out = [];
        foreach (['name' => 'denominazione', 'tax' => 'codice fiscale', 'seat' => 'sede legale', 'contact' => 'indirizzo email o PEC', 'rep' => 'legale rappresentante'] as $k => $label) {
            if ($e[$k] === self::TODO) {
                $out[] = $label;
            }
        }

        return $out;
    }

    /** @return list<Section> */
    public function sections(string $today): array
    {
        $e = $this->entity();
        $ent = $e['name'];
        $reach = $e['pec'] !== '' && $e['pec'] !== $e['contact'] ? 'Indirizzo email: '.$e['contact'].'; PEC: '.$e['pec'].'.' : 'Indirizzo email o PEC: '.$e['contact'].'.';
        $phone = $this->contacts->phone();
        $donors = $this->donations->checkout();

        $sections = [
            ['Titolare del trattamento', [
                $ent.', codice fiscale '.$e['tax'].', con sede legale in '.$e['seat'].' (di seguito «l\'Associazione»), è il titolare del trattamento dei dati personali.',
                'Per esercitare i propri diritti o per qualsiasi chiarimento: '.$reach.($phone !== null && $phone !== '' ? ' Telefono: '.$phone.'.' : ''),
            ]],
            ['Referente per la privacy', [
                'Per ogni richiesta sui tuoi dati puoi rivolgerti a '.$e['rep'].', legale rappresentante dell\'Associazione, che ne è il referente per la privacy.',
                'Chi opera per l\'Associazione (consiglio direttivo, segreteria, tesoriere, referenti di corsi ed eventi) accede ai soli dati necessari al proprio compito, con le istruzioni ricevute e con l\'obbligo di riservatezza.',
            ]],
            ['Quali dati trattiamo', [
                ['ul' => [
                    'dati anagrafici e di contatto: nome, cognome, codice fiscale, indirizzo, email, numero di telefono o di cellulare;',
                    'dati dell\'iscrizione: tipo di socio, numero e scadenza della tessera, data di ingresso e di cessazione, eventuali cariche;',
                    'dati di partecipazione: prenotazioni, iscrizioni a corsi ed eventi, presenze e ingressi registrati;',
                    'dati dei versamenti: importi, date e modalità di pagamento di quote e contributi, ricevute emesse (i dati completi delle carte di pagamento non sono conservati dall\'Associazione);',
                    'dati dell\'accesso all\'area soci: indirizzo email, registro delle operazioni svolte.',
                ]],
                'Non sono richiesti dati appartenenti a categorie particolari (art. 9 GDPR). L\'appartenenza all\'Associazione è trattata ai sensi dell\'art. 9, par. 2, lett. d), del GDPR, esclusivamente per le finalità dell\'ente e senza comunicazione all\'esterno.',
                'Per le persone ospitate dai soci (non soci) sono trattati i dati necessari alla partecipazione: nome, cognome, recapito e partecipazioni a corsi ed eventi.',
                $donors ? 'Per chi fa una donazione senza essere socio sono trattati nome, cognome, indirizzo email e, se forniti, codice fiscale e indirizzo, necessari a emettere la ricevuta e per gli adempimenti contabili e fiscali (art. 6, par. 1, lett. c); i dati di pagamento sono trattati dal gestore del pagamento scelto come titolare autonomo. I dati della ricevuta sono conservati per il tempo previsto dagli obblighi contabili.' : '',
            ]],
            ['Finalità e basi giuridiche', [
                ['ul' => [
                    'gestione del rapporto associativo: iscrizione, libro soci, tessera, convocazioni e comunicazioni istituzionali (base giuridica: esecuzione dell\'adesione, art. 6, par. 1, lett. b);',
                    'organizzazione e gestione di corsi, eventi e attività: prenotazioni, liste di attesa, controllo degli ingressi, avvisi su orari e variazioni, promemoria (art. 6, par. 1, lett. b);',
                    'adempimenti amministrativi, contabili e fiscali: prima nota, ricevute, rendiconto, assicurazioni, richieste di contributi (art. 6, par. 1, lett. c, obbligo di legge);',
                    'sicurezza del servizio, prevenzione degli abusi e tutela dei diritti dell\'Associazione (art. 6, par. 1, lett. f, legittimo interesse);',
                    'informazioni sulle iniziative dell\'Associazione rivolte ai soci (art. 6, par. 1, lett. f); per chi non è socio, solo con il consenso (art. 6, par. 1, lett. a), revocabile in ogni momento.',
                ]],
            ]],
            ['Modalità del trattamento, strumenti informatici e profilazione', [
                'I dati sono trattati con strumenti informatici e telematici (il gestionale online dell\'Associazione) e, in misura minore, su supporto cartaceo, con misure tecniche e organizzative adeguate: accesso riservato per ruolo, autenticazione, registro delle operazioni, cifratura dei dati più delicati, copie di sicurezza.',
                'Il sistema elabora in modo automatico alcune informazioni per la gestione dell\'Associazione, ad esempio lo stato e la scadenza della tessera, i pagamenti dovuti, le liste di attesa e la segnalazione di chi, senza essere socio, partecipa spesso alle attività, per invitarlo a iscriversi. Si tratta di una classificazione a fini organizzativi.',
                'Non è svolta alcuna profilazione per finalità commerciali o di marketing e non sono adottate decisioni basate unicamente su un trattamento automatizzato che producano effetti giuridici o incidano in modo analogo sulla persona (art. 22 GDPR).',
            ]],
            ['Comunicazione dei dati a terzi', [
                'I dati personali non sono ceduti né venduti e non sono comunicati a terzi per finalità commerciali, promozionali o di marketing.',
                'I dati possono essere comunicati a terzi esclusivamente per le finalità connesse agli eventi e alle attività cui si partecipa e nei limiti di quanto necessario: ad esempio a chi ospita o organizza l\'evento insieme all\'Associazione (strutture, enti co-organizzatori, guide e accompagnatori, vettori), alle compagnie assicuratrici per la copertura dei partecipanti e a chi deve verificare l\'accesso all\'evento. Chi partecipa è informato prima di ogni evento quando i suoi dati devono essere comunicati.',
                'Per il funzionamento dei servizi, i dati sono inoltre trattati, in qualità di responsabili del trattamento (art. 28 GDPR) o di titolari autonomi, da:',
                ['ul' => [
                    'il fornitore del gestionale online usato dall\'Associazione e i fornitori dei suoi servizi informatici (server, posta elettronica, copie di sicurezza);',
                    'il consulente contabile e fiscale dell\'Associazione, per gli adempimenti amministrativi e fiscali;',
                    'le amministrazioni pubbliche e le autorità, nei casi previsti dalla legge.',
                ]],
                'Se si paga con bonifico o con un servizio di pagamento online, o si fa una donazione, l\'istituto di credito o il servizio di pagamento scelto tratta i dati necessari all\'operazione come titolare autonomo.',
                'I dati non sono diffusi.',
            ]],
            ['Trasferimento dei dati extra UE', [
                'I dati non sono trasferiti verso Paesi al di fuori dello Spazio economico europeo.',
            ]],
            ['Per quanto tempo conserviamo i dati', [
                ['ul' => [
                    'i dati dei soci sono conservati per tutta la durata dell\'iscrizione; il libro soci e i verbali sono conservati per tutta la vita dell\'Associazione;',
                    'dopo la cessazione, i dati sono conservati per il tempo necessario alle finalità indicate; quando l\'Associazione elimina una persona, i suoi dati sono resi anonimi, salvo che la legge ne imponga la conservazione;',
                    'i documenti contabili e fiscali (prima nota, ricevute, rendiconti) sono conservati per '.self::ACCOUNTING_YEARS.' anni (art. 2220 del codice civile) e i movimenti contabili restano registrati anche dopo l\'anonimizzazione dei dati personali;',
                    'i dati delle persone non socie che partecipano a corsi ed eventi sono conservati per il tempo necessario alla partecipazione e agli obblighi contabili, poi sono resi anonimi quando l\'Associazione le elimina.',
                ]],
            ]],
            ['Accesso all\'area soci e cookie', [
                'Per entrare nell\'area soci non serve una password: si indica l\'indirizzo email e si riceve un link e un codice di 6 cifre, validi '.'15 minuti e usabili una sola volta. Chi non ha un indirizzo email riceve dalla segreteria un link personale valido 7 giorni.',
                'L\'area soci usa un solo cookie, tecnico e di prima parte («as_socio»): serve a mantenere l\'accesso dopo l\'ingresso, non è usato per profilare né per statistiche o pubblicità e per questo non richiede il consenso. Dura al più 30 giorni senza utilizzo e comunque non oltre 90 giorni, e si cancella uscendo dall\'area soci.',
                ['ul' => [
                    'link, codici e sessioni si conservano solo come impronte non reversibili;',
                    'dopo troppi tentativi sbagliati il codice non vale più e si deve chiederne uno nuovo.',
                ]],
            ]],
            ['Natura del conferimento', [
                'Il conferimento dei dati è necessario per iscriversi, partecipare alle attività e per gli adempimenti di legge: senza i dati richiesti non è possibile completare l\'iscrizione o la prenotazione. Le comunicazioni facoltative si possono rifiutare senza conseguenze.',
            ]],
            ['I diritti dell\'interessato', [
                'Ogni persona può chiedere all\'Associazione l\'accesso ai propri dati, la rettifica, la cancellazione, la limitazione del trattamento, la portabilità e può opporsi al trattamento (artt. 15-22 GDPR); può inoltre revocare in ogni momento il consenso, senza pregiudicare la liceità del trattamento già avvenuto.',
                'Per le richieste basta scrivere ai recapiti indicati sopra: si risponde entro un mese.',
                'Se ritiene che il trattamento violi la normativa, l\'interessato può proporre reclamo al Garante per la protezione dei dati personali (www.garanteprivacy.it).',
            ]],
            ['Aggiornamenti', [
                'La presente informativa è aggiornata al '.date('d/m/Y', (int) strtotime($today)).' e può essere modificata per adeguarsi a nuove norme o a nuove funzioni del servizio: la versione in vigore è sempre quella indicata dall\'Associazione.',
            ]],
        ];

        $out = [];
        foreach ($sections as [$title, $paragraphs]) {
            $out[] = ['title' => $title, 'paragraphs' => array_values(array_filter($paragraphs, static fn (string|array $p): bool => is_array($p) || $p !== ''))];
        }

        return $out;
    }

    private function text(string $key): string
    {
        $v = $this->settings->get('ente.'.$key);

        return is_string($v) ? trim($v) : '';
    }

    private static function orTodo(string $v): string
    {
        return trim($v) !== '' ? trim($v) : self::TODO;
    }
}
