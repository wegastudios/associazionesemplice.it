=== Associazione Semplice ===
Contributors: wegastudios
Tags: association, members, nonprofit, events, accounting
Requires at least: 6.0
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 1.3.48
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Member register, membership cards, events, courses and a cash book for small Italian non-profit associations (APS, ETS and the third sector).

== Description ==

**Associazione Semplice** keeps members, activities and accounts in order, right from your association's WordPress site: no external software and no subscription. It is built for **small Italian associations** (APS, ETS, ASD and other third-sector entities) and follows Italian rules: member register, fiscal years, privacy.

Optional features are off at first. A **guided setup** asks a few questions and turns on only what is needed: nothing complicated to configure and nothing to learn before you start.

👉 **[Try the live demo](https://associazionesemplice.it/prova)**: a real WordPress site with made-up data, where you can click and type without breaking anything.

A one-and-a-half-minute tour (in Italian, like the plugin):

https://www.youtube.com/watch?v=P8yHwfwaIGo

**Please note:** the plugin is made for Italian associations and Italian third-sector rules, so its interface and texts are in Italian. An English text pack is included in the Pro add-on and can be chosen in the settings. The plugin does not use the WordPress translation files.

= What you can do, for free =

* **A member register in order**: records of members and guests, progressive numbering, terminations, a member register per fiscal year with PDF and CSV, members that are organisations, minors with parents or guardians, import from CSV or Excel files, export.
* **Membership cards with QR code**: digital and printable cards with your colours and logo. The code is checked live and can be regenerated if a phone is lost.
* **Courses and events**: registrations, limited seats with a waiting list, single or recurring events, tickets with QR code, participant lists, an internal calendar and publishing to Google Calendar, Apple and Outlook.
* **Public event pages**: a page for every event or course, a card list, a monthly calendar, structured data for Google. People can book from your site even **without being members**, with email confirmation.
* **Cash book**: income and expenses in a single cash account, expenses with receipts and invoices attached, advances and discounts, export. **Fiscal years** with tracked closing and reopening.
* **Members' area** on your site: card, notices, rules to accept, events and courses, profile. Members can book for several people in one form: themselves, guests, minors and other members. Added with blocks, shortcodes and Elementor widgets. Members do not need a WordPress user.
* **Roles and permissions**: president, vice president, treasurer, councillors, secretariat and employees, each with the permissions of only the areas they need.
* **Registers and privacy**: minutes book, privacy notice, consents, anonymisation and download of a member's personal data.
* **Donations with PayPal**: a form that takes the donor to PayPal's own donation page, and a donation invitation to show where it is needed.
* **Backup**: download all your data whenever you like, or reset them to start over.
* Works with **WP All Import** and **Elementor** if you use them.

= Built to be safe =

Members' data is personal data: the plugin is written with this in mind.

* **Your data stays on your site.** By default the copy of the plugin on WordPress.org contacts no external service and sends no member or association data. Emails are sent by your own site's mail setup; the only optional features that involve third parties are listed under "External services".
* **Permissions by area.** Only the administrator sees everything; the others see only the areas they are given. A separate permission ("View confidential data and export") protects tax codes, notes and exports.
* **Protected member sign-in.** Link or password, with per-member rate limits on requests, cancellations, profile changes and receipts. Suspended members and former members cannot sign in.
* **Verified membership applications.** An application sent from the site reaches the secretariat only after the applicant confirms by email; applications never confirmed are deleted after 30 days.
* **Checked input.** Submitted data is validated and sanitised, text shown is escaped, and actions are protected by permission checks and security tokens (nonces).
* **Closed fiscal years cannot be changed.** Closings and reopenings leave a permanent trace.
* **Safer cards.** The QR code can be regenerated in one click; the old one stops working at once.
* **Privacy by design.** Privacy notice, recorded consents, anonymisation and download of personal data.

= Want more? Associazione Semplice Pro =

The free plugin is complete for managing members, activities and the cash book, and stays free for ever. When you need online payments or accounting, add **Associazione Semplice Pro**, a separate plugin with a licence per domain (**Pro Contabile** and **Pro Fiscale** plans):

* **Online payments**: Stripe, PayPal, SumUp, Satispay and WooCommerce, with refunds and a guided setup.
* **Several member levels**, family units, membership fee by instalments.
* **Several accounts, set-aside funds and management reports.**
* **PDF receipts** numbered per fiscal year, and an annual statement.
* **Messages to members**: email, text messages, newsletters (Brevo, Mailchimp, MailPoet).
* **Installable app** for the phone, with notifications, and cards in Apple Wallet and Google Wallet.
* **Bookable resources**: courts, rooms, parking spaces, lockers and boat berths.
* **Insurance and attendance registers**, customisable texts and more languages.
* With **Pro Fiscale** also **VAT, the "5 per mille" tax allocation and a cash-basis statement**.

[Compare the plans, feature by feature](https://associazionesemplice.it/confronto) · [Prices](https://associazionesemplice.it/prezzi) · [Free licence](https://associazionesemplice.it/free)

= Help and resources =

* [Features of the plugin](https://associazionesemplice.it/funzioni)
* [Try the demo](https://associazionesemplice.it/prova)
* [Frequently asked questions](https://associazionesemplice.it/domande)
* [Support and guides](https://supporto.associazionesemplice.it)
* [All versions](https://associazionesemplice.it/wordpress/changelog)

== External services ==

The plugin works fully on its own and contacts no external service by default. The optional features that involve a third party are described below.

= PayPal donations (optional) =
If you turn on donations, your website shows a form whose button opens PayPal's donation page (www.paypal.com/donate) in the visitor's browser, with the PayPal account, the purpose and the chosen amount you set. Nothing is sent from your server to PayPal. Terms: https://www.paypal.com/legalhub - Privacy: https://www.paypal.com/privacy

= Google Places search (optional) =
If you turn on place search and enter your own Google Maps API key, the "Location" fields of courses and events in the administration screens load Google's script (maps.googleapis.com) and show place suggestions while you type. The text typed in the field is sent to Google from the administrator's browser; no member data is sent. Off by default. Terms: https://cloud.google.com/maps-platform/terms - Privacy: https://policies.google.com/privacy

== Installation ==

1. Upload the `associazionesemplice` folder to `/wp-content/plugins/`, or install the plugin from the Plugins screen.
2. Activate it from the Plugins screen.
3. Follow the guided setup that opens on first activation (it can be started again from the Tools menu).

== Frequently Asked Questions ==

= Is the plugin only in Italian? =
Yes: it is made for Italian associations and Italian third-sector rules, so its interface and texts are in Italian. An English text pack can be chosen in the settings (included in the Pro add-on). The plugin does not use the WordPress translation files.

= What happens to the data if I delete the plugin? =
By default it stays. In the settings you can choose to delete it permanently when the plugin is deleted.

= Can I import my existing member list? =
Yes, from a CSV or Excel file, with a preview before confirming.

= Where do the donations go? =
Straight to the PayPal account you enter in the settings. They are recorded in the cash book by hand.

= Do members need a WordPress user? =
No. Members sign in to the members' area with email and password, or with a link sent by email.

= What data does the plugin send to external services? =
None by default in the copy on WordPress.org. The only optional features that involve third parties (PayPal, Google place search) are off at first and described in the "External services" section.

= What is the difference with the Pro version? =
The free plugin is complete for members, activities and the cash book. Pro adds online payments, several accounts and funds, receipts, messages to members, app and wallet cards, bookable resources and, with Pro Fiscale, VAT and the "5 per mille". The [full comparison](https://associazionesemplice.it/confronto) is on our website.

= Where can I get help? =
On the [support site](https://supporto.associazionesemplice.it) you find guides and can open a request.

== Screenshots ==

1. The plugin's dashboard: payments to collect and things to do.
2. Members and guests, with search, member type and card status.
3. A member's record: members' area access, card and enrolment, member register.
4. Courses and events: registrations, seats and the accounts of each activity.
5. The cash book, with income and expenses in a single cash account.
6. The public event and course pages on your site.

== Credits ==

The interface uses the Montserrat typeface (SIL Open Font License 1.1, copy in `assets/fonts/OFL.txt`) and icons from Lucide (ISC license, https://lucide.dev), both bundled with the plugin; nothing is loaded from external servers.

The front-end style sheet and script (`assets/frontend.css` and `assets/frontend.js`) are shipped minified to load faster. The readable sources are in the public repository: https://github.com/wegastudios/associazionesemplice.it (folder `wordpress/associazionesemplice/assets`); the minification step is `wordpress/build.sh` with `wordpress/minify-assets.pl`.

== Changelog ==

= 1.3.48 =
* Altro: aggiunto ciò che serve ai nuovi dettagli dei fondi di Associazione Semplice Pro 1.3.31.
Changelog di tutte le versioni: https://associazionesemplice.it/wordpress/changelog

= 1.3.47 =
* Nuovo: nel riepilogo di corsi ed eventi, sotto «Ancora da incassare», si apre l'elenco di chi deve ancora pagare, con i mesi o le date e l'importo di ciascuno.
Changelog di tutte le versioni: https://associazionesemplice.it/wordpress/changelog

= 1.3.46 =
* Nuovo: un conto sotto zero non blocca più nulla: dopo il salvataggio compare un avviso con l'importo e in Bacheca resta una voce finché il conto non torna a zero o sopra.
Changelog di tutte le versioni: https://associazionesemplice.it/wordpress/changelog

= 1.3.45 =
* Altro: cancellando un'iscrizione o eliminando un corso prima della prima lezione del mese, una lezione annullata già restituita non si restituisce una seconda volta.
Changelog di tutte le versioni: https://associazionesemplice.it/wordpress/changelog

= 1.3.44 =
* Sicurezza: «Elimina persona» cancella davvero i dati personali (nome, contatti, codice fiscale, indirizzo, note, accessi); i movimenti restano, e negli anni aperti il nome sparisce da tutte le descrizioni, anche dei movimenti intestati ad altri. Non si elimina chi ha una carica, ospiti, un corso aperto, beni in prestito o prenotazioni future: il pannello dice cosa sistemare. Le persone eliminate con le versioni precedenti si anonimizzano da sole, un po' ogni notte.
* Sicurezza: «Togli» un allegato di prima nota cancella davvero il file e il suo nome; resta la traccia. Anche gli allegati tolti in passato si ripuliscono da soli.
* Altro: restituire una quota o un contributo già incassato è uno storno dell'entrata. In prima nota l'uscita va sulla stessa voce dell'incasso, con «Storno»; nel rendiconto la voce compare al netto. Le restituzioni già registrate negli anni aperti si spostano da sole; gli anni chiusi non cambiano.
* Altro: l'iscrizione di un non socio non pagata nel termine libera il posto anche se la prima lezione del mese non è ancora tenuta.
Da fare dopo l'aggiornamento:
* Se usi il Pro, aggiorna anche quello.
Changelog di tutte le versioni: https://associazionesemplice.it/wordpress/changelog

= 1.3.43 =
* Altro: eliminando un corso con «Annulla gli incassi», gli importi a favore (lezioni pagate e non tenute, comprese quelle annullate) si restituiscono come con «Restituisci».
* Altro: nella cassa per più persone dell'area soci, un corso a lezioni lasciato senza importo propone il dovuto del mese (al netto delle lezioni annullate e di quanto già versato), non il prezzo di una lezione.
* Altro: eliminando un corso, l'email agli iscritti dice «Corso annullato» e «il corso … è stato annullato».
* Ottimizzazione: nel pannello da telefono la scheda della persona e le impostazioni delle comunicazioni non scorrono più di lato.
Da fare dopo l'aggiornamento:
* Se usi il Pro, aggiorna anche quello.
Changelog di tutte le versioni: https://associazionesemplice.it/wordpress/changelog

= 1.3.42 =
* Sicurezza: verifica in due passaggi, spenta di partenza: ognuno la accende per sé con un'app di codici e riceve 10 codici di riserva. Vale per i soci nell'area soci e per gli utenti WordPress (amministratori, segreteria, dipendenti). Con la verifica accesa, password per le applicazioni e XML-RPC sono rifiutate.
* Sicurezza: in Limiti e soglie l'associazione può richiederla, con due scelte separate: dipendenti e segreteria, soci. Chi non l'ha accesa la attiva al primo ingresso. L'amministratore la spegne dalla scheda della persona; il socio può spegnerla anche con un codice di riserva o con un link via email.
* Nuovo: la prova gratuita di chi non è socio si registra solo dopo la presa visione dell'avviso «Chi non è socio non è coperto dall'assicurazione dell'associazione» (per un minore la dà chi ne è responsabile).
* Nuovo: l'importo a favore di una lezione annullata scade anche per chi non è socio, l'ultimo giorno dell'anno fiscale della lezione, con un avviso prima; per i soci nulla cambia.
* Altro: chi prenota o iscrive un altro socio vede nome e cognome della persona nel riepilogo e nelle email, dopo la conferma (le ricevute restano con il numero di tessera). Se la segreteria cede il posto a un'altra persona, il pagante resta lo stesso.
* Altro: nei movimenti del fondo la quota tolta si chiama «Annullo dell'accantonamento».
Da fare dopo l'aggiornamento:
* Se usi il Pro, aggiorna anche quello.
* Se vuoi la verifica in due passaggi per tutti, attivala in Limiti e soglie (prima accendila sul tuo utente e conserva i codici di riserva).
Changelog di tutte le versioni: https://associazionesemplice.it/wordpress/changelog


Le versioni precedenti sono nel file CHANGELOG.md del plugin.
