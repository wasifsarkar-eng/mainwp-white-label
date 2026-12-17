/* global MWPWLT, jQuery */
( function ( $ ) {
	'use strict';

	var t = MWPWLT.i18n;

	function post( action, data ) {
		return $.post( MWPWLT.ajaxUrl, $.extend( { action: action, nonce: MWPWLT.nonce }, data ) ).then(
			function ( res ) {
				if ( res && res.success ) {
					return res.data;
				}
				return $.Deferred().reject( res && res.data && res.data.message ? res.data.message : t.failed ).promise();
			},
			function () {
				return $.Deferred().reject( t.failed ).promise();
			}
		);
	}

	// Run fn(item) for each item, one at a time. fn returns a promise.
	function each( items, fn, onProgress ) {
		var d = $.Deferred();
		var i = 0;
		( function next() {
			if ( onProgress ) {
				onProgress( i, items.length );
			}
			if ( i >= items.length ) {
				d.resolve();
				return;
			}
			fn( items[ i ] ).always( function () {
				i++;
				next();
			} );
		} )();
		return d.promise();
	}

	function progress( $el ) {
		return function ( i, n ) {
			$el.text( i < n ? t.progress.replace( '%1$d', i ).replace( '%2$d', n ) : '' );
		};
	}

	function fmtDate( ts ) {
		return ts ? new Date( ts * 1000 ).toLocaleString() : '';
	}

	function fmtUtc( mysql ) {
		return mysql ? new Date( mysql.replace( ' ', 'T' ) + 'Z' ).toLocaleString() : '';
	}

	function fmtSize( n ) {
		if ( null === n || undefined === n ) {
			return '';
		}
		if ( n < 1024 ) {
			return n + ' B';
		}
		if ( n < 1048576 ) {
			return ( n / 1024 ).toFixed( 1 ) + ' KB';
		}
		return ( n / 1048576 ).toFixed( 1 ) + ' MB';
	}

	function badge( text, tone ) {
		return $( '<span class="mwpwl-badge"></span>' ).addClass( 'mwpwl-' + tone ).text( text );
	}

	function csvDownload( name, header, rows ) {
		var cell = function ( v ) {
			v = null === v || undefined === v ? '' : String( v );
			if ( /^[=+\-@\t\r]/.test( v ) ) {
				v = "'" + v;
			}
			return '"' + v.replace( /"/g, '""' ) + '"';
		};
		var lines = [ header.map( cell ).join( ',' ) ].concat( rows.map( function ( r ) {
			return r.map( cell ).join( ',' );
		} ) );
		var blob = new Blob( [ '﻿' + lines.join( '\r\n' ) ], { type: 'text/csv;charset=utf-8' } );
		var a = document.createElement( 'a' );
		a.href = URL.createObjectURL( blob );
		a.download = name;
		document.body.appendChild( a );
		a.click();
		setTimeout( function () {
			URL.revokeObjectURL( a.href );
			a.remove();
		}, 500 );
	}

	/* ---------- Site picker ---------- */

	function pickerSelected( id ) {
		return $( '#' + id + ' .mwpwl-picker-list input:checked' ).map( function () {
			return { id: parseInt( this.value, 10 ), name: $( this ).data( 'name' ) };
		} ).get();
	}

	function pickerCount( $p ) {
		var n = $p.find( '.mwpwl-picker-list input:checked' ).length;
		$p.find( '.mwpwl-picker-count' ).text( n ? t.selected.replace( '%d', n ) : '' );
	}

	$( document ).on( 'input', '.mwpwl-picker-search', function () {
		var q = this.value.toLowerCase().trim();
		$( this ).closest( '.mwpwl-picker' ).find( '.mwpwl-picker-list label' ).each( function () {
			this.hidden = !! q && String( $( this ).data( 'search' ) ).indexOf( q ) === -1;
		} );
	} );

	$( document ).on( 'change', '.mwpwl-picker-all', function () {
		var $p = $( this ).closest( '.mwpwl-picker' );
		$p.find( '.mwpwl-picker-list label:not([hidden]) input' ).prop( 'checked', this.checked );
		pickerCount( $p );
	} );

	$( document ).on( 'change', '.mwpwl-picker-list input', function () {
		pickerCount( $( this ).closest( '.mwpwl-picker' ) );
	} );

	function resultLine( $list, name ) {
		return $( '<li></li>' ).append( $( '<strong></strong>' ).text( name + ': ' ), $( '<span></span>' ).text( t.working ) ).appendTo( $list ).find( 'span' );
	}

	/* ---------- Comments ---------- */

	var comments = [];

	function cmRender() {
		var q = ( $( '#mwpwl-cm-filter' ).val() || '' ).toLowerCase().trim();
		var $tb = $( '.mwpwl-cm-table tbody' ).empty();
		var tones = { approved: 'ok', unapproved: 'warn', spam: 'bad', trash: 'muted' };
		comments.forEach( function ( c, i ) {
			if ( c.gone ) {
				return;
			}
			var hay = ( c.author + ' ' + c.email + ' ' + c.content + ' ' + c.post + ' ' + c.site ).toLowerCase();
			if ( q && hay.indexOf( q ) === -1 ) {
				return;
			}
			var $tr = $( '<tr></tr>' ).attr( 'data-i', i );
			$tr.append( $( '<th scope="row" class="check-column"></th>' ).append( $( '<input type="checkbox" class="mwpwl-cm-check">' ).prop( 'checked', !! c.checked ) ) );
			$tr.append( $( '<td></td>' ).append( $( '<strong></strong>' ).text( c.author ), '<br>', $( '<span class="description"></span>' ).text( c.email + ( c.ip ? ' · ' + c.ip : '' ) ) ) );
			$tr.append( $( '<td class="mwpwl-cm-content"></td>' ).text( c.content ) );
			$tr.append( $( '<td></td>' ).text( c.post ) );
			$tr.append( $( '<td></td>' ).text( c.site ) );
			$tr.append( $( '<td></td>' ).append( badge( t.cstatus[ c.status ] || c.status, tones[ c.status ] || 'muted' ), c.note ? $( '<div class="description"></div>' ).text( c.note ) : '' ) );
			$tr.append( $( '<td></td>' ).text( fmtDate( c.dts ) ) );
			$tb.append( $tr );
		} );
		if ( ! $tb.children().length ) {
			$tb.append( $( '<tr><td colspan="7"></td></tr>' ).find( 'td' ).text( t.noComments ).end() );
		}
		cmSelected();
	}

	function cmSelected() {
		var n = comments.filter( function ( c ) {
			return c.checked && ! c.gone;
		} ).length;
		$( '#mwpwl-cm-selected' ).text( n ? t.selected.replace( '%d', n ) : '' );
		$( '#mwpwl-cm-apply' ).prop( 'disabled', ! n );
	}

	$( '#mwpwl-cm-load' ).on( 'click', function () {
		var sites = pickerSelected( 'mwpwl-cm-sites' );
		var statuses = $( '.mwpwl-cm-status:checked' ).map( function () {
			return this.value;
		} ).get();
		var $status = $( '#mwpwl-cm-status' );
		if ( ! sites.length ) {
			$status.text( t.pickSites );
			return;
		}
		if ( ! statuses.length ) {
			$status.text( t.pickStatus );
			return;
		}
		var $btn = $( this ).prop( 'disabled', true );
		var errors = [];
		comments = [];
		each( sites, function ( s ) {
			return post( 'mwpwl_comments', { op: 'list', site_id: s.id, statuses: statuses.join( ',' ), keyword: $( '#mwpwl-cm-keyword' ).val() } )
				.done( function ( data ) {
					data.rows.forEach( function ( r ) {
						r.site = s.name;
						r.siteId = s.id;
						comments.push( r );
					} );
				} )
				.fail( function ( msg ) {
					errors.push( s.name + ': ' + msg );
				} );
		}, progress( $status ) ).done( function () {
			$btn.prop( 'disabled', false );
			comments.sort( function ( a, b ) {
				return b.dts - a.dts;
			} );
			$( '#mwpwl-cm-results' ).prop( 'hidden', false );
			$( '#mwpwl-cm-all' ).prop( 'checked', false );
			cmRender();
			$status.text( t.loadedComments.replace( '%d', comments.length ) + ( errors.length ? ' ' + t.errors + ' ' + errors.join( '; ' ) : '' ) );
		} );
	} );

	$( document ).on( 'change', '.mwpwl-cm-check', function () {
		comments[ $( this ).closest( 'tr' ).data( 'i' ) ].checked = this.checked;
		cmSelected();
	} );

	$( '#mwpwl-cm-all' ).on( 'change', function () {
		var on = this.checked;
		$( '.mwpwl-cm-table tbody tr[data-i]' ).each( function () {
			comments[ $( this ).data( 'i' ) ].checked = on;
		} );
		$( '.mwpwl-cm-check' ).prop( 'checked', on );
		cmSelected();
	} );

	$( '#mwpwl-cm-filter' ).on( 'input', cmRender );

	$( '#mwpwl-cm-apply' ).on( 'click', function () {
		var action = $( '#mwpwl-cm-action' ).val();
		var label = $( '#mwpwl-cm-action option:selected' ).text();
		var picked = comments.filter( function ( c ) {
			return c.checked && ! c.gone;
		} );
		if ( ! picked.length || ! window.confirm( t.confirmComments.replace( '%1$s', label ).replace( '%2$d', picked.length ) ) ) {
			return;
		}
		var bySite = {};
		picked.forEach( function ( c ) {
			( bySite[ c.siteId ] = bySite[ c.siteId ] || [] ).push( c );
		} );
		var $btn = $( this ).prop( 'disabled', true );
		var $status = $( '#mwpwl-cm-status' );
		var done = 0;
		var newStatus = { trash: 'trash', spam: 'spam', unapprove: 'unapproved', approve: 'approved', restore: 'unapproved', unspam: 'unapproved' }[ action ];
		each( Object.keys( bySite ), function ( siteId ) {
			var list = bySite[ siteId ];
			return post( 'mwpwl_comments', { op: 'act', site_id: siteId, comment_action: action, ids: list.map( function ( c ) {
				return c.id;
			} ).join( ',' ) } )
				.done( function ( data ) {
					done += data.done;
					list.forEach( function ( c ) {
						c.status = newStatus;
						c.checked = false;
						c.note = '';
					} );
					if ( data.done < data.requested ) {
						list[ 0 ].note = t.partly.replace( '%1$d', data.done ).replace( '%2$d', data.requested );
					}
				} )
				.fail( function ( msg ) {
					list.forEach( function ( c ) {
						c.note = msg;
					} );
				} );
		}, progress( $status ) ).done( function () {
			$btn.prop( 'disabled', false );
			$( '#mwpwl-cm-all' ).prop( 'checked', false );
			cmRender();
			$status.text( t.commentsDone.replace( '%d', done ) );
		} );
	} );

	function cmToggle( off ) {
		var sites = pickerSelected( 'mwpwl-cm-sites' );
		if ( ! sites.length ) {
			window.alert( t.pickSites );
			return;
		}
		if ( off && ! window.confirm( t.confirmOff.replace( '%d', sites.length ) ) ) {
			return;
		}
		var $list = $( '#mwpwl-cm-toggle-results' ).empty();
		var $btns = $( '#mwpwl-cm-off, #mwpwl-cm-on, #mwpwl-cm-check' ).prop( 'disabled', true );
		each( sites, function ( s ) {
			var $line = resultLine( $list, s.name );
			var req = null === off ? post( 'mwpwl_comments', { op: 'status', site_id: s.id } ) : post( 'mwpwl_comments', { op: 'toggle', site_id: s.id, off: off ? 1 : 0 } );
			return req.done( function ( data ) {
				if ( data.state === 'missing' ) {
					$line.text( t.noHelper ).addClass( 'mwpwl-fail' );
					return;
				}
				$line.text( data.comments_off ? t.commentsOff : t.commentsOn ).addClass( 'mwpwl-ok' );
			} ).fail( function ( msg ) {
				$line.text( msg ).addClass( 'mwpwl-fail' );
			} );
		} ).done( function () {
			$btns.prop( 'disabled', false );
		} );
	}

	$( '#mwpwl-cm-off' ).on( 'click', function () {
		cmToggle( true );
	} );
	$( '#mwpwl-cm-on' ).on( 'click', function () {
		cmToggle( false );
	} );
	$( '#mwpwl-cm-check' ).on( 'click', function () {
		cmToggle( null );
	} );

	/* ---------- Users ---------- */

	var users = [];

	function usFiltered() {
		var q = ( $( '#mwpwl-us-filter' ).val() || '' ).toLowerCase().trim();
		var role = $( '#mwpwl-us-role' ).val();
		return users.filter( function ( u ) {
			if ( role && u.roles.indexOf( role ) === -1 ) {
				return false;
			}
			return ! q || ( u.login + ' ' + u.name + ' ' + u.email + ' ' + u.site ).toLowerCase().indexOf( q ) !== -1;
		} );
	}

	function usRender() {
		var list = usFiltered();
		var $tb = $( '.mwpwl-us-table tbody' ).empty();
		list.forEach( function ( u ) {
			var $tr = $( '<tr></tr>' );
			$tr.append( $( '<td></td>' ).append( $( '<strong></strong>' ).text( u.login ) ) );
			$tr.append( $( '<td></td>' ).text( u.name ) );
			$tr.append( $( '<td></td>' ).text( u.email ) );
			$tr.append( $( '<td></td>' ).append( u.roles.map( function ( r ) {
				return badge( r.replace( /_/g, ' ' ), 'administrator' === r ? 'warn' : 'muted' ).add( document.createTextNode( ' ' ) );
			} ) ) );
			$tr.append( $( '<td></td>' ).text( u.posts ) );
			$tr.append( $( '<td></td>' ).text( u.registered ) );
			$tr.append( $( '<td></td>' ).text( u.site ) );
			$tb.append( $tr );
		} );
		$( '#mwpwl-us-count' ).text( t.usersShown.replace( '%1$d', list.length ).replace( '%2$d', users.length ) );
	}

	$( '#mwpwl-us-load' ).on( 'click', function () {
		var sites = pickerSelected( 'mwpwl-us-sites' );
		var $status = $( '#mwpwl-us-status' );
		if ( ! sites.length ) {
			$status.text( t.pickSites );
			return;
		}
		var $btn = $( this ).prop( 'disabled', true );
		var errors = [];
		users = [];
		each( sites, function ( s ) {
			return post( 'mwpwl_users', { site_id: s.id } ).done( function ( data ) {
				data.users.forEach( function ( u ) {
					u.site = s.name;
					users.push( u );
				} );
			} ).fail( function ( msg ) {
				errors.push( s.name + ': ' + msg );
			} );
		}, progress( $status ) ).done( function () {
			$btn.prop( 'disabled', false );
			$( '#mwpwl-us-results' ).prop( 'hidden', false );
			usRender();
			$status.text( errors.length ? t.errors + ' ' + errors.join( '; ' ) : '' );
		} );
	} );

	$( '#mwpwl-us-filter, #mwpwl-us-role' ).on( 'input change', usRender );

	$( '#mwpwl-us-csv' ).on( 'click', function () {
		csvDownload( 'users.csv', [ 'Site', 'Username', 'Name', 'Email', 'Roles', 'Posts', 'Registered' ], usFiltered().map( function ( u ) {
			return [ u.site, u.login, u.name, u.email, u.roles.join( ' ' ), u.posts, u.registered ];
		} ) );
	} );

	/* ---------- Files ---------- */

	var fs = { site: null, scope: 'root', path: '' };

	function fsDownloadUrl( path ) {
		return $( '#mwpwl-fs-open' ).data( 'download' ) + '&site_id=' + fs.site.id + '&scope=' + fs.scope + '&path=' + encodeURIComponent( path );
	}

	function fsJoin( name ) {
		return fs.path ? fs.path + '/' + name : name;
	}

	function fsLoad( path ) {
		var $status = $( '#mwpwl-fs-status' ).text( t.working );
		return post( 'mwpwl_files', { op: 'list', site_id: fs.site.id, scope: fs.scope, path: path } ).done( function ( data ) {
			fs.path = data.path;
			$status.text( data.truncated ? t.truncated : '' );
			fsRender( data );
		} ).fail( function ( msg ) {
			$status.text( msg );
		} );
	}

	function fsRender( data ) {
		$( '#mwpwl-fs-browser' ).prop( 'hidden', false );
		var $crumbs = $( '.mwpwl-fs-crumbs' ).empty();
		var rootLabel = fs.site.name + ( 'parent' === fs.scope ? ' (' + t.parentFolder + ')' : '' );
		$crumbs.append( $( '<a href="#" data-path=""></a>' ).text( rootLabel ) );
		var acc = '';
		( data.path ? data.path.split( '/' ) : [] ).forEach( function ( part ) {
			acc = acc ? acc + '/' + part : part;
			$crumbs.append( ' / ', $( '<a href="#"></a>' ).attr( 'data-path', acc ).text( part ) );
		} );

		var showHidden = $( '#mwpwl-fs-hidden' ).prop( 'checked' );
		var $tb = $( '.mwpwl-fs-table tbody' ).empty();
		if ( data.can_up ) {
			var up = data.path.split( '/' ).slice( 0, -1 ).join( '/' );
			$tb.append( $( '<tr></tr>' ).append( $( '<td colspan="5"></td>' ).append( $( '<a href="#" class="mwpwl-fs-dir"></a>' ).attr( 'data-path', up ).text( '↑ ' + t.upFolder ) ) ) );
		}
		data.entries.forEach( function ( e ) {
			if ( e.hidden && ! showHidden ) {
				return;
			}
			var path = fsJoin( e.name );
			var $name = 'dir' === e.type
				? $( '<a href="#" class="mwpwl-fs-dir"></a>' ).attr( 'data-path', path ).text( '📁 ' + e.name )
				: $( '<span></span>' ).text( '📄 ' + e.name );
			var $tr = $( '<tr></tr>' ).toggleClass( 'mwpwl-fs-hidden', e.hidden );
			$tr.append( $( '<td></td>' ).append( $name, e.hidden ? [ ' ', badge( t.hidden, 'muted' ) ] : '', e.link ? [ ' ', badge( t.link, 'muted' ) ] : '', e.readable ? '' : [ ' ', badge( t.unreadable, 'bad' ) ] ) );
			$tr.append( $( '<td></td>' ).text( fmtSize( e.size ) ) );
			$tr.append( $( '<td></td>' ).text( fmtDate( e.mtime ) ) );
			$tr.append( $( '<td><code></code></td>' ).find( 'code' ).text( e.perms ).end() );
			var $act = $( '<td style="text-align:right;white-space:nowrap"></td>' );
			if ( 'file' === e.type && e.readable ) {
				$act.append(
					$( '<button type="button" class="button button-small mwpwl-fs-view"></button>' ).attr( 'data-path', path ).text( t.view ),
					' ',
					$( '<a class="button button-small"></a>' ).attr( 'href', fsDownloadUrl( path ) ).text( t.download )
				);
			}
			$tr.append( $act );
			$tb.append( $tr );
		} );
		if ( ! data.entries.length ) {
			$tb.append( $( '<tr><td colspan="5"></td></tr>' ).find( 'td' ).text( t.emptyFolder ).end() );
		}
		fs.last = data;
	}

	$( '#mwpwl-fs-open' ).on( 'click', function () {
		var sites = pickerSelected( 'mwpwl-fs-site' );
		if ( ! sites.length ) {
			$( '#mwpwl-fs-status' ).text( t.pickOneSite );
			return;
		}
		fs = { site: sites[ 0 ], scope: $( '#mwpwl-fs-scope' ).val(), path: '' };
		fsLoad( '' );
	} );

	$( document ).on( 'click', '.mwpwl-fs-crumbs a, .mwpwl-fs-dir', function ( e ) {
		e.preventDefault();
		fsLoad( $( this ).attr( 'data-path' ) );
	} );

	$( '#mwpwl-fs-hidden' ).on( 'change', function () {
		if ( fs.last ) {
			fsRender( fs.last );
		}
	} );

	function closeModal() {
		$( '#mwpwl-fs-modal' ).prop( 'hidden', true );
	}

	$( document ).on( 'click', '.mwpwl-fs-view', function () {
		var path = $( this ).attr( 'data-path' );
		var $btn = $( this ).prop( 'disabled', true );
		post( 'mwpwl_files', { op: 'view', site_id: fs.site.id, scope: fs.scope, path: path } ).done( function ( data ) {
			$( '#mwpwl-fs-modal-title' ).text( data.path );
			$( '#mwpwl-fs-modal-meta' ).text( fmtSize( data.size ) + ' · ' + fmtDate( data.mtime ) );
			$( '#mwpwl-fs-modal-dl' ).attr( 'href', fsDownloadUrl( path ) );
			$( '#mwpwl-fs-modal-body' ).text( data.binary ? t.binary : data.text );
			$( '#mwpwl-fs-modal' ).prop( 'hidden', false );
			$( '#mwpwl-fs-modal-close' ).trigger( 'focus' );
		} ).fail( function ( msg ) {
			window.alert( msg );
		} ).always( function () {
			$btn.prop( 'disabled', false );
		} );
	} );

	$( '#mwpwl-fs-modal-close' ).on( 'click', closeModal );
	$( '#mwpwl-fs-modal' ).on( 'click', function ( e ) {
		if ( e.target === this ) {
			closeModal();
		}
	} );
	$( document ).on( 'keydown', function ( e ) {
		if ( 'Escape' === e.key ) {
			closeModal();
		}
	} );

	/* ---------- Login Security ---------- */

	var attempts = [];
	var resultTone = { failed: 'warn', locked: 'bad', blocked: 'bad', success: 'ok' };

	$( '#mwpwl-ls-push' ).on( 'click', function () {
		var sites = pickerSelected( 'mwpwl-ls-apply' );
		var $status = $( '#mwpwl-ls-push-status' );
		if ( ! sites.length ) {
			$status.text( t.pickSites );
			return;
		}
		var $btn = $( this ).prop( 'disabled', true );
		var $list = $( '#mwpwl-ls-push-results' ).empty();
		each( sites, function ( s ) {
			var $line = resultLine( $list, s.name );
			return post( 'mwpwl_login', { op: 'push', site_id: s.id } ).done( function ( data ) {
				$line.text( data.installed ? t.appliedInstalled : t.applied ).addClass( 'mwpwl-ok' );
			} ).fail( function ( msg ) {
				$line.text( msg ).addClass( 'mwpwl-fail' );
			} );
		}, progress( $status ) ).done( function () {
			$btn.prop( 'disabled', false );
		} );
	} );

	function lsFiltered() {
		var q = ( $( '#mwpwl-ls-search' ).val() || '' ).toLowerCase().trim();
		var r = $( '#mwpwl-ls-filter' ).val();
		return attempts.filter( function ( a ) {
			if ( r && a.result !== r ) {
				return false;
			}
			return ! q || ( a.ip + ' ' + a.username + ' ' + a.site ).toLowerCase().indexOf( q ) !== -1;
		} );
	}

	function lsRender() {
		var list = lsFiltered();
		var $tb = $( '.mwpwl-ls-table tbody' ).empty();
		list.slice( 0, 3000 ).forEach( function ( a ) {
			var $tr = $( '<tr></tr>' );
			$tr.append( $( '<td></td>' ).text( fmtUtc( a.created_at ) ) );
			$tr.append( $( '<td></td>' ).text( a.site ) );
			$tr.append( $( '<td></td>' ).append( badge( t.result[ a.result ] || a.result, resultTone[ a.result ] || 'muted' ) ) );
			$tr.append( $( '<td></td>' ).text( a.username ) );
			$tr.append( $( '<td></td>' ).append(
				$( '<code></code>' ).text( a.ip ),
				a.ip ? [ ' ', $( '<a target="_blank" rel="noopener noreferrer"></a>' ).attr( 'href', 'https://ipinfo.io/' + encodeURIComponent( a.ip ) ).text( t.lookup ) ] : ''
			) );
			$tr.append( $( '<td></td>' ).text( a.country ) );
			$tr.append( $( '<td class="mwpwl-ls-ua"></td>' ).text( a.user_agent ).attr( 'title', a.user_agent ) );
			$tb.append( $tr );
		} );
		if ( ! list.length ) {
			$tb.append( $( '<tr><td colspan="7"></td></tr>' ).find( 'td' ).text( t.noAttempts ).end() );
		}

		// Busiest IPs among failed / locked / blocked attempts.
		var counts = {};
		list.forEach( function ( a ) {
			if ( 'success' !== a.result && a.ip ) {
				counts[ a.ip ] = ( counts[ a.ip ] || 0 ) + 1;
			}
		} );
		var top = Object.keys( counts ).sort( function ( x, y ) {
			return counts[ y ] - counts[ x ];
		} ).slice( 0, 8 );
		var $top = $( '#mwpwl-ls-top' ).empty();
		if ( top.length ) {
			$top.append( $( '<strong></strong>' ).text( t.topIps + ' ' ) );
			top.forEach( function ( ip ) {
				$top.append( $( '<a href="#" class="mwpwl-ls-ip"></a>' ).attr( 'data-ip', ip ).text( ip + ' (' + counts[ ip ] + ')' ), ' ' );
			} );
		}
	}

	$( document ).on( 'click', '.mwpwl-ls-ip', function ( e ) {
		e.preventDefault();
		$( '#mwpwl-ls-search' ).val( $( this ).attr( 'data-ip' ) );
		lsRender();
	} );

	$( '#mwpwl-ls-filter, #mwpwl-ls-search' ).on( 'input change', lsRender );

	function lsLockouts( locks ) {
		var $box = $( '#mwpwl-ls-lockouts' );
		var $tb = $box.find( 'tbody' ).empty();
		locks.forEach( function ( l ) {
			var $tr = $( '<tr></tr>' );
			$tr.append( $( '<td></td>' ).text( l.site ), $( '<td><code></code></td>' ).find( 'code' ).text( l.ip ).end(), $( '<td></td>' ).text( fmtDate( l.until ) ) );
			$tr.append( $( '<td style="text-align:right"></td>' ).append( $( '<button type="button" class="button button-small mwpwl-ls-unlock"></button>' ).attr( { 'data-ip': l.ip, 'data-site': l.siteId } ).text( t.unlock ) ) );
			$tb.append( $tr );
		} );
		$box.prop( 'hidden', ! locks.length );
	}

	$( '#mwpwl-ls-load' ).on( 'click', function () {
		var sites = pickerSelected( 'mwpwl-ls-log' );
		var $status = $( '#mwpwl-ls-status' );
		if ( ! sites.length ) {
			$status.text( t.pickSites );
			return;
		}
		var $btn = $( this ).prop( 'disabled', true );
		var days = $( '#mwpwl-ls-days' ).val();
		var errors = [];
		var locks = [];
		attempts = [];
		each( sites, function ( s ) {
			return post( 'mwpwl_login', { op: 'log', site_id: s.id, days: days } ).done( function ( data ) {
				data.rows.forEach( function ( r ) {
					r.site = s.name;
					attempts.push( r );
				} );
				Object.keys( data.lockouts || {} ).forEach( function ( ip ) {
					locks.push( { site: s.name, siteId: s.id, ip: ip, until: data.lockouts[ ip ] } );
				} );
			} ).fail( function ( msg ) {
				errors.push( s.name + ': ' + msg );
			} );
		}, progress( $status ) ).done( function () {
			$btn.prop( 'disabled', false );
			attempts.sort( function ( a, b ) {
				return a.created_at < b.created_at ? 1 : -1;
			} );
			$( '#mwpwl-ls-results' ).prop( 'hidden', false );
			lsLockouts( locks );
			lsRender();
			$status.text( t.loadedAttempts.replace( '%d', attempts.length ) + ( errors.length ? ' ' + t.errors + ' ' + errors.join( '; ' ) : '' ) );
		} );
	} );

	$( document ).on( 'click', '.mwpwl-ls-unlock', function () {
		var $btn = $( this ).prop( 'disabled', true );
		post( 'mwpwl_login', { op: 'unlock', site_id: $btn.attr( 'data-site' ), ip: $btn.attr( 'data-ip' ) } ).done( function () {
			$btn.closest( 'tr' ).remove();
			if ( ! $( '#mwpwl-ls-lockouts tbody tr' ).length ) {
				$( '#mwpwl-ls-lockouts' ).prop( 'hidden', true );
			}
		} ).fail( function ( msg ) {
			$btn.prop( 'disabled', false );
			window.alert( msg );
		} );
	} );

	$( '#mwpwl-ls-csv' ).on( 'click', function () {
		csvDownload( 'login-attempts.csv', [ 'Time (UTC)', 'Site', 'Result', 'Username', 'IP', 'Country', 'Browser' ], lsFiltered().map( function ( a ) {
			return [ a.created_at, a.site, a.result, a.username, a.ip, a.country, a.user_agent ];
		} ) );
	} );

	/* ---------- Password rotation ---------- */

	$( '#mwpwl-rot-interval' ).on( 'change', function () {
		var custom = 'custom' === this.value;
		$( '#mwpwl-rot-custom' ).prop( 'hidden', ! custom );
		if ( ! custom ) {
			$( '#mwpwl-rot-days' ).val( this.value );
		} else {
			$( '#mwpwl-rot-days' ).trigger( 'focus' );
		}
	} );

	function rotRow( id ) {
		return $( '.mwpwl-rot-table tr[data-site="' + id + '"] .mwpwl-row-status' ).attr( 'class', 'mwpwl-row-status' );
	}

	function rotate( id ) {
		var $row = rotRow( id ).text( t.working );
		return post( 'mwpwl_rotation', { op: 'rotate', site_id: id } ).done( function ( data ) {
			$row.addClass( 'mwpwl-ok' ).text( t.rotated.replace( '%d', data.count ) + ( data.message ? ' — ' + data.message : '' ) + ( data.stored ? ' · ' + t.reloadToSee : '' ) );
		} ).fail( function ( msg ) {
			$row.addClass( 'mwpwl-fail' ).text( msg );
		} );
	}

	$( document ).on( 'click', '.mwpwl-rot-now', function () {
		var $btn = $( this );
		if ( ! window.confirm( t.confirmRotate.replace( '%s', $btn.data( 'name' ) ) ) ) {
			return;
		}
		$btn.prop( 'disabled', true );
		rotate( $btn.data( 'site' ) ).always( function () {
			$btn.prop( 'disabled', false );
		} );
	} );

	$( '#mwpwl-rot-all' ).on( 'click', function () {
		var ids = $( '.mwpwl-rot-table tr[data-site]' ).map( function () {
			return $( this ).data( 'site' );
		} ).get();
		if ( ! ids.length || ! window.confirm( t.confirmRotateAll.replace( '%d', ids.length ) ) ) {
			return;
		}
		var $btn = $( this ).prop( 'disabled', true );
		each( ids, rotate, progress( $( '#mwpwl-rot-status' ) ) ).done( function () {
			$btn.prop( 'disabled', false );
		} );
	} );

	$( document ).on( 'click', '.mwpwl-rot-preview', function () {
		var id = $( this ).data( 'site' );
		var $row = rotRow( id ).text( t.working );
		post( 'mwpwl_rotation', { op: 'preview', site_id: id } ).done( function ( data ) {
			$row.text( data.users.length ? t.accountsLabel + ' ' + data.users.map( function ( u ) {
				return u.login;
			} ).join( ', ' ) : t.noAccounts );
		} ).fail( function ( msg ) {
			$row.addClass( 'mwpwl-fail' ).text( msg );
		} );
	} );

	$( document ).on( 'click', '.mwpwl-rot-reveal', function () {
		var $btn = $( this ).prop( 'disabled', true );
		var $item = $btn.closest( '.mwpwl-vault-item' );
		post( 'mwpwl_rotation', { op: 'reveal', site_id: $btn.data( 'site' ), login: $btn.data( 'login' ) } ).done( function ( data ) {
			var $field = $( '<input type="text" readonly class="mwpwl-vault-pw">' ).val( data.password );
			var $copy = $( '<button type="button" class="button button-small"></button>' ).text( t.copy ).on( 'click', function () {
				$field.trigger( 'select' );
				( navigator.clipboard ? navigator.clipboard.writeText( data.password ) : $.Deferred().resolve() ).then( function () {
					$copy.text( t.copied );
				} );
			} );
			$btn.hide().after( $field, $copy );
			// Hide again after 30 seconds.
			setTimeout( function () {
				$field.remove();
				$copy.remove();
				$btn.show().prop( 'disabled', false );
			}, 30000 );
		} ).fail( function ( msg ) {
			$btn.prop( 'disabled', false );
			window.alert( msg );
		} );
		return $item;
	} );

	/* ---------- Helper install / remove (Site Status) ---------- */

	$( '.mwpwl-agent-op' ).on( 'click', function () {
		var op = $( this ).data( 'op' );
		var ids = $( '.mwpwl-site-check:checked' ).map( function () {
			return this.value;
		} ).get();
		var $status = $( '#mwpwl-agent-status' );
		if ( ! ids.length ) {
			$status.text( t.pickSites );
			return;
		}
		if ( 'remove' === op && ! window.confirm( t.confirmRemove.replace( '%d', ids.length ) ) ) {
			return;
		}
		var $btns = $( '.mwpwl-agent-op' ).prop( 'disabled', true );
		each( ids, function ( id ) {
			var $row = $( '[data-site="' + id + '"] .mwpwl-row-status' ).first().attr( 'class', 'mwpwl-row-status' ).text( t.working );
			return post( 'mwpwl_agent', { op: op, site_id: id } ).done( function ( data ) {
				var msg = 'remove' === op ? t.helperRemoved : ( data.reason ? data.reason : ( 'missing' === data.state ? t.noHelper : ( 'current' === data.state ? t.helperOk : t.helperOld ) ) );
				$row.addClass( 'current' === data.state || 'remove' === op ? 'mwpwl-ok' : 'mwpwl-fail' ).text( msg );
				$( '[data-site="' + id + '"] .mwpwl-agent-badge' ).replaceWith( badge( 'remove' === op ? t.notInstalled : msg, 'current' === data.state ? 'ok' : 'muted' ).addClass( 'mwpwl-agent-badge' ) );
			} ).fail( function ( msg ) {
				$row.addClass( 'mwpwl-fail' ).text( msg );
			} );
		}, progress( $status ) ).done( function () {
			$btns.prop( 'disabled', false );
		} );
	} );
} )( jQuery );
