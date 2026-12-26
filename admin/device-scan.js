/**
 * Lynbro Image Optimizer — device-scan crawler (admin side).
 *
 * Drives the responsive device-size measurement entirely client-side:
 *   1. POST /start  → get the page list, breakpoints and a per-scan token.
 *   2. For each page × breakpoint, size a hidden same-origin iframe to the
 *      breakpoint width and load the page with the scan token + breakpoint in
 *      the query string.
 *   3. The page's measurement script (gated server-side by the token) posts its
 *      results back to REST and signals us via postMessage; we then advance.
 *   4. If a page cannot be framed (X-Frame-Options DENY / CSP frame-ancestors)
 *      the iframe never signals; a per-cell timeout marks it "could not measure"
 *      and the crawl continues — one stubborn page never breaks the scan.
 *
 * The crawl is throttled to one iframe at a time so it never hammers the site.
 */
( function () {
	'use strict';

	var cfg = window.lynbroImageOptimizerDevice || {};
	var state = {
		pages: [],
		breakpoints: [],
		token: '',
		flag: 'lio_devscan',
		queue: [],
		index: 0,
		measured: 0,
		failed: 0,
		running: false
	};

	function el( id ) {
		return document.getElementById( id );
	}

	function setStatus( text ) {
		var node = el( 'lio-device-status' );
		if ( node ) {
			node.textContent = text;
		}
	}

	function setProgress( done, total ) {
		var pct = total > 0 ? Math.round( ( done / total ) * 100 ) : 0;
		var fill = el( 'lio-device-fill' );
		if ( fill ) {
			fill.style.width = pct + '%';
		}
		var txt = el( 'lio-device-progress' );
		if ( txt ) {
			txt.textContent = done + ' / ' + total;
		}
	}

	/**
	 * Build the work queue: every page crossed with every breakpoint.
	 */
	function buildQueue() {
		state.queue = [];
		state.pages.forEach( function ( page ) {
			state.breakpoints.forEach( function ( bp ) {
				state.queue.push( { page: page, bp: bp } );
			} );
		} );
		state.index = 0;
	}

	/**
	 * Compose the front-end URL for a page + breakpoint, carrying the scan token.
	 */
	function scanUrl( page, bp ) {
		var sep = page.url.indexOf( '?' ) === -1 ? '?' : '&';
		return page.url + sep +
			encodeURIComponent( state.flag ) + '=1' +
			'&lio_token=' + encodeURIComponent( state.token ) +
			'&lio_bp=' + encodeURIComponent( bp.key );
	}

	var frame = null;
	var cellTimer = null;
	var cellSettled = false;

	function makeFrame() {
		var f = document.createElement( 'iframe' );
		f.setAttribute( 'aria-hidden', 'true' );
		f.style.position = 'fixed';
		f.style.left = '-10000px';
		f.style.top = '0';
		f.style.border = '0';
		f.style.visibility = 'hidden';
		document.body.appendChild( f );
		return f;
	}

	/**
	 * Process the next page × breakpoint cell.
	 */
	function next() {
		if ( ! state.running ) {
			return;
		}
		if ( state.index >= state.queue.length ) {
			finish();
			return;
		}

		var cell = state.queue[ state.index ];
		setProgress( state.index, state.queue.length );
		setStatus(
			cfg.i18n.measuring
				.replace( '%1$s', cell.page.title || cell.page.url )
				.replace( '%2$s', cell.bp.key )
		);

		cellSettled = false;
		if ( ! frame ) {
			frame = makeFrame();
		}
		// Size the iframe to the breakpoint viewport so media queries fire.
		frame.style.width = cell.bp.width + 'px';
		frame.style.height = '1200px';

		// Per-cell timeout: framing blocked or slow page → skip gracefully.
		cellTimer = window.setTimeout( function () {
			if ( cellSettled ) {
				return;
			}
			cellSettled = true;
			state.failed++;
			advance();
		}, cfg.cellTimeout || 12000 );

		try {
			frame.src = scanUrl( cell.page, cell.bp );
		} catch ( e ) {
			cellSettled = true;
			state.failed++;
			advance();
		}
	}

	function advance() {
		if ( cellTimer ) {
			window.clearTimeout( cellTimer );
			cellTimer = null;
		}
		state.index++;
		// Throttle: small gap between iframe loads so we never hammer the site.
		window.setTimeout( next, cfg.throttle || 400 );
	}

	/**
	 * Receive the "I measured" signal from a scan iframe.
	 */
	function onMessage( ev ) {
		if ( ev.origin !== window.location.origin ) {
			return;
		}
		var data = ev.data;
		if ( ! data || ! data.lynbroIoMeasure ) {
			return;
		}
		if ( cellSettled ) {
			return;
		}
		cellSettled = true;
		state.measured += ( data.count || 0 );
		advance();
	}

	function finish() {
		state.running = false;
		setProgress( state.queue.length, state.queue.length );
		if ( frame && frame.parentNode ) {
			frame.parentNode.removeChild( frame );
			frame = null;
		}
		// Pull the final summary counts.
		fetch( cfg.resultsUrl, {
			credentials: 'same-origin',
			headers: { 'X-WP-Nonce': cfg.restNonce }
		} ).then( function ( r ) {
			return r.json();
		} ).then( function ( res ) {
			var msg = cfg.i18n.done;
			if ( res ) {
				msg = cfg.i18n.summary
					.replace( '%1$d', res.measured )
					.replace( '%2$d', res.oversized )
					.replace( '%3$s', res.waste );
			}
			if ( state.failed > 0 ) {
				msg += ' ' + cfg.i18n.skipped.replace( '%d', state.failed );
			}
			setStatus( msg );
			var reload = el( 'lio-device-reload' );
			if ( reload ) {
				reload.style.display = '';
			}
		}, function () {
			setStatus( cfg.i18n.done );
		} );
	}

	function start() {
		if ( state.running ) {
			return;
		}
		state.running = true;
		state.measured = 0;
		state.failed = 0;
		setStatus( cfg.i18n.starting );
		setProgress( 0, 1 );

		fetch( cfg.startUrl, {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'X-WP-Nonce': cfg.restNonce }
		} ).then( function ( r ) {
			return r.json();
		} ).then( function ( res ) {
			if ( ! res || ! res.token || ! res.pages || ! res.pages.length ) {
				state.running = false;
				setStatus( cfg.i18n.noPages );
				return;
			}
			state.token = res.token;
			state.flag = res.flag || 'lio_devscan';
			state.pages = res.pages;
			state.breakpoints = res.breakpoints;
			buildQueue();
			window.addEventListener( 'message', onMessage, false );
			next();
		}, function () {
			state.running = false;
			setStatus( cfg.i18n.error );
		} );
	}

	document.addEventListener( 'DOMContentLoaded', function () {
		var btn = el( 'lio-device-start' );
		if ( btn ) {
			btn.addEventListener( 'click', function ( e ) {
				e.preventDefault();
				start();
			} );
		}
	} );
} )();
