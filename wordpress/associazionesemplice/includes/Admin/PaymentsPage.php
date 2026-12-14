<?php
namespace AssociazioneSemplice\Admin;

use AssociazioneSemplice\Bank;
use AssociazioneSemplice\Iban;
use AssociazioneSemplice\Money;
use AssociazioneSemplice\PaymentConfig;
use AssociazioneSemplice\PaymentService;
use AssociazioneSemplice\Texts;
use AssociazioneSemplice\PaymentItems;
use AssociazioneSemplice\Plugin;
use AssociazioneSemplice\SatispayRules;
use AssociazioneSemplice\Settings;

defined( 'ABSPATH' ) || exit;

/** Elenco dei pagamenti online (Stripe / PayPal / negozio) con il loro stato e quelli da controllare; impostazioni dei pagamenti e del bonifico. */
final class PaymentsPage {

	const STATUS = array(
		'paid' => 'Pagato', 'pending' => 'In attesa di conferma', 'created' => 'Avviato', 'processing' => 'In registrazione',
		'cancelled' => 'Annullato dal socio', 'failed' => 'Non riuscito', 'expired' => 'Scaduto',
	);

	/** Righe di personalizzazione di un metodo di pagamento: dicitura del pulsante e nota sotto il pulsante. */
	private static function label_rows( string $gateway, string $name, array $s, string $class, string $hint ): string {
		return '<tr class="' . esc_attr( $class ) . '"><th>' . esc_html( $name ) . ' — pulsante</th><td><input type="text" name="pay_label_' . esc_attr( $gateway ) . '" value="' . esc_attr( (string) $s[ 'pay_label_' . $gateway ] ) . '" class="regular-text" maxlength="60" placeholder="' . esc_attr( PaymentConfig::default_labels()[ $gateway ] ) . '"> '
			. '<p class="description">La scritta del pulsante che vedono i soci. Vuoto = «' . esc_html( PaymentConfig::default_labels()[ $gateway ] ) . '».' . ( '' !== $hint ? ' ' . esc_html( $hint ) : '' ) . '</p></td></tr>'
			. '<tr class="' . esc_attr( $class ) . '"><th>' . esc_html( $name ) . ' — nota</th><td><input type="text" name="pay_note_' . esc_attr( $gateway ) . '" value="' . esc_attr( (string) $s[ 'pay_note_' . $gateway ] ) . '" class="large-text" maxlength="300" placeholder="' . esc_attr( PaymentConfig::note( $gateway ) ) . '">'
			. '<p class="description">La frase sotto il pulsante. Vuoto = la frase standard.</p></td></tr>';
	}

	/** Costi di incasso di un metodo: commissione fissa e/o percentuale, e se ribaltarla sull'operazione (spento di default). */
	private static function fee_rows( string $gateway, string $name, array $s, string $class ): string {
		$fixed = (int) ( $s[ 'pay_fee_fixed_' . $gateway ] ?? 0 );
		$pct   = (int) ( $s[ 'pay_fee_pct_' . $gateway ] ?? 0 );
		return '<tr class="' . esc_attr( $class ) . '"><th>' . esc_html( $name ) . ' — commissioni</th><td>'
			. 'fissa <input type="text" name="pay_fee_fixed_' . esc_attr( $gateway ) . '" value="' . esc_attr( $fixed > 0 ? Money::plain( $fixed ) : '' ) . '" size="5" inputmode="decimal" placeholder="0,25"> € '
			. '+ <input type="text" name="pay_fee_pct_' . esc_attr( $gateway ) . '" value="' . esc_attr( $pct > 0 ? rtrim( rtrim( number_format( $pct / 100, 2, ',', '' ), '0' ), ',' ) : '' ) . '" size="4" inputmode="decimal" placeholder="1,5"> % per ogni pagamento'
			. '<p class="description">Quanto ti costa incassare con questo metodo. I valori di partenza sono le tariffe standard pubblicate dal gestore (carte europee standard per Stripe, vendite nazionali per PayPal, pagamenti online per SumUp): confrontali con il tuo contratto. Svuota i campi se non vuoi indicarli.</p>'
			. '<label><input type="checkbox" name="pay_fee_pass_' . esc_attr( $gateway ) . '" value="1"' . checked( ! empty( $s[ 'pay_fee_pass_' . $gateway ] ), true, false ) . '> Fai pagare la commissione a chi paga</label>'
			. '<p class="description">Con la spunta il totale da pagare aumenta di quanto serve a coprire la commissione e il socio la vede indicata sotto il pulsante. <strong>Attenzione:</strong> in Italia e nell\'Unione europea è vietato chiedere un supplemento ai consumatori che pagano con carta, e con alcuni bonifici e addebiti (direttiva PSD2, D.Lgs. 11/2010). La spunta parte spenta: accenderla è una scelta e una responsabilità dell\'associazione. Nel dubbio, lasciala spenta.</p></td></tr>';
	}

	/** Stato del collegamento a Satispay (mai la chiave: solo se c'è). */
	private static function satispay_status( array $s ): string {
		$ok = '' !== trim( (string) ( $s['satispay_key_id'] ?? '' ) ) && Settings::has_secret( 'satispay_private_key' ) && ! Settings::secret_unreadable( 'satispay_private_key' );
		return $ok
			? '<p><strong>Collegato</strong> (chiave ' . esc_html( \AssociazioneSemplice\Secrets::mask( (string) $s['satispay_key_id'] ) ) . ').</p>'
			: '<p class="asem-warn">Non ancora collegato.</p>';
	}

	/** Impostazioni dei pagamenti online (spenti di default: "Nessuno"). */
	private static function settings_card(): void {
		$s = \AssociazioneSemplice\Settings::all();
		echo '<div class="asem-card"><h2>Come incassare online</h2>';
		Ui::form_open( 'asem_save_payment_settings', Ui::url( 'asem-payments' ) );
		echo '<table class="form-table"><tbody>';
		echo '<tr><th>Come incassare online</th><td><select name="payment_provider" id="asem-pay-provider">' . Ui::options( PaymentConfig::providers(), $s['payment_provider'] ) . '</select>' // phpcs:ignore WordPress.Security.EscapeOutput
			. '<p class="description"><strong>Nessuno</strong> disattiva i pagamenti online: i soci vedono cosa devono e, se lo attivi più sotto, le coordinate per il bonifico. '
			. '<strong>WooCommerce</strong> è alternativo a Stripe e PayPal. <strong>Stripe e PayPal insieme</strong> mostrano due pulsanti, con le diciture che scegli: utile ad esempio per offrire il pagamento a rate di PayPal accanto alla carta. '
			. 'Con Stripe o PayPal i soci pagano su una <strong>pagina di Stripe o di PayPal</strong> (i dati della carta non passano dal tuo sito) e l\'incasso entra da solo in prima nota, sul conto «Stripe» o «PayPal». Prima di incassare davvero, fai una prova con le chiavi di prova.</p>'
			. '<p class="description">Associazione senza scopo di lucro? Stripe e PayPal possono avere condizioni particolari: le pagine dei gestori sono qui sotto. Le condizioni le decide il gestore e possono cambiare: chiedi sempre a lui.' . wp_kses_post( ProWizard::nonprofit_links( array( PaymentConfig::STRIPE, PaymentConfig::PAYPAL ) ) ) . '</p></td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput
		echo self::label_rows( PaymentConfig::STRIPE, 'Stripe', $s, 'asem-pay-stripe', 'Ad esempio «Paga con carta».' ); // phpcs:ignore WordPress.Security.EscapeOutput
		echo self::label_rows( PaymentConfig::PAYPAL, 'PayPal', $s, 'asem-pay-paypal', 'Se il tuo account PayPal offre il pagamento a rate puoi scrivere ad esempio «Paga a rate con PayPal» e spiegare nella nota come funziona.' ); // phpcs:ignore WordPress.Security.EscapeOutput
		echo self::label_rows( PaymentConfig::SUMUP, 'SumUp', $s, 'asem-pay-sumup', 'Ad esempio «Paga con carta (SumUp)».' ); // phpcs:ignore WordPress.Security.EscapeOutput
		echo self::label_rows( SatispayRules::ID, 'Satispay', $s, 'asem-pay-satispay', 'Ad esempio «Paga con Satispay».' ); // phpcs:ignore WordPress.Security.EscapeOutput
		echo self::label_rows( PaymentConfig::WOOCOMMERCE, 'Negozio', $s, 'asem-pay-woocommerce', '' ); // phpcs:ignore WordPress.Security.EscapeOutput
		echo SettingsPage::gateway_row( 'stripe_mode', 'Stripe — modalità', $s, 'select', array( 'test' => 'Prova (test)', 'live' => 'Reale (live)' ), 'asem-pay-stripe' ); // phpcs:ignore WordPress.Security.EscapeOutput
		echo SettingsPage::gateway_row( 'stripe_publishable_key', 'Stripe — chiave pubblicabile', $s, 'text', array(), 'asem-pay-stripe', 'pk_test_… / pk_live_…' ); // phpcs:ignore WordPress.Security.EscapeOutput
		echo SettingsPage::secret_row( 'stripe_secret_key', 'Stripe — chiave segreta', 'asem-pay-stripe', 'sk_test_… / sk_live_… (o rk_… con restrizioni)' ); // phpcs:ignore WordPress.Security.EscapeOutput
		echo SettingsPage::secret_row( 'stripe_webhook_secret', 'Stripe — segreto del webhook', 'asem-pay-stripe', 'whsec_… (da Stripe → Sviluppatori → Webhook)' ); // phpcs:ignore WordPress.Security.EscapeOutput
		echo '<tr class="asem-pay-stripe"><th>Indirizzo del webhook</th><td><code>' . esc_html( rest_url( 'associazionesemplice/v1/webhooks/stripe' ) ) . '</code><p class="description">In Stripe (Sviluppatori → Webhook) aggiungi questo indirizzo con gli eventi <code>checkout.session.completed</code>, <code>checkout.session.async_payment_succeeded</code>, <code>checkout.session.expired</code>, <code>charge.refunded</code> e <code>charge.dispute.created</code> (gli ultimi due segnalano un rimborso o una contestazione fatti su Stripe), poi incolla qui il segreto <code>whsec_…</code>. È una rete di sicurezza: il pagamento si conferma anche quando il socio torna sul sito e con un controllo automatico ogni ora.</p></td></tr>';
		echo '<tr class="asem-pay-stripe"><th>Klarna</th><td><label><input type="checkbox" name="stripe_klarna" value="1"' . checked( ! empty( $s['stripe_klarna'] ), true, false ) . '> Offri anche Klarna (paga dopo o a rate) nella pagina di pagamento di Stripe</label>'
			. '<p class="description">Klarna passa da Stripe: va attivato anche nel tuo account Stripe (Impostazioni → Metodi di pagamento). <strong>Attenzione:</strong> con Klarna acceso la pagina di pagamento mostra solo carta e Klarna: gli altri metodi attivati nel pannello di Stripe (ad esempio Link) non compaiono. Klarna si offre solo per pagamenti in euro, da ' . esc_html( Money::format( \AssociazioneSemplice\KlarnaRules::MIN_CENTS ) ) . ' a ' . esc_html( Money::format( \AssociazioneSemplice\KlarnaRules::MAX_CENTS ) ) . ' e quando il socio ha un indirizzo email; negli altri casi resta la sola carta. '
			. 'Nel webhook di Stripe aggiungi anche <code>checkout.session.async_payment_failed</code>, per chiudere i pagamenti differiti non riusciti.</p></td></tr>';
		echo '<tr class="asem-pay-paypal"><th>Conferma dei pagamenti</th><td><p class="description">PayPal non richiede configurazioni aggiuntive: il pagamento si conferma quando il socio torna sul sito e con un controllo automatico ogni ora.</p></td></tr>';
		echo SettingsPage::gateway_row( 'paypal_mode', 'PayPal — modalità', $s, 'select', array( 'sandbox' => 'Prova (sandbox)', 'live' => 'Reale (live)' ), 'asem-pay-paypal' ); // phpcs:ignore WordPress.Security.EscapeOutput
		echo SettingsPage::gateway_row( 'paypal_client_id', 'PayPal — Client ID', $s, 'text', array(), 'asem-pay-paypal', '' ); // phpcs:ignore WordPress.Security.EscapeOutput
		echo SettingsPage::secret_row( 'paypal_client_secret', 'PayPal — Client Secret', 'asem-pay-paypal', '' ); // phpcs:ignore WordPress.Security.EscapeOutput
		echo SettingsPage::gateway_row( 'sumup_merchant_code', 'SumUp — codice commerciante', $s, 'text', array(), 'asem-pay-sumup', 'MABCD123 (da SumUp → Profilo)' ); // phpcs:ignore WordPress.Security.EscapeOutput
		echo SettingsPage::secret_row( 'sumup_api_key', 'SumUp — chiave API', 'asem-pay-sumup', 'sup_sk_… (da SumUp → Sviluppatori → Chiavi API)' ); // phpcs:ignore WordPress.Security.EscapeOutput
		echo '<tr class="asem-pay-sumup"><th>Conferma dei pagamenti</th><td><p class="description">SumUp non richiede webhook: il pagamento si conferma quando il socio torna sul sito e con un controllo automatico ogni ora.</p></td></tr>';
		echo SettingsPage::gateway_row( 'satispay_mode', 'Satispay — modalità', $s, 'select', array( 'sandbox' => 'Prova (sandbox)', 'live' => 'Reale (live)' ), 'asem-pay-satispay' ); // phpcs:ignore WordPress.Security.EscapeOutput
		echo '<tr class="asem-pay-satispay"><th>Satispay — collegamento</th><td>';
		echo self::satispay_status( $s ); // phpcs:ignore WordPress.Security.EscapeOutput
		echo '<p class="description">In Satispay Business (Sviluppatori → Chiavi API) genera un <strong>codice di attivazione</strong> monouso, incollalo nel riquadro «Collega Satispay» qui sotto e premi il pulsante: il sito crea da solo la chiave di firma e la conserva cifrata. Scegli prima la modalità (prova o reale) e salva.</p></td></tr>';
		echo '<tr class="asem-pay-satispay"><th>Conferma dei pagamenti</th><td><code>' . esc_html( rest_url( 'associazionesemplice/v1/webhooks/satispay' ) ) . '</code><p class="description">Satispay avvisa questo indirizzo a pagamento concluso (il sito glielo comunica da solo: non devi configurare nulla). Per sicurezza il sito non si fida dell\'avviso e chiede a Satispay lo stato del pagamento. In più c\'è il controllo automatico ogni ora.</p></td></tr>';
		echo self::fee_rows( PaymentConfig::STRIPE, 'Stripe', $s, 'asem-pay-stripe' ); // phpcs:ignore WordPress.Security.EscapeOutput
		echo self::fee_rows( PaymentConfig::PAYPAL, 'PayPal', $s, 'asem-pay-paypal' ); // phpcs:ignore WordPress.Security.EscapeOutput
		echo self::fee_rows( PaymentConfig::SUMUP, 'SumUp', $s, 'asem-pay-sumup' ); // phpcs:ignore WordPress.Security.EscapeOutput
		echo self::fee_rows( SatispayRules::ID, 'Satispay', $s, 'asem-pay-satispay' ); // phpcs:ignore WordPress.Security.EscapeOutput
		echo '<tr><th>Donazione al pagamento</th><td><label><input type="checkbox" name="donation_on" value="1"' . checked( ! empty( $s['donation_on'] ), true, false ) . '> Proponi ai soci di aggiungere una donazione quando pagano</label>'
			. '<p class="description">Accesa, sotto l\'elenco di ciò che c\'è da pagare compare la spunta «Aggiungi … € per una donazione a …». La donazione è una voce di pagamento a sé, va in prima nota come «Erogazione liberale» e ha una sua ricevuta; sulla donazione non si ribalta la commissione. Funziona con Stripe, PayPal, SumUp e Satispay (non con il checkout di WooCommerce). Su PayPal la voce è indicata come donazione.</p>'
			. '<p>Importo proposto: <input type="text" name="donation_amount" value="' . esc_attr( Money::plain( (int) $s['donation_amount_cents'] ) ) . '" size="8" inputmode="decimal"> € <span class="description">chi paga può cambiarlo.</span></p></td></tr>';
		echo '<tr><th>Commissioni in prima nota</th><td><label><input type="checkbox" name="pay_fee_book" value="1"' . checked( ! empty( $s['pay_fee_book'] ), true, false ) . '> Registra come spesa la commissione stimata a ogni incasso online</label><p class="description">A ogni pagamento confermato si registra la spesa «Commissione di incasso» calcolata dai valori che hai indicato sopra (fissa + percentuale sul totale addebitato), sul conto del metodo usato. È una stima: quando arriva l\'estratto conto del gestore correggi la spesa se la cifra vera è diversa. Non vale per le domande di adesione.</p></td></tr>';
		if ( PaymentConfig::NONE !== $s['payment_provider'] ) {
			$check = PaymentConfig::validate( \AssociazioneSemplice\ProSettings::payment_config() );
			foreach ( $check['errors'] as $e ) {
				echo '<tr><th></th><td class="asem-neg">⚠ ' . esc_html( $e ) . '</td></tr>';
			}
			foreach ( $check['warnings'] as $w ) {
				echo '<tr><th></th><td class="asem-warn">ℹ ' . esc_html( $w ) . '</td></tr>';
			}
		}
		echo '<tr><th>Sicurezza delle chiavi</th><td><p class="description">Le chiavi segrete si salvano <strong>cifrate</strong> e non vengono più mostrate, nemmeno nel registro azioni. '
			. 'La cifratura vale solo per questo sito: su una copia del sito (ad esempio un sito di prova) le chiavi non si leggono e vanno reinserite, così una copia non può usare per errore le chiavi reali. Usa le chiavi di prova finché non hai verificato che tutto funziona.</p></td></tr>';
		if ( \AssociazioneSemplice\Secrets::salts_weak( defined( 'AUTH_KEY' ) ? (string) AUTH_KEY : null, defined( 'AUTH_SALT' ) ? (string) AUTH_SALT : null ) ) {
			echo '<tr><th></th><td class="asem-warn">⚠ I codici di sicurezza di <code>wp-config.php</code> (AUTH_KEY e AUTH_SALT) mancano o sono quelli di esempio: la cifratura delle chiavi qui sopra è più debole. Generane di nuovi su <a href="https://api.wordpress.org/secret-key/1.1/salt/" target="_blank" rel="noopener">api.wordpress.org/secret-key</a> e incollali in <code>wp-config.php</code>; poi reinserisci le chiavi.</td></tr>';
		}
		foreach ( \AssociazioneSemplice\Settings::secret_keys() as $sk ) {
			if ( Settings::secret_unreadable( $sk ) ) {
				echo '<tr><th></th><td class="asem-warn">⚠ Una chiave è salvata ma non è leggibile su questo sito: reinseriscila.</td></tr>';
				break;
			}
		}
		echo '</tbody></table>';
		submit_button( 'Salva' );
		Ui::form_close();
		echo '<h2>Prova di connessione</h2><p class="description">Usa le chiavi già salvate (salva prima le impostazioni). Non muove denaro: controlla solo che il gestore accetti le chiavi.</p><div style="display:flex;gap:12px;flex-wrap:wrap">';
		foreach ( array( PaymentConfig::STRIPE => 'Verifica connessione Stripe', PaymentConfig::PAYPAL => 'Verifica connessione PayPal', PaymentConfig::SUMUP => 'Verifica connessione SumUp', SatispayRules::ID => 'Verifica connessione Satispay' ) as $prov => $label ) {
			Ui::form_open( 'asem_test_gateway', Ui::url( 'asem-payments' ) );
			echo Ui::hidden( 'provider', $prov ) . '<button class="button">' . esc_html( $label ) . '</button>'; // phpcs:ignore WordPress.Security.EscapeOutput
			Ui::form_close();
		}
		echo '</div>'; // fine della riga dei pulsanti di prova: il riquadro di Satispay va sotto, non accanto (sul telefono usciva dallo schermo)
		echo '<h2>Collega Satispay</h2><p class="description">Incolla il codice di attivazione monouso che trovi in Satispay Business (Sviluppatori → Chiavi API). Il sito crea la chiave di firma, la registra presso Satispay e la conserva cifrata; il codice non viene salvato. Il collegamento usa la modalità (prova o reale) già salvata più sopra.</p>';
		Ui::form_open( 'asem_satispay_connect', Ui::url( 'asem-payments' ) );
		echo '<p><input type="text" name="token" class="regular-text" autocomplete="off" placeholder="Codice di attivazione" maxlength="40"> <button class="button">Collega Satispay</button></p>';
		Ui::form_close();
		Ui::inline_js( "(function(){var s=document.getElementById('asem-pay-provider');if(!s){return;}var f=function(){var on=s.value.split('_').indexOf('satispay')>=0;document.querySelectorAll('.asem-pay-satispay').forEach(function(r){r.style.display=on?'':'none';});};s.addEventListener('change',f);f();})();" );
		echo '</div>';
	}

	/**
	 * Riquadro «Importa da WooCommerce»: compare solo se su questo sito ci sono chiavi di Stripe, PayPal o SumUp salvate dai plugin di WooCommerce.
	 * Mostra da quale plugin arrivano e le chiavi mascherate; si importa solo ciò che l'amministratore spunta.
	 */
	private static function woo_import_card(): void {
		$found = \AssociazioneSemplice\WooImport::found();
		$other = \AssociazioneSemplice\WooImport::not_importable();
		if ( ! $found && ! $other ) {
			return;
		}
		echo '<div class="asem-card"><h2>Importa da WooCommerce</h2>';
		if ( ! $found ) {
			foreach ( $other as $line ) {
				echo '<p class="description">' . esc_html( $line ) . '</p>';
			}
			echo '</div>';
			return;
		}
		echo '<p class="description">Su questo sito ci sono chiavi di pagamento già inserite nei plugin di WooCommerce. Puoi copiarle qui per incassare direttamente con Stripe, PayPal o SumUp, senza passare dal negozio. Le chiavi restano anche in WooCommerce; qui si salvano cifrate e sostituiscono quelle già salvate per lo stesso metodo. Il metodo scelto in «Come incassare online» non cambia finché non lo cambi tu.</p>';
		Ui::form_open( 'asem_import_woo_payments', Ui::url( 'asem-payments' ) );
		echo '<table class="widefat striped"><thead><tr><th></th><th>Metodo</th><th>Trovato in</th><th>Modalità</th><th>Chiavi</th></tr></thead><tbody>';
		foreach ( $found as $g => $row ) {
			$keys = array();
			foreach ( $row['values'] as $k => $v ) {
				if ( isset( \AssociazioneSemplice\WooImport::KEY_NAMES[ $k ] ) ) {
					$keys[] = \AssociazioneSemplice\WooImport::KEY_NAMES[ $k ] . ' ' . \AssociazioneSemplice\Secrets::mask( (string) $v );
				}
			}
			echo '<tr><td><input type="checkbox" name="gateways[]" value="' . esc_attr( $g ) . '" id="asem-woo-import-' . esc_attr( $g ) . '"></td>'
				. '<td><label for="asem-woo-import-' . esc_attr( $g ) . '"><strong>' . esc_html( $row['name'] ) . '</strong></label></td><td>' . esc_html( $row['source'] ) . '</td><td>' . esc_html( $row['mode'] ) . '</td>'
				. '<td>' . esc_html( implode( '; ', $keys ) );
			foreach ( $row['notes'] as $note ) {
				echo '<br><span class="asem-warn">ℹ ' . esc_html( $note ) . '</span>';
			}
			echo '</td></tr>';
		}
		echo '</tbody></table>';
		foreach ( $other as $line ) {
			echo '<p class="description">' . esc_html( $line ) . '</p>';
		}
		echo '<p class="description">Dopo l\'importazione: premi «Verifica connessione», chiudi gli ordini del negozio ancora in attesa, scegli il metodo in «Come incassare online» e salva. Gli incassi già registrati in prima nota restano come sono.</p>';
		echo '<p><button class="button">Importa le chiavi spuntate</button></p>';
		Ui::form_close();
		echo '</div>';
	}

	/** Modulo «Rimborsa»: importo scritto a mano (mai precompilato) e spunta «non si può annullare». Si vede solo se il pagamento si può restituire da qui. */
	private static function refund_form( array $r, array $info ): string {
		ob_start();
		Ui::form_open( 'asem_payment_refund', Ui::url( 'asem-payments' ) );
		$form = ob_get_clean();
		$why  = 'a' === $info['case']
			? Texts::t( 'Questo pagamento non è in prima nota: il rimborso non vi registra nulla.' )
			: Texts::t( 'L\'incasso è già stato annullato in prima nota: il rimborso non vi registra nulla.' );
		return '<details><summary class="button button-small">' . esc_html( Texts::t( 'Rimborsa' ) ) . '</summary>' . $form
			. Ui::hidden( 'id', $r['id'] ) . Ui::hidden( 'expected', (int) $r['refunded_cents'] )
			. '<p><label>' . esc_html( Texts::t( 'Quanto restituire al socio (massimo {importo})? I soldi tornano sul suo metodo di pagamento e il rimborso non si può annullare.', array( 'importo' => Money::format( $info['remaining'] ) ) ) )
			. '<br><input type="text" name="amount" size="8" inputmode="decimal" placeholder="0,00" autocomplete="off" required> €</label></p>'
			. '<p><label>' . esc_html( Texts::t( 'Motivo del rimborso (lo leggerà il socio nell\'email):' ) ) . '<br><input type="text" name="reason" class="regular-text" maxlength="200" required></label></p>'
			. '<p class="description">' . esc_html( $why ) . ' ' . esc_html( Texts::t( 'Si può restituire da 0,50 € in su.' ) ) . ' ' . esc_html( Texts::t( 'Il rimborso restituisce solo i soldi: iscrizioni, prenotazioni e {moneta} collegati a questo pagamento restano come sono. Se vanno tolti, sistemali a mano.', array( 'moneta' => \AssociazioneSemplice\CoinName::plural() ) ) ) . '</p>'
			. '<p><label><input type="checkbox" name="ack" value="1" required> ' . esc_html( Texts::t( 'Ho capito: il rimborso non si può annullare' ) ) . '</label></p>'
			. '<button class="button button-small button-primary">' . esc_html( Texts::t( 'Rimborsa' ) ) . '</button></form></details>';
	}

	public static function render(): void {
		$status = Ui::get_str( 'status' );
		$review = '1' === Ui::get_str( 'review' );
		$rows   = Plugin::payments()->list( array( 'status' => $status, 'review' => $review ), 200 );
		$svc    = Plugin::payments();

		$admin = current_user_can( Plugin::CAP ); // le chiavi dei gateway e il bonifico sono solo dell'amministratore; segreteria e dipendente vedono l'elenco dei pagamenti
		Ui::header( $admin ? 'Impostazioni: pagamenti online' : 'Pagamenti online' );
		if ( $admin ) {
			self::settings_card();
			self::woo_import_card();
			BankPage::card();
		}
		echo '<h2>Pagamenti ricevuti</h2>';
		if ( ! $svc->enabled() ) {
			echo '<div class="notice notice-info inline"><p>I pagamenti online non sono attivi: scegli Stripe, PayPal o entrambi e inserisci le chiavi' . ( $admin ? ' qui sopra' : ' (le imposta un amministratore)' ) . '. Nel frattempo i soci possono pagare in sede o, se lo attivi, con il bonifico.</p></div>'; // phpcs:ignore WordPress.Security.EscapeOutput
		}
		echo '<form method="get" class="asem-filters"><input type="hidden" name="page" value="asem-payments"><select name="status">' . Ui::options( self::STATUS, $status, 'Tutti gli stati' ) . '</select> ' // phpcs:ignore WordPress.Security.EscapeOutput
			. '<label><input type="checkbox" name="review" value="1"' . checked( $review, true, false ) . '> Solo da controllare</label> <button class="button">Filtra</button></form>';
		Ui::form_open( 'asem_check_payments', Ui::url( 'asem-payments' ) );
		echo '<p><button class="button">Verifica i pagamenti in sospeso</button> <span class="description">Chiede al gestore lo stato dei pagamenti non ancora confermati (succede già da solo ogni ora).</span></p>';
		Ui::form_close();

		echo '<table class="widefat striped"><thead><tr><th>Data</th><th>Chi ha pagato</th><th>Metodo</th><th>Importo</th><th>Stato</th><th>Voci</th><th></th></tr></thead><tbody>';
		if ( ! $rows ) {
			echo '<tr><td colspan="7">Nessun pagamento.</td></tr>';
		}
		foreach ( $rows as $r ) {
			$items = array_map( array( PaymentItems::class, 'line_name' ), (array) json_decode( (string) $r['items'], true ) );
			$state = esc_html( self::STATUS[ $r['status'] ] ?? $r['status'] );
			if ( 'paid' === $r['status'] ) {
				$state = '<span class="asem-ok">' . $state . '</span>';
			} elseif ( in_array( $r['status'], array( 'failed', 'expired' ), true ) ) {
				$state = '<span class="asem-neg">' . $state . '</span>';
			}
			$refunded = (int) ( $r['refunded_cents'] ?? 0 );
			$rf_html  = '';
			if ( $refunded > 0 ) { // stato «Rimborsato / restituiti X,XX €»
				$rf_html = '<br><strong class="asem-warn">↩ ' . esc_html( $refunded >= (int) $r['amount_cents'] ? Texts::t( 'Rimborsato' ) : Texts::t( 'Rimborsato in parte' ) ) . '</strong> <span class="description">'
					. esc_html( Texts::t( 'restituiti {importo}', array( 'importo' => Money::format( $refunded ) ) ) ) . ( ! empty( $r['refunded_at'] ) ? ' — ' . esc_html( mysql2date( 'd/m/Y', $r['refunded_at'] ) ) : '' ) . '</span>';
			}
			if ( (int) ( $r['refund_pending_cents'] ?? 0 ) > 0 ) { // un tentativo senza esito certo: si ripete solo con lo stesso importo
				$rf_html .= '<br><strong class="asem-warn">↩ ' . esc_html( Texts::t( 'Rimborso di {importo} non confermato dal gestore: per ripeterlo usa lo stesso importo.', array( 'importo' => Money::format( (int) $r['refund_pending_cents'] ) ) ) ) . '</strong>';
			}
			$info = PaymentService::engine()->refund_info( $r );
			echo '<tr><td>' . esc_html( mysql2date( 'd/m/Y H:i', $r['created_at'] ) ) . '</td><td>' . esc_html( (string) $r['payer_name'] ) . '</td>'
				. '<td>' . esc_html( array( 'paypal' => 'PayPal', 'sumup' => 'SumUp', 'satispay' => 'Satispay', 'woocommerce' => 'WooCommerce' )[ $r['provider'] ] ?? 'Stripe' ) . '</td><td>' . esc_html( Money::format( (int) $r['amount_cents'] ) ) . '</td><td>' . $state // phpcs:ignore WordPress.Security.EscapeOutput
				. $rf_html . ( $r['review'] ? '<br><strong class="asem-warn">⚠ da controllare</strong>' : '' ) . ( ! empty( $r['refund_due'] ) ? '<br><strong class="asem-neg">↩ da rimborsare</strong> <span class="description">(domanda di adesione rifiutata: restituisci la quota con «Rimborsa» o, per i metodi non rimborsabili da qui, dal pannello del gestore)</span>' : '' ) . ( $r['error'] ? '<br><span class="description">' . esc_html( $r['error'] ) . '</span>' : '' ) . '</td>' // phpcs:ignore WordPress.Security.EscapeOutput
				. '<td>' . esc_html( implode( '; ', $items ) ) . '<br><span class="description">' . esc_html( (string) $r['provider_ref'] ) . '</span></td><td>';
			if ( ! empty( $r['refund_due'] ) ) {
				Ui::form_open( 'asem_payment_refunded', Ui::url( 'asem-payments' ) );
				echo Ui::hidden( 'id', $r['id'] ) . '<button class="button button-small">Segna come rimborsato</button>'; // phpcs:ignore WordPress.Security.EscapeOutput
				Ui::form_close();
			}
			if ( $r['review'] ) {
				Ui::form_open( 'asem_payment_reviewed', Ui::url( 'asem-payments' ) );
				echo Ui::hidden( 'id', $r['id'] ) . '<button class="button button-small">Segna come controllato</button>'; // phpcs:ignore WordPress.Security.EscapeOutput
				Ui::form_close();
			}
			if ( $info['ok'] ) {
				echo self::refund_form( $r, $info ); // phpcs:ignore WordPress.Security.EscapeOutput
			} elseif ( ( $r['refund_due'] || $r['review'] ) && 'paid' === $r['status'] && $refunded < (int) $r['amount_cents'] ) {
				echo '<p class="description">' . esc_html( $info['why'] ) . '</p>';
			}
			echo '</td></tr>';
		}
		echo '</tbody></table>';
		echo '<p class="description">I pagamenti riusciti sono già in <a href="' . esc_url( Ui::url( 'asem-ledger' ) ) . '">Prima nota</a>, sul conto «Stripe» o «PayPal». '
			. 'Le commissioni si registrano da sole come spesa stimata, se lo hai scelto più sopra; l\'accredito sul conto corrente si registra a mano con un giroconto. Un pagamento Stripe o PayPal si restituisce da qui con «Rimborsa» (tutto o in parte, da 0,50 €), ma solo se non è in prima nota: se l\'incasso c\'è ancora, annullalo prima da lì. I soldi tornano sul metodo del socio; il rimborso non si può annullare e non registra nulla in prima nota. Iscrizioni, prenotazioni e crediti collegati restano come sono: se vanno tolti, sistemali a mano. Se hai già rimborsato dal pannello di Stripe o PayPal, non farlo di nuovo da qui: usa «Segna come rimborsato». Con SumUp, Satispay e negozio il rimborso si fa dal pannello del gestore. I bonifici arrivati sul conto si registrano a mano da «Nuovo incasso».</p>';
		Ui::footer();
	}
}
