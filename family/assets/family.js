/* Clearyvo plugin family: the needle of the site health dial moves to the score once. */
( function () {
	'use strict';
	var g = document.querySelector( '.wpsc-gauge[data-score]' );
	if ( ! g || ( window.matchMedia && window.matchMedia( '(prefers-reduced-motion:reduce)' ).matches ) ) {
		return;
	}
	var t = parseInt( g.getAttribute( 'data-score' ), 10 );
	if ( isNaN( t ) ) {
		return;
	}
	var nd = g.querySelector( '.needle' ), nm = g.querySelector( '.num' ), sg = g.querySelectorAll( '.seg.hot' );
	var d = 1500, t0 = null;
	function e( x ) {
		return 1 - Math.pow( 1 - x, 3 );
	}
	function set( v ) {
		// SVG transform attribute: inline styles on SVG are removed by wp_kses, so the pivot is given here.
		nd.setAttribute( 'transform', 'rotate(' + ( v * 2.7 - 135 ) + ' ' + nd.getAttribute( 'data-cx' ) + ' ' + nd.getAttribute( 'data-cy' ) + ')' );
		nm.textContent = Math.round( v );
		for ( var i = 0; i < sg.length; i++ ) {
			sg[ i ].setAttribute( 'opacity', parseFloat( sg[ i ].getAttribute( 'data-v' ) ) <= v ? 1 : 0 );
		}
	}
	set( 0 );
	function f( ts ) {
		if ( t0 === null ) {
			t0 = ts;
		}
		var k = Math.min( 1, ( ts - t0 ) / d );
		set( t * e( k ) );
		if ( k < 1 ) {
			window.requestAnimationFrame( f );
		}
	}
	setTimeout( function () {
		window.requestAnimationFrame( f );
	}, 150 );
} )();

/* Confirmation before a destructive button, link or form (data-wpsc-confirm="question"); select-all fields. */
( function () {
	'use strict';
	document.addEventListener( 'click', function ( ev ) {
		var el = ev.target.closest ? ev.target.closest( 'a[data-wpsc-confirm], button[data-wpsc-confirm], input[data-wpsc-confirm]' ) : null;
		if ( el && ! window.confirm( el.getAttribute( 'data-wpsc-confirm' ) ) ) {
			ev.preventDefault();
			ev.stopImmediatePropagation();
		}
	}, true );
	document.addEventListener( 'submit', function ( ev ) {
		var f = ev.target;
		if ( f && f.getAttribute && f.getAttribute( 'data-wpsc-confirm' ) && ! window.confirm( f.getAttribute( 'data-wpsc-confirm' ) ) ) {
			ev.preventDefault();
		}
	}, true );
	document.addEventListener( 'focusin', function ( ev ) {
		if ( ev.target && ev.target.hasAttribute && ev.target.hasAttribute( 'data-wpsc-select' ) ) {
			ev.target.select();
		}
	} );
} )();
