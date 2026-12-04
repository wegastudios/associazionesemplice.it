# Sospensione dei soci (4/12/2026)

Decisione del titolare (S1 e S2, 4/12/2026). Tutto spento di partenza: interruttore `SAAS_MEMBER_SUSPENSION`
(funzione `member_suspension`). La parte contabile è **DA FAR CONTROLLARE AI CONSULENTI**.

## Regola
Vale per i soci (non fondatori, non ospiti) che hanno avuto almeno una tessera. **L** è l'ultimo anno fiscale con la tessera valida.

1. **Anno L+1, in attesa di rinnovo.** Il socio non ha la tessera L+1.
   - Senza presenze a lezione in L+1: decade ed è **sospeso da solo alla fine di L+1**.
   - Con presenze in L+1: deve la quota L+1. A fine anno la segreteria può registrare il credito (partita doppia, «Quote dei soci ancora da incassare») e il socio resta in attesa anche in L+2.
2. **Anno L+2.** Se la tessera L+1 non è pagata alla fine di L+2, il socio è sospeso. Con la Contabilità avanzata il credito della quota L+1 si chiude contro **sopravvenienze passive / perdite su crediti** (RG.A.C7).
3. **Data.** Sospensione e perdita hanno la data dell'ultimo giorno dell'anno in attesa: per competenza la perdita è di quell'anno (OIC 15). Il controllo gira ogni notte e agisce una volta per anno, a anno finito; di solito quell'anno è ancora aperto. Se fosse già chiuso, la scrittura va nel primo anno aperto, al primo giorno, come rettifica «di competenza dell'anno N» (risposta Q-B). L'anno chiuso non si tocca.
4. **Pagare dopo.** Il socio non torna attivo da solo: si riattiva a mano. Se poi paga la quota L+1, in partita doppia l'incasso va a **sopravvenienze attive** (RG.A.R10) invece che a ricavo delle quote. Il rendiconto per cassa non cambia.
5. **Sospeso vuol dire**, come nel plugin: niente rinnovo/incasso della quota, iscrizioni ai corsi, prenotazioni di lezioni e di risorse finché non è riattivato. Resta nel libro soci.

## Nel gestionale
- Scheda del socio, scheda «Altro»: **Sospendi** e **Riattiva** (registro `person.suspended`, `person.reactivated`). Chi è uscito non si riattiva.
- Comando notturno `saas:members:auto-suspend` (05:13), solo dove la funzione è accesa: registro `person.suspended_auto`, evento `MemberSuspended` che chiude il credito.
- Il pulsante manuale del plugin «tessera scaduta da oltre N mesi» non c'è (S2).

## Attenzione alla prima accensione
Il primo giro sospende **tutti** i soci rimasti senza tessera da più anni (ultima tessera L ≤ anno appena finito − 2), con data fine dell'anno appena finito. Prima di accendere, controllare l'elenco con l'associazione.

## Domande per i consulenti
- Data della perdita sul credito: ultimo giorno dell'anno in attesa (svalutazione di fine anno, OIC 15)?
- Pagamento dopo la sospensione come sopravvenienza attiva?
