# AI nel gestionale

Livello AI condiviso, modulo `Ai`. Decisioni del titolare del 3/12/2026, riferite dall'Audit.

## Regole

- **Oggi solo con la chiave dell'associazione (BYOK).**
  - Pacchetto `ai_byok`: gratuito, per tutti, nascosto nel catalogo finché le funzioni non sono complete.
  - Interruttore `SAAS_AI_BYOK`, spento di partenza.
- **Fornitore nostro: deciso più avanti.** Crediti, ricariche `ai`, voce a pagamento e chiave nel KeyVault sono rimandati.
  - Il punto d'innesto è un'altra implementazione di `Ai\Contracts\TextGeneration`.
- **Chiave dell'associazione:** una sola, per tutte le funzioni AI.
  - Sta in `app.ai_keys`, cifrata con la chiave dell'associazione e legata alla riga.
  - Non torna mai al browser.
  - La gestisce chi ha `org.settings`, dalla pagina `/gestionale/ai`. Salvarla e toglierla chiedono la password (scelta del titolare del 3/12/2026), e il registro scrive fornitore e modello, mai la chiave.
  - I parametri con la chiave hanno `#[SensitiveParameter]`; con la validazione fallita la chiave non resta nella sessione (`dontFlash` in `bootstrap/app.php`).
- **Fornitori:** Anthropic, OpenAI, Gemini, Mistral (`Ai\Vendors\Providers`).
  - I messaggi d'errore non riportano mai la chiave né il corpo della risposta del fornitore.
- **Tetto tecnico antiabuso per scopo, al mese** (`saas.ai.caps`):
  - `site` 50, `data_question` 200, `image` 30;
  - si azzera ogni mese e non si paga;
  - il conteggio è atomico;
  - una richiesta fallita non conta;
  - se chi chiama annulla la sua transazione, il conteggio si annulla con lei.

## Contratti

`Ai\Contracts\TextGeneration`:
- `available()`: c'è un fornitore utilizzabile;
- `complete($purpose, $system, $user, $json)`: chiama il fornitore. In caso di problema lancia `AiError`, con un messaggio leggibile.

Ogni scopo nuovo va in `TextGeneration::PURPOSES` e in `saas.ai.caps`.

## Chi lo usa

- **Sito** (`site`): `ByokSiteWriter` scrive la specifica del sito, che passa comunque dal validatore. Le rigenerazioni incluse nel Sito restano del Sito (`AiQuota`).
- **Domande sui dati** (`data_question`, funzione `ai_questions`, interruttore `SAAS_AI_QUESTIONS` spento): vedi sotto.
- **Immagini e loghi** (`image`, Sito): vedi in fondo.

## Domande sui dati

Pagina `/gestionale/domande-sui-dati`, voce «Domande sui dati» in «Cassa e conti».

- **Cosa riceve l'AI:** solo la domanda e il catalogo delle metriche che l'operatore può usare, mai i dati. Risponde con un JSON: metrica e parametri (`years`, `year`, `date`, `kind`, `aggregate`).
- **Validazione dei parametri:**
  - anni tra il 2000 e l'anno dopo quello in corso, al massimo 10; se mancano, gli ultimi 5;
  - date non nel futuro;
  - `kind` solo tra i valori ammessi.
- **Metrica sconosciuta o fuori permesso:** non si esegue.
- **Chi esegue:** la metrica la esegue il gestionale, dentro l'associazione (RLS), e restituisce solo totali (`MetricTable`).
- **Chi scrive i numeri:** il gestionale. Anche somma, media e variazione le calcola il gestionale.
- **Suddivisioni di persone** (`people`): i valori da 1 a 4 diventano «meno di 5», e non si calcolano totali.
- **Metriche:** ogni modulo dichiara le sue in una `MetricSource` (tag `MetricSource::TAG`), con il permesso e l'eventuale funzione.
  - Soci: `members.active`, `members.new`, `members.by_type`.
  - Contabilità: `ledger.totals`, `ledger.monthly`, `ledger.by_category`, `statement.sections`, `accounts.balances`, `ledger.membership_fees`, `ledger.donations`, `activities.results`, `budget.compare` (solo con il preventivo).
  - Attività: `activities.count`, `activities.participants`.
- **Cronologia:**
  - `app.ai_questions`, con la domanda cifrata;
  - la vede e la cancella solo chi l'ha fatta;
  - si cancella dopo `saas.ai_questions.keep_days` giorni (90, provvisorio), con `saas:ai:purge-questions` ogni notte.
- **Registro:** metrica e aggregazione, mai il testo della domanda.

## Privacy

- Con la chiave propria il fornitore lo sceglie e lo contratta l'associazione: noi trasmettiamo su sua istruzione.
- Il testo per l'Allegato A è in bozza presso l'Audit.

## Modelli: lista mista

- **Lista breve consigliata** (3-4 modelli per fornitore): sta solo in `config/ai_models.php`, `recommended`. I nomi cambiano spesso: si aggiornano lì, senza rilasciare codice. Nessun prezzo.
- **«Altri modelli»**: l'elenco preso dal fornitore con la chiave dell'associazione (`AiProvider::listModels()`), preso alla prova di collegamento (e al salvataggio, se il modello scelto non è in lista breve), messo in cache per chiave (`cache_hours`) e mostrato sotto la lista breve.
- **Filtro** dei modelli non adatti ai testi (immagini, audio, embedding, moderazione, in dismissione): una sola regola, `ModelCatalog::usable()`, con le espressioni in `config/ai_models.php`, `exclude`.
- **Se la chiamata fallisce o il formato cambia** non si ferma nulla: resta la lista breve (o l'ultimo elenco in cache).

## Immagini e loghi

- Contratto `Ai\Contracts\ImageGeneration` (`available()`, `generate($prompt)`): restituisce un `GeneratedImage` (byte e tipo). **Non salva nulla**: chi chiama (il Sito) la elabora (formato, EXIF) e la salva nello spazio dell'associazione. Prima di consegnarla si controlla `StorageQuota::assertRoom`.
- Solo OpenAI e Gemini (`config/ai_models.php`, `image`); con gli altri fornitori risulta «non disponibile per le immagini».
- Scopo `image`, tetto tecnico 30 al mese (`saas.ai.caps.image`), restituito se il fornitore sbaglia o l'immagine non è valida (controllo sul contenuto, tipo png/jpeg/webp, al massimo 10 MB).
- I tetti per scopo stanno in `Ai\Services\AiCaps`, usato da testo e immagini.
