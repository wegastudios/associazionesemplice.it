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
  - La gestisce chi ha `org.settings`, dalla pagina `/gestionale/ai`.
- **Fornitori:** Anthropic, OpenAI, Gemini, Mistral (`Ai\Vendors\Providers`).
  - I messaggi d'errore non riportano mai la chiave né il corpo della risposta del fornitore.
- **Tetto tecnico antiabuso per scopo, al mese** (`saas.ai.caps`):
  - `site` 50, `data_question` 200;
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
- **In arrivo:**
  - domande sui dati (`data_question`): catalogo di metriche, niente SQL, niente righe, numeri stampati dal gestionale, conteggi di persone sotto 5 mostrati come «meno di 5»;
  - immagini e loghi (Sito).

## Privacy

- Con la chiave propria il fornitore lo sceglie e lo contratta l'associazione: noi trasmettiamo su sua istruzione.
- Il testo per l'Allegato A è in bozza presso l'Audit.
