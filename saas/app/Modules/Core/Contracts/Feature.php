<?php

declare(strict_types=1);

namespace App\Modules\Core\Contracts;

use App\Modules\Portale\Contracts\Package;

/**
 * Le funzioni che si accendono e si spengono per singola associazione (decisione del titolare del 1/12/2026). Il valore
 * di partenza per tutte è la variabile d'ambiente (configurazione saas.<valore>.enabled); l'impostazione
 * dell'associazione, se c'è, la sostituisce. Si leggono solo da {@see Features}: un interruttore futuro si aggiunge qui.
 */
enum Feature: string
{
    case Credits = 'credits';
    case LessonsBilling = 'lessons_billing';
    case Refunds = 'refunds';
    case Funds = 'funds';
    case VolunteerRefunds = 'volunteer_refunds';
    case LedgerAttachments = 'ledger_attachments';
    case FundWatch = 'fund_watch';
    // Regola dei fondi del plugin (PR 1599 e 1601): rimborso annullato = fondo riaperto, attività annullata = residuo liberato,
    // rimborsi oltre l'accantonato nel rendiconto, «Porta a zero». Spenta finché il titolare non decide P1-P4.
    case FundRule = 'fund_rule';
    case PersonDelete = 'person_delete';
    // Sospensione dei soci (decisione del titolare 4/12/2026): Sospendi e Riattiva a mano, e sospensione automatica dopo un anno
    // fiscale in attesa di rinnovo, con la chiusura del credito della quota non pagata (passo F).
    case MemberSuspension = 'member_suspension';
    // Bilancio preventivo e report di gestione (add-on Tesoreria, dal plugin Budget e ReportService).
    case Budget = 'budget';
    // 5 per mille: messaggio ai soci e registro dei contributi con le scadenze del rendiconto (add-on Fiscale, dal plugin FivePerMille).
    case FivePerMille = 'five_per_mille';
    // Rendiconto provvisorio: situazione dell'anno in corso, stima di fine anno con avvisi, situazione mensile (add-on Fiscale, dal plugin BalanceWatch).
    case ProvisionalStatement = 'provisional_statement';
    // Registri IVA (vendite, corrispettivi, acquisti) e liquidazione mensile o trimestrale, stampa e CSV (add-on Fiscale).
    case VatRegisters = 'vat_registers';
    // Regime della L. 398/1991, a scelta dell'ente con la partita IVA: tipi di provento, prospetto mensile, scadenze dei versamenti, contatore dei 400.000 € (add-on Fiscale).
    case L398 = 'l398';
    case Transparency = 'transparency';
    // Cassa e competenza (4/12/2026, come il Plugin Pro Fiscale): doppia vista del rendiconto, raccordo e «gestione per cassa pura» (add-on Fiscale).
    case AccountingViews = 'accounting_views';
    // Partita doppia e competenza: piano dei conti, scritture dalla prima nota, libro giornale, mastrini, bilancio di verifica (add-on Contabilità avanzata).
    case DoubleEntry = 'double_entry';
    // Rimborsi spese ai volontari per competenza nella partita doppia (titolare 4/12/2026): costo dell'anno della spesa, debito a fine anno.
    case RefundAccrual = 'refund_accrual';
    // Competenza delle entrate nella partita doppia (4/12/2026): quote al primo mese dell'anno della tessera, prenotazioni al mese prenotato, fatture alla data della fattura.
    case IncomeAccrual = 'income_accrual';
    // Orari e turni di corsi ed eventi (piano del 4/12/2026, come il plugin 1.4.0): orario settimanale dei corsi, cambio orario da
    // una data, eventi e corsi a turni. Nella base, spento finché non è completo; prima solo all'associazione di prova.
    case Shifts = 'shifts';
    // Regole fiscali impostabili dall'ente (titolare 9/12/2026, «le leggi cambiano»): soglie, percentuali, termini e regimi con
    // il valore di legge di partenza e «valido dal»; le cambiano titolare, amministratore e commercialista. Nella base.
    case FiscalRules = 'fiscal_rules';
    // Relazione di missione (Mod. C, titolare 9/12/2026): modello da compilare per anno, con la partita doppia (add-on Contabilità avanzata).
    case MissionReport = 'mission_report';

    // Add-on in costruzione (piano del 2/12/2026): ognuno nel suo modulo, spento finché non è completo.
    case Communications = 'communications';
    case AssociationLife = 'association_life';
    case Sport = 'sport';
    case EInvoice = 'einvoice';
    case Site = 'site';
    // AI con la propria chiave (decisione del titolare del 3/12/2026): voce a parte, per tutti, senza costo nostro, fuori dal
    // prezzo del Sito, per tutte le funzioni AI. Chiavi cifrate, prova di collegamento e fornitori stanno nel modulo Ai (docs/AI.md).
    case AiByok = 'ai_byok';
    // Domande sui dati in linguaggio naturale con l'AI (3/12/2026, docs/AI.md): solo metriche predefinite, solo numeri aggregati.
    case AiQuestions = 'ai_questions';
    // App dei soci: area soci installabile sul telefono (PWA), notifiche push e tessera nel Wallet (decisioni del titolare del 3/12/2026: add-on a sé,
    // i pacchetti in cui entra si decidono dopo). Il codice sta nel modulo AreaSoci.
    case MemberApp = 'member_app';
    // Archivio documenti (nome dal 9/12/2026, prima «Archivio di legge»): spazio cloud dove i documenti restano fino a 10 anni, non conservazione a norma; oggi richiede ancora la Fattura elettronica.
    // Strada A: conservazione a norma col servizio gratuito dell'Agenzia delle Entrate; qui registro delle impronte e pacchetto con indice (modulo Fatturazione).
    case EInvoiceArchive = 'einvoice_archive';
    // Informativa privacy generata dai dati dell'ente (dal plugin, PrivacyNotice; Audit 14/12/2026): sola consultazione, modello da verificare. Spenta.
    case PrivacyNotice = 'privacy_notice';
    // Copia dei documenti nel cloud dell'associazione (titolare 9/12/2026, docs/COPIA_CLOUD.md): solo in uscita, sul suo account. Senza pacchetto finché il titolare non decide; spenta.
    case CloudCopy = 'cloud_copy';
    // Posto liberato se il contributo non arriva entro le ore scelte per l'evento (dal plugin, confronto del 14/12/2026). Spento di partenza.
    case BookingHolds = 'booking_holds';
    // Email delle risorse (dal plugin, confronto del 14/12/2026): promemoria della prenotazione e «si è liberata» alla lista d'attesa. Spento di partenza.
    case ResourceMails = 'resource_mails';
    // Promemoria della mensilità dei corsi non pagata (dal Reminders::dues del plugin, confronto del 14/12/2026). Nella base.
    case CourseDues = 'course_dues';
    // Pagamenti con SumUp (titolare 14/12/2026): interruttore di rilascio come le altre funzioni, spento finché non lo dice lui. Nessun pacchetto suo (sta nell'area soci).
    case SumUp = 'sumup';
    // Richieste di posto dal sito per chi non è socio (dal plugin, EventRequests): eventi con date, anche per più persone, e corsi. Spento di partenza.
    case PublicRequests = 'public_requests';
    // Staff dell'evento (dal plugin, activity_staff): referente e soci indicati gestiscono prenotati e ingressi dall'area soci. Spento di partenza.
    case EventStaff = 'event_staff';
    // Testi personalizzati (dal plugin, TextsEngine e Terms): tipo di ente, termini e singoli testi di area soci, email e tessera. Solo in italiano. Spento di partenza.
    case CustomTexts = 'custom_texts';

    public function label(): string
    {
        return match ($this) {
            self::Credits => 'AssoCrediti (moneta interna)',
            self::LessonsBilling => 'Corsi a lezioni effettive',
            self::Refunds => 'Cancellazioni e rimborsi delle attività',
            self::Funds => 'Fondi per i rimborsi',
            self::VolunteerRefunds => 'Rimborsi spese dei volontari',
            self::LedgerAttachments => 'Allegati della prima nota',
            self::FundWatch => 'Spese ai fondi e quadratura',
            self::FundRule => 'Fondi: regola dei rimborsi annullati e delle attività annullate',
            self::PersonDelete => 'Elimina persona e conservazione dei certificati',
            self::MemberSuspension => 'Sospensione dei soci dopo un anno in attesa di rinnovo',
            self::Budget => 'Bilancio preventivo e report di gestione',
            self::FivePerMille => '5 per mille',
            self::ProvisionalStatement => 'Rendiconto provvisorio',
            self::VatRegisters => 'Registri e liquidazione IVA',
            self::L398 => 'Regime L.398',
            self::Transparency => 'Trasparenza dei contributi pubblici (L. 124/2017)',
            self::AccountingViews => 'Cassa e competenza: doppia vista, raccordo e gestione per cassa pura',
            self::DoubleEntry => 'Partita doppia e competenza',
            self::RefundAccrual => 'Rimborsi spese per competenza nella partita doppia',
            self::IncomeAccrual => 'Entrate per competenza: quote, prenotazioni e fatture',
            self::Shifts => 'Orari e turni di corsi ed eventi',
            self::FiscalRules => 'Regole fiscali impostabili dall\'associazione',
            self::MissionReport => 'Relazione di missione (Mod. C)',
            self::Communications => 'Comunicazioni: email a gruppi, SMS, newsletter',
            self::AssociationLife => 'Vita associativa: assemblee, votazioni, verbali, documenti',
            self::Sport => 'Sport: discipline, affiliazioni, lavoro sportivo',
            self::EInvoice => 'Fattura elettronica',
            self::Site => 'Sito dell\'associazione',
            self::AiByok => 'AI con la propria chiave',
            self::AiQuestions => 'Domande sui dati con l\'AI',
            self::MemberApp => 'App dei soci: installazione sul telefono, notifiche e tessera nel Wallet',
            self::EInvoiceArchive => 'Archivio documenti: spazio per tenere i documenti fino a 10 anni',
            self::PrivacyNotice => 'Informativa privacy generata dai dati dell\'ente (modello da verificare)',
            self::CloudCopy => 'Copia dei documenti nel cloud dell\'associazione',
            self::BookingHolds => 'Posto liberato se il contributo non arriva in tempo',
            self::ResourceMails => 'Email delle risorse: promemoria e lista d\'attesa',
            self::CourseDues => 'Promemoria della mensilità dei corsi non pagata',
            self::SumUp => 'Pagamenti online con SumUp',
            self::PublicRequests => 'Richieste di posto dal sito per chi non è socio',
            self::EventStaff => 'Staff dell\'evento: prenotati e ingressi dall\'area soci',
            self::CustomTexts => 'Testi personalizzati: tipo di ente, termini e testi di area soci, email e tessera',
        };
    }

    /**
     * Le funzioni che devono essere accese perché questa lavori (senza i fondi le spese ai fondi restano spente, come prima).
     *
     * @return list<self>
     */
    public function requires(): array
    {
        return match ($this) {
            self::FundWatch, self::FundRule => [self::Funds],
            self::AiQuestions => [self::AiByok],
            self::RefundAccrual => [self::DoubleEntry, self::VolunteerRefunds],
            self::IncomeAccrual, self::MissionReport => [self::DoubleEntry],
            default => [],
        };
    }

    /**
     * Il pacchetto (add-on) che l'associazione deve avere comprato perché la funzione lavori; null = nessun pacchetto
     * (funzione della base, o ancora senza add-on deciso). Lo controlla solo {@see AddOns}.
     */
    public function package(): ?Package
    {
        return match ($this) {
            self::Communications => Package::Communications,
            self::AssociationLife => Package::AssociationLife,
            self::Sport => Package::Sport,
            self::EInvoice => Package::EInvoice,
            self::Site => Package::Site,
            self::AiByok, self::AiQuestions => Package::AiByok,
            self::MemberApp => Package::MemberApp,
            self::EInvoiceArchive => Package::EInvoiceArchive,
            self::Funds, self::FundRule, self::VolunteerRefunds, self::Budget => Package::Treasury,
            self::FundWatch, self::FivePerMille, self::ProvisionalStatement, self::VatRegisters, self::L398, self::Transparency, self::AccountingViews => Package::Fiscal,
            self::DoubleEntry, self::RefundAccrual, self::IncomeAccrual, self::MissionReport => Package::AdvancedAccounting,
            default => null,
        };
    }

    /** La chiave della configurazione con il valore di partenza: la legge solo l'implementazione di Features. */
    public function configKey(): string
    {
        return 'saas.'.$this->value.'.enabled';
    }
}
