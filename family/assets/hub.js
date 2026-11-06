/**
 * Clearyvo hubs (family 3.5; Site Toolkit, Store Toolkit, Clearyvo Pro's notices): Install / Activate buttons and
 * "install all" batches (one request per plugin, one after the other), and the background check of which checkers of
 * the hub are on WordPress.org. Nothing runs without a click, except that check.
 * Data: window.cvscHub (ajaxUrl, nonce, network, check, hub, l10n). UI kit: window.WPSiteCheckerUI.
 */
( function () {
	'use strict';
	var D = window.cvscHub;
	var UI = window.WPSiteCheckerUI;
	if ( ! D || ! UI ) {
		return;
	}
	var busy = false;

	function rows( folder ) {
		return Array.prototype.slice.call( document.querySelectorAll( '[data-cvsc-row="' + folder + '"]' ) );
	}

	function post( data ) {
		var f = new FormData();
		Object.keys( data ).forEach( function ( k ) {
			f.append( k, data[ k ] );
		} );
		f.append( '_ajax_nonce', D.nonce );
		return fetch( D.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: f } )
			.then( function ( r ) {
				return r.json();
			} )
			.catch( function () {
				return { success: false, data: { message: D.l10n.failed } };
			} );
	}

	function setRow( folder, state, msg ) {
		rows( folder ).forEach( function ( r ) {
			var m = r.querySelector( '.cvsc-hub-msg' );
			if ( m && undefined !== msg ) {
				m.textContent = msg;
			}
			if ( 'active' !== state && 'coming' !== state ) {
				return;
			}
			r.querySelectorAll( '[data-cvsc-install]' ).forEach( function ( b ) {
				b.remove();
			} );
			var pick = r.querySelector( '[data-cvsc-pick]' );
			if ( pick ) {
				pick.checked = false;
				pick.disabled = true;
			}
			var badge = 'active' === state ? UI.statusBadge( D.l10n.active, 'good' ) : UI.statusBadge( D.l10n.coming, 'neutral' );
			var st = r.querySelector( '.column-status' ) || r.querySelector( '.cvf-status' );
			if ( st && st.classList.contains( 'cvf-status' ) ) {
				st.outerHTML = badge;
			} else if ( st ) {
				st.innerHTML = badge;
			} else if ( m ) {
				m.insertAdjacentHTML( 'beforebegin', badge + ' ' );
			}
			if ( r.hasAttribute( 'data-status' ) ) {
				r.setAttribute( 'data-status', state + ( / pro\b/.test( r.getAttribute( 'data-status' ) ) ? ' pro' : '' ) );
			}
			r.setAttribute( 'data-cvsc-done', state );
		} );
	}

	function nameOf( folder ) {
		var r = rows( folder )[ 0 ];
		var n = r ? r.querySelector( 'strong, h3' ) : null;
		return n ? n.textContent : folder;
	}

	function controls( on ) {
		document.querySelectorAll( '[data-cvsc-install], [data-cvsc-batch]' ).forEach( function ( b ) {
			b.disabled = ! on;
		} );
	}

	function run( list, progressId, statusId ) {
		if ( busy ) {
			return;
		}
		list = list.filter( function ( f, i ) {
			var r = rows( f )[ 0 ];
			return list.indexOf( f ) === i && ! ( r && r.getAttribute( 'data-cvsc-done' ) );
		} );
		if ( ! list.length ) {
			if ( statusId ) {
				UI.status( statusId, D.l10n.nothing );
			}
			return;
		}
		busy = true;
		controls( false );
		var bar = progressId && list.length > 1 ? UI.progress( progressId ) : null;
		var n = { active: 0, coming: 0, failed: 0 };
		var i = 0;
		function next() {
			if ( i >= list.length ) {
				var sum = UI.format( D.l10n.summary, [ n.active, n.coming, n.failed ] );
				if ( bar ) {
					bar.finish( sum );
				}
				if ( n.active ) {
					if ( statusId ) {
						UI.status( statusId, sum + ' ' + D.l10n.reloading );
					}
					window.setTimeout( function () {
						window.location.reload();
					}, 700 );
					return;
				}
				if ( statusId ) {
					UI.status( statusId, sum );
				}
				busy = false;
				controls( true );
				return;
			}
			var folder = list[ i ];
			var text = UI.format( D.l10n.installing, [ nameOf( folder ) ] );
			if ( bar ) {
				bar.update( i, list.length, UI.format( D.l10n.progress, [ i + 1, list.length ] ) + ' ' + text );
			}
			if ( statusId && ! bar ) {
				UI.status( statusId, text );
			}
			setRow( folder, 'working', text );
			post( { action: 'cvsc_hub_install', folder: folder, network: D.network } ).then( function ( res ) {
				var d = res && res.data ? res.data : {};
				var state = res && res.success ? d.state : 'error';
				var msg = d.message || D.l10n.failed;
				if ( 'active' === state ) {
					n.active++;
				} else if ( 'coming' === state ) {
					n.coming++;
				} else {
					n.failed++;
				}
				setRow( folder, state, msg );
				i++;
				next();
			} );
		}
		next();
	}

	document.addEventListener( 'click', function ( e ) {
		var one = e.target.closest ? e.target.closest( '[data-cvsc-install]' ) : null;
		if ( one ) {
			e.preventDefault();
			run( [ one.getAttribute( 'data-cvsc-install' ) ], '', '' );
			return;
		}
		var b = e.target.closest ? e.target.closest( '[data-cvsc-batch]' ) : null;
		if ( ! b ) {
			return;
		}
		e.preventDefault();
		var list = ( b.getAttribute( 'data-cvsc-batch' ) || '' ).split( ' ' ).filter( Boolean );
		var picks = b.getAttribute( 'data-cvsc-picks' );
		if ( picks && document.getElementById( picks ) ) {
			list = Array.prototype.map.call( document.getElementById( picks ).querySelectorAll( '[data-cvsc-pick]:checked' ), function ( c ) {
				return c.getAttribute( 'data-cvsc-pick' );
			} );
		}
		run( list, b.getAttribute( 'data-cvsc-progress' ), b.getAttribute( 'data-cvsc-status' ) );
	} );

	// Which checkers are on WordPress.org (cached on the server for 12 hours): the others become "Coming soon".
	if ( '1' === String( D.check ) ) {   // wp_localize_script() passes numbers as strings
		post( { action: 'cvsc_hub_availability', hub: D.hub || 'site' } ).then( function ( res ) {
			if ( ! res || ! res.success || ! res.data || ! res.data.slugs ) {
				return;
			}
			Object.keys( res.data.slugs ).forEach( function ( folder ) {
				if ( 'missing' === res.data.slugs[ folder ] ) {
					setRow( folder, 'coming' );
				}
			} );
			if ( UI.refreshFilters ) {
				UI.refreshFilters();
			}
		} );
	}
}() );
