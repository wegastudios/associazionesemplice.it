<?php /** @var array $subs @var string $email @var array $trial @var int $trial_days @var string $trial_label @var Portale\Billing $billing @var bool $is_admin @var array $releases @var string $name @var bool $has_password @var bool $via_link @var string $flash */
$csrf = Portale\App::csrf();
?>
<section class="page"><div class="wrap" style="max-width:860px">
	<div class="account-head">
		<div><h1>Il tuo account</h1><div class="muted"><?php echo e( $email ); ?></div></div>
		<div style="display:flex;gap:10px;flex-wrap:wrap">
			<?php if ( $is_admin ) : ?><a class="btn small" href="/wordpress/admin">Gestione</a><?php endif; ?>
			<?php if ( Portale\Identity::current() ) : ?><a class="btn small" href="/account/profilo">Profilo e sicurezza</a><?php endif; ?>
			<form method="post" action="<?php echo ! empty( $areas ) ? "/account/esci" : "/esci"; ?>"><input type="hidden" name="csrf" value="<?php echo e( $csrf ); ?>"><button class="btn alt small" type="submit">Esci</button></form>
		</div>
	</div>
	<?php if ( ! empty( $flash ) ) : ?><div class="flash" role="status"><?php echo e( $flash ); ?></div><?php endif; ?>
	<?php $unconfirmed = ! empty( $unconfirmed ); if ( $unconfirmed ) : ?><div class="notice" role="status"><b>Conferma la tua email.</b> Ti abbiamo scritto un link: aprilo e la chiave della licenza compare qui sotto. <form method="post" action="/account/conferma-email" style="display:inline"><input type="hidden" name="csrf" value="<?php echo e( $csrf ); ?>"><button class="linklike" type="submit">Rimanda il link</button></form></div><?php endif; ?>
	<?php $areas = $areas ?? array(); include __DIR__ . "/_areas.php"; ?>
	<div class="sub">
		<div class="sub-top"><h2>Il tuo nome</h2></div>
		<form method="post" action="/account/nome" class="domain-form" style="display:flex;gap:10px;flex-wrap:wrap;align-items:flex-end">
			<input type="hidden" name="csrf" value="<?php echo e( $csrf ); ?>">
			<div style="flex:1;min-width:220px"><label for="acc-name" style="margin-top:0">Nome e cognome</label><input id="acc-name" type="text" name="name" value="<?php echo e( $name ?? '' ); ?>" maxlength="150" autocomplete="name" placeholder="Come vuoi essere chiamato"></div>
			<button class="btn alt" type="submit">Salva</button>
		</form>
		<p class="hint">Lo useremo nelle richieste di supporto, che si aprono già con il tuo nome e la tua email.</p>
	</div>
	<div class="sub">
		<div class="sub-top"><h2>Password</h2><?php if ( $has_password ) : ?><span class="badge">Impostata</span><?php else : ?><span class="badge warn">Da impostare</span><?php endif; ?></div>
		<?php if ( ! $has_password ) : ?><p class="muted small" style="margin:0 0 6px">Scegli una password per entrare con email e password, senza aspettare il link.</p><?php endif; ?>
		<details<?php echo $has_password ? '' : ' open'; ?>><summary class="muted small"><?php echo $has_password ? 'Cambia la password' : 'Imposta la password'; ?></summary>
		<form method="post" action="/account/password" class="domain-form" style="display:block;margin-top:10px">
			<input type="hidden" name="csrf" value="<?php echo e( $csrf ); ?>">
			<?php if ( $has_password && ! $via_link ) : ?><label for="pw-cur">Password attuale</label><input id="pw-cur" type="password" name="current" autocomplete="current-password" required><?php endif; ?>
			<label for="pw-new">Nuova password</label><input id="pw-new" type="password" name="password" autocomplete="new-password" minlength="<?php echo (int) Portale\Settings::limit( 'password_min' ); ?>" required>
			<label for="pw-conf">Ripeti la nuova password</label><input id="pw-conf" type="password" name="confirm" autocomplete="new-password" required>
			<p class="hint">Almeno <?php echo (int) Portale\Settings::limit( 'password_min' ); ?> caratteri.</p>
			<button class="btn" type="submit" style="margin-top:8px">Salva la password</button>
		</form></details>
	</div>
	<?php foreach ( (array) ( $saas ?? array() ) as $g ) : $gl = Portale\SaasAccount::stateLabel( $g['state'] ); ?>
	<div class="sub" id="<?php echo $g === reset( $saas ) ? 'gestionale' : 'gestionale-' . e( $g['id'] ); ?>">
		<div class="sub-top"><h2>Gestionale · <?php echo e( $g['org_name'] ); ?></h2><span class="badge <?php echo e( $gl[1] ); ?>"><?php echo e( $gl[0] ); ?></span></div>
		<div class="facts">
			<div><span>Piano</span><b><?php echo e( $g['plan'] ); ?> · <?php echo 'year' === $g['period'] ? 'annuale' : 'mensile'; ?></b></div>
			<div><span>Soci</span><b><?php echo (int) $g['members']; ?></b></div>
			<div><span>Importo</span><b><?php echo e( money( $g['total'] ) ); ?> <small class="muted"><?php echo 'exempt' === ( $g['vat_mode'] ?? '' ) ? 'senza IVA' : 'IVA inclusa'; ?></small></b></div>
			<?php if ( '' !== $g['until'] ) : ?><div><span><?php echo 'trial' === $g['status'] ? 'La prova finisce il' : ( ! empty( $g['cancel_at_period_end'] ) ? 'Attivo fino al' : 'Prossimo rinnovo' ); ?></span><b><?php echo e( date_it( $g['until'] ) ); ?></b></div><?php endif; ?>
		</div>
		<?php if ( 'pending' === $g['state'] ) : ?><p class="hint">Stiamo preparando il gestionale: di solito basta qualche minuto. Ricarica la pagina tra poco.</p><?php endif; ?>
		<?php if ( ! empty( $g['re'] ) ) : $re = $g['re']; ?>
		<p class="hint"><b>Il gestionale di <?php echo e( $g['org_name'] ); ?> è sospeso<?php echo '' !== $re['since'] ? ' dal ' . e( date_it( $re['since'] ) ) : ''; ?>.</b><?php echo '' !== $re['delete_on'] ? ' I dati restano conservati fino al ' . e( date_it( $re['delete_on'] ) ) . '.' : ''; ?></p>
		<?php endif; ?>
		<?php if ( 'trial' === $g['status'] && '' !== $g['until'] && $g['until'] < gmdate( 'Y-m-d' ) ) : ?>
		<p class="hint"><b>La prova è finita.</b> Puoi ancora entrare e consultare i dati, ma non modificarli: scegli un piano per riprendere.</p>
		<?php endif; ?>
		<div class="actions">
			<?php if ( 'trial' === $g['status'] ) : ?>
			<a class="btn" href="/saas/acquista?convert=<?php echo e( $g['id'] ); ?>">Scegli un piano</a>
			<?php endif; ?>
			<?php if ( ! empty( $g['re'] ) ) : ?>
			<form method="post" action="/account/gestionale-riattiva" onsubmit="<?php echo js_confirm( 'Riattivare il piano ' . $g['plan'] . '? ' . ( $g['re']['pay_now'] ? 'Paghi ' . money( $g['re']['total'] ) . ' adesso e il gestionale torna subito disponibile.' : 'ti portiamo al pagamento di ' . money( $g['re']['total'] ) . ' e il gestionale torna disponibile appena è fatto.' ) ); ?>"><input type="hidden" name="csrf" value="<?php echo e( $csrf ); ?>"><input type="hidden" name="id" value="<?php echo e( $g['id'] ); ?>"><input type="hidden" name="seen_total" value="<?php echo (int) $g['re']['total']; ?>"><button class="btn" type="submit">Riattiva</button></form>
			<?php endif; ?>
			<?php if ( '' !== $g['url'] && 'pending' !== $g['state'] ) : ?><a class="btn" href="<?php echo e( $g['url'] ); ?>">Apri il gestionale</a><?php endif; ?>
			<?php if ( Portale\SaasAccount::manageEnabled() && 'pending' !== $g['state'] ) : ?><a class="btn alt" href="/account/gestionale/<?php echo e( $g['id'] ); ?>">Gestisci</a><?php endif; ?>
			<?php if ( 'stripe' === $g['provider'] && $g['provider_customer'] ) : ?>
			<form method="post" action="/account/gestionale-fatturazione"><input type="hidden" name="csrf" value="<?php echo e( $csrf ); ?>"><input type="hidden" name="id" value="<?php echo e( $g['id'] ); ?>"><button class="btn alt" type="submit">Fatture e metodo di pagamento</button></form>
			<?php endif; ?>
			<?php if ( 'active' === $g['status'] && empty( $g['cancel_at_period_end'] ) && 'cancelled' !== $g['state'] ) : ?>
			<form method="post" action="/account/gestionale-disdici" onsubmit="return confirm('Disdire il rinnovo automatico? Il gestionale resta attivo fino alla scadenza già pagata.')"><input type="hidden" name="csrf" value="<?php echo e( $csrf ); ?>"><input type="hidden" name="id" value="<?php echo e( $g['id'] ); ?>"><button class="btn alt" type="submit">Disdici il rinnovo</button></form>
			<?php endif; ?>
		</div>
	</div>
	<?php endforeach; ?>
	<?php if ( ! $subs && empty( $saas ) ) : ?>
		<div class="sub empty"><div class="ico" style="margin:0 auto 16px"><?php echo icon( 'key' ); ?></div><h2>Nessuna licenza, per ora</h2><p class="muted">Parti dal piano gratuito oppure scegli un piano Pro.</p>
		<a class="btn" href="/free">Licenza gratuita</a> <a class="btn alt" href="/prezzi">Vedi i piani</a></div>
	<?php endif; ?>
	<?php if ( ! empty( $releases ) ) : ?>
	<div class="sub">
		<div class="sub-top"><h2>Scarica il plugin</h2></div>
		<?php foreach ( $releases as $prod => $list ) : if ( ! $list ) { continue; } ?>
			<p style="margin:12px 0 6px"><b><?php echo e( Portale\Releases::PRODUCTS[ $prod ][1] ); ?></b> <span class="muted small">versione <?php echo e( $list[0]['version'] ); ?> · <?php echo e( date_it( $list[0]['created_at'] ) ); ?></span></p>
			<?php if ( 'free' === $prod ) : ?>
			<a class="btn" href="https://wordpress.org/plugins/associazionesemplice/">Scarica la <?php echo e( $list[0]['version'] ); ?> da WordPress.org</a>
			<?php else : ?>
			<a class="btn" href="/scarica/<?php echo e( $prod ); ?>/<?php echo e( $list[0]['version'] ); ?>">Scarica la <?php echo e( $list[0]['version'] ); ?></a>
			<?php endif; ?>
			<?php if ( count( $list ) > 1 ) : ?>
			<details style="margin-top:10px"><summary class="muted small">Versioni precedenti, per tornare indietro</summary>
				<ul class="muted small" style="margin:8px 0 0;padding-left:18px"><?php foreach ( array_slice( $list, 1 ) as $r ) : ?><li><a href="/scarica/<?php echo e( $prod ); ?>/<?php echo e( $r['version'] ); ?>"><?php echo e( $r['version'] ); ?></a> · <?php echo e( date_it( $r['created_at'] ) ); ?><?php echo $r['note'] ? ' · ' . e( $r['note'] ) : ''; ?></li><?php endforeach; ?></ul>
			</details>
			<?php endif; ?>
		<?php endforeach; ?>
		<p class="hint"><b>L'ultima versione del plugin gratuito si scarica da <a href="https://wordpress.org/plugins/associazionesemplice/">WordPress.org</a></b> (Plugin → Aggiungi nuovo) e si aggiorna da lì. Da qui, con la licenza in regola, scarichi le versioni precedenti (dalla 1.4.0 in poi) se WordPress.org non le mette a disposizione. Il Pro è solo qui.</p>
		<p class="hint"><b>Aggiorna sempre insieme il plugin gratuito e il Pro:</b> se ne aggiorni uno solo, WordPress mostra un avviso finché non aggiorni anche l'altro. Il Pro si aggiorna da WordPress (Bacheca → Aggiornamenti); da qui scarichi lo zip se vuoi installarlo a mano con <b>Plugin → Aggiungi nuovo → Carica plugin</b>. Per tornare a una versione precedente carichi il suo zip: i dati restano.</p>
	</div>
	<?php endif; ?>
	<?php foreach ( $subs as $s ) :
		$key = '';
		if ( ! empty( $s['license_key_enc'] ) ) { try { $key = Portale\Secrets::open( $s['license_key_enc'] ); } catch ( \Throwable $e ) { $key = ''; } }
		if ( $unconfirmed ) { $key = ''; } // la chiave si vede solo a email confermata
		$label =Portale\Config::get( 'plans.' . $s['plan_code'] . '.label', $s['plan_code'] );
		$st    = sub_status( $s );
		$exp   = $s['expires_at'] ? strtotime( $s['expires_at'] . ' UTC' ) : 0;
		$days  = $exp ? (int) ceil( ( $exp - time() ) / 86400 ) : null;
		$rec   = $billing->isRecurring( $s );
		$over  = $exp && $exp < time();
	?>
	<div class="sub">
		<div class="sub-top"><h2><?php echo e( $label ); ?></h2><span class="badge <?php echo e( $st[1] ); ?>"><?php echo e( $st[0] ); ?></span><span class="muted small"><?php echo e( sub_kind( $s ) ); ?></span></div>
		<?php if ( $key ) : ?>
			<label style="margin-top:0">Chiave di licenza</label>
			<div class="keybox"><code><?php echo e( $key ); ?></code><button class="btn alt small" type="button" data-copy="<?php echo e( $key ); ?>">Copia</button></div>
			<p class="hint">Incollala in Associazione Semplice → Impostazioni → Licenza, nel tuo sito WordPress.<?php echo 'trial' === $s['provider'] ? ' Questa è la chiave di prova: alla fine della prova rimetti quella gratuita.' : ''; ?></p>
		<?php endif; ?>
		<div class="facts">
			<div><span>Dominio</span><b><?php echo e( $s['domain'] ); ?></b></div>
			<?php if ( $exp ) : ?><div><span><?php echo $over ? 'Scaduta il' : ( $rec && ! $s['cancel_at_period_end'] ? 'Prossimo rinnovo' : 'Valida fino al' ); ?></span><b><?php echo e( date( 'd/m/Y', $exp ) ); ?></b><?php if ( null !== $days && $days >= 0 && $days <= 30 ) : ?> <span class="muted">(tra <?php echo (int) $days; ?> giorni)</span><?php endif; ?></div><?php endif; ?>
			<?php if ( $s['cancel_at_period_end'] ) : ?><div><span>Rinnovo</span><b>Disdetto</b></div><?php elseif ( $rec && 'active' === $s['status'] ) : ?><div><span>Rinnovo</span><b>Automatico</b></div><?php elseif ( in_array( $s['provider'], array( 'stripe', 'paypal' ), true ) ) : ?><div><span>Rinnovo</span><b>Manuale</b></div><?php endif; ?>
		</div>

		<?php if ( ! empty( $trial[ $s['id'] ] ) ) : ?>
		<div class="trial-box">
			<p><b>Prova <?php echo e( $trial_label ); ?> gratis per <?php echo (int) $trial_days; ?> giorni</b><br><span class="muted small">Una sola volta per licenza. Riceverai una chiave di prova da incollare nel plugin; alla fine rimetti quella gratuita o scegli un piano.</span></p>
			<form method="post" action="/account/prova"><input type="hidden" name="csrf" value="<?php echo e( $csrf ); ?>"><input type="hidden" name="id" value="<?php echo e( $s['id'] ); ?>"><button class="btn" type="submit">Attiva la prova</button></form>
		</div>
		<?php endif; ?>

		<?php
		$pc_reason = in_array( $s['provider'], array( 'stripe', 'paypal' ), true ) && $key ? $billing->planChange()->reason( $s ) : 'no';
		$pc_opts   = null === $pc_reason ? $billing->planChange()->options( $s ) : array();
		$pc_next   = ! empty( $s['next_plan'] ) ? (string) Portale\Config::get( 'plans.' . $s['next_plan'] . '.label', $s['next_plan'] ) : '';
		?>
		<?php if ( $pc_next ) : ?>
		<div class="trial-box">
			<p><b>Dal prossimo rinnovo passi a <?php echo e( $pc_next ); ?></b><br><span class="muted small">Fino al <?php echo e( date( 'd/m/Y', $exp ) ); ?> la licenza resta com'è; poi cambiano piano e prezzo. La chiave non cambia.</span></p>
			<form method="post" action="/account/piano-annulla" style="display:flex;gap:8px;flex-wrap:wrap"><input type="hidden" name="csrf" value="<?php echo e( $csrf ); ?>"><input type="hidden" name="id" value="<?php echo e( $s['id'] ); ?>"><button class="btn alt small" type="submit">Annulla il cambio</button></form>
		</div>
		<?php elseif ( $pc_opts ) : ?>
		<div class="trial-box">
			<p><b>Cambia piano</b><br><span class="muted small">La chiave e la scadenza (<?php echo e( date( 'd/m/Y', $exp ) ); ?>) non cambiano. Passando a un piano superiore paghi ora solo la differenza fino alla scadenza; passando a uno inferiore il cambio vale dal prossimo rinnovo.</span></p>
			<?php foreach ( $pc_opts as $o ) : ?>
			<form method="post" action="<?php echo $o['up'] ? '/account/piano' : '/account/piano-programma'; ?>" style="margin-top:8px"<?php if ( ! $o['up'] ) : ?> onsubmit="<?php echo js_confirm( 'Dal prossimo rinnovo la licenza passa a ' . $o['label'] . ': le funzioni in più si disattivano, i dati restano. Confermi?' ); ?>"<?php endif; ?>><input type="hidden" name="csrf" value="<?php echo e( $csrf ); ?>"><input type="hidden" name="id" value="<?php echo e( $s['id'] ); ?>"><input type="hidden" name="to" value="<?php echo e( $o['plan'] ); ?>">
				<button class="btn <?php echo $o['up'] ? '' : 'alt'; ?>" type="submit"><?php echo $o['up'] ? 'Passa a ' . e( $o['label'] ) . ' · paghi ' . e( number_format( $o['pay'] / 100, 2, ',', '.' ) ) . ' € ora' : 'Passa a ' . e( $o['label'] ) . ' dal prossimo rinnovo'; ?></button></form>
			<?php endforeach; ?>
		</div>
		<?php elseif ( is_string( $pc_reason ) && 'no' !== $pc_reason && 'paypal' === $s['provider'] && $rec ) : ?>
		<p class="hint"><?php echo e( $pc_reason ); ?></p>
		<?php endif; ?>

		<?php if ( in_array( $s['provider'], array( 'stripe', 'paypal' ), true ) && ! $rec && $key ) : ?>
		<div class="trial-box">
			<p><b>Rinnova <?php echo 'year' === $s['period'] ? 'per un altro anno' : 'per un altro mese'; ?></b><br><span class="muted small">Pagamento singolo: la chiave resta la stessa, la scadenza si sposta in avanti.</span></p>
			<form method="post" action="/account/rinnova" style="display:flex;gap:8px;flex-wrap:wrap"><input type="hidden" name="csrf" value="<?php echo e( $csrf ); ?>"><input type="hidden" name="id" value="<?php echo e( $s['id'] ); ?>">
				<button class="btn" type="submit" name="provider" value="stripe">Paga con carta</button><button class="btn alt" type="submit" name="provider" value="paypal">Paga con PayPal</button></form>
		</div>
		<?php endif; ?>

		<div class="actions">
			<?php $lockUntil = $key ? Portale\Billing::domainUnlockAt( $s ) : null; if ( $key && $lockUntil ) : ?>
			<p class="hint" style="margin:0">Dominio cambiato il <?php echo e( date_it( $s["domain_changed_at"] ) ); ?>: potrai cambiarlo di nuovo dal <?php echo e( date_it( $lockUntil ) ); ?>. Se devi cambiarlo prima, scrivici dal supporto.</p>
			<?php elseif ( $key ) : ?>
			<form class="domain-form" method="post" action="/account/dominio">
				<input type="hidden" name="csrf" value="<?php echo e( $csrf ); ?>"><input type="hidden" name="id" value="<?php echo e( $s['id'] ); ?>">
				<div><label for="d<?php echo e( $s['id'] ); ?>">Cambia dominio</label>
				<input id="d<?php echo e( $s['id'] ); ?>" type="text" name="domain" placeholder="nuovodominio.it" autocapitalize="none" required></div>
				<button class="btn alt" type="submit">Aggiorna</button>
			</form>
			<?php endif; ?>
			<?php if ( 'stripe' === $s['provider'] && $s['provider_customer'] ) : ?>
			<form method="post" action="/account/fatturazione"><input type="hidden" name="csrf" value="<?php echo e( $csrf ); ?>"><input type="hidden" name="id" value="<?php echo e( $s['id'] ); ?>"><button class="btn alt" type="submit">Carta e fatture</button></form>
			<?php endif; ?>
			<?php if ( $rec && 'canceled' !== $s['status'] && ! $s['cancel_at_period_end'] ) : ?>
			<form method="post" action="/account/annulla" onsubmit="return confirm('Disdire il rinnovo automatico? La licenza resta valida fino alla scadenza.')"><input type="hidden" name="csrf" value="<?php echo e( $csrf ); ?>"><input type="hidden" name="id" value="<?php echo e( $s['id'] ); ?>"><button class="btn danger" type="submit">Disdici il rinnovo</button></form>
			<?php endif; ?>
		</div>
		<?php if ( $key ) : ?><p class="hint"><b>Siti di prova inclusi.</b> La licenza vale per il dominio registrato <b><?php echo e( $s['domain'] ); ?></b> e per tutti i suoi sottodomini e sottocartelle: puoi usarla anche su <code>staging.<?php echo e( $s['domain'] ); ?></code>, <code>test.<?php echo e( $s['domain'] ); ?></code>, <code>clone.<?php echo e( $s['domain'] ); ?></code> oppure <code><?php echo e( $s['domain'] ); ?>/staging</code>, con la stessa chiave e senza cambiare nulla.</p><?php endif; ?>
		<p class="hint">Dopo il cambio il vecchio dominio smette di funzionare, di norma, nel giro di un paio di giorni. Il cambio è libero, ma poi la chiave resta legata al nuovo dominio per <?php echo (int) Portale\Settings::limit( 'domain_lock_days' ); ?> giorni: dopo puoi cambiarlo di nuovo.</p>
	</div>
	<?php endforeach; ?>
	<p class="muted small" style="margin-top:28px"><a href="/account/elimina">Elimina il mio account</a></p>
</div></section>
