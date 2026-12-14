/**
 * Lynbro Image Optimizer — Images worklist (vanilla JS, no jQuery).
 *
 * Lets the admin select one / several / all images and process them IN TURN
 * (one at a time) by calling the existing per-image REST endpoints. Shows a
 * live progress bar ("Processing 3 / 12: file…"), a per-row spinner that resolves
 * to a before → after result, continues past errors, and offers per-row rollback
 * (Restore / Revert alt). For AI bulk runs it first shows a cost preview and
 * requires confirmation before spending.
 *
 * Every request carries the wp_rest nonce; the server re-checks the capability.
 * No API key ever reaches the browser.
 */
( function () {
	'use strict';

	var cfg = window.lynbroImageOptimizerWorklist;
	if ( ! cfg ) {
		return;
	}
	var i18n = cfg.i18n;
	var root = document.querySelector( '.lynbro-io-worklist' );
	if ( ! root ) {
		return;
	}

	var bulkBar    = root.querySelector( '.lynbro-io-worklist-bulk' );
	var progress   = root.querySelector( '.lynbro-io-worklist-progress' );
	var fill       = progress ? progress.querySelector( '.lio-wl-fill' ) : null;
	var progText   = progress ? progress.querySelector( '.lio-wl-progress-text' ) : null;
	var selCountEl = document.getElementById( 'lio-wl-selected' );
	var busy       = false;

	function esc( s ) {
		var d = document.createElement( 'div' );
		d.textContent = s == null ? '' : String( s );
		return d.innerHTML;
	}

	function post( url, body ) {
		return fetch( url, {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': cfg.restNonce },
			body: JSON.stringify( body || {} )
		} ).then( function ( r ) {
			return r.json().then( function ( data ) {
				if ( ! r.ok ) {
					throw new Error( ( data && data.message ) ? data.message : i18n.error );
				}
				return data;
			} );
		} );
	}

	function rows() {
		return Array.prototype.slice.call( root.querySelectorAll( 'tr[data-attachment]' ) );
	}

	function checkedRows() {
		return rows().filter( function ( tr ) {
			var cb = tr.querySelector( '.lio-wl-cb' );
			return cb && cb.checked;
		} );
	}

	function fileName( tr ) {
		var f = tr.querySelector( '.lio-wl-file a, .lio-wl-file' );
		return f ? f.textContent.trim().split( '\n' )[ 0 ] : '#' + tr.getAttribute( 'data-attachment' );
	}

	/* ----------------------------- Selection ----------------------------- */

	function refreshSelection() {
		var n = checkedRows().length;
		if ( selCountEl ) {
			selCountEl.textContent = n;
		}
		if ( bulkBar ) {
			if ( n > 0 ) {
				bulkBar.removeAttribute( 'hidden' );
			} else {
				bulkBar.setAttribute( 'hidden', '' );
			}
		}
		var all = root.querySelector( '.lio-wl-all' );
		if ( all ) {
			var total = rows().length;
			all.checked = total > 0 && n === total;
			all.indeterminate = n > 0 && n < total;
		}
	}

	root.addEventListener( 'change', function ( e ) {
		if ( e.target.classList.contains( 'lio-wl-all' ) ) {
			var on = e.target.checked;
			rows().forEach( function ( tr ) {
				var cb = tr.querySelector( '.lio-wl-cb' );
				if ( cb ) {
					cb.checked = on;
				}
			} );
			refreshSelection();
		} else if ( e.target.classList.contains( 'lio-wl-cb' ) ) {
			refreshSelection();
		}
	} );

	/* --------------------------- Result rendering ------------------------ */

	var ENDPOINT = {
		'optimize':   cfg.rest.optimize,
		'rightsize':  cfg.rest.rightsize,
		'restore':    cfg.rest.restore,
		'revert-alt': cfg.rest.revertAlt
	};

	// AI uses the existing two-step metadata + apply endpoints.
	function runAiMeta( tr, attId ) {
		return post( cfg.rest.aiMetadata, { attachment_id: attId } ).then( function ( meta ) {
			var oldAlt = currentAlt( tr );
			var newAlt = meta && meta.alt ? meta.alt : '';
			return post( cfg.rest.aiMetadataApply, {
				attachment_id: attId,
				alt: newAlt,
				title: meta.title || '',
				caption: meta.caption || '',
				description: meta.description || ''
			} ).then( function () {
				// Mark this row as revertable and update the alt badge.
				tr.setAttribute( 'data-prevalt', '1' );
				toggleBtn( tr, 'revert-alt', true );
				setAltBadge( tr, newAlt );
				return {
					beforeAfter: ( oldAlt ? oldAlt : i18n.noAlt ) + ' → ' + ( newAlt ? newAlt : i18n.noAlt ),
					message: i18n.appliedAlt,
					status: 'applied'
				};
			} );
		} );
	}

	function currentAlt( tr ) {
		var badge = tr.querySelector( '.lio-wl-status .lynbro-io-badge--alt' );
		return badge ? ( badge.getAttribute( 'data-alt' ) || '' ) : ( tr.getAttribute( 'data-alttext' ) || '' );
	}

	function setAltBadge( tr, alt ) {
		var status = tr.querySelector( '.lio-wl-status' );
		if ( ! status ) {
			return;
		}
		tr.setAttribute( 'data-alttext', alt || '' );
		// Flip a "No alt" badge to "Has alt" if present.
		var badges = status.querySelectorAll( '.lynbro-io-badge' );
		badges.forEach( function ( b ) {
			if ( b.textContent.trim() === i18n.noAltBadge ) {
				b.textContent = i18n.hasAltBadge;
				b.classList.remove( 'lynbro-io-badge--warn' );
				b.classList.add( 'lynbro-io-badge--ok' );
			}
		} );
	}

	function toggleBtn( tr, action, show ) {
		var btn = tr.querySelector( '.lio-wl-actions [data-action="' + action + '"]' );
		if ( btn ) {
			btn.style.display = show ? '' : 'none';
		}
	}

	// Map an action to the endpoint that undoes it, so the success toast can offer
	// an immediate one-click rollback (in addition to the per-row Restore button).
	function undoActionFor( action ) {
		if ( 'optimize' === action || 'rightsize' === action ) {
			return 'restore';
		}
		if ( 'ai-meta' === action ) {
			return 'revert-alt';
		}
		return '';
	}

	// Concise, friendly toast label derived from the action result.
	function toastLabel( action, data ) {
		if ( 'optimize' === action ) {
			return data.toast || data.message || i18n.toastOptimized;
		}
		if ( 'rightsize' === action ) {
			return data.toast || data.message || i18n.toastResized;
		}
		if ( 'ai-meta' === action ) {
			return i18n.toastAlt;
		}
		if ( 'restore' === action ) {
			return i18n.toastRestored;
		}
		if ( 'revert-alt' === action ) {
			return i18n.toastReverted;
		}
		return data.message || '';
	}

	// Brief inline toast next to the processed row: "−540 KB · Undo".
	function showToast( tr, action, data ) {
		var undo = undoActionFor( action );
		var cell = tr.querySelector( '.lio-wl-actions' );
		if ( ! cell ) {
			return;
		}
		var old = cell.querySelector( '.lio-wl-toast' );
		if ( old ) {
			old.parentNode.removeChild( old );
		}
		var label = toastLabel( action, data );
		var toast = document.createElement( 'span' );
		toast.className = 'lio-wl-toast';
		toast.setAttribute( 'role', 'status' );
		toast.appendChild( document.createTextNode( label + ' ' ) );

		// Only offer Undo when this action is reversible right now.
		var canUndo = ( 'restore' === undo && '1' === tr.getAttribute( 'data-backup' ) ) ||
			( 'revert-alt' === undo && '1' === tr.getAttribute( 'data-prevalt' ) );
		if ( undo && canUndo ) {
			var btn = document.createElement( 'button' );
			btn.type = 'button';
			btn.className = 'lio-wl-undo';
			btn.textContent = i18n.undo;
			btn.addEventListener( 'click', function () {
				if ( busy ) {
					return;
				}
				if ( toast.parentNode ) {
					toast.parentNode.removeChild( toast );
				}
				runOne( tr, undo );
			} );
			toast.appendChild( btn );
		}
		cell.appendChild( toast );
		window.setTimeout( function () {
			toast.classList.add( 'is-gone' );
			window.setTimeout( function () {
				if ( toast.parentNode ) {
					toast.parentNode.removeChild( toast );
				}
			}, 500 );
		}, 7000 );
	}

	function showResult( tr, data, action ) {
		var baCell = tr.querySelector( '.lio-wl-ba-val' );
		if ( baCell && data.beforeAfter ) {
			baCell.innerHTML = '<span class="lio-wl-ba-changed" title="' + esc( data.beforeAfter ) + '">' + esc( data.beforeAfter ) + '</span>';
		}
		var msg = tr.querySelector( '.lio-wl-msg' );
		if ( msg ) {
			msg.textContent = data.message || '';
			msg.classList.remove( 'lio-wl-err' );
		}
		tr.classList.add( 'lio-wl-changed' );
		// Reversibility: reveal/hide Restore.
		if ( typeof data.reversible !== 'undefined' ) {
			toggleBtn( tr, 'restore', !! data.reversible );
			tr.setAttribute( 'data-backup', data.reversible ? '1' : '0' );
		}
		if ( 'restored' === data.status ) {
			toggleBtn( tr, 'restore', false );
		}
		if ( 'reverted' === data.status ) {
			toggleBtn( tr, 'revert-alt', false );
			tr.setAttribute( 'data-prevalt', '0' );
		}
		// Success toast with an immediate Undo (after the reversibility flags above
		// are up to date, so the toast knows whether Undo is currently possible).
		showToast( tr, action, data );
	}

	function showError( tr, message ) {
		var msg = tr.querySelector( '.lio-wl-msg' );
		if ( msg ) {
			msg.textContent = message || i18n.error;
			msg.classList.add( 'lio-wl-err' );
		}
	}

	function spin( tr, on ) {
		var s = tr.querySelector( '.lio-wl-spin' );
		if ( s ) {
			s.classList.toggle( 'is-active', !! on );
		}
	}

	/* --------------------------- Run one action -------------------------- */

	function runOne( tr, action ) {
		var attId = parseInt( tr.getAttribute( 'data-attachment' ), 10 );
		if ( ! attId ) {
			return Promise.resolve();
		}
		spin( tr, true );
		var p;
		if ( 'ai-meta' === action ) {
			p = runAiMeta( tr, attId );
		} else {
			var url = ENDPOINT[ action ];
			if ( ! url ) {
				spin( tr, false );
				return Promise.resolve();
			}
			p = post( url, { attachment_id: attId } );
		}
		return p.then( function ( data ) {
			spin( tr, false );
			showResult( tr, data, action );
		} ).catch( function ( e ) {
			spin( tr, false );
			showError( tr, e.message );
		} );
	}

	/* ----------------------- Sequential (in turn) queue ------------------ */

	function setProgress( done, total, name ) {
		if ( ! progress ) {
			return;
		}
		progress.removeAttribute( 'hidden' );
		if ( fill ) {
			fill.style.width = ( total ? Math.round( done / total * 100 ) : 0 ) + '%';
		}
		if ( progText ) {
			if ( done >= total ) {
				progText.textContent = i18n.done.replace( '%d', total );
			} else {
				progText.textContent = i18n.processing
					.replace( '%1$d', done + 1 )
					.replace( '%2$d', total )
					.replace( '%3$s', name );
			}
		}
	}

	function runQueue( list, action ) {
		if ( busy || ! list.length ) {
			return;
		}
		busy = true;
		setBulkDisabled( true );
		var total = list.length;
		var idx = 0;

		function next() {
			if ( idx >= total ) {
				setProgress( total, total, '' );
				busy = false;
				setBulkDisabled( false );
				return;
			}
			var tr = list[ idx ];
			setProgress( idx, total, fileName( tr ) );
			runOne( tr, action ).then( function () {
				idx++;
				next();
			} );
		}
		next();
	}

	function setBulkDisabled( on ) {
		if ( ! bulkBar ) {
			return;
		}
		bulkBar.querySelectorAll( 'button' ).forEach( function ( b ) {
			b.disabled = on;
		} );
	}

	/* --------------------------- AI cost preview ------------------------- */

	function confirmAiCost( count ) {
		return post( cfg.rest.estimate, { kind: 'metadata', count: count } ).then( function ( est ) {
			var usd = ( est && typeof est.usd !== 'undefined' ) ? est.usd : 0;
			return window.confirm( i18n.costConfirm.replace( '%1$d', count ).replace( '%2$s', usd ) );
		} ).catch( function () {
			return window.confirm( i18n.costConfirmFallback.replace( '%d', count ) );
		} );
	}

	/* ------------------------------ Wiring ------------------------------- */

	function targetsFor( action ) {
		var sel = checkedRows();
		if ( 'rightsize' === action ) {
			sel = sel.filter( function ( tr ) {
				return '1' === tr.getAttribute( 'data-oversized' );
			} );
		} else if ( 'restore' === action ) {
			sel = sel.filter( function ( tr ) {
				return '1' === tr.getAttribute( 'data-backup' );
			} );
		}
		return sel;
	}

	if ( bulkBar ) {
		bulkBar.addEventListener( 'click', function ( e ) {
			var btn = e.target.closest( '[data-action]' );
			if ( ! btn || busy ) {
				return;
			}
			var action = btn.getAttribute( 'data-action' );
			var list = targetsFor( action );
			if ( ! list.length ) {
				window.alert( 'rightsize' === action ? i18n.noOversized : ( 'restore' === action ? i18n.noBackups : i18n.noneSelected ) );
				return;
			}
			if ( 'restore' === action && ! window.confirm( i18n.confirmRestore.replace( '%d', list.length ) ) ) {
				return;
			}
			if ( 'ai-meta' === action ) {
				confirmAiCost( list.length ).then( function ( ok ) {
					if ( ok ) {
						runQueue( list, action );
					}
				} );
				return;
			}
			runQueue( list, action );
		} );
	}

	// Per-row action buttons.
	root.addEventListener( 'click', function ( e ) {
		var btn = e.target.closest( '.lio-wl-row-act' );
		if ( ! btn || busy ) {
			return;
		}
		var tr = btn.closest( 'tr[data-attachment]' );
		if ( ! tr ) {
			return;
		}
		var action = btn.getAttribute( 'data-action' );
		if ( 'restore' === action && ! window.confirm( i18n.confirmRestoreOne ) ) {
			return;
		}
		if ( 'revert-alt' === action && ! window.confirm( i18n.confirmRevertAlt ) ) {
			return;
		}
		if ( 'ai-meta' === action ) {
			confirmAiCost( 1 ).then( function ( ok ) {
				if ( ok ) {
					runOne( tr, action );
				}
			} );
			return;
		}
		runOne( tr, action );
	} );

	refreshSelection();
} )();
