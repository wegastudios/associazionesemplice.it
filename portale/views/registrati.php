<?php
/** @var string $error @var array $old @var string $next */
$old  = $old ?? array();
$next = (string) ( $next ?? '' );
parse_str( (string) parse_url( $next, PHP_URL_QUERY ), $nq );
?>
<section class="page"><div class="wrap page-grid">
	<div class="panel">
		<span class="eyebrow">Passo 1 di 2</span>
		<h1>Crea il tuo account</h1>
		<p class="muted">Con l'account ritrovi la chiave e le fatture e gestisci l'abbonamento. Dopo la registrazione passi al pagamento.</p>
		<?php if ( '' !== (string) ( $error ?? '' ) ) : ?><p class="notice err" role="alert"><?php echo e( $error ); ?></p><?php endif; ?>
		<form method="post" action="/registrati">
			<input type="hidden" name="csrf" value="<?php echo e( Portale\App::csrf() ); ?>">
			<?php if ( ! empty( $nq['plan'] ) ) : ?><input type="hidden" name="plan" value="<?php echo e( (string) $nq['plan'] ); ?>"><input type="hidden" name="period" value="<?php echo e( (string) ( $nq['period'] ?? '' ) ); ?>"><?php endif; ?>
			<label for="email">Email</label>
			<input id="email" type="email" name="email" value="<?php echo e( (string) ( $old['email'] ?? '' ) ); ?>" placeholder="segreteria@miaassociazione.it" autocomplete="username" required>
			<label for="password">Scegli una password</label>
			<input id="password" type="password" name="password" autocomplete="new-password" minlength="<?php echo (int) Portale\Settings::limit( 'password_min' ); ?>" maxlength="200" required>
			<p class="hint">Almeno <?php echo (int) Portale\Settings::limit( 'password_min' ); ?> caratteri.</p>
			<h2 style="margin-top:24px">Dati per la fattura</h2>
			<?php include __DIR__ . '/_billing_fields.php'; ?>
			<label class="check"><input type="checkbox" name="accept" value="1" required<?php echo ! empty( $old['accept'] ) ? ' checked' : ''; ?>><span>Ho letto l'<a href="/privacy" target="_blank" rel="noopener">informativa sulla privacy</a> e i <a href="/termini" target="_blank" rel="noopener">termini di utilizzo</a>.</span></label>
			<button class="btn big block" type="submit"><?php echo '' !== $next ? 'Continua al pagamento' : 'Crea l\'account'; ?></button>
		</form>
		<p class="hint" style="margin-top:16px">Hai già un account? <a href="/accedi">Accedi</a>.</p>
	</div>
	<div class="side">
		<h2>Come funziona</h2>
		<ul>
			<li><?php echo icon( 'key' ); ?><div><b>1. Crei l'account</b>Email, password e dati per la fattura.</div></li>
			<li><?php echo icon( 'card' ); ?><div><b>2. Paghi</b>Sul sito di Stripe o di PayPal: noi non vediamo i dati della carta.</div></li>
			<li><?php echo icon( 'mail' ); ?><div><b>3. Confermi l'email</b>Con il link che ti scriviamo: sblocca la chiave nell'area riservata.</div></li>
		</ul>
	</div>
</div></section>
