/**
 * Lynbro Image Optimizer — front-end device-size measurement.
 *
 * Loaded ONLY inside the admin device-scan crawl (gated server-side by a secret
 * per-scan token + an authenticated, capable user). It measures how large every
 * image actually renders in the current viewport, multiplies the CSS width by
 * the device pixel ratio for the simulated device, maps each image to its
 * attachment ID, and POSTs the result to the nonce-protected REST endpoint.
 *
 * No data about visitors is collected: only attachment IDs and rendered widths.
 */
( function () {
	'use strict';

	var cfg = window.lynbroImageOptimizerMeasure || {};
	if ( ! cfg.restUrl || ! cfg.token || ! cfg.breakpoint ) {
		return;
	}

	/**
	 * Extract the attachment ID for an element from the conventions WordPress
	 * uses: a wp-image-{ID} class, a data attribute, or — as a last resort — a
	 * size-suffixed uploads filename in the URL is matched server-side, so here
	 * we only need the reliable ID hints.
	 *
	 * @param {Element} el  The <img> (or element carrying a background image).
	 * @return {number} Attachment ID, or 0 if unknown.
	 */
	function attachmentId( el ) {
		// 1. wp-image-{ID} class (classic + block editor output).
		var cls = el.className || '';
		var m = /wp-image-(\d+)/.exec( cls );
		if ( m ) {
			return parseInt( m[ 1 ], 10 );
		}
		// 2. Explicit data attribute (our own + several themes/builders).
		var data = el.getAttribute( 'data-id' ) || el.getAttribute( 'data-attachment-id' ) || el.getAttribute( 'data-image-id' );
		if ( data && /^\d+$/.test( data ) ) {
			return parseInt( data, 10 );
		}
		// 3. Walk up to a wrapper that carries the id (gallery figures, etc.).
		var parent = el.closest ? el.closest( '[data-id],[data-attachment-id],.wp-image-1' ) : null;
		if ( parent ) {
			var pm = /wp-image-(\d+)/.exec( parent.className || '' );
			if ( pm ) {
				return parseInt( pm[ 1 ], 10 );
			}
			var pd = parent.getAttribute( 'data-id' ) || parent.getAttribute( 'data-attachment-id' );
			if ( pd && /^\d+$/.test( pd ) ) {
				return parseInt( pd, 10 );
			}
		}
		return 0;
	}

	/**
	 * Collect rendered measurements for every on-page image we can identify.
	 *
	 * @return {Array<{id:number,w:number}>}
	 */
	/**
	 * The on-page source URL of an element, used as a server-side fallback when
	 * the markup carries no attachment-id hint (common for featured/theme images).
	 *
	 * @param {Element} el The <img> element.
	 * @return {string} An absolute-or-relative image URL, or ''.
	 */
	function sourceUrl( el ) {
		if ( el.currentSrc ) {
			return el.currentSrc;
		}
		return el.getAttribute( 'src' ) || '';
	}

	function collect() {
		var best = {}; // key -> { w: maxWidth, id: attachmentId, u: url }.

		function consider( el ) {
			var id  = attachmentId( el );
			var url = sourceUrl( el );
			// Need at least one way to identify the image (ID hint or a URL the
			// server can map back to an attachment).
			if ( ! id && ! url ) {
				return;
			}
			var rect = el.getBoundingClientRect();
			var w = Math.round( rect.width );
			if ( w < 1 ) {
				return;
			}
			// Key by ID when known, otherwise by URL, so each image is counted once.
			var key = id ? 'id:' + id : 'u:' + url;
			if ( ! best[ key ] || w > best[ key ].w ) {
				best[ key ] = { w: w, id: id, u: url };
			}
		}

		var imgs = document.querySelectorAll( 'img' );
		var i;
		for ( i = 0; i < imgs.length; i++ ) {
			consider( imgs[ i ] );
		}

		// Background images that carry an attachment-id hint (cover blocks etc.).
		var bg = document.querySelectorAll( '[data-attachment-id],[data-image-id]' );
		for ( i = 0; i < bg.length; i++ ) {
			consider( bg[ i ] );
		}

		var items = [];
		for ( var k in best ) {
			if ( Object.prototype.hasOwnProperty.call( best, k ) ) {
				var b = best[ k ];
				items.push( { id: b.id, w: b.w, u: b.u } );
			}
		}
		return items;
	}

	/**
	 * Report collected measurements to the REST endpoint, then signal the parent
	 * crawler frame that this page/breakpoint is done.
	 */
	function report() {
		var payload = {
			token: cfg.token,
			breakpoint: cfg.breakpoint,
			dpr: window.devicePixelRatio || 1,
			items: collect()
		};

		var done = function () {
			try {
				if ( window.parent && window.parent !== window ) {
					window.parent.postMessage(
						{ lynbroIoMeasure: true, breakpoint: cfg.breakpoint, count: payload.items.length },
						window.location.origin
					);
				}
			} catch ( e ) {} // eslint-disable-line no-empty
		};

		if ( ! window.fetch ) {
			done();
			return;
		}

		fetch( cfg.restUrl, {
			method: 'POST',
			credentials: 'same-origin',
			headers: {
				'Content-Type': 'application/json',
				'X-WP-Nonce': cfg.restNonce
			},
			body: JSON.stringify( payload )
		} ).then( done, done );
	}

	// Measure after layout has settled (images sized, fonts applied).
	function run() {
		// Give late-loading/lazy images a brief moment to take their slot size.
		window.setTimeout( report, 600 );
	}

	if ( document.readyState === 'complete' ) {
		run();
	} else {
		window.addEventListener( 'load', run );
	}
} )();
