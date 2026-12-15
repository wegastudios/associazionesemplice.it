## Quota associativa con la domanda di adesione (come nel plugin)

Spenta di partenza (impostazione «Chi fa domanda può pagare subito la quota online» in Domande online).

- La ricevuta della domanda, se l'opzione è accesa, i pagamenti online sono pronti e la quota è > 0, porta un link firmato (14 giorni) per pagare.
- Pagina pubblica `/adesione/{indirizzo}/quota/{link}` con esito e annullamento; pagamento trattenuto («held») finché la segreteria decide.
- Domanda accolta: la quota entra in prima nota sulla scheda nuova (ricevuta, tessera). Respinta: il pagamento passa «da controllare», da restituire dai Pagamenti online (avviso a chi ha fatto domanda).
- Pagamenti con domanda non accolta o importo diverso restano da controllare, mai in prima nota.
- La segreteria vede la quota già pagata nella scheda della domanda.

**Migrazione (unica):** `2027_03_12_000100_application_payments.php` — `online_payments.person_id` nullable, nuova colonna `application_id`, stato `held`.

Impila su #1973 (commissione): va unita dopo.

🤖 Generated with [Claude Code](https://claude.com/claude-code)
