<?php

declare(strict_types=1);

return [

    'db' => [
        // Database condiviso: connessione dell'applicazione e del proprietario (config/database.php).
        'app_connection' => 'pgsql',
        'owner_connection' => 'pgsql_owner',

        // Elenco dei database dedicati (pacchetto Database dedicato), fuori dal repository e dalla cartella
        // pubblica. Formato in App\Modules\Core\Database\DatabaseRegistry.
        'dedicated_file' => env('SAAS_DEDICATED_DB_FILE'),

        // Attesa massima di un blocco forte (migrazioni, partizioni, potatura), poi si riprova: tre tentativi in tutto
        // (App\Modules\Core\Contracts\ShortLocks). Dietro un'istruzione in fila si fermano tutte le query sulla tabella.
        'lock_timeout' => env('SAAS_DB_LOCK_TIMEOUT', '3s'),

        // Interruttore di `saas:db:revoke-group` (e del suo lancio a ogni rilascio): spento, il comando non tocca nessun
        // permesso (il dry-run funziona comunque). Si accende solo dove il titolare ha detto sì. docs/DATABASE.md §8.
        'revoke_group' => filter_var(env('SAAS_DB_REVOKE_GROUP', false), FILTER_VALIDATE_BOOLEAN),

        // Interruttore di `saas:db:narrow-portal` (azione di manutenzione a mano, mai a ogni rilascio): spento, il comando
        // non tocca nessun permesso (il dry-run funziona comunque). docs/DATABASE.md §8.
        'narrow_portal' => filter_var(env('SAAS_DB_NARROW_PORTAL', false), FILTER_VALIDATE_BOOLEAN),

        // Utente principale dell'account cPanel (decisione del titolare del 26/11/2026): vede tutto, in sola lettura, con
        // permessi DIRETTI dati da `saas:db:revoke-group`, così non dipende dal gruppo; il controllo non lo blocca. Il nome
        // non sta in nessuna configurazione: è il prefisso del ruolo di gruppo («<account>_…»). Nessuna applicazione lo usa.
        'account_reader' => filter_var(env('SAAS_DB_ACCOUNT_READER', false), FILTER_VALIDATE_BOOLEAN),
    ],

    'auth' => [
        // Verifica in due passaggi obbligatoria per chi è operatore. Si spegne SOLO in sviluppo, con dati inventati
        // (SAAS_REQUIRE_TWO_FACTOR=false nel file d'ambiente): saas:health lo segnala finché è spenta.
        // Si spegne solo con un «no» esplicito (false, 0, off, no): un valore vuoto o sconosciuto lascia la verifica accesa.
        'require_two_factor' => env('SAAS_REQUIRE_TWO_FACTOR', true) === '' ? true : (filter_var(env('SAAS_REQUIRE_TWO_FACTOR', true), FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? true),
        // Durata massima del gestionale dall'accesso (minuti), anche se si lavora di continuo: 12 ore.
        'session_max_minutes' => (int) env('SAAS_SESSION_MAX_MINUTES', 720),
    ],

    'crypto' => [
        // remote = servizio chiavi su un account separato (produzione); local = chiave principale nel file
        // d'ambiente (sviluppo, test e ripiego).
        'vault' => env('SAAS_KEY_VAULT', 'local'),
        'master_key' => env('SAAS_MASTER_KEY'),
        // Solo per saas:keys:rewrap local-nuova: la chiave locale da cui si parte. Mai da riga di comando; si toglie a lavoro finito.
        'master_key_old' => env('SAAS_MASTER_KEY_OLD'),
        'service_url' => env('SAAS_KEY_SERVICE_URL'),
        'signing_key' => env('SAAS_KEY_SERVICE_SIGNING_KEY'),
        'timeout' => env('SAAS_KEY_SERVICE_TIMEOUT', '3'),
        // Quanto resta in memoria (APCu) una chiave sbloccata, in secondi.
        'cache_ttl' => 300,
        // Pausa tra un'associazione e l'altra nei comandi che girano su tutte (millisecondi): con 500 al massimo 120
        // associazioni al minuto, sotto il tetto della corsia dei comandi del servizio chiavi anche con due versioni di
        // chiave ciascuna.
        'batch_pause_ms' => env('SAAS_KEY_BATCH_PAUSE_MS', '500'),
        // Formato dei campi cifrati legato alla riga (0x02, con l'id della riga) per i campi che lo dichiarano (soci e
        // impostazioni di pagamento). Interruttore d'emergenza: con SAAS_ROW_BOUND_FORMAT=false le nuove scritture
        // tornano a 0x01; la lettura apre sempre entrambi i formati.
        'row_bound_format' => (bool) env('SAAS_ROW_BOUND_FORMAT', true),
    ],

    // Area soci: https://<slug>.<members_domain>/area (docs/ARCHITETTURA.md §3). In locale si usa per esempio
    // «localhost»: i browser portano <slug>.localhost sul computer stesso.
    'members_domain' => env('SAAS_MEMBERS_DOMAIN', 'associazionesemplice.it'),

    // Nomi che nessuna associazione vera può avere come indirizzo dell'area soci: indirizzi della piattaforma e, con il
    // sottodominio jolly *.associazionesemplice.it, quelli che cPanel e l'hosting hanno già come sottodomini espliciti
    // (vincono sul jolly: un'associazione con quel nome non vedrebbe mai la sua area soci).
    'reserved_slugs' => [
        'app', 'app-demo', 'demo', 'demosaas', 'wpdemo', 'www', 'mail', 'api', 'admin', 'staging', 'supporto', 'chiavi',
        'portale', 'test', 'webmail', 'cpanel', 'whm', 'webdisk', 'autodiscover', 'autoconfig', 'ftp', 'cpcalendars', 'cpcontacts',
        'smtp', 'imap', 'pop', 'pop3', 'ns', 'ns1', 'ns2', 'mx', 'cpanelwebmail', 'webdav', 'dev', 'prova',
    ],

    // Percorso dell'amministrazione della piattaforma (docs/PIATTAFORMA.md §4): `admin` qui; dietro il proxy del
    // portale sarà `saas/admin`, con `ASSET_URL` e `APP_URL` coerenti.
    'admin_path' => env('SAAS_ADMIN_PATH', 'saas/admin'),

    // Segreto condiviso con il proxy del portale (almeno 32 caratteri): solo con questo l'indirizzo del visitatore si legge da
    // X-Forwarded-For. Quando c'è, SAAS_TRUSTED_PROXIES non si usa più.
    'proxy_secret' => env('SAAS_PROXY_SECRET', ''),

    // `saas:health`: con SAAS_HEALTH_STRICT acceso la chiave principale locale e i permessi eccessivi del ruolo fermano il rilascio;
    // spento (sviluppo, dati inventati) restano avvisi. Va acceso insieme alla 2FA e al repository privato, prima dei dati veri.
    'health_strict' => filter_var(env('SAAS_HEALTH_STRICT', false), FILTER_VALIDATE_BOOLEAN),

    // `saas:health`, controllo degli schemi: oltre a public, app, audit, sites, core, portal e a quelli che iniziano per «org_»,
    // altri schemi attesi (nomi separati da virgola). Vuoto = nessuno.
    'health_extra_schemas' => array_values(array_filter(array_map('trim', explode(',', (string) env('SAAS_HEALTH_EXTRA_SCHEMAS', ''))))),

    // Cartella dei file di manutenzione con permessi 600 (~/saas/shared sul server): vuoto = quella che contiene storage.
    'ops_dir' => env('SAAS_OPS_DIR', ''),

    // Indirizzi da cui fidarsi degli X-Forwarded-* (il proxy del portale), separati da virgole; vuoto = nessuno.
    'trusted_proxies' => env('SAAS_TRUSTED_PROXIES', ''),

    // Impostazioni della piattaforma lette all'avvio (PlatformConfig): si tengono, ancora cifrate, in questa cache per
    // 5 minuti e si dimenticano a ogni salvataggio. «file» perché la cache generale dipende proprio da queste impostazioni.
    'platform_settings_cache' => env('SAAS_PLATFORM_SETTINGS_CACHE', 'file'),

    // Cache tra le richieste (H20, Core\Contracts\SharedCache): secondi di validità, 0 = spenta. Il catalogo si dimentica a
    // ogni pubblicazione; i diritti di un'associazione a ogni scrittura dal portale e a ogni cambio di stato (sospensione).
    'shared_cache' => [
        'catalog' => (int) env('SAAS_CACHE_CATALOG_SECONDS', 300),
        'entitlements' => (int) env('SAAS_CACHE_ENTITLEMENTS_SECONDS', 300),
        // Stato dell'associazione e sola lettura: al massimo 60 secondi (SharedCache::MAX_SECONDS).
        'status' => (int) env('SAAS_CACHE_STATUS_SECONDS', 60),
    ],

    // Registro delle query lente (millisecondi; 0 = spento). Scrive solo il testo della query con i segnaposto, mai i valori.
    'slow_query_ms' => (int) env('SAAS_SLOW_QUERY_MS', 200),

    // Tempi massimi sulla connessione dell'associazione (OrgContext::enter, nella stessa istruzione di app.org_id): attesa
    // di un blocco, durata di un'istruzione, transazione aperta e ferma. Scaduti, la richiesta risponde «riprova tra poco».
    // «long»: comandi, code e le rotte lunghe del gestionale con il middleware «db.long». Vedi docs/TEMPI_MASSIMI_DATABASE.md.
    // Le migrazioni e i backup usano le loro connessioni (proprietario, sola lettura) e non passano da qui.
    'database_timeouts' => [
        'web' => ['lock' => '5s', 'statement' => '30s', 'idle_in_transaction' => '60s'],
        'long' => ['lock' => '30s', 'statement' => '900s', 'idle_in_transaction' => '300s'],
    ],

    // Import di soci e prima nota in coda (H10, H11): righe per blocco (una transazione ciascuno) e secondi di lavoro per
    // giro di coda; finiti i secondi, il lavoro si rimette in coda e riparte dal blocco successivo.
    'imports' => [
        'block' => (int) env('SAAS_IMPORT_BLOCK', 100),
        'seconds_per_run' => (int) env('SAAS_IMPORT_SECONDS', 40),
    ],

    // Indirizzo pubblico di /saas/admin e /saas/staff dietro il proxy del portale (https://associazionesemplice.it): gli
    // indirizzi scritti dal SaaS in quelle pagine partono da qui, mai dalle intestazioni della richiesta. Vuoto = nessuno.
    'public_url' => env('SAAS_PUBLIC_URL', ''),

    // Risorse prenotate dai soci dall'area soci (la segreteria non ha questi limiti): prenotazioni ancora da usare per
    // persona. L'anticipo massimo è solo quello indicato dalla risorsa (a zero: nessun limite).
    'resources' => [
        'member_max_active' => (int) env('SAAS_MEMBER_MAX_ACTIVE_BOOKINGS', 10),
    ],

    // Code: quanti lavoratori il cron tiene accesi insieme oltre a quello della posta urgente, che c'è sempre (1-2; il server
    // ha 25 processi PHP in tutto, condivisi con il web). 2 = lavori brevi e lavori lunghi; 1 = uno per entrambi.
    'queue' => [
        'max_workers' => (int) env('SAAS_QUEUE_MAX_WORKERS', 2),
    ],

    // Promemoria delle scadenze: vanno in coda come posta massiva, un'email per lavoro (tetti in mail_queue). In più, un
    // massimo di email al minuto per ogni associazione (oltre, il lavoro riparte più tardi).
    'reminders' => [
        'per_org_per_minute' => (int) env('SAAS_REMINDERS_PER_ORG_PER_MINUTE', 5),
    ],

    // Posta in coda (App\Modules\Core\Contracts\MailQueue): tetti di invio per mailer, contati a parte per ciascuno.
    // Chiavi: per_second, per_minute, per_hour, per_day, per_month (30 giorni) sul totale; le stesse con «bulk_» davanti
    // sui massivi, che contano anche sul totale. Un mailer non elencato usa i numeri di «smtp».
    // smtp: quota del gestionale sul limite orario condiviso dell'account di posta (140, di cui 40 lasciati agli urgenti).
    // per_day: giorno UTC, azzerato a mezzanotte UTC.
    'mail_queue' => [
        // Dopo un rifiuto del server di posta, per quanti minuti la posta in coda resta ferma.
        'blocked_minutes' => (int) env('SAAS_MAIL_BLOCKED_MINUTES', 60),
        // Servizio di invio principale (Core\Mail\PrimaryMailer, docs/POSTA_EMAILIT.md): «cpanel» (di base) = solo il mailer
        // di sempre; «emailit» = prima Emailit (con la chiave EMAILIT_PASSWORD), il mailer di sempre come ripiego.
        'primary' => env('SAAS_MAIL_PRIMARY', 'cpanel'),
        'mailers' => [
            'smtp' => [
                'per_hour' => (int) env('SAAS_MAIL_SMTP_PER_HOUR', 140),
                'bulk_per_hour' => (int) env('SAAS_MAIL_SMTP_BULK_PER_HOUR', 100),
                'bulk_per_minute' => (int) env('SAAS_MAIL_SMTP_BULK_PER_MINUTE', 3),
            ],
            // Quota del gestionale sul workspace Emailit condiviso (al giorno: gestionale 4.000, portale 500, supporto 200,
            // margine 300); al mese il 90% dei crediti del piano.
            'emailit' => [
                'per_second' => (int) env('SAAS_MAIL_EMAILIT_PER_SECOND', 2),
                'per_hour' => (int) env('SAAS_MAIL_EMAILIT_PER_HOUR', 900),
                'per_day' => (int) env('SAAS_MAIL_EMAILIT_PER_DAY', 4000),
                'bulk_per_day' => (int) env('SAAS_MAIL_EMAILIT_BULK_PER_DAY', 3500),
                'per_month' => (int) env('SAAS_MAIL_EMAILIT_PER_MONTH', 900000),
            ],
        ],
    ],

    // Cookie col prefisso __Host- (docs/COOKIE_HOST.md): fino a queste date (ISO, per esempio 2026-12-15) i vecchi cookie
    // «ricordami» (`remember_web_<hash>`) e `as_socio` (percorso /area) si leggono ancora e passano al nome nuovo alla prima
    // visita; poi si ignorano e si cancellano. Vuote = nessuna lettura dei vecchi nomi (è anche il passo indietro del rollout).
    'legacy_cookies' => [
        'remember_until' => env('SAAS_LEGACY_REMEMBER_UNTIL'),
        'member_until' => env('SAAS_LEGACY_MEMBER_UNTIL'),
    ],

    // Copia di sicurezza completa (Core\Export\FullExports): si prepara in coda, a riposo è cifrata con la chiave
    // dell'associazione e resta scaricabile per keep_hours ore (PHP la decifra mentre la manda); poi il file si cancella
    // (saas:tmp:purge).
    'export' => [
        'keep_hours' => (int) env('SAAS_EXPORT_KEEP_HOURS', 6),
    ],

    // Interruttori delle funzioni (refunds, funds, person_delete, volunteer_refunds, ledger_attachments, fund_watch,
    // lessons_billing, credits): questi sono i valori globali, di partenza per tutte le associazioni. Ogni associazione può
    // averne uno suo dal pannello «Gestisci SaaS» (core.org_features); si leggono solo da Core\Contracts\Features.
    // Cancellazioni e rimborsi (passi R1-R3, dal plugin ActivityReset): spenti finché non ci sono tutti.
    'refunds' => [
        'enabled' => filter_var(env('SAAS_REFUNDS', false), FILTER_VALIDATE_BOOLEAN),
    ],

    // Fondi per i rimborsi ai volontari (passi E1-E6, dal plugin FundService): spenti finché non ci sono tutti.
    'funds' => [
        'enabled' => filter_var(env('SAAS_FUNDS', false), FILTER_VALIDATE_BOOLEAN),
    ],

    // Regola dei fondi del plugin (PR 1601): spenta finché il titolare non decide P1-P4; spenta = i fondi come prima.
    'fund_rule' => [
        'enabled' => filter_var(env('SAAS_FUND_RULE', false), FILTER_VALIDATE_BOOLEAN),
    ],

    // «Elimina persona» = anonimizza, con la conservazione dei certificati medici (dal plugin: PeopleService::delete,
    // Privacy::anonymize, CertificateRetention). Spento: niente pulsante né rotta, niente pulizia notturna né avviso.
    // Sospensione dei soci: a mano e automatica dopo un anno fiscale in attesa di rinnovo (4/12/2026). Spenta.
    'member_suspension' => [
        'enabled' => filter_var(env('SAAS_MEMBER_SUSPENSION', false), FILTER_VALIDATE_BOOLEAN),
    ],

    // Cassa e competenza (add-on Fiscale, 4/12/2026): doppia vista, raccordo, gestione per cassa pura. Spenta.
    'accounting_views' => [
        'enabled' => filter_var(env('SAAS_ACCOUNTING_VIEWS', false), FILTER_VALIDATE_BOOLEAN),
    ],

    // Entrate per competenza nella partita doppia (Contabilità avanzata, 4/12/2026): quote, prenotazioni, fatture. Spente.
    'income_accrual' => [
        'enabled' => filter_var(env('SAAS_INCOME_ACCRUAL', false), FILTER_VALIDATE_BOOLEAN),
    ],

    // Rimborsi spese per competenza nella partita doppia (Contabilità avanzata, 4/12/2026). Spenti.
    'refund_accrual' => [
        'enabled' => filter_var(env('SAAS_REFUND_ACCRUAL', false), FILTER_VALIDATE_BOOLEAN),
    ],

    // Orari e turni di corsi ed eventi (piano del 4/12/2026): spento, prima solo all'associazione di prova.
    // Regole fiscali impostabili dall'ente (titolare 9/12/2026): spente, valgono i valori di legge di partenza.
    'fiscal_rules' => [
        'enabled' => filter_var(env('SAAS_FISCAL_RULES', false), FILTER_VALIDATE_BOOLEAN),
    ],

    // Relazione di missione (Mod. C, Contabilità avanzata, titolare 9/12/2026): spenta.
    'mission_report' => [
        'enabled' => filter_var(env('SAAS_MISSION_REPORT', false), FILTER_VALIDATE_BOOLEAN),
    ],

    // Promemoria della mensilità dei corsi non pagata (come il plugin): spento finché non si prova.
    'course_dues' => [
        'enabled' => filter_var(env('SAAS_COURSE_DUES', false), FILTER_VALIDATE_BOOLEAN),
    ],

    'shifts' => [
        'enabled' => filter_var(env('SAAS_SHIFTS', false), FILTER_VALIDATE_BOOLEAN),
    ],

    'person_delete' => [
        'enabled' => filter_var(env('SAAS_PERSON_DELETE', false), FILTER_VALIDATE_BOOLEAN),
    ],

    // Rimborsi spese dei volontari (passi E8a-E8b, dal plugin Refunds): spenti finché non ci sono tutti.
    'volunteer_refunds' => [
        'enabled' => filter_var(env('SAAS_VOLUNTEER_REFUNDS', false), FILTER_VALIDATE_BOOLEAN),
    ],

    // Bilancio preventivo e report di gestione (add-on Tesoreria, dal plugin Budget e ReportService): spenti finché il
    // titolare non li accende. Spenti, niente pagine né rotte; i preventivi già scritti restano.
    'provisional_statement' => [
        'enabled' => filter_var(env('SAAS_PROVISIONAL_STATEMENT', false), FILTER_VALIDATE_BOOLEAN),
    ],
    // Registri e liquidazione IVA (add-on Fiscale): da far controllare ai consulenti prima di accenderli.
    'vat_registers' => [
        'enabled' => filter_var(env('SAAS_VAT_REGISTERS', false), FILTER_VALIDATE_BOOLEAN),
    ],
    // Regime L.398 per le ASD (add-on Fiscale): da far controllare ai consulenti prima di accenderlo.
    'l398' => [
        'enabled' => filter_var(env('SAAS_L398', false), FILTER_VALIDATE_BOOLEAN),
    ],
    // Trasparenza dei contributi pubblici, L. 124/2017 (add-on Fiscale): da far controllare ai consulenti prima di accenderla.
    'transparency' => [
        'enabled' => filter_var(env('SAAS_TRANSPARENCY', false), FILTER_VALIDATE_BOOLEAN),
    ],
    // Partita doppia e competenza (add-on Contabilità avanzata): da far controllare ai consulenti prima di accenderla.
    'double_entry' => [
        'enabled' => filter_var(env('SAAS_DOUBLE_ENTRY', false), FILTER_VALIDATE_BOOLEAN),
    ],
    'five_per_mille' => [
        'enabled' => filter_var(env('SAAS_FIVE_PER_MILLE', false), FILTER_VALIDATE_BOOLEAN),
    ],
    'budget' => [
        'enabled' => filter_var(env('SAAS_BUDGET', false), FILTER_VALIDATE_BOOLEAN),
    ],

    // Allegati ai movimenti di prima nota (passo E9a, dal plugin Attachments): spenti finché non ci sono tutti. Spenti, niente
    // pagine né rotte; i file già caricati restano e finiscono comunque nella copia di sicurezza.
    'ledger_attachments' => [
        'enabled' => filter_var(env('SAAS_LEDGER_ATTACHMENTS', false), FILTER_VALIDATE_BOOLEAN),
    ],

    // Spese attribuite ai fondi e quadratura per persona (passi E9b-E9c, dal plugin ExpenseFunds e FundReconciliation, nel
    // plugin parte di Pro Fiscale): spente finché il piano con la contabilità avanzata non c'è. Spente, niente pagine, rotte,
    // avvisi né controlli alla chiusura dell'anno; le righe già scritte restano. Servono anche i fondi (SAAS_FUNDS).
    'fund_watch' => [
        'enabled' => filter_var(env('SAAS_FUND_WATCH', false), FILTER_VALIDATE_BOOLEAN),
    ],

    // Corsi a lezioni effettive (passo C4): spenti finché non ci sono anche l'importo a favore e la scadenza (passi C5 e C6).
    'lessons_billing' => [
        'enabled' => filter_var(env('SAAS_LESSONS_BILLING', false), FILTER_VALIDATE_BOOLEAN),
    ],

    // Moneta interna dei soci (AssoCrediti, modulo Crediti): spenta finché tutti i passi non sono pronti (le funzioni escono
    // complete). Accesa vale solo per le associazioni con il pacchetto area soci; il piano definitivo lo decide il titolare.
    'credits' => [
        'enabled' => filter_var(env('SAAS_CREDITS', false), FILTER_VALIDATE_BOOLEAN),
    ],

    // Add-on in costruzione (piano del 2/12/2026, saas/docs/ADDON.md): ognuno nel suo modulo, spento finché non è completo.
    // Acceso vale solo per chi ha comprato il pacchetto con lo stesso nome (Core\Contracts\AddOns).
    'communications' => [
        'enabled' => filter_var(env('SAAS_COMMUNICATIONS', false), FILTER_VALIDATE_BOOLEAN),
    ],
    'association_life' => [
        'enabled' => filter_var(env('SAAS_ASSOCIATION_LIFE', false), FILTER_VALIDATE_BOOLEAN),
    ],
    'sport' => [
        'enabled' => filter_var(env('SAAS_SPORT', false), FILTER_VALIDATE_BOOLEAN),
    ],
    'einvoice' => [
        'enabled' => filter_var(env('SAAS_EINVOICE', false), FILTER_VALIDATE_BOOLEAN),
        // Codice destinatario (7 caratteri) della piattaforma per le fatture ricevute. Vuoto finché il portale non lo dà:
        // le passive risultano «non ancora attive».
        'destination_code' => env('SAAS_EINVOICE_DESTINATION_CODE'),
    ],
    // Ponte SDI della fattura elettronica (saas/docs/FATTURA_ELETTRONICA.md): «fake» (di partenza, nessuna chiamata) o
    // «portal» (il ponte del portale, firmato con PortalSigner). Il fornitore vero sta solo nel portale.
    'einvoice_bridge' => in_array(env('SAAS_EINVOICE_BRIDGE', 'fake'), ['fake', 'portal'], true) ? env('SAAS_EINVOICE_BRIDGE', 'fake') : 'fake',
    'site' => [
        'enabled' => filter_var(env('SAAS_SITE', false), FILTER_VALIDATE_BOOLEAN),
        // Rigenerazioni con l'AI incluse ogni mese per associazione (le ricariche si aggiungono).
        'ai_monthly' => 20,
        // Le pagine si scrivono con l'AI solo con la chiave propria dell'ente (decisione di Luca, 15/12): senza chiave nessuna rigenerazione si consuma.
        'require_own_key' => true,
    ],
    // AI con la propria chiave (pacchetto ai_byok, gratuito, per tutte le funzioni AI; modulo Ai): spenta di partenza.
    'ai_byok' => [
        'enabled' => filter_var(env('SAAS_AI_BYOK', false), FILTER_VALIDATE_BOOLEAN),
    ],
    // App dei soci (pacchetto member_app, add-on a sé dal 3/12/2026): area soci installabile e notifiche push. Spenta di partenza.
    'member_app' => [
        'enabled' => filter_var(env('SAAS_MEMBER_APP', false), FILTER_VALIDATE_BOOLEAN),
    ],
    // Archivio documenti (pacchetto einvoice_archive, nome dal 9/12/2026): spazio dove i documenti restano fino a 10 anni, non conservazione a norma; vale per tutti i documenti, anche senza la fattura elettronica (9/12/2026). Spento di partenza.
    'einvoice_archive' => [
        'enabled' => filter_var(env('SAAS_EINVOICE_ARCHIVE', false), FILTER_VALIDATE_BOOLEAN),
    ],
    // Informativa privacy generata dai dati dell'ente (dal plugin, PrivacyNotice): sola consultazione, modello da verificare. Spenta di partenza.
    'privacy_notice' => [
        'enabled' => filter_var(env('SAAS_PRIVACY_NOTICE', false), FILTER_VALIDATE_BOOLEAN),
    ],
    // Copia dei documenti nel cloud dell'associazione (modulo CopiaCloud, saas/docs/COPIA_CLOUD.md). Spenta di partenza.
    // Pagamenti con SumUp (14/12/2026): spento di partenza; acceso vale per le associazioni con il pacchetto area soci che mettono le loro chiavi.
    'sumup' => [
        'enabled' => filter_var(env('SAAS_SUMUP', false), FILTER_VALIDATE_BOOLEAN),
    ],
    'cloud_copy' => [
        'enabled' => filter_var(env('SAAS_CLOUD_COPY', false), FILTER_VALIDATE_BOOLEAN),
        // App registrate dal titolare presso Google e Microsoft. Senza, quel servizio non si può collegare.
        'google' => ['client_id' => env('SAAS_CLOUD_GOOGLE_CLIENT_ID'), 'client_secret' => env('SAAS_CLOUD_GOOGLE_CLIENT_SECRET')],
        'microsoft' => ['client_id' => env('SAAS_CLOUD_MICROSOFT_CLIENT_ID'), 'client_secret' => env('SAAS_CLOUD_MICROSOFT_CLIENT_SECRET')],
    ],
    // Posto liberato se il contributo non arriva entro le ore scelte per l'evento (dal plugin, Holds). Spento di partenza.
    'booking_holds' => [
        'enabled' => filter_var(env('SAAS_BOOKING_HOLDS', false), FILTER_VALIDATE_BOOLEAN),
    ],
    // Email delle risorse: promemoria della prenotazione e «si è liberata» alla lista d'attesa (dal plugin). Spento di partenza.
    'resource_mails' => [
        'enabled' => filter_var(env('SAAS_RESOURCE_MAILS', false), FILTER_VALIDATE_BOOLEAN),
    ],
    // Richieste di posto dal sito per chi non è socio (dal plugin, EventRequests): conferma dell'email, coda della segreteria,
    // posto liberato se il contributo non arriva. Spento di partenza.
    'public_requests' => [
        'enabled' => filter_var(env('SAAS_PUBLIC_REQUESTS', false), FILTER_VALIDATE_BOOLEAN),
    ],
    // Staff dell'evento (dal plugin, activity_staff): referente e soci indicati vedono i prenotati e registrano gli ingressi
    // dall'area soci, senza un accesso da operatore. Spento di partenza.
    'event_staff' => [
        'enabled' => filter_var(env('SAAS_EVENT_STAFF', false), FILTER_VALIDATE_BOOLEAN),
    ],
    // Testi personalizzati (dal plugin): tipo di ente, termini e singoli testi di area soci, email e tessera, dal catalogo
    // resources/testi/catalogo.json. Spenti di partenza: a interruttore spento ogni testo è quello scritto nel codice.
    'custom_texts' => [
        'enabled' => filter_var(env('SAAS_CUSTOM_TEXTS', false), FILTER_VALIDATE_BOOLEAN),
    ],
    // Domande sui dati con l'AI (modulo Ai, saas/docs/AI.md): servono anche ai_byok e la chiave. Spenta di partenza.
    'ai_questions' => [
        'enabled' => filter_var(env('SAAS_AI_QUESTIONS', false), FILTER_VALIDATE_BOOLEAN),
        // Giorni di conservazione della cronologia delle domande (provvisorio, da confermare a funzione completa).
        'keep_days' => 90,
    ],
    // Livello AI condiviso (saas/docs/AI.md): tetti tecnici mensili antiabuso per scopo con la chiave propria (non si pagano,
    // si azzerano ogni mese). Ogni scopo nuovo di TextGeneration::PURPOSES ha qui il suo tetto.
    'ai' => [
        'caps' => [
            'site' => 50,
            'data_question' => 200,
            'image' => 30,
        ],
    ],

    // Ambiente demo (docs/PIATTAFORMA.md §6): attiva solo con SAAS_DEMO acceso E APP_ENV=demo (DemoScale::active(), l'unico
    // punto che lo decide); con qualunque altro ambiente nessun accesso pubblico e nessuna restrizione.
    // `saas:demo:reset` cancella il database e lo ricrea con dati finti; gli accessi sono pubblici per ruolo.
    'demo' => [
        'enabled' => filter_var(env('SAAS_DEMO', false), FILTER_VALIDATE_BOOLEAN),
        // Nome del database della demo: l'azzeramento si rifiuta se il database collegato è un altro (obbligatorio).
        'database' => env('SAAS_DEMO_DATABASE', ''),
        // L'applicazione e i suoi file devono stare in una cartella con questo nome: altrimenti niente azzeramento.
        'path_marker' => env('SAAS_DEMO_PATH_MARKER', 'saas-demo'),
        'org_name' => 'Polisportiva Demo',
        'org_slug' => env('SAAS_DEMO_SLUG', 'polisportiva-demo'),
        // Quante persone fisiche ha l'associazione dimostrativa: più sono, più il reset notturno dura (ricevute comprese).
        'people' => env('SAAS_DEMO_PEOPLE', 400),
        // Password pubblica dei 5 utenti di prova (titolare@, amministratore@, segreteria@, dipendente@, commercialista@ su
        // mail_domain). Con la variabile vuota vale la predefinita (mai una password vuota: `?:`, non il secondo argomento di env()).
        'password' => env('SAAS_DEMO_PASSWORD') ?: 'demo-demo-demo-2026',
        'mail_domain' => env('SAAS_DEMO_MAIL_DOMAIN', 'demosaas.associazionesemplice.it'),
        // Limiti della demo pubblica (DemoScale::LIMITS ha i valori di partenza; qui si cambiano). Frequenze per indirizzo IP
        // in un'ora; «*_extra» = quanto i visitatori possono aggiungere a ciò che l'azzeramento notturno ha scritto;
        // storage_mb = spazio totale dei file. Superato un limite: «Nella demo hai raggiunto il limite…».
        'limits' => [
            'creations_per_hour' => 40,
            'writes_per_hour' => 200,
            'people_extra' => 100,
            'applications_extra' => 50,
            'movements_extra' => 200,
            'receipts_extra' => 200,
            'bookings_extra' => 150,
            'activities_extra' => 30,
            'resources_extra' => 20,
            'funds_extra' => 60,
            'refunds_extra' => 60,
            'cash_counts_extra' => 60,
            'einvoices_extra' => 30, // bozze di fattura elettronica
            'storage_mb' => 300,
        ],
    ],

    // Accesso unico dello staff (docs/UTENTI_E_ACCESSI.md): /saas/admin si apre con il token `staff_sso` del portale.
    // Spento finché SAAS_STAFF_SSO non è true; spento resta l'accesso locale dello staff.
    'staff_sso' => [
        'enabled' => filter_var(env('SAAS_STAFF_SSO', false), FILTER_VALIDATE_BOOLEAN),
        // Dove mandare chi non ha sessione (vuoto = <portale>/staff/accedi?area=saas).
        'login_url' => env('SAAS_STAFF_LOGIN_URL'),
    ],

    // Il SaaS come fornitore di identità dello staff (docs/UTENTI_E_ACCESSI.md): spento finché SAAS_STAFF_ISSUER non è true.
    'staff_issuer' => [
        'enabled' => filter_var(env('SAAS_STAFF_ISSUER', false), FILTER_VALIDATE_BOOLEAN),
        'issuer' => env('SAAS_STAFF_ISSUER_URL', 'https://associazionesemplice.it/saas'),
        'request_issuer' => env('SAAS_STAFF_REQUEST_ISSUER', 'https://associazionesemplice.it'),
        // Seme Ed25519 (base64, 32 byte) della chiave staff-… che firma gli staff_sso.
        'signing_key' => env('SAAS_STAFF_SIGNING_KEY'),
        // Chiavi pubbliche delle aree: "kid=x@area,…" (area = wordpress|supporto).
        'area_keys' => env('SAAS_STAFF_AREA_KEYS', ''),
        // Email della titolare (admin di tutte le aree, sempre): solo qui, mai nel repository.
        'super_admins' => env('SAAS_STAFF_SUPER_ADMINS', ''),
        // Dove porta il link degli inviti (vuoto = <APP_URL>/saas): dietro il proxy del portale è https://associazionesemplice.it/saas.
        'invite_base' => env('SAAS_STAFF_INVITE_BASE', ''),
    ],

    // Accesso unico dello staff (docs/LOGIN_UNICO_E_DATABASE.md): l'accesso è /accedi del portale; acceso, i vecchi moduli
    // di /saas/admin rinviano lì. Spento finché SAAS_UNIFIED_LOGIN non è true.
    'unified_login' => [
        'enabled' => filter_var(env('SAAS_UNIFIED_LOGIN', false), FILTER_VALIDATE_BOOLEAN),
        // Anche gli operatori delle associazioni entrano nel gestionale da /accedi (passo 6); spento finché SAAS_UNIFIED_OPERATORS non è true.
        'operators' => filter_var(env('SAAS_UNIFIED_OPERATORS', false), FILTER_VALIDATE_BOOLEAN),
    ],

    // Registro delle azioni: cancellare le partizioni più vecchie dell'anno precedente (saas:audit:prune). Spento finché non si accende.
    'audit_prune_enabled' => filter_var(env('SAAS_AUDIT_PRUNE_ENABLED', false), FILTER_VALIDATE_BOOLEAN),

    // Conteggi d'uso del gestionale (core.product_counters, Core\Contracts\ProductCounters): solo contatori giornalieri, senza
    // persone né enti. Spento finché il titolare non approva la riga dell'informativa; in demo non conta mai.
    'product_counters' => [
        'enabled' => filter_var(env('SAAS_PRODUCT_COUNTERS', false), FILTER_VALIDATE_BOOLEAN),
        // Conservazione (titolare 10/12/2026, Piattaforma\Usage\CounterArchive): 24 mesi qui, altri 24 in CSV cifrato. Tetto della
        // tabella in MB: circa 40 righe al giorno per 24 mesi sono 30.000 righe, meno di 5 MB; 20 lascia quattro volte lo spazio.
        'max_mb' => (int) env('SAAS_PRODUCT_COUNTERS_MAX_MB', 20),
        'archive_dir' => storage_path('app/usage-archive'),
    ],

    // Add-on tolti (decisione del titolare del 2/12/2026, saas:addons:retire): i giorni si segnano sempre; avvisi al titolare
    // a 30 e 7 giorni e cancellazione dei dati dopo 12 mesi solo con l'interruttore acceso. Cancella per sempre: si accende
    // solo con il sì del titolare.
    'addons' => [
        'purge_enabled' => filter_var(env('SAAS_ADDON_PURGE', false), FILTER_VALIDATE_BOOLEAN),
    ],

    // Contratto con il portale (docs/CONTRATTO_PORTALE.md).
    'portal' => [
        'url' => env('SAAS_PORTAL_URL', 'https://associazionesemplice.it'),
        // Chiavi pubbliche del portale fissate qui: "kid=x,kid2=x2" (x = chiave pubblica Ed25519 in base64url).
        'public_keys' => env('SAAS_PORTAL_PUBLIC_KEYS', ''),
        // Seme della chiave Ed25519 con cui il SaaS firma verso il portale (base64, 32 byte).
        'signing_key' => env('SAAS_PORTAL_SIGNING_KEY'),
        // Giorni dopo la scadenza prima che il SaaS sospenda da sé un'associazione: 0 = sospesa il giorno dopo l'ultimo giorno pagato
        // (decisione del 13/11/2026).
        'grace_days' => 0,
        // Giorni in cui si conservano i dati di un'associazione sospesa o che ha disdetto, poi si cancellano: 12 mesi, in cui
        // si riattiva senza perdere niente (decisione del 10/12/2026, prima 180 giorni). 366 e non 365: mai meno di 12 mesi, anche col bisestile.
        // La cancellazione la fa `saas:portal:purge-expired`, ogni notte solo se `purge_enabled` è acceso.
        'retention_days' => 366,
        // Giorni dopo la fine della prova, senza un piano, prima di cancellare i dati della prova (decisione del 13/11/2026).
        'trial_purge_days' => 7,
        // Avvisi sul ciclo di vita (scadenza, sospensione, cancellazione, fine prova): spenti finché non si accendono.
        'notices_enabled' => filter_var(env('SAAS_NOTICES_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
        // Interruttore della cancellazione notturna: spento finché la titolare non dà il via.
        'purge_enabled' => filter_var(env('SAAS_PURGE_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
        // Se in una notte i candidati sono di più la cancellazione non parte e avvisa: un errore di data non cancella tutto.
        'purge_max_per_night' => 5,
    ],

    // Dominio personalizzato: il cliente delega il dominio ai nostri nameserver (elenco separato da virgole), noi emettiamo
    // il certificato (cPanel/AutoSSL) sul dominio associato al sottodominio dell'associazione.
    'domains' => [
        'nameservers' => array_values(array_filter(array_map('trim', explode(',', (string) env('SAAS_DOMAIN_NAMESERVERS', ''))))),
        // Ore dopo le quali una delega non ancora visibile è segnalata come errore.
        'delegation_hours' => 72,
        // In alternativa alla delega, un record CNAME (solo per un sottodominio come www) verso questo nome. SPENTO finché
        // Luca non dà il via scritto (decisione dell'11/12/2026): servono SAAS_DOMAIN_CNAME=true e il nome di destinazione.
        'cname' => (bool) env('SAAS_DOMAIN_CNAME', false),
        'cname_target' => (string) env('SAAS_DOMAIN_CNAME_TARGET', ''),
        // Registrar consigliati ai clienti (nome, link, prezzi: Gestisci SaaS → Impostazioni). SPENTO finché Luca non dà il
        // via scritto e non ci sono le iscrizioni ai programmi di affiliazione. Uno senza prezzo di rinnovo non si mostra mai.
        'registrars_enabled' => (bool) env('SAAS_DOMAIN_REGISTRARS', false),
        'registrars' => [],
    ],

    // API firmate (portale e staff): il limite scatta dopo il controllo della firma, con due secchi per indirizzo e per
    // ambito. Richieste con firma valida: `valid_per_minute`; firma assente o non valida: `invalid_per_minute`, oltre
    // il quale rispondono 429 senza altro lavoro. I due secchi non si toccano.
    'signed_api' => [
        'valid_per_minute' => (int) env('SAAS_SIGNED_API_VALID_PER_MINUTE', 120),
        'invalid_per_minute' => (int) env('SAAS_SIGNED_API_INVALID_PER_MINUTE', 10),
    ],

    // Dump orari cifrati (docs/RILASCIO.md). Sul server solo la chiave pubblica; la coppia completa solo dove si fa
    // la prova di ripristino (staging).
    'backup' => [
        'public_key' => env('SAAS_BACKUP_PUBLIC_KEY'),
        'secret_key' => env('SAAS_BACKUP_SECRET_KEY'),
        'pg_dump' => env('SAAS_PG_DUMP', 'pg_dump'),
        'pg_restore' => env('SAAS_PG_RESTORE', 'pg_restore'),
        // Compressione del dump (H35): zstd è molto più leggero di gzip per il processore. Con «gzip:6» si torna al
        // vecchio comportamento se il pg_dump del server non è compilato con zstd.
        'compression' => env('SAAS_BACKUP_COMPRESSION', 'zstd:3'),
        // Dump a priorità bassa (nice e ionice, se il server li ammette).
        'low_priority' => (bool) env('SAAS_BACKUP_LOW_PRIORITY', true),
        // Sotto questo numero di righe stimato dalle statistiche la tabella si conta davvero; sopra si usa la stima.
        'exact_rows_below' => (int) env('SAAS_BACKUP_EXACT_ROWS_BELOW', 50000),
        // Copia esterna dei dump su SFTP (4/12/2026): destinazione e «attiva» dal pannello (Impostazioni → Copia
        // esterna). L'invio parte solo con questo interruttore acceso, spento di partenza: si accende in produzione solo
        // con il sì scritto del titolare.
        'external' => [
            'enabled' => (bool) env('SAAS_BACKUP_EXTERNAL', false),
            'active' => false, // dal pannello, vedi PlatformConfig
        ],
    ],

];
