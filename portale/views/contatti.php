<?php
/** @var string $error */
/** @var array $old */
$old = $old ?? array();
$val = static function ( string $k ) use ( $old ) {
	return e( (string) ( $old[ $k ] ?? '' ) );
};
?>
<section class="page"><div class="wrap page-grid">
	<div class="panel">
		<span class="eyebrow">Contatti</span>
		<h1>Scrivici</h1>
		<p class="muted">Per domande sui piani, sul plugin o sui tuoi dati. Se hai già una licenza, dal supporto ci raggiungi più in fretta.</p>
		<?php if ( '' !== (string) ( $error ?? '' ) ) : ?><p class="notice err" role="alert"><?php echo e( $error ); ?></p><?php endif; ?>
		<form method="post" action="/contatti">
			<input type="hidden" name="csrf" value="<?php echo e( Portale\App::csrf() ); ?>">
			<input type="hidden" name="t" value="<?php echo e( Portale\Contact::stamp() ); ?>">
			<label for="motivo">Di cosa si tratta</label>
			<select class="field" id="motivo" name="motivo" required>
				<?php foreach ( Portale\Contact::REASONS as $k => $label ) : ?>
					<option value="<?php echo e( $k ); ?>"<?php echo ( $old['motivo'] ?? '' ) === $k ? ' selected' : ''; ?>><?php echo e( $label ); ?></option>
				<?php endforeach; ?>
			</select>
			<label for="nome">Il tuo nome</label>
			<input id="nome" type="text" name="nome" value="<?php echo $val( 'nome' ); ?>" maxlength="120" autocomplete="name" required>
			<label for="email">La tua email</label>
			<input id="email" type="email" name="email" value="<?php echo $val( 'email' ); ?>" maxlength="190" autocomplete="email" required>
			<label for="messaggio">Il messaggio</label>
			<textarea id="messaggio" name="messaggio" rows="7" maxlength="<?php echo (int) Portale\Contact::MAX_BODY; ?>" required><?php echo $val( 'messaggio' ); ?></textarea>
			<div style="position:absolute;left:-9999px;top:auto;width:1px;height:1px;overflow:hidden" aria-hidden="true">
				<label for="sito">Non compilare questo campo</label>
				<input id="sito" type="text" name="sito" value="" tabindex="-1" autocomplete="off">
			</div>
			<label class="check"><input type="checkbox" name="privacy" value="1" required<?php echo ! empty( $old['privacy'] ) ? ' checked' : ''; ?>><span>Ho letto l'<a href="/privacy">informativa sulla privacy</a> e accetto che il messaggio sia trattato per rispondermi.</span></label>
			<button class="btn big block" type="submit">Invia il messaggio</button>
		</form>
	</div>
	<div class="side">
		<h2>Come rispondiamo</h2>
		<p class="muted">Leggiamo ogni messaggio e rispondiamo all'indirizzo che ci lasci. Non ti mandiamo una ricevuta automatica: se non ricevi risposta entro qualche giorno lavorativo, controlla la posta indesiderata.</p>
		<p class="muted small">Il messaggio arriva solo nella nostra casella di posta e vi resta per 24 mesi.</p>
	</div>
</div></section>
