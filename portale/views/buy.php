<?php /** @var string $error @var array $old @var string $plan @var string $period @var array $price @var string $label @var array $methods @var int $days @var array $cust */
$old   = $old ?? array();
$year  = 'year' === $period;
$names = array(
	'stripe:recurring' => array( 'Carta · rinnovo automatico', 'Si rinnova da sola ' . ( $year ? 'ogni anno' : 'ogni mese' ) . '. Disdici quando vuoi.' ),
	'paypal:recurring' => array( 'PayPal · rinnovo automatico', 'Si rinnova da sola ' . ( $year ? 'ogni anno' : 'ogni mese' ) . '. Disdici quando vuoi.' ),
	'stripe:once'      => array( 'Carta · pagamento singolo', 'Paghi una volta sola: la licenza vale ' . ( $year ? '1 anno' : '1 mese' ) . ' e non si rinnova da sola.' ),
	'paypal:once'      => array( 'PayPal · pagamento singolo', 'Paghi una volta sola: la licenza vale ' . ( $year ? '1 anno' : '1 mese' ) . ' e non si rinnova da sola.' ),
);
?>
<section class="page"><div class="wrap page-grid">
	<div class="panel">
		<span class="eyebrow">Passo 2 di 2 · Piano <?php echo e( $label ); ?></span>
		<h1>Completa l'acquisto</h1>
		<div class="summary"><span><?php echo e( $label ); ?> · <?php echo $year ? 'annuale' : 'mensile'; ?></span><b><?php $lc = Portale\Settings::listCents( $plan, $period ); echo $lc ? '<s class="was">' . e( money( $lc ) ) . '</s> ' : ''; echo e( money( $price['cents'] ) ); ?> <small class="muted"><?php echo $year ? '/ anno' : '/ mese'; ?></small></b></div>
		<?php $vl = Portale\Settings::vatLine( true ); if ( '' !== $vl ) : ?><p class="muted small"><?php echo e( $vl ); ?></p><?php endif; ?>
		<?php if ( ! $methods ) : ?>
			<p class="muted">I pagamenti online non sono ancora attivi. Intanto puoi partire con la licenza gratuita e provare i piani Pro senza carta. Per acquistare subito scrivici a <a href="mailto:info@associazionesemplice.it">info@associazionesemplice.it</a>.</p>
			<p><a class="btn" href="/free">Inizia gratis</a></p>
		<?php else : ?>
		<?php if ( "" !== (string) ( $error ?? "" ) ) : ?><p class="notice err" role="alert"><?php echo e( $error ); ?></p><?php endif; ?>
		<form method="post" action="/acquista">
			<input type="hidden" name="csrf" value="<?php echo e( Portale\App::csrf() ); ?>">
			<input type="hidden" name="plan" value="<?php echo e( $plan ); ?>"><input type="hidden" name="period" value="<?php echo e( $period ); ?>">
			<p class="summary" style="margin:0 0 12px"><span>Acquisti come</span><b><?php echo e( (string) ( $cust["name"] ?? "" ) ); ?></b></p>
			<p class="hint" style="margin-top:0"><?php echo e( (string) ( $cust["email"] ?? "" ) ); ?> · <a href="/account/dati?plan=<?php echo rawurlencode( $plan ); ?>&period=<?php echo rawurlencode( $period ); ?>">Modifica i dati di fatturazione</a></p>
			<label for="domain">Indirizzo del sito WordPress</label>
			<input id="domain" type="text" name="domain" value="<?php echo e( (string) ( $old["domain"] ?? "" ) ); ?>" placeholder="miaassociazione.it" autocapitalize="none" spellcheck="false" required>
			<p class="hint">La licenza sarà legata a questo dominio; potrai cambiarlo in seguito.</p>
			<label for="promo">Codice promozionale <span class="muted">(facoltativo)</span></label>
			<input id="promo" type="text" name="promo" value="<?php echo e( (string) ( $old["promo"] ?? "" ) ); ?>" maxlength="40" autocapitalize="characters" spellcheck="false" autocomplete="off">
			<p class="hint">Lo sconto vale sul primo periodo; poi si rinnova al prezzo pieno. L'importo scontato lo vedi nella pagina di pagamento, prima di confermare.</p>
			<label>Come vuoi pagare</label>
			<p class="hint" style="margin-top:0">Il rinnovo è automatico: puoi disdire quando vuoi dall'area riservata, e la licenza resta valida fino alla scadenza già pagata.</p>
			<div class="choice">
			<?php $first = true; $want = (string) ( $old["method"] ?? "" ); $keys = array_map( function ( $m ) { return $m[0] . ":" . $m[1]; }, $methods ); if ( ! in_array( $want, $keys, true ) ) { $want = ""; } foreach ( $methods as $m ) : $k = $m[0] . ":" . $m[1]; ?>
				<label><input type="radio" name="method" value="<?php echo e( $k ); ?>"<?php echo ( "" !== $want ? $want === $k : $first ) ? " checked" : ""; ?>><span><?php echo e( $names[ $k ][0] ); ?><small class="muted" style="display:block;font-weight:400"><?php echo e( $names[ $k ][1] ); ?></small></span></label>
			<?php $first = false; endforeach; ?>
			</div>
			<button class="btn big block" type="submit">Ordina e paga</button>
		</form>
		<?php endif; ?>
	</div>
	<div class="side">
		<h2>Cosa succede dopo</h2>
		<ul>
			<li><?php echo icon( 'card' ); ?><div><b>Paghi in modo sicuro</b>Sul sito di Stripe o di PayPal: noi non vediamo i dati della carta.</div></li>
			<li><?php echo icon( 'mail' ); ?><div><b>Ricevi un'email</b>Con il link per entrare nell'area riservata.</div></li>
			<li><?php echo icon( 'key' ); ?><div><b>Trovi la chiave</b>È nell'area riservata: la incolli nel plugin e le funzioni Pro si attivano.</div></li>
		</ul>
		<p class="muted small"><a href="/prezzi">Confronta di nuovo i piani</a></p>
	</div>
</div></section>
