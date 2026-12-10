# Add-on del gestionale e lavoro in parallelo

Piano del 2/12/2026 (richiesta del titolare): tutte le funzioni diventano **add-on indipendenti**, venduti da soli o in
bundle. Ogni add-on nuovo si costruisce in un suo modulo, da una sessione diversa, senza toccare i file delle altre.

## Il controllo unico

Una funzione lavora per un'associazione solo se lo dice `Core\Contracts\AddOns::enabled(Feature)`:

1. il suo **interruttore di rilascio** è acceso (`Features`: per associazione dal pannello «Gestisci SaaS», o globale con
   la variabile `SAAS_<FUNZIONE>`);
2. e, se la funzione ha un pacchetto (`Feature::package()`), l'associazione **l'ha comprato** (diritti firmati dal
   portale), oppure l'interruttore è «acceso anche fuori piano» (associazione di prova, demo).

Nelle rotte: middleware `addon:<valore>` (404 se non lavora). Nel menu: `org.features` e le voci dei moduli. Niente
controlli propri su piani o pacchetti nei moduli.

## Moduli già pronti, vuoti

| Modulo | Funzione (`Feature`) | Pacchetto | Variabile | Cosa contiene |
|---|---|---|---|---|
| `Comunicazioni` | `communications` | `communications` | `SAAS_COMMUNICATIONS` | email a gruppi con storico, SMS, newsletter |
| `VitaAssociativa` | `association_life` | `association_life` | `SAAS_ASSOCIATION_LIFE` | assemblee, deleghe, numero legale, votazioni, verbali, documenti, inventario, convenzioni |
| `Sport` | `sport` | `sport` | `SAAS_SPORT` | discipline, affiliazioni, assicurazioni, lavoro sportivo |
| `Fatturazione` | `einvoice` | `einvoice` | `SAAS_EINVOICE` | fattura elettronica attiva e passiva, SDI tramite il portale, conservazione |
| `Fatturazione` | `einvoice_archive` | `einvoice_archive` | `SAAS_EINVOICE_ARCHIVE` | Archivio documenti (3/12/2026): le fatture restano finché l’add-on è rinnovato (senza Archivio attivo e pagato: 12 mesi dalla chiusura dell’anno fiscale del documento, poi cancellazione; alla disdetta i più vecchi di 12 mesi subito al primo controllo; decisione di Luca 9/12/2026, orologio per documento nel piano del Gestionale), non richiede `einvoice` (vale per tutti i documenti); strada A (servizio gratuito dell'Agenzia delle Entrate) + registro impronte e pacchetto con indice. L'esportazione completa delle fatture NON dipende da nessun add-on (decisione del titolare: l'associazione la ha sempre, anche con Fattura spento) |
| `Sito` | `site` | `site` | `SAAS_SITE` | editor e generatore del sito ([SITI.md](SITI.md)) |
| `AreaSoci` | `member_app` | `member_app` | `SAAS_MEMBER_APP` | app dei soci: area soci installabile (PWA), notifiche push e tessera nel Wallet (Wallet: sì del titolare del 3/12); add-on a sé, pacchetti e prezzo da decidere (3/12/2026) |
| `Ai` | `ai_byok` | `ai_byok` | `SAAS_AI_BYOK` | AI con la propria chiave per tutte le funzioni AI: voce a parte, gratuita (3/12/2026, [AI.md](AI.md)) |

Ogni modulo ha già il provider registrato in `bootstrap/providers.php` e `Http/routes.php` con il gruppo
`['web', 'auth', 'two-factor', 'operator', 'addon:<valore>']` e il prefisso `/gestionale`.

## Funzioni di prima legate a un add-on

| Funzione | Pacchetto | Note |
|---|---|---|
| `funds`, `volunteer_refunds` | `treasury` (Tesoreria) | |
| `budget` | `treasury` (Tesoreria) | bilancio preventivo e report di gestione (`SAAS_BUDGET`, spenti); dati in `app.budgets`, ritiro con `BudgetAddOnData` |
| `fund_watch` | `fiscal` (Fiscale) | poi anche IVA completa, L.398 |
| `provisional_statement` | `fiscal` (Fiscale) | rendiconto provvisorio: situazione dell'anno in corso, stima di fine anno con avvisi, quota del preventivo, situazione di fine mese (`SAAS_PROVISIONAL_STATEMENT`, spento); dati in `app.balance_snapshots`, ritiro con `ProvisionalAddOnData`; comando `saas:provisional:snapshots` ogni giorno |
| `vat_registers` | `fiscal` (Fiscale) | registri e liquidazione IVA: registri vendite, corrispettivi e acquisti letti dalla prima nota, riepilogo mensile o trimestrale con credito riportato e scadenze (la liquidazione definitiva e gli interessi li fa il commercialista), IVA degli acquisti detraibile in parte (percentuale della spesa in uso promiscuo in `app.transactions.vat_deductible_bp`, pro-rata dell'anno in `app.vat_years.prorata_bp`; la parte non detraibile è costo in partita doppia; decisione del titolare 3/12/2026), stampa e CSV, nessun invio (`SAAS_VAT_REGISTERS`, spento; da far controllare ai consulenti prima di accenderlo); dati in `app.vat_years` e `app.vat_settlements`, ritiro con `VatAddOnData` |
| `l398` | `fiscal` (Fiscale) | regime L.398 per qualunque ente con partita IVA che lo sceglie (spento di partenza per tutti, ASD comprese; decisione del titolare 3/12/2026): opzione con data, tipo di provento sulle voci d'entrata, prospetto mensile di proventi e IVA per il commercialista, promemoria delle scadenze trimestrali, contatore dei 400.000 € solo avviso (chiudibile per l'anno dai 300.000 €, fisso dai 380.000 €, solo con la 398 accesa; impostazione `fiscale.l398_warning_closed`); niente detrazione forfettaria, IVA dovuta né stima del reddito: li calcola il commercialista (`SAAS_L398`, spento; da far controllare ai consulenti prima di accenderlo); dati in `app.l398_categories`, `app.l398_years` e l'impostazione `fiscale.l398_since`, ritiro con `L398AddOnData` |
| `five_per_mille` | `fiscal` (Fiscale) | 5 per mille: messaggio ai soci e registro dei contributi con le scadenze dell'art. 16 del D.P.C.M. 23/7/2020; promemoria in Bacheca accesi di partenza, l'ente li spegne (`five_per_mille.reminders`, decisione del titolare 3/12/2026) (`SAAS_FIVE_PER_MILLE`, spento; da far controllare ai consulenti prima di accenderlo); dati in `app.five_per_mille`, ritiro con `FivePerMilleAddOnData` |
| `double_entry` | `advanced_accounting` (Contabilità avanzata) | partita doppia e competenza, fase F1: piano dei conti dagli schemi del D.M. 5/3/2020 con sottoconti, conto di ogni categoria, scritture ricavate dalla prima nota e mai salvate (incassi e spese con l'IVA, storni, giroconti, apertura, fondi a fine anno), libro giornale, mastrini, bilancio di verifica, CSV; fase F2: scritture da modello (fatture da ricevere o da emettere, quote da incassare, ratei e risconti) e libere, quote dei soci ancora da incassare per socio (chi ha presenze nell’anno senza la tessera: credito che non si storna, lo chiude l’incasso della tessera; da far controllare ai consulenti), storno da solo il primo giorno dell'anno dopo, assestamento guidato dei risconti dal mese di competenza, anno chiuso intoccabile (`SAAS_DOUBLE_ENTRY`, spento; da far controllare ai consulenti prima di accenderla); dati in `app.gl_subaccounts`, `app.gl_category_accounts`, `app.gl_entries`, `app.gl_entry_lines`, `app.gl_assets`, `app.gl_start_lines`, `app.gl_year_snapshots` e l'impostazione `contabilita.partita_doppia_dal`, ritiro con `DoubleEntryAddOnData` |
| `credits` | — | AssoCrediti resta come prima: Media e Grande con l'area soci (`CreditService`) |
| le altre | — | nella base |

Un'associazione **senza abbonamento dal portale** (creata a mano dalla piattaforma, `rev` 0) segue solo gli interruttori:
non ha comprato niente, e la piattaforma accende per lei quello che serve. I clienti hanno sempre un abbonamento.

## Regole per chi lavora su un modulo

- **Si tocca solo la cartella del proprio modulo** (`app/Modules/<Modulo>`, le sue pagine in `resources/js/pages/<Modulo>`,
  i test in `tests/Feature/<Modulo>`). Migrazioni solo nel proprio modulo, schema delle associazioni (`Org`).
- **Menu**: le voci si dichiarano dal provider del modulo con una classe che implementa `Core\Contracts\MenuSection`
  (tag `MenuSection::TAG`), una `MenuLink` per voce: gruppo, indirizzo, etichetta, icona (tra `MenuLink::ICONS`),
  permesso e funzione. Con `create: true` la voce va nel foglio «Nuovo». `AppLayout.vue` non si tocca.
- **Bacheca, esportazione completa, demo, cancellazione di una persona**: con i tag già esistenti (`HomeWidget`,
  `DataExport`, `DemoSeeder`, `PersonDeletionCheck`, `FeatureData`).
- **Dati di un add-on tolto** (decisione del titolare del 2/12/2026): a fine periodo i dati non si vedono e non si
  esportano più, restano 12 mesi, poi si cancellano. Ogni modulo add-on implementa `Core\Contracts\AddOnData` (tag
  `AddOnData::TAG`): `feature()`, `count()` e `purge()`. `purge()` cancella solo le tabelle e i file del modulo per
  l'associazione corrente; la prima nota non si tocca mai. Il ritiro, gli avvisi e la cancellazione li fa
  `saas:addons:retire` (ogni notte alle 01:07, tabella `core.addon_retirements`). Avvisi e cancellazione partono solo con
  `SAAS_ADDON_PURGE` acceso, che si accende solo con il sì del titolare. Le pagine spariscono da sole con il controllo
  degli add-on. **L'esportazione completa del modulo (`DataExport`) deve saltare i dati quando
  `AddOns::enabled(<funzione>)` è falso**: è la regola «non esportabili».
- **Altri moduli**: solo dalle loro `Contracts`. Se serve un contratto nuovo in un altro modulo, o un cambio a Core, al
  catalogo, all'enum `Package` o al contratto con il portale, si chiede alla sessione Gestionale.
- **Dal plugin**: le classi *Rules e i calcoli si copiano con i loro test ([PORTING_DAL_PLUGIN.md](PORTING_DAL_PLUGIN.md));
  i servizi si riscrivono tenendo la logica e i casi di prova; i testi si riprendono.
- **Regole di legge** (lavoro sportivo, IVA, L.398): dalle norme, con la fonte nel commento; il controllo dei consulenti
  si fa prima di accendere, non prima di scrivere.
- A CI verde si unisce. La funzione resta **spenta** in produzione finché non è completa e il titolare non dice di
  accenderla.

## Dopo lo scheletro (sessione Gestionale)

Versioni degli add-on, bundle nel catalogo (`catalogo/v2`) e «foto» di ciò che ogni cliente ha comprato
(`core.org_subscriptions`): piano nella cartella delle note, «piano-addon-composer-e-foto.md». Composer e prezzi
aspettano il titolare.
