<?php
/** @var string $error @var string $email @var ?string $blocker @var array $subs */
$paid = array_filter( (array) $subs, function ( $s ) {
	return 'free' !== $s['provider'] && 'trial' !== $s['provider'] && in_array( $s['status'], array( 'active', 'past_due' ), true );
} );
?>
<section class="page"><div class="wrap page-narrow">
	<div class="panel">
		<h1>Elimina il tuo account</h1>
		<p>Stai per eliminare l'account <b><?php echo e( $email ); ?></b>. Succede subito e non si può annullare:</p>
		<ul>
			<li>spariscono i tuoi dati, le tue licenze (anche sul server licenze) e la cronologia degli scarichi;</li>
			<li>le chiavi smettono di funzionare sui tuoi siti;</li>
			<li>non potrai più scaricare i pacchetti dal portale.</li>
		</ul>
		<?php if ( $paid ) : ?><p class="notice" role="status">Hai una licenza a pagamento: il periodo già pagato <b>non viene rimborsato</b>. Se vuoi un rimborso scrivici prima, dalla pagina Contatti.</p><?php endif; ?>
		<?php if ( '' !== (string) ( $error ?? '' ) ) : ?><p class="notice err" role="alert"><?php echo e( $error ); ?></p><?php endif; ?>
		<?php if ( $blocker ) : ?>
			<p class="notice" role="status"><?php echo e( $blocker ); ?></p>
			<a class="btn" href="/account">Torna al tuo account</a>
		<?php else : ?>
			<form method="post" action="/account/elimina" onsubmit="return confirm('Eliminare definitivamente il tuo account?')">
				<input type="hidden" name="csrf" value="<?php echo e( Portale\App::csrf() ); ?>">
				<label for="del-email">Per confermare scrivi la tua email</label>
				<input id="del-email" type="email" name="email" autocomplete="off" required placeholder="<?php echo e( $email ); ?>">
				<div class="row-actions"><button class="btn danger" type="submit">Elimina il mio account</button> <a class="btn alt" href="/account">Annulla</a></div>
			</form>
		<?php endif; ?>
	</div>
</div></section>
