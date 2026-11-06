/**
 * Clearyvo family 3.4.2: third menu level for the Site Toolkit menu (docs/MENU-FLYOUT.md).
 *
 * Every folded group entry ("Media", "Speed"…) gets the list of its checkers:
 *   - pointer with hover (desktop, expanded or folded sidebar): a flyout to the inline-end side of the submenu,
 *     opened by hover or keyboard focus; arrow keys move through it (WAI-ARIA menu pattern), Esc closes it;
 *   - phones (≤ 782 px, WordPress's responsive menu) and touch screens without hover: a toggle button next to the
 *     group; the list opens as an indented list under the group (the current group starts open).
 * "Site health" gets a "Find a checker…" flyout (search over every checker the user may open) on hover screens.
 * Data comes from PHP (window.wpsiteCheckerMenus: one configuration per hub menu – family 3.5: Site Toolkit and
 * Store Toolkit; window.wpsiteCheckerMenu of family 3.4 is read when the list is missing); without it, or without the
 * menu, nothing happens.
 */
( function () {
	'use strict';
	var cfgs = window.wpsiteCheckerMenus || ( window.wpsiteCheckerMenu ? [ window.wpsiteCheckerMenu ] : [] );
	if ( ! document.getElementById ) {
		return;
	}
	for ( var c = 0; c < cfgs.length; c++ ) {
		if ( cfgs[ c ] && cfgs[ c ].groups ) {
			setup( cfgs[ c ] );
		}
	}

	function setup( cfg ) {
		var top = document.getElementById( cfg.menu );
		var sub = top && top.querySelector( '.wp-submenu' );
		if ( ! sub || top.getAttribute( 'data-cvf-mf' ) ) {
			return;
		}
		top.setAttribute( 'data-cvf-mf', '1' );

		var doc = document.documentElement;
		var rtl = doc.dir === 'rtl' || document.body.classList.contains( 'rtl' );
		var inlineMQ = window.matchMedia ? window.matchMedia( '(max-width: 782px), (hover: none) and (pointer: coarse)' ) : null;
		var T = cfg.text || {};
		var entries = []; // { li, link, panel, items(), kind: 'group'|'find', key, open, input, toggle }
		var openEntry = null;
		var openTimer = 0;
		var closeTimer = 0;

		function isInline() {
			return !! ( inlineMQ && inlineMQ.matches );
		}
		function fmt( s, v ) {
			return String( s || '' ).replace( '%s', v ).replace( '%d', v );
		}
		function el( tag, cls, attrs ) {
			var n = document.createElement( tag );
			if ( cls ) {
				n.className = cls;
			}
			for ( var k in attrs || {} ) {
				if ( Object.prototype.hasOwnProperty.call( attrs, k ) ) {
					n.setAttribute( k, attrs[ k ] );
				}
			}
			return n;
		}
		function pageOf( a ) {
			var m = /[?&]page=([^&#]*)/.exec( a.getAttribute( 'href' ) || '' );
			return m ? decodeURIComponent( m[ 1 ] ) : '';
		}

		// Submenu entries by page slug.
		var bySlug = {};
		Array.prototype.forEach.call( sub.children, function ( li ) {
			var a = li.firstElementChild;
			if ( a && a.tagName === 'A' ) {
				var p = pageOf( a );
				if ( p && ! bySlug[ p ] ) {
					bySlug[ p ] = li;
				}
			}
		} );

		// ---- colours: the admin colour scheme's submenu colours ---------------------------------------------------
		// Our links sit inside the submenu, so WordPress's (and the scheme's) "#adminmenu .wp-submenu a" rules style them.
		// Inside the current group entry, "li.current a" would make every checker look current: the normal, hover and
		// current colours of the scheme are therefore read once and set as custom properties.
		function ruleColor( selector ) {
			var found = '';
			Array.prototype.forEach.call( document.styleSheets, function ( sh ) {
				var rules;
				try {
					rules = sh.cssRules;
				} catch ( e ) {
					return; // another origin
				}
				Array.prototype.forEach.call( rules || [], function ( r ) {
					if ( ! r.selectorText || ! r.style || ! r.style.color ) {
						return;
					}
					var parts = r.selectorText.split( ',' );
					for ( var i = 0; i < parts.length; i++ ) {
						if ( parts[ i ].replace( /\s+/g, ' ' ).trim() === selector ) {
							found = r.style.color;
							return;
						}
					}
				} );
			} );
			return found;
		}
		function setColors() {
			var plain = null;
			Array.prototype.forEach.call( sub.children, function ( li ) {
				if ( ! plain && ! li.classList.contains( 'current' ) && li.firstElementChild && li.firstElementChild.tagName === 'A' ) {
					plain = li.firstElementChild;
				}
			} );
			var s = top.style;
			if ( plain ) {
				s.setProperty( '--cvf-mf-link', getComputedStyle( plain ).color );
			}
			var hover = ruleColor( '#adminmenu .wp-submenu a:hover' ) || ruleColor( '#adminmenu .wp-submenu a:focus' );
			var cur = ruleColor( '#adminmenu .wp-submenu li.current a' );
			if ( hover ) {
				s.setProperty( '--cvf-mf-hover', hover );
			}
			if ( cur ) {
				s.setProperty( '--cvf-mf-current', cur );
			}
		}

		// ---- markup ----------------------------------------------------------------------------------------------
		function itemLi( it, extraCls, plain ) {
			var li = el( 'li', 'cvf-mf-item' + ( it.current ? ' is-current' : '' ) + ( extraCls || '' ), plain ? {} : { role: 'none' } );
			var a = el( 'a', '', plain ? { href: it.url, tabindex: '-1' } : { href: it.url, role: 'menuitem', tabindex: '-1' } );
			if ( it.current ) {
				a.setAttribute( 'aria-current', 'page' );
			}
			if ( it.icon ) {
				a.appendChild( el( 'img', 'cvf-mf-icon', { src: it.icon, alt: '', width: '18', height: '18', loading: 'lazy', decoding: 'async' } ) );
			}
			var t = el( 'span', 'cvf-mf-name' );
			t.textContent = it.name;
			a.appendChild( t );
			if ( it.sub ) {
				var g = el( 'span', 'cvf-mf-sub' );
				g.textContent = it.sub;
				a.appendChild( g );
			}
			li.appendChild( a );
			return li;
		}

		cfg.groups.forEach( function ( g ) {
			var li = bySlug[ g.first ];
			var link = li && li.firstElementChild;
			if ( ! link || ! g.items || ! g.items.length ) {
				return;
			}
			var id = 'cvf-mf-' + String( g.key ).replace( /[^a-z0-9_-]/gi, '' );
			var label = fmt( T.checkersIn, g.label );
			var panel = el( 'div', 'cvf-mf', { id: id } );
			var ul = el( 'ul', 'cvf-mf-list', { 'aria-label': label } );
			g.items.forEach( function ( it ) {
				ul.appendChild( itemLi( it ) );
			} );
			if ( g.more && cfg.more ) {
				ul.appendChild( itemLi( { url: cfg.more, name: T.more || 'Install more…' }, ' cvf-mf-more' ) );
			}
			panel.appendChild( ul );
			var toggle = el( 'button', 'cvf-mf-toggle', { type: 'button', 'aria-controls': id, 'aria-label': fmt( T.show, g.label ) } );
			toggle.appendChild( el( 'span', 'cvf-mf-chevron', { 'aria-hidden': 'true' } ) );
			li.classList.add( 'cvf-mf-group' );
			link.classList.add( 'cvf-mf-trigger' );
			li.appendChild( toggle );
			li.appendChild( panel );
			entries.push( { li: li, link: link, panel: panel, list: ul, toggle: toggle, kind: 'group', key: g.key } );
		} );

		// "Find a checker…" on the Site health entry (hover screens only).
		var home = bySlug[ cfg.home ];
		if ( home && cfg.all && cfg.all.length ) {
			var flink = home.firstElementChild;
			var fpanel = el( 'div', 'cvf-mf cvf-mf--find', { id: 'cvf-mf-find', role: 'group', 'aria-label': T.allLabel || 'All checkers' } );
			var input = el( 'input', 'cvf-mf-search', { type: 'search', placeholder: T.find || 'Find a checker…', 'aria-label': T.findLabel || 'Find a checker', 'aria-controls': 'cvf-mf-find-list', autocomplete: 'off', spellcheck: 'false' } );
			var flist = el( 'ul', 'cvf-mf-list', { id: 'cvf-mf-find-list', 'aria-label': T.allLabel || 'All checkers' } );
			cfg.all.forEach( function ( it ) {
				var li = itemLi( { url: it.url, name: it.name, icon: it.icon, current: it.current, sub: it.group }, '', true );
				li.setAttribute( 'data-search', ( it.name + ' ' + it.group ).toLowerCase() );
				flist.appendChild( li );
			} );
			var none = el( 'p', 'cvf-mf-none' );
			none.textContent = T.none || 'No checker matches.';
			none.hidden = true;
			var live = el( 'span', 'screen-reader-text', { role: 'status', 'aria-live': 'polite' } );
			fpanel.appendChild( input );
			fpanel.appendChild( flist );
			fpanel.appendChild( none );
			fpanel.appendChild( live );
			home.classList.add( 'cvf-mf-group', 'cvf-mf-home' );
			flink.classList.add( 'cvf-mf-trigger' );
			home.appendChild( fpanel );
			var fe = { li: home, link: flink, panel: fpanel, list: flist, kind: 'find', input: input };
			entries.push( fe );
			var lastQ = null;
			input.addEventListener( 'input', function () {
				var q = input.value.trim().toLowerCase();
				if ( q === lastQ ) {
					return;
				}
				lastQ = q;
				var n = 0;
				Array.prototype.forEach.call( flist.children, function ( li ) {
					var hit = q === '' || li.getAttribute( 'data-search' ).indexOf( q ) !== -1;
					li.hidden = ! hit;
					n += hit ? 1 : 0;
				} );
				none.hidden = n > 0;
				live.textContent = q === '' ? '' : ( n === 1 ? T.foundOne : fmt( T.found, n ) );
				place( fe );
			} );
			input.addEventListener( 'keydown', function ( e ) {
				var vis = items( fe );
				if ( e.key === 'ArrowDown' && vis.length ) {
					e.preventDefault();
					vis[ 0 ].focus();
				} else if ( e.key === 'Enter' && vis.length && input.value.trim() !== '' ) {
					e.preventDefault();
					window.location.href = vis[ 0 ].href;
				} else if ( e.key === 'Escape' ) {
					e.preventDefault();
					e.stopPropagation();
					if ( input.value !== '' ) {
						input.value = '';
						input.dispatchEvent( new Event( 'input' ) );
					} else {
						close( fe, true );
					}
				}
			} );
		}
		if ( ! entries.length ) {
			return;
		}
		setColors();

		function items( e ) {
			return Array.prototype.filter.call( e.list.querySelectorAll( 'a' ), function ( a ) {
				return ! a.parentNode.hidden;
			} );
		}

		// ---- mode: flyout (hover) or inline (phones / touch) -------------------------------------------------------
		function applyMode() {
			var inline = isInline();
			closeAll();
			doc.classList.toggle( 'cvf-mf-inline', inline );
			entries.forEach( function ( e ) {
				if ( e.kind === 'find' ) {
					e.panel.hidden = inline;
					if ( inline ) {
						e.link.removeAttribute( 'aria-expanded' );
						e.link.removeAttribute( 'aria-controls' );
					} else {
						e.link.setAttribute( 'aria-expanded', 'false' );
						e.link.setAttribute( 'aria-controls', e.panel.id );
					}
					return;
				}
				var links = e.list.querySelectorAll( 'a' );
				if ( inline ) {
					e.link.removeAttribute( 'aria-haspopup' );
					e.link.removeAttribute( 'aria-expanded' );
					e.link.removeAttribute( 'aria-controls' );
					e.list.removeAttribute( 'role' );
					Array.prototype.forEach.call( links, function ( a ) {
						a.removeAttribute( 'role' );
						a.removeAttribute( 'tabindex' );
						a.parentNode.removeAttribute( 'role' );
					} );
					var exp = e.li.classList.contains( 'current' );
					setExpanded( e, exp );
				} else {
					e.link.setAttribute( 'aria-haspopup', 'menu' );
					e.link.setAttribute( 'aria-expanded', 'false' );
					e.link.setAttribute( 'aria-controls', e.panel.id );
					e.list.setAttribute( 'role', 'menu' );
					Array.prototype.forEach.call( links, function ( a ) {
						a.setAttribute( 'role', 'menuitem' );
						a.setAttribute( 'tabindex', '-1' );
						a.parentNode.setAttribute( 'role', 'none' );
					} );
					e.li.classList.remove( 'is-expanded' );
					e.toggle.setAttribute( 'aria-expanded', 'false' );
				}
			} );
		}
		function setExpanded( e, on ) {
			e.li.classList.toggle( 'is-expanded', on );
			e.toggle.setAttribute( 'aria-expanded', on ? 'true' : 'false' );
		}

		// ---- flyout: open, place, close ----------------------------------------------------------------------------
		function place( e ) {
			if ( openEntry !== e ) {
				return;
			}
			var p = e.panel;
			var r = e.li.getBoundingClientRect();
			var u = e.li.parentNode.getBoundingClientRect();
			var vw = doc.clientWidth;
			var vh = window.innerHeight;
			p.style.maxHeight = Math.max( 120, vh - 16 ) + 'px';
			var w = p.offsetWidth;
			var h = p.offsetHeight;
			var x = rtl ? u.left - w : u.right;
			if ( ! rtl && x + w > vw && u.left - w >= 0 ) {
				x = u.left - w;
			} else if ( rtl && x < 0 && u.right + w <= vw ) {
				x = u.right;
			}
			var y = r.top - 6; // the list's top padding: the first checker lines up with the group entry
			if ( y + h > vh - 8 ) {
				y = Math.max( 8, vh - 8 - h );
			}
			p.style.left = Math.round( x ) + 'px';
			p.style.top = Math.round( Math.max( 8, y ) ) + 'px';
			var bg = getComputedStyle( e.li.parentNode ).backgroundColor;
			if ( bg && bg !== 'rgba(0, 0, 0, 0)' && bg !== 'transparent' ) {
				p.style.backgroundColor = bg;
			}
		}
		function open( e ) {
			clearTimeout( openTimer );
			clearTimeout( closeTimer );
			if ( isInline() || e.suppress ) {
				return;
			}
			if ( openEntry === e ) {
				return;
			}
			if ( openEntry ) {
				close( openEntry );
			}
			openEntry = e;
			e.li.classList.add( 'is-open' );
			e.link.setAttribute( 'aria-expanded', 'true' );
			place( e );
		}
		function close( e, refocus ) {
			if ( ! e ) {
				return;
			}
			var had = e.panel.contains( document.activeElement );
			e.li.classList.remove( 'is-open' );
			if ( ! isInline() ) {
				e.link.setAttribute( 'aria-expanded', 'false' );
			}
			if ( openEntry === e ) {
				openEntry = null;
			}
			if ( refocus || had ) {
				e.suppress = true; // do not reopen at once from the focus that returns to the entry
				e.link.focus();
			}
		}
		function closeAll() {
			clearTimeout( openTimer );
			clearTimeout( closeTimer );
			entries.forEach( function ( e ) {
				e.li.classList.remove( 'is-open' );
				e.panel.style.left = e.panel.style.top = e.panel.style.maxHeight = '';
			} );
			openEntry = null;
		}
		function focusIn( e, idx ) {
			var list = items( e );
			if ( e.kind === 'find' && ( idx === 0 || idx === -2 ) ) {
				e.input.focus();
				return;
			}
			if ( ! list.length ) {
				return;
			}
			if ( idx < 0 ) {
				idx = list.length - 1;
			}
			list[ Math.min( idx, list.length - 1 ) ].focus();
		}

		entries.forEach( function ( e ) {
			e.li.addEventListener( 'mouseenter', function () {
				if ( isInline() ) {
					return;
				}
				clearTimeout( closeTimer );
				clearTimeout( openTimer );
				// Opens at once; when another flyout is open, wait a moment so a diagonal move towards it does not switch.
				openTimer = setTimeout( function () {
					open( e );
				}, openEntry && openEntry !== e ? 140 : 40 );
			} );
			e.li.addEventListener( 'mouseleave', function () {
				clearTimeout( openTimer );
				e.suppress = false;
				if ( isInline() || openEntry !== e ) {
					return;
				}
				closeTimer = setTimeout( function () {
					if ( e.kind === 'find' && document.activeElement === e.input && e.input.value !== '' ) {
						return; // typing a search: keep it until the focus leaves
					}
					close( e );
				}, 300 );
			} );
			e.li.addEventListener( 'focusin', function ( ev ) {
				if ( isInline() ) {
					return;
				}
				if ( e.panel.contains( ev.target ) ) {
					top.classList.add( 'opensub' ); // keep WordPress's own flyout of the menu open (it only watches links)
				}
				if ( ev.target === e.link && e.suppress ) {
					return;
				}
				open( e );
			} );
			e.li.addEventListener( 'focusout', function ( ev ) {
				if ( isInline() ) {
					return;
				}
				if ( ev.relatedTarget && e.li.contains( ev.relatedTarget ) ) {
					return;
				}
				e.suppress = false;
				if ( openEntry === e && ! e.li.matches( ':hover' ) ) {
					close( e );
				}
			} );
			e.link.addEventListener( 'keydown', function ( ev ) {
				if ( isInline() ) {
					return;
				}
				var into = rtl ? 'ArrowLeft' : 'ArrowRight';
				if ( ev.key === into ) {
					ev.preventDefault();
					e.suppress = false;
					open( e );
					focusIn( e, 0 );
				} else if ( ev.key === 'Escape' && openEntry === e ) {
					ev.preventDefault();
					close( e, true );
				}
			} );
			e.list.addEventListener( 'keydown', function ( ev ) {
				if ( isInline() ) {
					return;
				}
				var list = items( e );
				var i = list.indexOf( document.activeElement );
				var back = rtl ? 'ArrowRight' : 'ArrowLeft';
				if ( i === -1 ) {
					return;
				}
				if ( ev.key === 'ArrowDown' ) {
					ev.preventDefault();
					focusIn( e, i + 1 < list.length ? i + 1 : ( e.kind === 'find' ? -2 : 0 ) );
				} else if ( ev.key === 'ArrowUp' ) {
					ev.preventDefault();
					focusIn( e, i > 0 ? i - 1 : ( e.kind === 'find' ? -2 : -1 ) );
				} else if ( ev.key === 'Home' ) {
					ev.preventDefault();
					list[ 0 ].focus();
				} else if ( ev.key === 'End' ) {
					ev.preventDefault();
					list[ list.length - 1 ].focus();
				} else if ( ev.key === 'Escape' || ev.key === back ) {
					ev.preventDefault();
					ev.stopPropagation();
					close( e, true );
				} else if ( ev.key === 'Tab' ) {
					close( e ); // focus goes on to the next menu entry
					e.suppress = false;
				}
			} );
			if ( e.toggle ) {
				e.toggle.addEventListener( 'click', function ( ev ) {
					ev.preventDefault();
					ev.stopPropagation();
					setExpanded( e, ! e.li.classList.contains( 'is-expanded' ) );
				} );
			}
		} );

		var raf = 0;
		function reposition() {
			if ( ! openEntry || raf ) {
				return;
			}
			raf = window.requestAnimationFrame( function () {
				raf = 0;
				if ( openEntry ) {
					place( openEntry );
				}
			} );
		}
		window.addEventListener( 'scroll', reposition, { passive: true } );
		window.addEventListener( 'resize', reposition );
		document.addEventListener( 'keydown', function ( ev ) {
			if ( ev.key === 'Escape' && openEntry && ! openEntry.li.contains( document.activeElement ) ) {
				close( openEntry );
			}
		} );
		// The folded / expanded switch and the responsive breakpoint.
		if ( inlineMQ ) {
			if ( inlineMQ.addEventListener ) {
				inlineMQ.addEventListener( 'change', applyMode );
			} else if ( inlineMQ.addListener ) {
				inlineMQ.addListener( applyMode );
			}
		}
		if ( window.jQuery ) {
			window.jQuery( document ).on( 'wp-collapse-menu', closeAll ); // WordPress triggers it with jQuery
		}
		applyMode();
	}
}() );
