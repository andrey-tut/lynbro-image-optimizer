/**
 * AI module admin actions (vanilla JS, no jQuery dependency).
 *
 * - Test connection (never exposes the key; server-side only).
 * - Generate context-grounded metadata + "matches reality" verdict, with a
 *   cost preview confirmed before the billable call, then review + apply.
 * - Generate / edit / variant an image, with a cost preview, written as a new
 *   media library item.
 *
 * All requests carry the wp_rest nonce. No API key ever reaches the browser.
 */
( function () {
	'use strict';

	var cfg = window.lynbroImageOptimizerAI;
	if ( ! cfg ) {
		return;
	}
	var i18n = cfg.i18n;

	function $( id ) {
		return document.getElementById( id );
	}

	function attId() {
		var el = $( 'lio-ai-att' );
		var v = el ? parseInt( el.value, 10 ) : 0;
		return v > 0 ? v : 0;
	}

	function post( url, body ) {
		return fetch( url, {
			method: 'POST',
			credentials: 'same-origin',
			headers: {
				'Content-Type': 'application/json',
				'X-WP-Nonce': cfg.restNonce
			},
			body: JSON.stringify( body || {} )
		} ).then( function ( r ) {
			return r.json().then( function ( data ) {
				if ( ! r.ok ) {
					var msg = data && data.message ? data.message : i18n.error;
					throw new Error( msg );
				}
				return data;
			} );
		} );
	}

	function sprintf2( tpl, a, b ) {
		return tpl.replace( '%1$d', a ).replace( '%2$s', b );
	}

	function esc( s ) {
		var d = document.createElement( 'div' );
		d.textContent = s == null ? '' : String( s );
		return d.innerHTML;
	}

	/* --------------- Selected image (visual picker + preview) -------------- */
	var selected = { id: 0, thumb: '', name: '', dims: '' };

	function renderSelected() {
		var box = $( 'lio-ai-selected' );
		if ( ! box ) {
			return;
		}
		if ( ! selected.id ) {
			box.innerHTML = '<p class="description">' + esc( i18n.noImageSelected ) + '</p>';
			return;
		}
		var img = selected.thumb ? '<img src="' + esc( selected.thumb ) + '" alt="" class="lio-ai-thumb">' : '';
		box.innerHTML = '<div class="lio-ai-selected-row">' + img +
			'<div><strong>' + esc( i18n.workingOn ) + '</strong><br>' +
			esc( selected.name ) +
			( selected.dims ? ' <span class="description">(' + esc( selected.dims ) + ')</span>' : '' ) +
			'</div></div>';
	}

	function setSelected( att ) {
		if ( ! att ) {
			return;
		}
		selected.id = att.id || 0;
		var sizes = att.sizes || {};
		var t = sizes.medium || sizes.thumbnail || sizes.full || {};
		selected.thumb = t.url || att.url || att.icon || '';
		selected.name = att.filename || att.title || ( '#' + selected.id );
		selected.dims = ( att.width && att.height ) ? ( att.width + '×' + att.height ) : '';
		var hid = $( 'lio-ai-att' );
		if ( hid ) {
			hid.value = selected.id;
		}
		renderSelected();
	}

	var pickBtn = $( 'lio-ai-pick' );
	var frame = null;
	if ( pickBtn && window.wp && window.wp.media ) {
		pickBtn.addEventListener( 'click', function () {
			if ( ! frame ) {
				frame = window.wp.media( {
					title: i18n.mediaTitle,
					button: { text: i18n.mediaButton },
					library: { type: 'image' },
					multiple: false
				} );
				frame.on( 'select', function () {
					var sel = frame.state().get( 'selection' ).first();
					setSelected( sel ? sel.toJSON() : null );
				} );
			}
			frame.open();
		} );
	}

	// Advanced power-user path: typing an Attachment ID directly loads its preview
	// so picker and ID field stay in sync (the field lives in the <details>).
	( function () {
		var idEl = $( 'lio-ai-att' );
		if ( ! idEl || ! window.wp || ! window.wp.media ) {
			return;
		}
		var t = null;
		idEl.addEventListener( 'input', function () {
			var id = parseInt( idEl.value, 10 );
			if ( t ) {
				window.clearTimeout( t );
			}
			if ( ! ( id > 0 ) ) {
				return;
			}
			t = window.setTimeout( function () {
				var a = window.wp.media.attachment( id );
				a.fetch().then( function () {
					setSelected( a.toJSON() );
				} );
			}, 400 );
		} );
	} )();

	// Prefill: if an image ID came in the URL (from Images / Media row action),
	// load its preview so the user sees exactly which image they are working on.
	( function () {
		var hid = $( 'lio-ai-att' );
		var pre = hid ? parseInt( hid.value, 10 ) : 0;
		if ( pre > 0 && window.wp && window.wp.media ) {
			var a = window.wp.media.attachment( pre );
			a.fetch().then( function () {
				setSelected( a.toJSON() );
			} );
		} else {
			renderSelected();
		}
	} )();

	function fmtUsd( n ) {
		n = Number( n ) || 0;
		return n < 0.01 ? n.toFixed( 4 ) : n.toFixed( 2 );
	}

	// Ask the server for an estimate, then confirm (total + per-image).
	function confirmCost( kind, count ) {
		return post( cfg.rest.estimate, { kind: kind, count: count } ).then( function ( est ) {
			est = est || {};
			var msg = ( i18n.costConfirm || '' )
				.replace( '%1$s', fmtUsd( est.usd ) )
				.replace( '%2$d', count )
				.replace( '%3$s', fmtUsd( est.usd_per_op ) );
			return window.confirm( msg );
		} );
	}

	// Cost panel: a typical-cost line + a tiny "N images → ≈ $" calculator.
	( function () {
		var c = cfg.cost;
		if ( ! c ) {
			return;
		}
		var altPer = ( Number( c.textPerMtok ) || 0 ) * ( Number( c.metaTokens ) || 0 ) / 1000000;
		var imgPer = Number( c.imagePerOp ) || 0;
		var typical = $( 'lio-ai-cost-typical' );
		if ( typical && i18n.costTypical ) {
			typical.textContent = i18n.costTypical
				.replace( '%1$s', fmtUsd( altPer ) )
				.replace( '%2$s', String( c.metaTokens ) )
				.replace( '%3$s', fmtUsd( imgPer ) );
		}
		var n = $( 'lio-ai-calc-n' );
		var out = $( 'lio-ai-calc-out' );
		function recalc() {
			var k = Math.max( 1, parseInt( n.value, 10 ) || 1 );
			out.textContent = ( i18n.calcResult || '' )
				.replace( '%1$s', fmtUsd( k * altPer ) )
				.replace( '%2$s', fmtUsd( k * imgPer ) );
		}
		if ( n && out ) {
			n.addEventListener( 'input', recalc );
			recalc();
		}
	} )();

	/* ----------------------------- Test ------------------------------ */
	var testBtn = $( 'lio-ai-test' );
	if ( testBtn ) {
		testBtn.addEventListener( 'click', function () {
			var out = $( 'lio-ai-test-result' );
			out.textContent = i18n.testing;
			post( cfg.rest.test, {} ).then( function ( data ) {
				out.textContent = ( data && data.message ) || i18n.testOk;
			} ).catch( function ( e ) {
				out.textContent = e.message || i18n.error;
			} );
		} );
	}

	/* --------------------------- Metadata ---------------------------- */
	var metaBtn = $( 'lio-ai-gen-meta' );
	if ( metaBtn ) {
		metaBtn.addEventListener( 'click', function () {
			var id = attId();
			if ( ! id ) {
				window.alert( i18n.noAttachment );
				return;
			}
			var spin = $( 'lio-ai-meta-spin' );
			confirmCost( 'metadata', 1 ).then( function ( ok ) {
				if ( ! ok ) {
					return;
				}
				spin.classList.add( 'is-active' );
				var metaOut = $( 'lio-ai-meta-out' );
				metaOut.innerHTML = '<p class="description">' + esc( i18n.analyzing ) + '</p>';
				metaOut.hidden = false;
				post( cfg.rest.metadata, { attachment_id: id } ).then( function ( data ) {
					spin.classList.remove( 'is-active' );
					renderMeta( id, data );
				} ).catch( function ( e ) {
					spin.classList.remove( 'is-active' );
					window.alert( e.message || i18n.error );
				} );
			} );
		} );
	}

	function field( label, key, value, multiline ) {
		var input = multiline
			? '<textarea data-k="' + key + '" rows="2" class="large-text">' + esc( value ) + '</textarea>'
			: '<input type="text" data-k="' + key + '" class="large-text" value="' + esc( value ).replace( /"/g, '&quot;' ) + '">';
		return '<p><label><input type="checkbox" class="lio-ai-apply-cb" data-k="' + key + '" checked> <strong>' +
			esc( label ) + '</strong></label><br>' + input + '</p>';
	}

	function renderMeta( id, data ) {
		var out = $( 'lio-ai-meta-out' );
		var head = '';
		if ( selected.id === id && selected.thumb ) {
			head = '<div class="lio-ai-selected-row"><img src="' + esc( selected.thumb ) + '" alt="" class="lio-ai-thumb">' +
				'<div><strong>' + esc( i18n.analyzed ) + '</strong><br>' + esc( selected.name ) + '</div></div>';
		}
		var verdict = data.matches_context
			? '<p class="lio-ai-verdict ok">' + esc( i18n.matchYes ) + ' (' + esc( i18n.confidence ) + ': ' + esc( data.confidence ) + '%)</p>'
			: '<p class="lio-ai-verdict warn">' + esc( i18n.matchNo ) + ' (' + esc( i18n.confidence ) + ': ' + esc( data.confidence ) + '%)' +
				( data.mismatch_reason ? '<br>' + esc( data.mismatch_reason ) : '' ) + '</p>';

		var html = head + verdict;
		html += field( i18n.altLabel, 'alt', data.alt, false );
		html += field( i18n.titleLabel, 'title', data.title, false );
		html += field( i18n.captionLabel, 'caption', data.caption, false );
		html += field( i18n.descLabel, 'description', data.description, true );
		// SEO meta is shown read-only (no attachment field to write it to).
		html += '<p><strong>' + esc( i18n.seoLabel ) + ':</strong> ' + esc( data.seo_meta ) + '</p>';
		html += '<p><button type="button" class="button button-primary" id="lio-ai-apply">' + esc( i18n.apply ) + '</button> <span id="lio-ai-apply-msg" class="description"></span></p>';

		out.innerHTML = html;
		out.hidden = false;

		$( 'lio-ai-apply' ).addEventListener( 'click', function () {
			var payload = { attachment_id: id };
			var cbs = out.querySelectorAll( '.lio-ai-apply-cb' );
			cbs.forEach( function ( cb ) {
				if ( ! cb.checked ) {
					return;
				}
				var k = cb.getAttribute( 'data-k' );
				var input = out.querySelector( '[data-k="' + k + '"]:not(.lio-ai-apply-cb)' );
				if ( input ) {
					payload[ k ] = input.value;
				}
			} );
			var msg = $( 'lio-ai-apply-msg' );
			msg.textContent = i18n.working;
			post( cfg.rest.metadataApply, payload ).then( function () {
				msg.textContent = i18n.applied;
			} ).catch( function ( e ) {
				msg.textContent = e.message || i18n.error;
			} );
		} );
	}

	/* ------------------------- Generate image ------------------------ */
	var imgBtn = $( 'lio-ai-gen-img' );
	if ( imgBtn ) {
		imgBtn.addEventListener( 'click', function () {
			var modeEl = document.querySelector( 'input[name="lio-ai-mode"]:checked' );
			var mode = modeEl ? modeEl.value : 'generate';
			var prompt = ( $( 'lio-ai-img-prompt' ).value || '' ).trim();
			var id = attId();

			if ( ! prompt ) {
				window.alert( i18n.error );
				return;
			}
			if ( ( mode === 'edit' || mode === 'variant' ) && ! id ) {
				window.alert( i18n.noAttachment );
				return;
			}

			var spin = $( 'lio-ai-img-spin' );
			confirmCost( 'image', 1 ).then( function ( ok ) {
				if ( ! ok ) {
					return;
				}
				spin.classList.add( 'is-active' );
				var imgOut = $( 'lio-ai-img-out' );
				imgOut.innerHTML = '<p class="description">' + esc( i18n.generating ) + '</p>';
				imgOut.hidden = false;
				var body = { mode: mode, prompt: prompt };
				if ( id ) {
					body.attachment_id = id;
				}
				post( cfg.rest.image, body ).then( function ( data ) {
					spin.classList.remove( 'is-active' );
					var out = $( 'lio-ai-img-out' );
					out.innerHTML = '<p>' + esc( i18n.newImage ) + '</p>' +
						( data.url ? '<p><img src="' + esc( data.url ) + '" style="max-width:320px;height:auto"></p>' : '' ) +
						( data.edit ? '<p><a href="' + esc( data.edit ) + '">' + esc( i18n.openImage ) + '</a></p>' : '' );
					out.hidden = false;
				} ).catch( function ( e ) {
					spin.classList.remove( 'is-active' );
					window.alert( e.message || i18n.error );
				} );
			} );
		} );
	}
} )();
