/* Action Scheduler: settings screen and queue visualizer (experimental). */
( function () {
	'use strict';

	var config = window.asSettingsVisualizer;
	if ( ! config ) {
		return;
	}

	var i18n = config.i18n;
	var STORAGE_KEY = 'actionSchedulerVisualizerEnabled';
	var MIN_POLL = Math.max( 2000, config.minPoll || 2000 );
	var STALL_AFTER = config.stallAfter || 20000;
	var MAX_ERROR_BACKOFF = 60000;

	/* ---- Helpers ---- */

	function sprintf( format ) {
		var args = Array.prototype.slice.call( arguments, 1 );
		var i = 0;
		return format.replace( /%(?:(\d+)\$)?s/g, function ( m, pos ) {
			var value = pos ? args[ pos - 1 ] : args[ i++ ];
			return value === undefined ? '' : String( value );
		} );
	}

	function el( tag, attrs, children ) {
		var node = document.createElement( tag );
		Object.keys( attrs || {} ).forEach( function ( key ) {
			if ( 'text' === key ) {
				node.textContent = attrs[ key ];
			} else if ( 'style' === key ) {
				node.style.cssText = attrs[ key ];
			} else {
				node.setAttribute( key, attrs[ key ] );
			}
		} );
		( children || [] ).forEach( function ( child ) {
			if ( child ) {
				node.appendChild( child );
			}
		} );
		return node;
	}

	function formatNumber( n ) {
		return Number( n || 0 ).toLocaleString();
	}

	function formatDuration( seconds ) {
		if ( null === seconds || undefined === seconds ) {
			return '–';
		}
		if ( seconds < 60 ) {
			return seconds + 's';
		}
		if ( seconds < 3600 ) {
			return Math.floor( seconds / 60 ) + 'm ' + ( seconds % 60 ) + 's';
		}
		if ( seconds < 86400 ) {
			return Math.floor( seconds / 3600 ) + 'h ' + Math.floor( ( seconds % 3600 ) / 60 ) + 'm';
		}
		return Math.floor( seconds / 86400 ) + 'd ' + Math.floor( ( seconds % 86400 ) / 3600 ) + 'h';
	}

	/* ---- Visualizer ---- */

	var panel = document.getElementById( 'as-vis' );
	var toggle = document.getElementById( 'as-vis-toggle' );
	if ( ! panel || ! toggle || toggle.disabled ) {
		return; // Disabled: the data store in use is not supported.
	}

	var body = document.getElementById( 'as-vis-body' );
	var status = document.getElementById( 'as-vis-status' );
	var announcer = document.getElementById( 'as-vis-announce' );
	var stats = document.getElementById( 'as-vis-stats' );
	var bucketsList = document.getElementById( 'as-vis-buckets' );
	var dueDots = document.getElementById( 'as-vis-due-dots' );
	var oldest = document.getElementById( 'as-vis-oldest' );
	var lanes = document.getElementById( 'as-vis-lanes' );
	var runnerCount = document.getElementById( 'as-vis-runner-count' );

	var enabled = false;
	var interval = MIN_POLL;
	var timer = null;
	var inFlight = false;
	var controller = null;
	var requestId = 0;
	var watchdog = null;
	var lastStart = null; // When the most recent request started (performance.now()), even if since aborted.
	var consecutiveErrors = 0;

	var bucketLabels = i18n.buckets || {};
	var segmentLabels = i18n.segments || {};

	/**
	 * Update the visible status. Unless `quiet` is set (as it is for the routine timings shown after every poll), the
	 * text is also announced to screen readers, but only when it differs from the previous announcement.
	 */
	function setStatus( text, isError, quiet ) {
		status.textContent = text;
		status.classList.toggle( 'is-error', !! isError );
		if ( ! quiet ) {
			announce( text );
		}
	}

	function announce( text ) {
		if ( announcer && announcer.textContent !== text ) {
			announcer.textContent = text;
		}
	}

	/**
	 * Poll interval: never faster than MIN_POLL. If a response took longer than that, slow down to the response time
	 * (rounded up to the next whole second); speed back up once responses are quick again. Intervals are measured from
	 * the start of one request to the start of the next, and only one request is ever in flight.
	 */
	function nextInterval( durationMs ) {
		return Math.max( MIN_POLL, Math.ceil( durationMs / 1000 ) * 1000 );
	}

	/**
	 * Resume polling (after enabling, or the tab becoming visible) without breaking the minimum interval: an aborted
	 * request may still be running on the server.
	 */
	function resume() {
		schedule( null === lastStart ? 0 : interval - ( performance.now() - lastStart ) );
	}

	function schedule( delay ) {
		clearTimeout( timer );
		timer = null;
		if ( enabled && ! document.hidden ) {
			timer = setTimeout( poll, Math.max( 0, delay ) );
		}
	}

	function poll() {
		if ( ! enabled || inFlight ) {
			return;
		}
		if ( document.hidden ) {
			setStatus( i18n.paused );
			return;
		}

		inFlight = true;
		controller = window.AbortController ? new AbortController() : null;
		var started = performance.now();
		var id = ++requestId;
		lastStart = started;

		// Give up entirely if the server takes too long: see stall().
		clearTimeout( watchdog );
		watchdog = setTimeout( stall, STALL_AFTER );
		var data = new FormData();
		data.append( 'action', config.action );
		data.append( '_ajax_nonce', config.nonce );

		fetch( config.ajaxUrl, {
			method: 'POST',
			body: data,
			credentials: 'same-origin',
			signal: controller ? controller.signal : undefined,
		} )
			.then( function ( response ) {
				// Expired nonce (403), logged out (400) and the like will not fix themselves by retrying.
				var terminal = [ 400, 401, 403 ].indexOf( response.status ) !== -1;
				return response.json().then(
					function ( json ) {
						return { json: json, terminal: terminal, status: response.status };
					},
					function () {
						return { json: null, terminal: terminal, status: response.status };
					}
				);
			} )
			.then( function ( result ) {
				if ( id !== requestId ) {
					return; // Superseded (e.g. the request stalled, or the visualizer was switched off).
				}
				var json = result.json;
				var message =
					( json && json.data && json.data.message ) ||
					( json && ! result.terminal ? i18n.unexpected : 'HTTP ' + result.status );
				if ( result.terminal || ( json && json.data && json.data.terminal ) ) {
					stop( message );
					return;
				}
				if ( ! json || ! json.success ) {
					throw new Error( message );
				}
				var duration = performance.now() - started;
				consecutiveErrors = 0;
				interval = nextInterval( duration );
				render( json.data );
				setStatus( sprintf( i18n.polling, interval / 1000, Math.round( duration ), json.data.query_ms ), false, true );
				announce( '' ); // So that a later error, even a repeat of an earlier one, is announced.
			} )
			.catch( function ( error ) {
				if ( id !== requestId || ( error && 'AbortError' === error.name ) ) {
					return;
				}
				// Back off on repeated failures: a quick error response would otherwise never trip the stall guard.
				consecutiveErrors++;
				interval = Math.max(
					nextInterval( performance.now() - started ),
					Math.min( MAX_ERROR_BACKOFF, MIN_POLL * Math.pow( 2, consecutiveErrors - 1 ) )
				);
				setStatus( sprintf( i18n.error, error.message, interval / 1000 ), true );
			} )
			.then( function () {
				if ( id !== requestId ) {
					return;
				}
				clearTimeout( watchdog );
				inFlight = false;
				controller = null;
				if ( enabled ) {
					schedule( interval - ( performance.now() - started ) );
				}
			} );
	}

	/**
	 * The server failed to respond within STALL_AFTER: stop polling altogether rather than adding to its load. The
	 * last snapshot stays visible (greyed out), and the visualizer is switched off, including for future page loads.
	 */
	function stall() {
		requestId++; // Ignore the outstanding response, should it ever arrive.
		inFlight = false;
		clearTimeout( timer );
		if ( controller ) {
			controller.abort();
			controller = null;
		}

		enabled = false;
		toggle.checked = false;
		panel.classList.add( 'is-stalled' );
		try {
			window.localStorage.setItem( STORAGE_KEY, '0' );
		} catch ( e ) {}

		status.classList.add( 'is-error' );
		status.appendChild( document.createTextNode( ( status.textContent ? ' · ' : '' ) ) );
		status.appendChild( el( 'strong', { text: i18n.stalled } ) );
		announce( i18n.stalled );
	}

	/**
	 * Polling cannot succeed (for example, the nonce has expired): stop, and say so. Unlike stall(), the preference is
	 * not changed, because reloading the page normally fixes it.
	 */
	function stop( message ) {
		enabled = false;
		toggle.checked = false;
		clearTimeout( timer );
		clearTimeout( watchdog );
		inFlight = false;
		controller = null;
		setStatus( sprintf( i18n.stopped, message ), true );
	}

	function setEnabled( on ) {
		enabled = on;
		panel.classList.remove( 'is-stalled' );
		toggle.checked = on;
		panel.setAttribute( 'data-state', on ? 'on' : 'off' );
		body.hidden = ! on;

		try {
			window.localStorage.setItem( STORAGE_KEY, on ? '1' : '0' );
		} catch ( e ) {}

		if ( on ) {
			resume();
		} else {
			requestId++;
			consecutiveErrors = 0;
			inFlight = false;
			clearTimeout( timer );
			clearTimeout( watchdog );
			if ( controller ) {
				controller.abort();
				controller = null;
			}
			setStatus( '' );
		}
	}

	toggle.addEventListener( 'change', function () {
		setEnabled( toggle.checked );
	} );

	document.addEventListener( 'visibilitychange', function () {
		if ( ! enabled ) {
			return;
		}
		if ( document.hidden ) {
			clearTimeout( timer );
			setStatus( i18n.paused );
		} else {
			resume();
		}
	} );

	/* ---- Rendering ---- */

	function render( snap ) {
		var settings = snap.settings;
		var pool = snap.pool;
		var claims = snap.claims || [];
		var allowed = Math.max( 0, settings.concurrent_batches );

		// Stats.
		stats.replaceChildren(
			stat( i18n.statAllow, formatNumber( allowed ) ),
			stat( i18n.statAct, formatNumber( claims.length ) ),
			stat( i18n.statBatch, formatNumber( settings.batch_size ) ),
			stat( i18n.statAsync, null === settings.async_runner ? i18n.default : ( settings.async_runner ? i18n.on : i18n.off ) ),
			stat( i18n.statOver, settings.overrides ? i18n.on : i18n.off )
		);

		// Counts in headings.
		panel.querySelectorAll( '.as-vis-count[data-k]' ).forEach( function ( node ) {
			node.textContent = formatNumber( pool[ node.getAttribute( 'data-k' ) ] );
		} );
		runnerCount.textContent = sprintf( i18n.runners, claims.length, allowed );

		// Future buckets, log-scaled so small counts remain visible next to large ones.
		var max = 0;
		pool.future_buckets.forEach( function ( b ) {
			max = Math.max( max, b.count );
		} );
		bucketsList.replaceChildren.apply(
			bucketsList,
			pool.future_buckets.map( function ( b ) {
				var pct = max > 0 ? ( Math.log( b.count + 1 ) / Math.log( max + 1 ) ) * 100 : 0;
				return el( 'li', {}, [
					el( 'span', { text: bucketLabels[ b.key ] || b.key } ),
					el( 'span', { class: 'as-vis-bar' }, [ el( 'i', { style: 'width:' + pct.toFixed( 1 ) + '%' } ) ] ),
					el( 'span', { class: 'n', text: formatNumber( b.count ) } ),
				] );
			} )
		);

		// Needs processing: one dot per action, capped.
		var cap = 300;
		var dots = [];
		for ( var i = 0; i < Math.min( pool.due, cap ); i++ ) {
			dots.push( el( 'i' ) );
		}
		if ( pool.due > cap ) {
			dots.push( el( 'span', { class: 'more', text: '+' + formatNumber( pool.due - cap ) } ) );
		}
		dueDots.replaceChildren.apply( dueDots, dots );
		oldest.textContent = pool.due > 0 ? sprintf( i18n.oldest, formatDuration( pool.oldest_due_age ) ) : i18n.none;

		// Runner lanes: one per allowed batch, plus any claims beyond the limit (e.g. after lowering the setting).
		var laneCount = Math.max( allowed, claims.length );
		var laneNodes = [];
		for ( var n = 0; n < laneCount; n++ ) {
			laneNodes.push( lane( n, claims[ n ], n >= allowed, settings.routine_logging ) );
		}
		lanes.replaceChildren.apply( lanes, laneNodes );
	}

	function stat( label, value ) {
		return el( 'div', { class: 'as-vis-stat' }, [ el( 'b', { text: value } ), el( 'span', { text: label } ) ] );
	}

	// Short labels for the contexts Action Scheduler itself uses; anything else is shown as-is.
	var contextLabels = {
		'WP CLI': [ 'CLI', 'cli' ],
		'WP Cron': [ 'Cron', 'cron' ],
		'Async Request': [ 'Async', 'async' ],
		'Admin List Table': [ 'Admin', 'admin' ],
	};

	function contextBadge( context, routineLogging ) {
		if ( ! context && false === routineLogging ) {
			// Contexts come from "action started via" log entries, which are not being written.
			return el( 'span', { class: 'as-vis-ctx ctx-none', text: i18n.noCtx, title: i18n.noCtxWhy } );
		}
		if ( ! context ) {
			return el( 'span', { class: 'as-vis-ctx ctx-none', text: i18n.starting } );
		}
		var known = contextLabels[ context ];
		return el( 'span', {
			class: 'as-vis-ctx ctx-' + ( known ? known[ 1 ] : 'other' ),
			text: known ? known[ 0 ] : context,
			title: context,
		} );
	}

	function lane( index, claim, over, routineLogging ) {
		var label = el( 'div', { class: 'as-vis-lane-label' }, [
			el( 'strong', { text: '#' + ( index + 1 ) } ),
			claim ? contextBadge( claim.context, routineLogging ) : null,
			el( 'small', {
				text: claim
					? sprintf( i18n.claim, claim.id ) + ' · ' + formatDuration( claim.age ) + ( over ? ' · ' + i18n.overLimit : '' )
					: i18n.idle,
			} ),
		] );

		if ( ! claim ) {
			return el( 'div', { class: 'as-vis-lane is-idle' }, [ label, el( 'div', { class: 'as-vis-track', 'aria-hidden': 'true' } ) ] );
		}

		var c = claim.counts;
		var order = [ 'complete', 'failed', 'canceled', 'running', 'pending' ];
		var present = order.filter( function ( key ) {
			return c[ key ] > 0;
		} );
		var segments = present.map( function ( key ) {
			return el( 'i', {
				class: 'seg-' + key,
				style: 'flex-grow:' + c[ key ],
				title: ( segmentLabels[ key ] || key ) + ': ' + c[ key ],
			} );
		} );

		// The coloured track is only a picture of these counts, so give screen readers the counts themselves.
		var summary = present
			.map( function ( key ) {
				return ( segmentLabels[ key ] || key ) + ': ' + formatNumber( c[ key ] );
			} )
			.join( ', ' );

		var hooks = ( claim.running || [] )
			.map( function ( r ) {
				return r.hook + ' (#' + r.action_id + ')';
			} )
			.join( ', ' );

		return el( 'div', { class: 'as-vis-lane' + ( over ? ' is-over' : '' ) }, [
			label,
			el( 'div', { class: 'as-vis-track', 'aria-hidden': 'true' }, segments ),
			summary ? el( 'span', { class: 'screen-reader-text', text: summary } ) : null,
			hooks
				? el( 'div', { class: 'as-vis-hook', title: hooks }, [
						el( 'span', { 'aria-hidden': 'true', text: '▶ ' } ),
						document.createTextNode( hooks ),
				  ] )
				: null,
		] );
	}

	/* ---- Start ---- */

	var remembered = false;
	try {
		remembered = '1' === window.localStorage.getItem( STORAGE_KEY );
	} catch ( e ) {}
	setEnabled( remembered );
} )();
