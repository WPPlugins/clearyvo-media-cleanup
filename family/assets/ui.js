/**
 * Clearyvo family UI kit (family 3.1–3.3) – shared behaviour of every checker.
 *
 * - Filter bars: server mode submits on select change and after a 400 ms typing pause; client mode filters the rows
 *   of the target table by data-* attributes and text (group heading rows with data-filter-heading follow their rows).
 * - Forms with data-cvf-busy: on submit the buttons are disabled and a running progress bar + text appear.
 * - Buttons/links/forms with data-cvf-confirm: a confirmation dialog first.
 * - Buttons with data-cvf-job (family 3.3, WPSiteChecker_UI::job_attrs()): an AJAX job (action + nonce, repeated with
 *   the cursor while the answer says continue) that drives the kit's progress bar and status line, then reloads.
 * - Forms with data-cvf-pro-hide (family 3.4, "Hide for 30 days" on a Pro box / Pro banner): sent by AJAX; every box of
 *   that checker on the page is replaced by one focused status line. Without JavaScript the form posts to admin-post.php.
 * - The review request card (family 3.4.4, [data-cvf-review]): "Later" and "Don't ask again" are sent by AJAX; "Rate on
 *   WordPress.org" posts to admin-post.php in a new tab (it records the answer and opens the review form). The card is
 *   replaced by one focused status line at once. Without JavaScript every button is a plain form post.
 * - window.WPSiteCheckerUI (also window.ClearyvoUI when no other copy defined it): progress(), status(), runningText(),
 *   severityBadge(), statusBadge(), escape(), format(), refreshFilters(), init(), job().
 */
( function () {
	'use strict';

	var l10n = window.wpsitecheckerUIL10n || {};
	var REFOCUS_KEY = 'cvfFilterRefocus';

	function escapeHtml( text ) {
		return String( null === text || undefined === text ? '' : text )
			.replace( /&/g, '&amp;' )
			.replace( /</g, '&lt;' )
			.replace( />/g, '&gt;' )
			.replace( /"/g, '&quot;' )
			.replace( /'/g, '&#039;' );
	}

	function format( template, args ) {
		var i = 0;
		return String( template ).replace( /%(\d+\$)?[sd]/g, function ( match, pos ) {
			var index = pos ? parseInt( pos, 10 ) - 1 : i++;
			return undefined !== args[ index ] ? args[ index ] : '';
		} );
	}

	// The interface is English (family rule): 1,234.
	function number( n ) {
		var x = Number( n );
		return isFinite( x ) ? x.toLocaleString( 'en-US' ) : String( n );
	}

	function el( target ) {
		if ( ! target ) {
			return null;
		}
		if ( 'string' === typeof target ) {
			return document.getElementById( target.replace( /^#/, '' ) ) || document.querySelector( target );
		}
		return target;
	}

	/* Server-mode filter bars ----------------------------------------------------------------------------------- */

	function initServer( form ) {
		var timer = null;
		function submit( fromSearch ) {
			try {
				if ( fromSearch ) {
					window.sessionStorage.setItem( REFOCUS_KEY, form.id + '|' + fromSearch );
				}
			} catch ( e ) {}
			if ( form.requestSubmit ) {
				form.requestSubmit();
			} else {
				form.submit();
			}
		}
		// Short URLs: empty filters are not sent.
		form.addEventListener( 'submit', function () {
			form.querySelectorAll( 'select[data-filter], input[data-filter-search]' ).forEach( function ( field ) {
				if ( '' === field.value ) {
					field.disabled = true;
				}
			} );
		} );
		window.addEventListener( 'pageshow', function () {
			form.querySelectorAll( 'select[data-filter], input[data-filter-search]' ).forEach( function ( field ) {
				field.disabled = false;
			} );
		} );
		form.querySelectorAll( 'select[data-filter], input[data-filter-check]' ).forEach( function ( select ) {
			select.addEventListener( 'change', function () {
				submit( '' );
			} );
		} );
		form.querySelectorAll( 'input[data-filter-search]' ).forEach( function ( input ) {
			var initial = input.value;
			input.addEventListener( 'input', function () {
				clearTimeout( timer );
				timer = setTimeout( function () {
					if ( input.value !== initial ) {
						submit( input.name );
					}
				}, 400 );
			} );
			input.addEventListener( 'search', function () {
				if ( '' === input.value && '' !== initial ) {
					clearTimeout( timer );
					submit( input.name );
				}
			} );
		} );
		// Put the cursor back into the search field after an automatic submit.
		try {
			var saved = window.sessionStorage.getItem( REFOCUS_KEY );
			if ( saved && 0 === saved.indexOf( form.id + '|' ) ) {
				window.sessionStorage.removeItem( REFOCUS_KEY );
				var field = form.querySelector( 'input[name="' + saved.split( '|' )[ 1 ] + '"]' );
				if ( field ) {
					field.focus();
					var len = field.value.length;
					field.setSelectionRange( len, len );
				}
			}
		} catch ( e ) {}
	}

	/* Client-mode filter bars ----------------------------------------------------------------------------------- */

	// The value a filter control asks for ('' = no restriction): selects by value, checkboxes when ticked.
	function wantedOf( field ) {
		if ( field.hasAttribute( 'data-filter-check' ) ) {
			return field.checked ? field.value : '';
		}
		return field.value;
	}

	function nameOf( field ) {
		return field.getAttribute( 'data-filter' ) || field.getAttribute( 'data-filter-check' );
	}

	function rowMatches( row, filters, query ) {
		for ( var i = 0; i < filters.length; i++ ) {
			var wanted = wantedOf( filters[ i ] );
			if ( '' === wanted ) {
				continue;
			}
			var have = row.getAttribute( 'data-' + nameOf( filters[ i ] ) );
			if ( null === have || -1 === ( ' ' + have + ' ' ).indexOf( ' ' + wanted + ' ' ) ) {
				return false;
			}
		}
		if ( query ) {
			var text = ( row.getAttribute( 'data-search' ) || row.textContent || '' ).toLowerCase();
			if ( -1 === text.indexOf( query ) ) {
				return false;
			}
		}
		return true;
	}

	function applyClient( form ) {
		var table = el( form.getAttribute( 'data-target' ) );
		if ( ! table ) {
			return;
		}
		var filters = Array.prototype.slice.call( form.querySelectorAll( 'select[data-filter], input[data-filter-check]' ) );
		var search = form.querySelector( 'input[data-filter-search]' );
		var query = search ? search.value.trim().toLowerCase() : '';
		var all = Array.prototype.slice.call( table.querySelectorAll( 'tbody > tr' ) );
		var rows = all.filter( function ( r ) {
			return ! r.hasAttribute( 'data-filter-skip' ) && ! r.hasAttribute( 'data-filter-heading' );
		} );
		var shown = 0;
		var active = !! query || filters.some( function ( f ) {
			return '' !== wantedOf( f );
		} );
		rows.forEach( function ( row ) {
			var ok = rowMatches( row, filters, query );
			row.hidden = ! ok;
			row.classList.remove( 'cvf-row-alt' );
			if ( ok ) {
				shown++;
				row.classList.toggle( 'cvf-row-alt', 1 === shown % 2 );
			}
		} );
		// Group heading rows: hidden when none of their rows (up to the next heading) is shown.
		all.forEach( function ( row, i ) {
			if ( ! row.hasAttribute( 'data-filter-heading' ) ) {
				return;
			}
			var any = false;
			for ( var j = i + 1; j < all.length && ! all[ j ].hasAttribute( 'data-filter-heading' ); j++ ) {
				if ( ! all[ j ].hidden ) {
					any = true;
					break;
				}
			}
			row.hidden = ! any;
		} );
		table.classList.toggle( 'cvf-is-filtered', active );
		var count = form.querySelector( '[data-filter-count]' );
		if ( count ) {
			count.textContent = active ? format( l10n.showing || 'Showing %1$s of %2$s', [ number( shown ), number( rows.length ) ] ) : '';
		}
		var nomatch = document.querySelector( '[data-filter-nomatch="' + form.id + '"]' );
		var wrap = table.closest( '.cvf-table-scroll' ) || table;
		var none = rows.length > 0 && 0 === shown;
		if ( nomatch ) {
			nomatch.hidden = ! none;
		}
		wrap.hidden = none;
		syncExport( form, filters, search );
	}

	// "Export CSV" exports what the filters show: the active filter values (and the search as s) go into its link.
	function syncExport( form, filters, search ) {
		var link = form.querySelector( 'a.cvf-export' );
		if ( ! link || ! window.URL ) {
			return;
		}
		try {
			var url = new URL( link.getAttribute( 'href' ), window.location.href );
			filters.forEach( function ( f ) {
				var name = nameOf( f );
				if ( '' === wantedOf( f ) ) {
					url.searchParams.delete( name );
				} else {
					url.searchParams.set( name, wantedOf( f ) );
				}
			} );
			if ( search ) {
				if ( '' === search.value.trim() ) {
					url.searchParams.delete( 's' );
				} else {
					url.searchParams.set( 's', search.value.trim() );
				}
			}
			link.setAttribute( 'href', url.toString() );
		} catch ( e ) {}
	}

	function initClient( form ) {
		var timer = null;
		form.addEventListener( 'submit', function ( event ) {
			event.preventDefault();
			applyClient( form );
		} );
		form.querySelectorAll( 'select[data-filter], input[data-filter-check]' ).forEach( function ( select ) {
			select.addEventListener( 'change', function () {
				applyClient( form );
			} );
		} );
		form.querySelectorAll( 'input[data-filter-search]' ).forEach( function ( input ) {
			input.addEventListener( 'input', function () {
				clearTimeout( timer );
				timer = setTimeout( function () {
					applyClient( form );
				}, 150 );
			} );
		} );
		var nomatch = document.querySelector( '[data-filter-nomatch="' + form.id + '"]' );
		if ( nomatch ) {
			nomatch.addEventListener( 'click', function ( event ) {
				var clear = event.target.closest( '[data-filter-clear]' );
				if ( ! clear ) {
					return;
				}
				event.preventDefault();
				form.querySelectorAll( 'select[data-filter], input[data-filter-search]' ).forEach( function ( f ) {
					f.value = '';
				} );
				form.querySelectorAll( 'input[data-filter-check]' ).forEach( function ( f ) {
					f.checked = false;
				} );
				applyClient( form );
				var first = form.querySelector( 'select, input[type="search"]' );
				if ( first ) {
					first.focus();
				}
			} );
		}
		var table = el( form.getAttribute( 'data-target' ) );
		var body = table && table.tBodies ? table.tBodies[ 0 ] : null;
		if ( body && window.MutationObserver ) {
			new MutationObserver( function () {
				applyClient( form );
			} ).observe( body, { childList: true } );
		}
		applyClient( form );
	}

	/* Busy forms and confirmations -------------------------------------------------------------------------------- */

	function initBusy( form ) {
		form.addEventListener( 'submit', function () {
			if ( form.getAttribute( 'data-cvf-submitted' ) ) {
				return;
			}
			form.setAttribute( 'data-cvf-submitted', '1' );
			var text = form.getAttribute( 'data-cvf-busy' );
			var box = el( form.getAttribute( 'data-cvf-progress' ) );
			// Disable after the submit so the clicked button's name/value is still sent.
			setTimeout( function () {
				form.querySelectorAll( 'button, input[type="submit"]' ).forEach( function ( b ) {
					b.disabled = true;
				} );
			}, 0 );
			form.setAttribute( 'aria-busy', 'true' );
			if ( box ) {
				box.hidden = false;
				box.classList.add( 'is-busy' );
				var t = box.querySelector( '.cvf-progress__text' );
				var track = box.querySelector( '[role="progressbar"]' );
				if ( track ) {
					track.removeAttribute( 'aria-valuenow' );
					track.setAttribute( 'aria-valuetext', text );
				}
				if ( t ) {
					t.textContent = text;
				}
			}
			status( form.getAttribute( 'data-cvf-status' ), text );
		} );
	}

	function onConfirm( event ) {
		var node = event.target.closest ? event.target.closest( '[data-cvf-confirm]' ) : null;
		if ( ! node ) {
			return;
		}
		if ( 'submit' === event.type && 'FORM' !== node.tagName ) {
			return;
		}
		if ( 'click' === event.type && 'FORM' === node.tagName ) {
			return;
		}
		// eslint-disable-next-line no-alert
		if ( ! window.confirm( node.getAttribute( 'data-cvf-confirm' ) ) ) {
			event.preventDefault();
			event.stopImmediatePropagation();
		}
	}

	function init( root ) {
		var scope = root || document;
		scope.querySelectorAll( 'form[data-cvf-filter]' ).forEach( function ( form ) {
			if ( form.getAttribute( 'data-cvf-ready' ) ) {
				return;
			}
			form.setAttribute( 'data-cvf-ready', '1' );
			if ( 'client' === form.getAttribute( 'data-cvf-filter' ) ) {
				initClient( form );
			} else {
				initServer( form );
			}
		} );
		scope.querySelectorAll( 'form[data-cvf-busy]' ).forEach( function ( form ) {
			if ( ! form.getAttribute( 'data-cvf-busy-ready' ) ) {
				form.setAttribute( 'data-cvf-busy-ready', '1' );
				initBusy( form );
			}
		} );
	}

	/* AJAX jobs (family 3.3) ---------------------------------------------------------------------------------------- */

	function t( key, fallback ) {
		return ( l10n.job && l10n.job[ key ] ) || fallback;
	}

	function post( url, params ) {
		var body = new window.URLSearchParams();
		Object.keys( params ).forEach( function ( k ) {
			body.append( k, params[ k ] );
		} );
		return window.fetch( url, { method: 'POST', credentials: 'same-origin', body: body } )
			.then( function ( r ) {
				return r.text();
			} )
			.then( function ( text ) {
				var json;
				if ( '-1' === text.trim() || '0' === text.trim() ) {
					throw new Error( t( 'expired', 'Your session has expired. Please reload the page and try again.' ) );
				}
				try {
					json = JSON.parse( text );
				} catch ( e ) {
					throw new Error( t( 'unexpected', 'The server returned an unexpected answer (timeout or PHP error).' ) );
				}
				if ( ! json.success ) {
					throw new Error( ( json.data && json.data.message ) || t( 'failed', 'Request failed.' ) );
				}
				return json.data || {};
			} );
	}

	/**
	 * Runs an AJAX job. opts: action, nonce, field ('nonce'), data ({}), progress (id), status (id), start, done,
	 * error ('Error: %s'), verb, reload (true), buttons (elements disabled while it runs), url (admin-ajax.php).
	 * Returns a promise of the last answer (rejected with the error).
	 */
	function job( opts ) {
		var o = opts || {};
		var bar = progress( o.progress );
		var buttons = o.buttons || [];
		var url = o.url || l10n.ajax || window.ajaxurl || 'admin-ajax.php';
		var start = o.start || t( 'working', 'Working…' );
		function say( text ) {
			if ( o.status ) {
				status( o.status, text );
			}
		}
		function lock( on ) {
			Array.prototype.forEach.call( buttons, function ( b ) {
				b.disabled = on;
			} );
		}
		function step( cursor ) {
			var params = { action: o.action };
			params[ o.field || 'nonce' ] = o.nonce || '';
			Object.keys( o.data || {} ).forEach( function ( k ) {
				params[ k ] = o.data[ k ];
			} );
			if ( undefined !== cursor && null !== cursor ) {
				params.cursor = cursor;
			}
			return post( url, params ).then( function ( r ) {
				var msg = r.message || '';
				var total = Number( r.total );
				if ( total > 0 ) {
					var text = o.verb ? runningText( Number( r.done ) || 0, total, o.verb ) : msg;
					bar.update( Number( r.done ) || 0, total, text );
					msg = text;
				} else if ( 'number' === typeof r.progress ) {
					bar.update( r.progress, 100, msg );
				} else if ( msg && r[ 'continue' ] ) {
					bar.busy( msg );
				}
				if ( msg ) {
					say( msg );
				}
				if ( r[ 'continue' ] ) {
					return step( r.cursor );
				}
				if ( false === r.reload || false === o.reload ) {
					bar.finish( r.message || '' );
					say( r.message || '' );
					lock( false );
					return r;
				}
				var done = o.done || ( ( r.message ? r.message + ' ' : '' ) + t( 'reloading', 'Reloading…' ) );
				bar.finish( done );
				say( done );
				window.setTimeout( function () {
					window.location.reload();
				}, 500 );
				return r;
			} );
		}
		lock( true );
		bar.busy( start );
		say( start );
		return step().catch( function ( e ) {
			bar.hide();
			say( format( o.error || t( 'error', 'Error: %s' ), [ e.message ] ) );
			lock( false );
			throw e;
		} );
	}

	function onJob( event ) {
		var btn = event.target.closest ? event.target.closest( '[data-cvf-job]' ) : null;
		if ( ! btn || btn.disabled || event.defaultPrevented ) {
			return;
		}
		event.preventDefault();
		var data = {};
		try {
			data = JSON.parse( btn.getAttribute( 'data-cvf-job-data' ) || '{}' ) || {};
		} catch ( e ) {}
		job( {
			action: btn.getAttribute( 'data-cvf-job' ),
			nonce: btn.getAttribute( 'data-cvf-job-nonce' ),
			field: btn.getAttribute( 'data-cvf-job-field' ) || 'nonce',
			data: data,
			progress: btn.getAttribute( 'data-cvf-job-progress' ),
			status: btn.getAttribute( 'data-cvf-job-status' ),
			start: btn.getAttribute( 'data-cvf-job-start' ),
			done: btn.getAttribute( 'data-cvf-job-done' ),
			error: btn.getAttribute( 'data-cvf-job-error' ),
			verb: btn.getAttribute( 'data-cvf-job-verb' ),
			reload: '0' !== btn.getAttribute( 'data-cvf-job-reload' ),
			buttons: document.querySelectorAll( '[data-cvf-job]' ),
		} ).catch( function () {} );
	}

	/* Public API --------------------------------------------------------------------------------------------------- */

	function progress( target ) {
		var box = el( target );
		var bar = box ? box.querySelector( '.cvf-progress__bar' ) : null;
		var track = box ? box.querySelector( '[role="progressbar"]' ) : null;
		var text = box ? box.querySelector( '.cvf-progress__text' ) : null;
		var api = {
			update: function ( done, total, message ) {
				if ( ! box ) {
					return api;
				}
				var pct = total > 0 ? Math.max( 0, Math.min( 100, Math.round( ( done / total ) * 100 ) ) ) : 0;
				box.hidden = false;
				box.classList.remove( 'is-busy' );
				bar.style.inlineSize = pct + '%';
				track.setAttribute( 'aria-valuenow', String( pct ) );
				if ( undefined !== message && null !== message ) {
					text.textContent = message;
					track.setAttribute( 'aria-valuetext', message );
				}
				return api;
			},
			busy: function ( message ) {
				if ( box ) {
					box.hidden = false;
					box.classList.add( 'is-busy' );
					track.removeAttribute( 'aria-valuenow' );
					text.textContent = message || '';
				}
				return api;
			},
			start: function ( message ) {
				return api.update( 0, 1, message || '' );
			},
			finish: function ( message ) {
				return api.update( 1, 1, message || '' );
			},
			hide: function () {
				if ( box ) {
					box.hidden = true;
				}
				return api;
			},
		};
		return api;
	}

	function status( target, message ) {
		var node = el( target );
		if ( node ) {
			node.textContent = message;
		}
	}

	function severityBadge( severity ) {
		var labels = l10n.severity || {};
		var map = { good: 'ok', bad: 'critical', warn: 'warning', info: 'notice' };
		var key = String( severity || '' ).toLowerCase();
		key = map[ key ] || key;
		if ( ! labels[ key ] ) {
			key = 'notice';
		}
		return '<span class="cvf-badge cvf-badge--' + key + '">' + escapeHtml( labels[ key ] || key ) + '</span>';
	}

	function statusBadge( label, tone ) {
		tone = -1 !== [ 'critical', 'warning', 'notice', 'good', 'neutral' ].indexOf( tone ) ? tone : 'neutral';
		return '<span class="cvf-status cvf-status--' + tone + '">' + escapeHtml( label ) + '</span>';
	}

	function runningText( done, total, verb ) {
		var running = l10n.running || {};
		return format( running[ verb ] || running.scan || '%1$s / %2$s', [ number( done ), number( total ) ] );
	}

	function onProHide( event ) {
		var form = event.target;
		if ( ! form || ! form.matches || ! form.matches( 'form[data-cvf-pro-hide]' ) || ! window.fetch || ! window.FormData ) {
			return;
		}
		event.preventDefault();
		var id = form.getAttribute( 'data-cvf-pro-hide' );
		var button = form.querySelector( 'button' );
		var url = l10n.ajax || String( form.getAttribute( 'action' ) || '' ).replace( 'admin-post.php', 'admin-ajax.php' );
		var fallback = function () {
			HTMLFormElement.prototype.submit.call( form );   // the plain form post (admin-post.php) shows the reason
		};
		if ( button ) {
			button.disabled = true;
		}
		window.fetch( url, { method: 'POST', credentials: 'same-origin', body: new window.FormData( form ) } )
			.then( function ( response ) {
				return response.json();
			} )
			.then( function ( answer ) {
				if ( ! answer || ! answer.success ) {
					fallback();
					return;
				}
				var note = document.createElement( 'p' );
				note.className = 'wpsc-pro-hidden';
				note.setAttribute( 'role', 'status' );
				note.tabIndex = -1;
				note.textContent = form.getAttribute( 'data-done' ) || '';
				var boxes = document.querySelectorAll( '[data-cvf-pro]' );
				var first = true;
				Array.prototype.forEach.call( boxes, function ( box ) {
					if ( box.getAttribute( 'data-cvf-pro' ) !== id || ! box.parentNode ) {
						return;
					}
					if ( first ) {
						box.parentNode.replaceChild( note, box );
						first = false;
					} else {
						box.parentNode.removeChild( box );
					}
				} );
				if ( ! first ) {
					note.focus();
				}
			} )
			.catch( fallback );
	}

	function onReview( event ) {
		var form = event.target;
		if ( ! form || ! form.matches || ! form.matches( '[data-cvf-review] form[data-cvf-review-do]' ) ) {
			return;
		}
		var card = form.closest( '[data-cvf-review]' );
		var what = form.getAttribute( 'data-cvf-review-do' );
		var done = function () {
			if ( ! card.parentNode ) {
				return;
			}
			var note = document.createElement( 'p' );
			note.className = 'cvf-review-done';
			note.setAttribute( 'role', 'status' );
			note.tabIndex = -1;
			note.textContent = card.getAttribute( 'data-done-' + what ) || '';
			card.parentNode.replaceChild( note, card );
			note.focus();
		};
		if ( 'rate' === what ) {
			// The form itself opens WordPress.org in a new tab (through admin-post.php, which records the answer).
			window.setTimeout( done, 0 );
			return;
		}
		if ( ! window.fetch || ! window.FormData ) {
			return;
		}
		event.preventDefault();
		var url = l10n.ajax || String( form.getAttribute( 'action' ) || '' ).replace( 'admin-post.php', 'admin-ajax.php' );
		Array.prototype.forEach.call( card.querySelectorAll( 'button' ), function ( b ) {
			b.disabled = true;
		} );
		var fallback = function () {
			HTMLFormElement.prototype.submit.call( form );   // the plain form post (admin-post.php) shows the reason
		};
		window.fetch( url, { method: 'POST', credentials: 'same-origin', body: new window.FormData( form ) } )
			.then( function ( response ) {
				return response.json();
			} )
			.then( function ( answer ) {
				if ( answer && answer.success ) {
					done();
				} else {
					fallback();
				}
			} )
			.catch( fallback );
	}

	var api = {
		runningText: runningText,
		progress: progress,
		status: status,
		severityBadge: severityBadge,
		statusBadge: statusBadge,
		escape: escapeHtml,
		format: format,
		number: number,
		refreshFilters: function () {
			document.querySelectorAll( 'form[data-cvf-filter="client"]' ).forEach( applyClient );
		},
		init: init,
		job: job,
	};
	window.WPSiteCheckerUI = api;
	if ( ! window.ClearyvoUI ) {
		window.ClearyvoUI = api;
	}

	document.addEventListener( 'click', onConfirm, true );
	document.addEventListener( 'click', onJob );
	document.addEventListener( 'submit', onConfirm, true );
	document.addEventListener( 'submit', onProHide );
	document.addEventListener( 'submit', onReview );
	if ( 'loading' === document.readyState ) {
		document.addEventListener( 'DOMContentLoaded', function () {
			init();
		} );
	} else {
		init();
	}
}() );
