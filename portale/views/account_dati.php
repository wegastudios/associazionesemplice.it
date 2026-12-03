<?php
/** @var string $error @var array $old @var string $next */
$old  = $old ?? array();
$next = (string) ( $next ?? '' );
parse_str( (string) parse_url( $next, PHP_URL_QUERY ), $nq );
?>
<section class="page"><div class="wrap page-narrow">
	<div class="panel">
		<h1>Dati di fatturazione</h1>
		<p class="muted"><?php echo '' !== $next ? 'Prima di pagare ci servono i dati per la fattura.' : 'Questi dati finiscono sulle tue fatture.'; ?></p>
		<?php if ( '' !== (string) ( $error ?? '' ) ) : ?><p class="notice err" role="alert"><?php echo e( $error ); ?></p><?php endif; ?>
		<form method="post" action="/account/dati">
			<input type="hidden" name="csrf" value="<?php echo e( Portale\App::csrf() ); ?>">
			<?php if ( ! empty( $nq['plan'] ) ) : ?><input type="hidden" name="plan" value="<?php echo e( (string) $nq['plan'] ); ?>"><input type="hidden" name="period" value="<?php echo e( (string) ( $nq['period'] ?? '' ) ); ?>"><?php endif; ?>
			<?php include __DIR__ . '/_billing_fields.php'; ?>
			<button class="btn big block" type="submit"><?php echo '' !== $next ? 'Salva e vai al pagamento' : 'Salva'; ?></button>
		</form>
	</div>
</div></section>
