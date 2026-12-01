/* CitedShelf admin. No dependencies. */
( function () {
	'use strict';

	var C = window.CitedShelf || {};
	var T = C.i18n || {};

	function fmt( s ) {
		var args = Array.prototype.slice.call( arguments, 1 );
		return String( s ).replace( /%(\d+)\$[sd]|%[sd]/g, function ( m, n ) {
			var v = n ? args[ n - 1 ] : args.shift();
			return v === undefined ? '' : v;
		} );
	}

	function post( action, data ) {
		var body = new URLSearchParams();
		body.append( 'action', 'citedshelf_' + action );
		body.append( 'nonce', C.nonce );
		Object.keys( data || {} ).forEach( function ( k ) {
			var v = data[ k ];
			if ( Array.isArray( v ) ) {
				v.forEach( function ( x ) { body.append( k + '[]', x ); } );
			} else {
				body.append( k, v );
			}
		} );
		return fetch( C.ajax, { method: 'POST', credentials: 'same-origin', body: body } )
			.then( function ( r ) { return r.json(); } )
			.then( function ( j ) {
				if ( ! j || ! j.success ) {
					throw new Error( ( j && j.data && j.data.message ) || 'Request failed' );
				}
				return j.data;
			} );
	}

	function el( tag, attrs, children ) {
		var e = document.createElement( tag );
		Object.keys( attrs || {} ).forEach( function ( k ) {
			if ( k === 'text' ) { e.textContent = attrs[ k ]; } else { e.setAttribute( k, attrs[ k ] ); }
		} );
		( children || [] ).forEach( function ( c ) { if ( c ) { e.appendChild( c ); } } );
		return e;
	}

	function progressFor( btn ) {
		var card = btn.closest( '.sc-card' );
		return card ? card.querySelector( '.sc-progress' ) : null;
	}

	/* Scan ---------------------------------------------------------------- */
	document.querySelectorAll( '[data-sc-scan]' ).forEach( function ( btn ) {
		btn.addEventListener( 'click', function () {
			var out = progressFor( btn );
			btn.disabled = true;
			if ( out ) { out.textContent = T.scanning; }
			( function step( page ) {
				post( 'scan', { page: page } ).then( function ( r ) {
					if ( out ) { out.textContent = fmt( T.scanned, r.scanned, r.total ); }
					if ( r.done ) {
						if ( out ) { out.textContent = T.done; }
						window.location.reload();
					} else {
						step( page + 1 );
					}
				} ).catch( function ( e ) {
					btn.disabled = false;
					if ( out ) { out.textContent = T.error + ' ' + e.message; }
				} );
			} )( 1 );
		} );
	} );

	/* Visibility run ------------------------------------------------------ */
	document.querySelectorAll( '[data-sc-run]' ).forEach( function ( btn ) {
		btn.addEventListener( 'click', function () {
			var out = progressFor( btn );
			btn.disabled = true;
			post( 'vis_plan' ).then( function ( r ) {
				var jobs = r.jobs || [];
				if ( ! jobs.length ) { throw new Error( T.noJobs ); }
				var i = 0;
				function next() {
					if ( i >= jobs.length ) {
						return post( 'vis_finish' ).then( function () {
							out.textContent = T.done;
							window.location.reload();
						} );
					}
					out.textContent = fmt( T.progress, i, jobs.length ) + ' — ' + fmt( T.asking, C.providers[ jobs[ i ].provider ] || jobs[ i ].provider, jobs[ i ].q );
					return post( 'vis_step', { i: i } ).then( function () { i++; return next(); } );
				}
				return next();
			} ).catch( function ( e ) {
				btn.disabled = false;
				if ( out ) { out.textContent = T.error + ' ' + e.message; }
			} );
		} );
	} );

	/* Suggest questions --------------------------------------------------- */
	document.querySelectorAll( '[data-sc-suggestq]' ).forEach( function ( btn ) {
		btn.addEventListener( 'click', function () {
			var ta = document.getElementById( 'sc-questions' );
			var list = [];
			try { list = JSON.parse( btn.getAttribute( 'data-sc-suggestq' ) ) || []; } catch ( e ) {}
			var have = ta.value.split( /\n/ ).map( function ( s ) { return s.trim(); } ).filter( Boolean );
			list.forEach( function ( q ) { if ( have.indexOf( q ) === -1 ) { have.push( q ); } } );
			ta.value = have.slice( 0, 25 ).join( '\n' );
			ta.focus();
		} );
	} );

	/* Test key ------------------------------------------------------------ */
	document.querySelectorAll( '[data-sc-test]' ).forEach( function ( btn ) {
		btn.addEventListener( 'click', function () {
			var p = btn.getAttribute( 'data-sc-test' );
			var out = document.querySelector( '.sc-test-result[data-for="' + p + '"]' );
			out.className = 'sc-test-result';
			out.textContent = T.testing;
			post( 'test_key', { provider: p } ).then( function () {
				out.className = 'sc-test-result ok';
				out.textContent = T.keyOk;
			} ).catch( function ( e ) {
				out.className = 'sc-test-result bad';
				out.textContent = e.message;
			} );
		} );
	} );

	/* Improve with AI ----------------------------------------------------- */
	function panelFor( id ) {
		var panel = document.querySelector( '.sc-panel[data-panel="' + id + '"]' );
		panel.closest( 'tr' ).hidden = false;
		return panel;
	}

	function setScore( id, score ) {
		var cell = document.querySelector( 'tr[data-id="' + id + '"] .sc-score-cell' );
		if ( ! cell ) { return; }
		var band = score >= 80 ? 'good' : ( score >= 50 ? 'fair' : 'poor' );
		cell.innerHTML = '';
		cell.appendChild( el( 'span', { 'class': 'sc-badge sc-' + band, text: String( score ) } ) );
	}

	function compareRow( key, now, next, checked ) {
		if ( next === '' || next === null || ( Array.isArray( next ) && ! next.length ) ) { return null; }
		var nextText = Array.isArray( next ) ? next.map( function ( a ) { return a.name + ': ' + a.value; } ).join( '\n' ) : next;
		var box = el( 'input', { type: 'checkbox', name: 'f', value: key } );
		box.checked = checked;
		return el( 'div', { 'class': 'sc-cmp' }, [
			el( 'label', { 'class': 'sc-cmp-label' }, [ box, document.createTextNode( ' ' + ( T.fields[ key ] || key ) ) ] ),
			el( 'div', { 'class': 'sc-cmp-cols' }, [
				el( 'div', {}, [ el( 'small', { text: T.current } ), el( 'div', { 'class': 'sc-cmp-now', text: now || '—' } ) ] ),
				el( 'div', {}, [ el( 'small', { text: T.suggested } ), el( 'div', { 'class': 'sc-cmp-new', text: nextText } ) ] )
			] )
		] );
	}

	document.addEventListener( 'click', function ( ev ) {
		var s = ev.target.closest( '[data-sc-suggest]' );
		if ( s ) {
			var id = s.getAttribute( 'data-sc-suggest' );
			var panel = panelFor( id );
			s.disabled = true;
			panel.textContent = T.thinking;
			post( 'suggest', { id: id } ).then( function ( r ) {
				s.disabled = false;
				var cur = r.current, sug = r.suggestion;
				panel.innerHTML = '';
				var form = el( 'form', { 'class': 'sc-sugg' } );
				[
					compareRow( 'title', cur.title, sug.title, sug.title !== cur.title ),
					compareRow( 'short_description', cur.short_description, sug.short_description, ! cur.short_description ),
					compareRow( 'description', cur.description, sug.description, cur.description.length < 300 ),
					compareRow( 'brand', cur.brand, sug.brand, ! cur.brand && !! sug.brand ),
					compareRow( 'attributes', '', sug.attributes, true )
				].forEach( function ( row ) { if ( row ) { form.appendChild( row ); } } );
				if ( sug.missing && sug.missing.length ) {
					var ul = el( 'ul' );
					sug.missing.forEach( function ( m ) { ul.appendChild( el( 'li', { text: m } ) ); } );
					form.appendChild( el( 'div', { 'class': 'sc-missing' }, [ el( 'strong', { text: T.missing } ), ul ] ) );
				}
				var apply = el( 'button', { 'class': 'button button-primary', type: 'submit', text: T.apply } );
				var msg = el( 'span', { 'class': 'sc-muted', 'aria-live': 'polite' } );
				form.appendChild( el( 'p', {}, [ apply, document.createTextNode( ' ' ), msg ] ) );
				form.addEventListener( 'submit', function ( e ) {
					e.preventDefault();
					var fields = Array.prototype.map.call( form.querySelectorAll( 'input[name=f]:checked' ), function ( b ) { return b.value; } );
					apply.disabled = true;
					post( 'apply', { id: id, fields: fields } ).then( function ( r2 ) {
						msg.textContent = fmt( T.applied, r2.score );
						setScore( id, r2.score );
					} ).catch( function ( e2 ) {
						apply.disabled = false;
						msg.textContent = T.error + ' ' + e2.message;
					} );
				} );
				panel.appendChild( form );
			} ).catch( function ( e ) {
				s.disabled = false;
				panel.textContent = T.error + ' ' + e.message;
			} );
			return;
		}
		var u = ev.target.closest( '[data-sc-undo]' );
		if ( u ) {
			var uid = u.getAttribute( 'data-sc-undo' );
			u.disabled = true;
			post( 'undo', { id: uid } ).then( function ( r ) {
				setScore( uid, r.score );
				var p = panelFor( uid );
				p.textContent = fmt( T.undone, r.score );
				u.remove();
			} ).catch( function ( e ) {
				u.disabled = false;
				panelFor( uid ).textContent = T.error + ' ' + e.message;
			} );
		}
	} );
} )();
