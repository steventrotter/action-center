/* Action bar: rotate, open the drawer, hide expired actions. No dependencies. */
( function () {
	'use strict';

	var bar = document.getElementById( 'cta-bar' );
	if ( ! bar ) {
		return;
	}

	var toggle = bar.querySelector( '.cta-bar__toggle' );
	var drawer = bar.querySelector( '.cta-bar__drawer' );
	var close = bar.querySelector( '.cta-bar__close' );
	var pause = bar.querySelector( '.cta-bar__pause' );
	var row = bar.querySelector( '.cta-bar__row' );
	var interval = parseInt( bar.getAttribute( 'data-interval' ), 10 ) || 6000;
	var motion = window.matchMedia ? window.matchMedia( '(prefers-reduced-motion: reduce)' ) : { matches: false };

	var userPaused = false;
	var hovering = false;
	var focusing = false;
	var timer = null;

	// A cached page can outlive a deadline: drop anything already past.
	function dropExpired() {
		var now = Math.floor( Date.now() / 1000 );
		Array.prototype.forEach.call( bar.querySelectorAll( '[data-end]' ), function ( el ) {
			var end = parseInt( el.getAttribute( 'data-end' ), 10 );
			if ( end > 0 && end < now ) {
				el.parentNode.removeChild( el );
			}
		} );
	}

	function items() {
		return bar.querySelectorAll( '.cta-bar__item' );
	}

	function current( list ) {
		for ( var i = 0; i < list.length; i++ ) {
			if ( ! list[ i ].hidden ) {
				return i;
			}
		}
		return 0;
	}

	function show( n ) {
		var list = items();
		for ( var i = 0; i < list.length; i++ ) {
			list[ i ].hidden = i !== n;
		}
	}

	function next() {
		var list = items();
		if ( list.length < 2 ) {
			return;
		}
		show( ( current( list ) + 1 ) % list.length );
	}

	function drawerOpen() {
		return ! drawer.hidden;
	}

	function shouldRun() {
		return ! motion.matches && ! userPaused && ! hovering && ! focusing && ! drawerOpen() && ! document.hidden && items().length > 1;
	}

	function sync() {
		if ( timer ) {
			window.clearInterval( timer );
			timer = null;
		}
		if ( shouldRun() ) {
			timer = window.setInterval( next, interval );
		}
	}

	function openDrawer() {
		drawer.hidden = false;
		toggle.setAttribute( 'aria-expanded', 'true' );
		sync();
	}

	function closeDrawer( returnFocus ) {
		drawer.hidden = true;
		toggle.setAttribute( 'aria-expanded', 'false' );
		if ( returnFocus ) {
			toggle.focus();
		}
		sync();
	}

	dropExpired();
	if ( ! items().length ) {
		bar.parentNode.removeChild( bar );
		return;
	}
	show( 0 );

	// With one action, or reduced motion, there is nothing to pause.
	if ( pause && ( items().length < 2 || motion.matches ) ) {
		pause.hidden = true;
	}

	toggle.addEventListener( 'click', function () {
		if ( drawerOpen() ) {
			closeDrawer( false );
		} else {
			openDrawer();
		}
	} );
	close.addEventListener( 'click', function () {
		closeDrawer( true );
	} );
	bar.addEventListener( 'keydown', function ( e ) {
		if ( ( 'Escape' === e.key || 'Esc' === e.key ) && drawerOpen() ) {
			closeDrawer( true );
		}
	} );
	document.addEventListener( 'click', function ( e ) {
		if ( drawerOpen() && ! bar.contains( e.target ) ) {
			closeDrawer( false );
		}
	} );

	if ( pause ) {
		pause.addEventListener( 'click', function () {
			userPaused = ! userPaused;
			pause.setAttribute( 'aria-label', pause.getAttribute( userPaused ? 'data-play' : 'data-pause' ) );
			pause.classList.toggle( 'is-paused', userPaused );
			sync();
		} );
	}

	row.addEventListener( 'mouseenter', function () {
		hovering = true;
		sync();
	} );
	row.addEventListener( 'mouseleave', function () {
		hovering = false;
		sync();
	} );
	row.addEventListener( 'focusin', function () {
		focusing = true;
		sync();
	} );
	row.addEventListener( 'focusout', function () {
		focusing = false;
		sync();
	} );
	document.addEventListener( 'visibilitychange', sync );
	if ( motion.addEventListener ) {
		motion.addEventListener( 'change', function () {
			if ( pause ) {
				pause.hidden = motion.matches || items().length < 2;
			}
			sync();
		} );
	}

	sync();
}() );
