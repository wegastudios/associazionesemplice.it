# Ticket aperti dal gestionale

Il gestionale (SaaS) apre un ticket sul sito di supporto, per esempio quando un ente invia un modulo script da far approvare allo staff, e lo chiude quando lo staff decide.

## Configurazione

`SUPPORT_SAAS_TICKETS_SECRET` nel `.env` del sito di supporto e nello stesso modo nel gestionale: almeno 32 caratteri, mai nel codice né in chat. Per generarlo: `openssl rand -hex 32`. Vuoto = funzione spenta (risposta 404).

## Firma

Ogni richiesta porta `X-Timestamp` (secondi unix, scarto massimo 5 minuti) e `X-Signature`, esadecimale:

    HMAC-SHA256(segreto, timestamp "\n" METODO "\n" percorso "\n" sha256(corpo))

Il percorso è quello dell'URL senza dominio né query, per esempio `/api/v1/saas/tickets`. Il corpo è JSON.

## Apertura: `POST /api/v1/saas/tickets`

Campi: `request_uuid` (uuid, scelto dal gestionale), `entity` (nome dell'ente), `entity_email` (facoltativo), `subject`, `body` (almeno 10 caratteri), `priority` (3 Alta di partenza, oppure 4), `module_id`, `staff_url` (https), `topic` (nome di un argomento, facoltativo).

Risposta `201` se nuovo, `200` se esiste già un ticket con lo stesso `request_uuid` (nessun doppione): `{"data": {"request_uuid", "id", "status", "priority"}}`. `id` è l'id dell'hub, vuoto finché l'hub non risponde (poi si registra da solo). Se l'hub non consente il livello, il ticket scende al livello consentito più vicino.

Riferimento e link di revisione vanno in fondo al testo del primo messaggio e in `portal_context.saas`. Il cliente del ticket è l'ente e non riceve email di conferma; lo staff riceve l'avviso come per ogni ticket (e l'hub per i livelli 3 e 4).

## Chiusura: `PATCH /api/v1/saas/tickets/{request_uuid}`

Campi: `status` (`solved` o `closed`), `note` (facoltativa, diventa nota interna). Solo i ticket aperti da questo canale. `503` se l'hub non risponde: si può riprovare.

## Errori

`401 UNAUTHENTICATED` firma o orario non validi, `404` funzione spenta o ticket sconosciuto, `422` campi non validi.
