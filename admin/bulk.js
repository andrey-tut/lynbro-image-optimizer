/**
 * Lynbro Image Optimizer — bulk page client.
 *
 * Drives the batched job: start, then step repeatedly until done, updating the
 * progress bar. Each request carries the nonce; the server enforces capability.
 */
( function ( $ ) {
	'use strict';

	var cfg = window.lynbroImageOptimizerBulk || {};
	var busy = false;

	function setProgress( data ) {
		$( '#lio-progress-fill' ).css( 'width', ( data.percent || 0 ) + '%' );
		var text = data.processed + ' / ' + data.total;
		if ( data.saved ) {
			text += ' · ' + data.saved;
		}
		$( '#lio-progress-text' ).text( text );
	}

	function step() {
		$.post( cfg.ajaxUrl, {
			action: 'lynbro_image_optimizer_step',
			nonce: cfg.nonce
		} ).done( function ( res ) {
			if ( ! res || ! res.success ) {
				busy = false;
				$( '#lio-progress-text' ).text( cfg.i18n.error );
				return;
			}
			setProgress( res.data );
			if ( 'done' === res.data.status ) {
				busy = false;
				$( '#lio-progress-text' ).text( res.data.note ? cfg.i18n.done + ' ' + res.data.note : cfg.i18n.done );
			} else {
				step();
			}
		} ).fail( function () {
			busy = false;
			$( '#lio-progress-text' ).text( cfg.i18n.error );
		} );
	}

	function start( kind ) {
		if ( busy ) {
			return;
		}
		busy = true;
		$( '#lio-progress-text' ).text( cfg.i18n.starting );
		$.post( cfg.ajaxUrl, {
			action: 'lynbro_image_optimizer_start',
			nonce: cfg.nonce,
			kind: kind
		} ).done( function ( res ) {
			if ( ! res || ! res.success ) {
				busy = false;
				$( '#lio-progress-text' ).text( cfg.i18n.error );
				return;
			}
			setProgress( res.data );
			$( '#lio-progress-text' ).text( cfg.i18n.running );
			step();
		} ).fail( function () {
			busy = false;
			$( '#lio-progress-text' ).text( cfg.i18n.error );
		} );
	}

	$( function () {
		$( '#lio-start-optimize' ).on( 'click', function () {
			start( 'optimize' );
		} );
		$( '#lio-start-scan' ).on( 'click', function () {
			start( 'scan' );
		} );
		$( '#lio-start-rightsize' ).on( 'click', function () {
			start( 'rightsize' );
		} );
	} );
} )( jQuery );
