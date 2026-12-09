<?php
/** Campi dei dati di fatturazione, comuni a «Crea il tuo account» e a «Dati di fatturazione». @var array $old */
$old = $old ?? array();
$v   = static function ( string $k ) use ( $old ) {
	return e( (string) ( $old[ $k ] ?? '' ) );
};
$kind = (string) ( $old['kind'] ?? 'ente' );
$sel  = isset( Portale\Registration::KINDS[ $kind ] ) ? $kind : 'ente';
?>
<label>Chi acquista</label>
<div class="choice">
	<?php $kindHints = array( 'ente' => 'Associazioni, enti del Terzo settore e simili', 'professional' => 'Con partita IVA' ); foreach ( Portale\Registration::KINDS as $k => $label ) : ?>
		<label><input type="radio" name="kind" value="<?php echo e( $k ); ?>"<?php echo $sel === $k ? ' checked' : ''; ?>><span><?php echo e( $label ); ?><small class="muted" style="display:block;font-weight:400"><?php echo e( $kindHints[ $k ] ?? '' ); ?></small></span></label>
	<?php endforeach; ?>
</div>
<label for="name">Nome e cognome, o ragione sociale</label>
<input id="name" type="text" name="name" value="<?php echo $v( 'name' ); ?>" maxlength="150" autocomplete="organization" required>
<div class="form-grid two">
	<div><label for="tax_code">Codice fiscale</label><input id="tax_code" type="text" name="tax_code" value="<?php echo $v( 'tax_code' ); ?>" maxlength="20" autocapitalize="characters" spellcheck="false" autocomplete="off" required></div>
	<div><label for="vat_id">Partita IVA <span class="muted">(se ce l'hai)</span></label><input id="vat_id" type="text" name="vat_id" value="<?php echo $v( 'vat_id' ); ?>" maxlength="20" autocapitalize="characters" spellcheck="false" inputmode="numeric"></div>
</div>
<label for="address">Indirizzo (via e numero)</label>
<input id="address" type="text" name="address" value="<?php echo $v( 'address' ); ?>" maxlength="190" autocomplete="address-line1" required>
<div class="form-grid two">
	<div><label for="zip">CAP</label><input id="zip" type="text" name="zip" value="<?php echo $v( 'zip' ); ?>" maxlength="5" inputmode="numeric" pattern="[0-9]{5}" title="CAP di 5 cifre, per esempio 80132" autocomplete="postal-code" required></div>
	<div><label for="city">Città</label><input id="city" type="text" name="city" value="<?php echo $v( 'city' ); ?>" maxlength="80" autocomplete="address-level2" required></div>
</div>
<div class="form-grid two">
	<div><label for="province">Provincia <span class="muted">(sigla, per esempio NA)</span></label>
	<input id="province" type="text" name="province" value="<?php echo $v( 'province' ); ?>" maxlength="2" pattern="[A-Za-z]{2}" title="Sigla di 2 lettere, per esempio NA" autocomplete="address-level1" autocapitalize="characters" spellcheck="false" required></div>
	<div><label for="country">Paese</label>
	<select id="country" name="country" class="field" autocomplete="country"><option value="IT" selected>Italia</option></select></div>
</div>
<div class="form-grid two">
	<div><label for="sdi_code">Codice destinatario <span class="muted">(facoltativo)</span></label><input id="sdi_code" type="text" name="sdi_code" value="<?php echo $v( 'sdi_code' ); ?>" maxlength="7" autocapitalize="characters" spellcheck="false"></div>
	<div><label for="pec">PEC <span class="muted">(facoltativa)</span></label><input id="pec" type="email" name="pec" value="<?php echo $v( 'pec' ); ?>" maxlength="190"></div>
</div>
<p class="hint">Servono per emettere la fattura elettronica. Se non hai né il codice destinatario né la PEC puoi lasciarli vuoti: la fattura la trovi comunque nell'area riservata.</p>
