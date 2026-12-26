/**
 * Lynbro Image Optimizer — Images page behaviour.
 *
 * Per-row "Resize to optimal" on the device-sizes table, revealing the shared
 * bulk progress when "Right-size all oversized" runs, and auto-starting a device
 * scan when the Dashboard links here with ?lio_run=device.
 */
( function ( $ ) {
	'use strict';

	$( function () {
		// Reveal the shared bulk progress block when a bulk action starts.
		$( document ).on( 'click', '#lio-start-rightsize, #lio-start-scan', function () {
			$( '.lynbro-io-images-bulk' ).removeAttr( 'hidden' );
		} );

		// Auto-start a device scan when arriving from the Dashboard CTA.
		try {
			var params = new URLSearchParams( window.location.search );
			if ( 'device' === params.get( 'lio_run' ) ) {
				var startBtn = document.getElementById( 'lio-device-start' );
				if ( startBtn ) {
					startBtn.scrollIntoView( { block: 'center' } );
					startBtn.click();
				}
			}
		} catch ( e ) {} // eslint-disable-line no-empty

		// Per-row "Resize to optimal" on the Device sizes report.
		var rs = window.lynbroImageOptimizerRightsize || null;
		if ( rs ) {
			$( document ).on( 'click', '.lio-rightsize', function () {
				var $btn = $( this );
				var id = $btn.data( 'attachment' );
				var $out = $btn.siblings( '.lio-rightsize-result' );
				if ( ! id || $btn.prop( 'disabled' ) ) {
					return;
				}
				$btn.prop( 'disabled', true );
				$out.text( rs.i18n.working );
				$.post( rs.ajaxUrl, {
					action: 'lynbro_image_optimizer_rightsize',
					nonce: rs.nonce,
					attachment_id: id
				} ).done( function ( res ) {
					if ( res && res.success ) {
						$out.text( res.data.message || rs.i18n.done );
						$btn.remove();
					} else {
						$out.text( ( res && res.data && res.data.message ) || rs.i18n.error );
						$btn.prop( 'disabled', false );
					}
				} ).fail( function () {
					$out.text( rs.i18n.error );
					$btn.prop( 'disabled', false );
				} );
			} );
		}
	} );
} )( jQuery );
