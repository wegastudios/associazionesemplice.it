=== Associazione Semplice Pro ===
Contributors: wegastudios
Requires at least: 6.0
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.5.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Advanced features for Associazione Semplice: online payments, accounts and funds, accounting and reports, insurance and attendance registers, mass communications, app and wallet cards.

== Description ==

Associazione Semplice Pro adds the advanced features to Associazione Semplice (required):

* Online payments (Stripe, PayPal, SumUp, Satispay)
* Several accounts and funds, accounting and reports, VAT
* Insurance and attendance registers
* Mass emails, installable app with notifications
* Apple and Google Wallet cards, PDF receipts
* Several member levels
* Every text and language can be customised

== External services ==

With a license key entered in Associazione Semplice Pro, once a day (and when you save the key or press "Check now") the plugin sends the key and your site's domain name to the Associazione Semplice website (https://associazionesemplice.it) to confirm that the key is valid for that domain and to receive the plan and its expiry date. No member data, no content and no other information is sent. The same website is asked for new versions of the plugin and, when you update, for the update package (this can be turned off in Settings → Limits and thresholds). Online payments and the other services below are used only if you set them up in Associazione Semplice Pro, each with your own account and key. Nothing is sent to them until you do.

= Online payments: Stripe, PayPal, SumUp, Satispay (optional) =
When someone pays online, the plugin asks the provider you chose (Stripe: api.stripe.com; PayPal: api-m.paypal.com; SumUp: api.sumup.com; Satispay: authservices.satispay.com) to create the payment. It sends the amount, the currency, a short description of what is paid, the internal payment reference and the address of your site to return to. Later it asks the provider whether the payment went through and, if you refund, it sends the refund request. The payer is sent to the provider's own payment page: card and account details are entered there and never reach your site. Your own API keys (stored encrypted) authenticate the requests. Stripe also calls your site back (webhook) to confirm the payment. Terms and privacy: Stripe https://stripe.com/legal - https://stripe.com/privacy; PayPal https://www.paypal.com/legalhub - https://www.paypal.com/privacy; SumUp https://www.sumup.com/legal/ - https://www.sumup.com/privacy/; Satispay https://www.satispay.com/en-it/legal/ - https://www.satispay.com/en-it/privacy-policy/

= Newsletter: Brevo, Mailchimp (optional) =
If you choose one of them and enter its API key, the plugin adds or updates a contact in your list when a member agrees to receive the newsletter, and removes it or marks it as unsubscribed when the consent is withdrawn. It sends the member's email address, first name and surname, and the list chosen. The messages themselves are sent by the provider. Brevo (api.brevo.com): https://www.brevo.com/legal/termsofuse/ - https://www.brevo.com/legal/privacypolicy/. Mailchimp (the server of your account, for example us21.api.mailchimp.com): https://mailchimp.com/legal/terms/ - https://mailchimp.com/legal/privacy/

= Text messages: Twilio, Brevo (optional) =
If you choose one of them and enter its credentials, when the secretariat sends a text message the plugin sends the recipient's mobile number, the text of the message and the sender name or number. Twilio (api.twilio.com): https://www.twilio.com/en-us/legal/tos - https://www.twilio.com/en-us/legal/privacy. Brevo (api.brevo.com): https://www.brevo.com/legal/termsofuse/ - https://www.brevo.com/legal/privacypolicy/

= App notifications (push) (optional) =
If a member installs the app and allows notifications, the browser gives the site an address on the push service of the browser's maker. When you send a notification, the plugin sends it, encrypted, to that address: the service therefore receives the message (readable only by the member's device), the device address and the IP address of your server. Depending on the browser the service is Google (googleapis.com), Mozilla (push.services.mozilla.com), Apple (push.apple.com) or Microsoft (notify.windows.com); the plugin refuses any other address. Terms and privacy: Google https://policies.google.com/terms - https://policies.google.com/privacy; Mozilla https://www.mozilla.org/about/legal/terms/mozilla/ - https://www.mozilla.org/en-US/privacy/; Apple https://www.apple.com/legal/internet-services/terms/site.html - https://www.apple.com/legal/privacy/; Microsoft https://www.microsoft.com/servicesagreement - https://privacy.microsoft.com/privacystatement

= Wallet cards: Apple Wallet, Google Wallet (optional) =
The Apple Wallet pass is built on your server and downloaded by the member: the plugin sends nothing to Apple. For Google Wallet, the plugin signs the card data (association name, member name, membership type and number, expiry) on your server with your own Google service account and gives the member a link to pay.google.com; the data reach Google only when the member opens that link. Terms and privacy: Google Wallet https://pay.google.com/about/terms/ - https://policies.google.com/privacy; Apple https://www.apple.com/legal/internet-services/terms/site.html - https://www.apple.com/legal/privacy/

== Third-party data ==

The plugin includes a copy of the Public Suffix List (https://publicsuffix.org, Mozilla Public License 2.0) to tell which domain a license covers.

== Changelog ==

= 1.5.0 =
* Nuovo: partita doppia con libro giornale, ratei e risconti, beni e ammortamenti, stato patrimoniale e rendiconto gestionale (spenta di partenza, da far controllare al commercialista).
* Nuovo: registri IVA, regime L. 398/1991, relazione di missione e trasparenza dei contributi pubblici (spenti di partenza, da far controllare al commercialista).
* Nuovo: IVA detraibile in parte e reverse charge nelle spese (spenti di partenza, da far controllare al commercialista).
* Nuovo: lavoro sportivo e rimborsi forfettari ai volontari sportivi (spenti di partenza, da far controllare al consulente).
* Nuovo: regole fiscali impostabili dall'associazione.
* Nuovo: date di trasmissione e pubblicazione del rendiconto del 5 per mille.
* Nuovo: domande sui dati con l'AI, con la chiave dell'associazione (spente di partenza).
* Nuovo: pulizia manuale dei certificati medici e dei destinatari delle comunicazioni, con durate impostabili.
* Altro: cancellazione automatica dei certificati medici legata alla chiusura dell'anno fiscale.
* Altro: correzione di bug.
Changelog di tutte le versioni: https://associazionesemplice.it/wordpress/changelog

= 1.4.0 =
* Prima versione.
Changelog di tutte le versioni: https://associazionesemplice.it/wordpress/changelog
