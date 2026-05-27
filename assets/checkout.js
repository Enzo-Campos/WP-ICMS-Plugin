/**
 * ICMS-ST PJ — frontend do checkout.
 *
 * Ao mudar o select de billing_persontype:
 *  - loga a opção escolhida no console;
 *  - força o update_checkout do WooCommerce para recalcular fees/totais.
 */
( function ( $ ) {
	'use strict';

	$( function () {
		var $body = $( document.body );

		// Delegação de evento: cobre o select mesmo quando o DOM é re-renderizado.
		$body.on( 'change', '#billing_persontype, [name="billing_persontype"]', function () {
			var valor = $( this ).val();
			console.log( '[ICMS-ST PJ] billing_persontype alterado para:', valor );

			// Dispara o recálculo do checkout (refaz o AJAX update_checkout).
			$body.trigger( 'update_checkout' );
		} );
	} );
} )( jQuery );
