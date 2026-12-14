/**
 * VitalLens admin behaviour.
 *
 * No framework and no build step: a plugin that ships un-minified source is one
 * a host can debug without asking us for anything.
 *
 * Screens are rendered by PHP. An action posts to admin-ajax, then the current
 * screen is rendered again and swapped into #vl-screen, so the browser never
 * computes a figure of its own. Every listener is delegated from the document,
 * which is what keeps swapped-in content working without re-wiring.
 */
( function () {
	'use strict';

	var cfg = window.vitallensAdmin || {};
	var i18n = cfg.i18n || {};
	var root = null;
	var running = false;
	var stopRequested = false;
	var loadToken = 0;

	/**
	 * Fill %s / %1$s placeholders.
	 *
	 * @param {string} template Template.
	 * @return {string} Filled.
	 */
	function fill( template ) {
		var values = Array.prototype.slice.call( arguments, 1 );
		var next = 0;
		return String( template || '' ).replace( /%(?:(\d+)\$)?[sd]/g, function ( match, position ) {
			var index = position ? parseInt( position, 10 ) - 1 : next++;
			return values[ index ] === undefined ? match : values[ index ];
		} );
	}

	/**
	 * POST to admin-ajax with the plugin's nonce.
	 *
	 * @param {string}              action Action name without the prefix.
	 * @param {Object|FormData=}    data   Extra fields.
	 * @return {Promise<Object>} Parsed response; rejects with a readable message.
	 */
	function post( action, data ) {
		var body = data instanceof window.FormData ? new URLSearchParams( data ) : new URLSearchParams();
		if ( data && ! ( data instanceof window.FormData ) ) {
			Object.keys( data ).forEach( function ( key ) {
				body.append( key, data[ key ] );
			} );
		}
		body.set( 'action', 'vitallens_' + action );
		body.set( 'nonce', cfg.nonce || '' );

		return window.fetch( cfg.ajaxUrl, {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
			body: body
		} ).then( function ( res ) {
			return res.text().then( function ( text ) {
				var json;
				try {
					json = JSON.parse( text );
				} catch ( e ) {
					// A dead nonce answers "-1"; a fatal answers HTML.
					throw new Error( '-1' === text.trim() || 403 === res.status ? i18n.expired : i18n.failed );
				}
				return json;
			} );
		} );
	}

	/**
	 * The message in a response, or a generic failure.
	 *
	 * @param {Object} res Response.
	 * @return {string} Message.
	 */
	function messageOf( res ) {
		return ( res && res.data && res.data.message ) || i18n.failed;
	}

	/* ---------------------------------------------------------- messages */

	var toastTimer = null;

	function toast( text, tone ) {
		var el = document.getElementById( 'vl-toast' );
		if ( ! el || ! text ) {
			return;
		}
		window.clearTimeout( toastTimer );
		el.textContent = text;
		el.className = 'vl-toast is-shown' + ( tone ? ' is-' + tone : '' );
		toastTimer = window.setTimeout( function () {
			el.className = 'vl-toast';
		}, 'bad' === tone ? 12000 : 5000 );
	}

	function say( el, text, state ) {
		if ( ! el ) {
			toast( text, state );
			return;
		}
		el.textContent = text;
		el.className = 'vl-result' + ( state ? ' is-' + state : '' );
	}

	/* ----------------------------------------------------------- screens */

	/**
	 * Render the current screen again for a query string and swap it in.
	 *
	 * @param {string} query Location search.
	 * @return {Promise} Resolves when swapped.
	 */
	function load( query ) {
		if ( ! root ) {
			return Promise.resolve();
		}
		var token = ++loadToken;
		var focusKey = focusSelector( document.activeElement );
		root.classList.add( 'is-loading' );
		root.setAttribute( 'aria-busy', 'true' );

		return post( 'view', { screen: root.getAttribute( 'data-vl-screen' ), query: query } ).then( function ( res ) {
			// A slow earlier request must not overwrite a later one.
			if ( token !== loadToken ) {
				return;
			}
			if ( ! res.success ) {
				toast( messageOf( res ), 'bad' );
				return;
			}
			root.innerHTML = res.data.html;
			if ( running ) {
				setRunButtons( true );
			}
			syncBulk();
			if ( focusKey ) {
				var again = root.querySelector( focusKey );
				if ( again ) {
					again.focus( { preventScroll: true } );
				}
			}
		} ).catch( function ( error ) {
			toast( error.message || i18n.failed, 'bad' );
		} ).then( function () {
			if ( token === loadToken ) {
				root.classList.remove( 'is-loading' );
				root.removeAttribute( 'aria-busy' );
			}
		} );
	}

	/**
	 * How to find the same control again after a refresh.
	 *
	 * @param {Element} el Focused element.
	 * @return {string} Selector, or empty.
	 */
	function focusSelector( el ) {
		if ( ! el || ! root || ! root.contains( el ) ) {
			return '';
		}
		if ( el.hasAttribute( 'data-vl-track' ) ) {
			return '[data-vl-track][data-post="' + el.getAttribute( 'data-post' ) + '"][data-device="' + el.getAttribute( 'data-device' ) + '"]';
		}
		if ( el.getAttribute( 'href' ) ) {
			return 'a[href="' + el.getAttribute( 'href' ).replace( /"/g, '\\"' ) + '"]';
		}
		return el.id ? '#' + el.id : '';
	}

	function reload() {
		return load( window.location.search );
	}

	function navigate( url, keepScroll ) {
		window.history.pushState( { vl: true }, '', url );
		load( window.location.search );
		if ( ! keepScroll && root && root.getBoundingClientRect().top < 0 ) {
			root.scrollIntoView();
		}
	}

	/* ---------------------------------------------------------- tracking */

	function track( button ) {
		button.disabled = true;
		post( 'track', {
			post: button.getAttribute( 'data-post' ),
			device: button.getAttribute( 'data-device' ),
			on: button.getAttribute( 'data-on' )
		} ).then( function ( res ) {
			if ( ! res.success ) {
				button.disabled = false;
				toast( messageOf( res ), 'bad' );
				return;
			}
			// On the post lists there is no screen to redraw.
			if ( button.hasAttribute( 'data-vl-column' ) ) {
				var done = document.createElement( 'span' );
				done.className = 'vl-col__done';
				done.textContent = messageOf( res );
				button.parentNode.replaceChild( done, button );
				return;
			}
			toast( messageOf( res ), 'ok' );
			reload();
		} ).catch( function ( error ) {
			button.disabled = false;
			toast( error.message, 'bad' );
		} );
	}

	function checkedIds() {
		return Array.prototype.map.call( document.querySelectorAll( '[data-vl-check]:checked' ), function ( box ) {
			return box.value;
		} );
	}

	function syncBulk() {
		var boxes = document.querySelectorAll( '[data-vl-check]' );
		var on = checkedIds().length;
		var all = document.querySelector( '[data-vl-check-all]' );
		if ( all ) {
			all.checked = on > 0 && on === boxes.length;
			all.indeterminate = on > 0 && on < boxes.length;
		}
		Array.prototype.forEach.call( document.querySelectorAll( '[data-vl-bulk]' ), function ( button ) {
			button.disabled = 0 === on;
		} );
	}

	var rangeAnchor = null;

	function bulk( button ) {
		var ids = checkedIds();
		if ( ! ids.length ) {
			return;
		}
		button.disabled = true;
		post( 'bulk', { posts: ids.join( ',' ), device: button.getAttribute( 'data-vl-bulk' ), on: button.getAttribute( 'data-on' ) } )
			.then( function ( res ) {
				toast( messageOf( res ), res.success ? 'ok' : 'bad' );
				return reload();
			} )
			.catch( function ( error ) {
				button.disabled = false;
				toast( error.message, 'bad' );
			} );
	}

	/* ------------------------------------------------------------ checks */

	function progress( text, extra ) {
		var box = document.getElementById( 'vl-progress' );
		if ( ! box ) {
			return;
		}
		box.hidden = ! text;
		box.textContent = '';
		if ( ! text ) {
			return;
		}
		var span = document.createElement( 'span' );
		span.textContent = text;
		box.appendChild( span );
		if ( extra ) {
			box.appendChild( extra );
		}
	}

	function actionButton( label, attribute ) {
		var button = document.createElement( 'button' );
		button.type = 'button';
		button.className = 'vl-btn vl-btn--ghost vl-btn--sm';
		button.textContent = label;
		button.setAttribute( attribute, '' );
		return button;
	}

	function setRunButtons( disabled ) {
		Array.prototype.forEach.call( document.querySelectorAll( '[data-vl-run], [data-vl-check-one]' ), function ( button ) {
			button.disabled = disabled;
		} );
	}

	/**
	 * Check every due page, one request each, with progress.
	 *
	 * @param {boolean} force Check everything, due or not.
	 */
	function runQueue( force ) {
		if ( running ) {
			return;
		}
		running = true;
		stopRequested = false;
		setRunButtons( true );
		progress( i18n.loading );

		var done = 0;
		var failed = 0;
		var firstError = '';

		post( 'run_queue', { force: force ? '1' : '0' } ).then( function ( res ) {
			if ( ! res.success ) {
				throw new Error( messageOf( res ) );
			}
			var items = res.data.items || [];
			if ( ! items.length ) {
				if ( res.data.active ) {
					progress( i18n.nothingDue, actionButton( fill( i18n.checkAll, res.data.active ), 'data-vl-run-all' ) );
				} else {
					progress( i18n.noneTracked );
				}
				return null;
			}

			var index = 0;
			function next() {
				if ( stopRequested || index >= items.length ) {
					return Promise.resolve();
				}
				var item = items[ index++ ];
				progress( fill( i18n.progress, index, items.length, item.label ), actionButton( i18n.stop, 'data-vl-stop' ) );

				return post( 'check_one', { tracked: item.tracked, batch: '1' } ).then( function ( result ) {
					if ( result.success ) {
						done++;
					} else {
						failed++;
						firstError = firstError || messageOf( result );
						// These will fail every remaining page the same way.
						var code = result.data && result.data.code;
						if ( 'vitallens_bad_key' === code || 'vitallens_forbidden' === code || 'vitallens_rate_limited' === code ) {
							stopRequested = true;
						}
					}
					return next();
				} );
			}

			return next().then( function () {
				return post( 'run_finish' );
			} ).then( function () {
				progress( '' );
				toast( fill( i18n.finished, done, failed ) + ( firstError ? ' ' + firstError : '' ), failed && ! done ? 'bad' : 'ok' );
			} );
		} ).catch( function ( error ) {
			progress( '' );
			toast( error.message || i18n.failed, 'bad' );
		} ).then( function () {
			running = false;
			setRunButtons( false );
			return reload();
		} );
	}

	function checkOne( button ) {
		if ( running ) {
			return;
		}
		running = true;
		setRunButtons( true );
		progress( i18n.checking );
		post( 'check_one', { tracked: button.getAttribute( 'data-tracked' ) } ).then( function ( res ) {
			toast( messageOf( res ), res.success ? 'ok' : 'bad' );
		} ).catch( function ( error ) {
			toast( error.message, 'bad' );
		} ).then( function () {
			running = false;
			progress( '' );
			setRunButtons( false );
			return reload();
		} );
	}

	/* ------------------------------------------------- forms and actions */

	/**
	 * A button that calls one action: test key, test email, backups.
	 *
	 * @param {HTMLElement} button Button.
	 */
	function runAction( button ) {
		var confirmText = button.getAttribute( 'data-vl-confirm' );
		if ( confirmText && ! window.confirm( confirmText ) ) {
			return;
		}
		var section = button.closest( '.vl-card, section' ) || root;
		var result = section ? section.querySelector( '[data-vl-result]' ) : null;
		var data = {};
		var field = button.getAttribute( 'data-vl-field' );
		if ( field && button.form && button.form.elements[ field ] ) {
			data[ field ] = button.form.elements[ field ].value;
		}
		[ 'do', 'file' ].forEach( function ( key ) {
			if ( button.getAttribute( 'data-' + key ) ) {
				data[ key ] = button.getAttribute( 'data-' + key );
			}
		} );
		var busy = i18n[ button.getAttribute( 'data-vl-busy' ) ];
		var reloads = button.hasAttribute( 'data-vl-reload' );

		button.disabled = true;
		if ( busy ) {
			say( result, busy, 'busy' );
		}
		post( button.getAttribute( 'data-vl-action' ), data ).then( function ( res ) {
			var tone = res.success && 'bad' !== ( res.data && res.data.tone ) ? 'ok' : 'bad';
			if ( reloads ) {
				toast( messageOf( res ), tone );
				return reload();
			}
			say( result, messageOf( res ), tone );
			return null;
		} ).catch( function ( error ) {
			say( result, error.message || i18n.failed, 'bad' );
		} ).then( function () {
			button.disabled = false;
		} );
	}

	function submitForm( form ) {
		var action = form.getAttribute( 'data-vl-form' );
		var button = form.querySelector( '[type="submit"]' );
		var section = form.closest( '.vl-card' );
		var result = section ? section.querySelector( '[data-vl-result]' ) : null;
		var busy = i18n[ form.getAttribute( 'data-vl-busy' ) ];

		if ( button ) {
			button.disabled = true;
		}
		if ( busy && result ) {
			say( result, busy, 'busy' );
		} else if ( busy ) {
			toast( busy );
		}

		post( action, new window.FormData( form ) ).then( function ( res ) {
			var tone = res.success && 'bad' !== ( res.data && res.data.tone ) ? 'ok' : 'bad';
			if ( res.success ) {
				toast( messageOf( res ), tone );
				return reload();
			}
			say( result, messageOf( res ), 'bad' );
			return null;
		} ).catch( function ( error ) {
			say( result, error.message || i18n.failed, 'bad' );
		} ).then( function () {
			if ( button ) {
				button.disabled = false;
			}
		} );
	}

	function copy( button ) {
		var text = button.getAttribute( 'data-vl-copy' ) || '';
		var done = function () {
			button.textContent = i18n.copied || 'Copied';
			window.setTimeout( function () {
				button.textContent = i18n.copy || 'Copy';
			}, 1600 );
		};

		if ( navigator.clipboard && navigator.clipboard.writeText ) {
			navigator.clipboard.writeText( text ).then( done, done );
			return;
		}

		// execCommand is deprecated but it is the only thing that works on a
		// site served over plain HTTP, which plenty of staging installs are.
		var scratch = document.createElement( 'textarea' );
		scratch.value = text;
		scratch.setAttribute( 'readonly', '' );
		scratch.style.position = 'absolute';
		scratch.style.left = '-9999px';
		document.body.appendChild( scratch );
		scratch.select();
		try {
			document.execCommand( 'copy' );
		} catch ( e ) {
			// Nothing useful to do; the text is on screen to select.
		}
		document.body.removeChild( scratch );
		done();
	}

	/* ------------------------------------------------------------ charts */

	var charts = new window.WeakMap();

	/*
	 * The chart's viewBox is stretched to the container, so everything that
	 * must stay round or one pixel wide lives in HTML on top of it and is
	 * positioned from the point data the server rendered.
	 */
	function chartState( wrap ) {
		var state = charts.get( wrap );
		if ( state ) {
			return state;
		}
		var points = [];
		try {
			points = JSON.parse( wrap.getAttribute( 'data-vl-chart' ) ) || [];
		} catch ( e ) {
			points = [];
		}
		state = {
			points: points,
			current: -1,
			width: parseFloat( wrap.getAttribute( 'data-vl-chart-w' ) ) || 900,
			height: parseFloat( wrap.getAttribute( 'data-vl-chart-h' ) ) || 200
		};
		charts.set( wrap, state );
		return state;
	}

	function showPoint( wrap, index ) {
		var state = chartState( wrap );
		if ( ! state.points.length ) {
			return;
		}
		index = Math.max( 0, Math.min( state.points.length - 1, index ) );
		state.current = index;

		var point = state.points[ index ];
		var box = wrap.getBoundingClientRect();
		var left = ( point.x / state.width ) * box.width;
		var top = ( point.y / state.height ) * box.height;
		var guide = wrap.querySelector( '.vl-chart-guide' );
		var dot = wrap.querySelector( '.vl-chart-dot' );
		var tip = wrap.querySelector( '.vl-chart-tip' );

		guide.style.left = left + 'px';
		dot.style.left = left + 'px';
		dot.style.top = top + 'px';
		dot.style.borderColor = point.b;
		tip.textContent = '';

		var value = document.createElement( 'strong' );
		value.textContent = point.v;
		var when = document.createElement( 'span' );
		when.textContent = point.d;
		tip.appendChild( value );
		tip.appendChild( when );

		// Keep the card inside the chart rather than hanging off it.
		var half = tip.offsetWidth / 2;
		tip.style.left = Math.max( half, Math.min( box.width - half, left ) ) + 'px';
		wrap.classList.add( 'is-hover' );
	}

	function nearestPoint( wrap, clientX ) {
		var state = chartState( wrap );
		var box = wrap.getBoundingClientRect();
		var x = ( ( clientX - box.left ) / box.width ) * state.width;
		var best = 0;
		state.points.forEach( function ( point, i ) {
			if ( Math.abs( point.x - x ) < Math.abs( state.points[ best ].x - x ) ) {
				best = i;
			}
		} );
		return best;
	}

	function hideChart( wrap ) {
		chartState( wrap ).current = -1;
		wrap.classList.remove( 'is-hover' );
	}

	/* ------------------------------------------------------------ events */

	function closest( event, selector ) {
		return event.target && event.target.closest ? event.target.closest( selector ) : null;
	}

	function onClick( event ) {
		var el;

		// Menus close the way menus close.
		Array.prototype.forEach.call( document.querySelectorAll( '.vl-menu[open]' ), function ( menu ) {
			if ( ! menu.contains( event.target ) ) {
				menu.open = false;
			}
		} );

		el = closest( event, 'a[data-vl-nav], [data-vl-nav-area] a[href]' );
		if ( el && root && 0 === event.button && ! event.metaKey && ! event.ctrlKey && ! event.shiftKey ) {
			event.preventDefault();
			navigate( el.href, el.hasAttribute( 'data-vl-keep-scroll' ) );
			return;
		}

		if ( ( el = closest( event, '[data-vl-track]' ) ) ) {
			track( el );
		} else if ( ( el = closest( event, '[data-vl-bulk]' ) ) ) {
			bulk( el );
		} else if ( closest( event, '[data-vl-run]' ) ) {
			runQueue( false );
		} else if ( closest( event, '[data-vl-run-all]' ) ) {
			runQueue( true );
		} else if ( closest( event, '[data-vl-stop]' ) ) {
			stopRequested = true;
			progress( i18n.stopping );
		} else if ( ( el = closest( event, '[data-vl-check-one]' ) ) ) {
			checkOne( el );
		} else if ( ( el = closest( event, '[data-vl-action]' ) ) ) {
			runAction( el );
		} else if ( ( el = closest( event, '[data-vl-copy]' ) ) ) {
			copy( el );
		} else if ( closest( event, '#vl-print' ) ) {
			window.print();
		} else if ( ( el = closest( event, '[data-vl-notice] .notice-dismiss' ) ) ) {
			post( 'dismiss', { notice: el.closest( '[data-vl-notice]' ).getAttribute( 'data-vl-notice' ) } ).catch( function () {} );
		} else if ( ( el = closest( event, '[data-vl-check]' ) ) ) {
			// Shift-click fills the range, as every list table in wp-admin does.
			var boxes = Array.prototype.slice.call( document.querySelectorAll( '[data-vl-check]' ) );
			var index = boxes.indexOf( el );
			if ( event.shiftKey && null !== rangeAnchor && boxes[ rangeAnchor ] ) {
				for ( var i = Math.min( rangeAnchor, index ); i <= Math.max( rangeAnchor, index ); i++ ) {
					boxes[ i ].checked = el.checked;
				}
			}
			rangeAnchor = index;
			syncBulk();
		}
	}

	function onChange( event ) {
		var input = event.target;
		if ( input.hasAttribute( 'data-vl-check-all' ) ) {
			Array.prototype.forEach.call( document.querySelectorAll( '[data-vl-check]' ), function ( box ) {
				box.checked = input.checked;
			} );
			rangeAnchor = null;
			syncBulk();
		} else if ( input.hasAttribute( 'data-vl-check' ) ) {
			syncBulk();
		} else if ( input.hasAttribute( 'data-vl-autosubmit' ) && input.form ) {
			submitFilter( input.form );
		} else if ( input.closest( '.vl-radio-card' ) && input.name ) {
			Array.prototype.forEach.call( document.querySelectorAll( 'input[name="' + input.name + '"]' ), function ( sibling ) {
				var card = sibling.closest( '.vl-radio-card' );
				if ( card ) {
					card.classList.toggle( 'is-on', sibling.checked );
				}
			} );
		} else if ( input.closest( '.vl-alert' ) ) {
			input.closest( '.vl-alert' ).classList.toggle( 'is-on', input.checked );
		}
	}

	function submitFilter( form ) {
		var params = new URLSearchParams( new window.FormData( form ) );
		if ( 'any' === params.get( 'vitallens_type' ) ) {
			params.delete( 'vitallens_type' );
		}
		if ( ! params.get( 'vitallens_s' ) ) {
			params.delete( 'vitallens_s' );
		}
		navigate( window.location.pathname + '?' + params.toString(), true );
	}

	function onSubmit( event ) {
		var form = event.target;
		if ( root && form.hasAttribute( 'data-vl-filter' ) ) {
			event.preventDefault();
			submitFilter( form );
		} else if ( form.hasAttribute( 'data-vl-form' ) ) {
			event.preventDefault();
			submitForm( form );
		}
	}

	function onKey( event ) {
		var wrap = closest( event, '[data-vl-chart]' );
		if ( 'Escape' === event.key ) {
			Array.prototype.forEach.call( document.querySelectorAll( '.vl-menu[open]' ), function ( menu ) {
				menu.open = false;
				var summary = menu.querySelector( 'summary' );
				if ( summary ) {
					summary.focus();
				}
			} );
		}
		if ( ! wrap ) {
			return;
		}
		var state = chartState( wrap );
		var current = state.current < 0 ? state.points.length - 1 : state.current;
		var next = {
			ArrowRight: current + 1,
			ArrowLeft: current - 1,
			Home: 0,
			End: state.points.length - 1
		}[ event.key ];
		if ( undefined === next ) {
			return;
		}
		event.preventDefault();
		showPoint( wrap, next );
	}

	function init() {
		root = document.getElementById( 'vl-screen' );

		document.addEventListener( 'click', onClick );
		document.addEventListener( 'change', onChange );
		document.addEventListener( 'submit', onSubmit );
		document.addEventListener( 'keydown', onKey );

		document.addEventListener( 'pointermove', function ( event ) {
			var wrap = closest( event, '[data-vl-chart]' );
			if ( wrap && wrap.getBoundingClientRect().width > 0 ) {
				showPoint( wrap, nearestPoint( wrap, event.clientX ) );
			}
		} );
		document.addEventListener( 'pointerout', function ( event ) {
			var wrap = closest( event, '[data-vl-chart]' );
			if ( wrap && ! wrap.contains( event.relatedTarget ) ) {
				hideChart( wrap );
			}
		} );
		document.addEventListener( 'focusin', function ( event ) {
			if ( event.target.hasAttribute( 'data-vl-chart' ) ) {
				showPoint( event.target, chartState( event.target ).points.length - 1 );
			}
		} );
		document.addEventListener( 'focusout', function ( event ) {
			if ( event.target.hasAttribute( 'data-vl-chart' ) ) {
				hideChart( event.target );
			}
		} );

		window.addEventListener( 'popstate', function () {
			reload();
		} );
		window.addEventListener( 'beforeunload', function ( event ) {
			if ( running ) {
				event.preventDefault();
				event.returnValue = i18n.leave;
			}
		} );

		syncBulk();

		// Arrived from "Save as PDF", so open the dialog without a second
		// click. After paint, or Safari prints a half-laid-out page.
		if ( document.getElementById( 'vl-autoprint' ) ) {
			window.requestAnimationFrame( function () {
				window.setTimeout( function () {
					window.print();
				}, 180 );
			} );
		}
	}

	if ( 'loading' === document.readyState ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}
}() );
