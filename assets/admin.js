/* global MWPWL, wp, jQuery */
( function ( $ ) {
	'use strict';

	// Media picker for image URL fields.
	$( document ).on( 'click', '.mwpwl-media', function ( e ) {
		e.preventDefault();
		var target = $( $( this ).data( 'target' ) );
		var frame = wp.media( {
			title: MWPWL.i18n.choose,
			library: { type: 'image' },
			multiple: false,
		} );
		frame.on( 'select', function () {
			target.val( frame.state().get( 'selection' ).first().toJSON().url ).trigger( 'change' );
		} );
		frame.open();
	} );

	// Push / reset branding on every child site, one request per site.
	function run( reset ) {
		var sites = MWPWL.sites || [];
		var $log = $( '#mwpwl-push-log' );
		var $body = $log.find( 'tbody' ).empty();
		var $summary = $( '#mwpwl-push-summary' );
		var $buttons = $( '#mwpwl-push, #mwpwl-reset' );
		var ok = 0;
		var failed = 0;

		if ( ! sites.length ) {
			$summary.text( MWPWL.i18n.noSites );
			return;
		}

		$log.show();
		$buttons.prop( 'disabled', true );
		$summary.text( MWPWL.i18n.working );

		var rows = sites.map( function ( site ) {
			var $row = $( '<tr><td></td><td class="mwpwl-result">…</td></tr>' );
			$row.find( 'td' ).first().text( site.name + ' (' + site.url + ')' );
			$body.append( $row );
			return $row;
		} );

		var i = 0;
		( function next() {
			if ( i >= sites.length ) {
				$buttons.prop( 'disabled', false );
				$summary.text( MWPWL.i18n.done.replace( '%1$d', ok ).replace( '%2$d', failed ) );
				return;
			}
			var $cell = rows[ i ].find( '.mwpwl-result' ).text( MWPWL.i18n.working );
			$.post( MWPWL.ajaxUrl, {
				action: 'mwpwl_push_branding',
				nonce: MWPWL.nonce,
				site_id: sites[ i ].id,
				reset: reset ? 1 : 0,
			} )
				.done( function ( res ) {
					var msg = res && res.data && res.data.message ? res.data.message : MWPWL.i18n.failed;
					if ( res && res.success ) {
						ok++;
						$cell.addClass( 'mwpwl-ok' ).text( msg );
					} else {
						failed++;
						$cell.addClass( 'mwpwl-fail' ).text( msg );
					}
				} )
				.fail( function () {
					failed++;
					$cell.addClass( 'mwpwl-fail' ).text( MWPWL.i18n.failed );
				} )
				.always( function () {
					i++;
					next();
				} );
		} )();
	}

	/* ---------- Site Status tab ---------- */

	var newest = $( '.mwpwl-status-table' ).data( 'newest' ) || '';

	function siteBody( id ) {
		return $( 'tbody.mwpwl-site[data-site="' + id + '"]' );
	}

	// Re-render one site; sync=true runs a fresh MainWP sync first.
	function refreshSite( id, sync ) {
		return $.post( MWPWL.ajaxUrl, {
			action: 'mwpwl_site_row',
			nonce: MWPWL.nonce,
			site_id: id,
			sync: sync ? 1 : 0,
			newest: newest,
		} ).done( function ( res ) {
			if ( res && res.success ) {
				var wasOpen = ! siteBody( id ).find( '.mwpwl-details' ).prop( 'hidden' );
				var $new = $( res.data.html );
				siteBody( id ).replaceWith( $new );
				if ( wasOpen || ( sync && res.data.synced === false ) ) {
					$new.find( '.mwpwl-details' ).prop( 'hidden', false );
					$new.find( '.mwpwl-toggle-details' ).attr( 'aria-expanded', 'true' );
				}
			}
		} );
	}

	function pushSite( id ) {
		var after = function () {
			return refreshSite( id, false );
		};
		return $.post( MWPWL.ajaxUrl, {
			action: 'mwpwl_push_branding',
			nonce: MWPWL.nonce,
			site_id: id,
		} ).then( after, after );
	}

	// Run fn(id) for each id one after another, reporting progress.
	function sequence( ids, fn ) {
		var $progress = $( '#mwpwl-bulk-progress' );
		var $buttons = $( '#mwpwl-check-all, #mwpwl-push-needed' ).prop( 'disabled', true );
		var i = 0;
		( function next() {
			$progress.text( MWPWL.i18n.progress.replace( '%1$d', i ).replace( '%2$d', ids.length ) );
			if ( i >= ids.length ) {
				$buttons.prop( 'disabled', false );
				return;
			}
			siteBody( ids[ i ] ).addClass( 'is-busy' );
			fn( ids[ i ] ).always( function () {
				i++;
				next();
			} );
		} )();
	}

	$( document ).on( 'click', '.mwpwl-toggle-details', function () {
		var $details = $( this ).closest( 'tbody' ).find( '.mwpwl-details' );
		var open = $details.prop( 'hidden' );
		$details.prop( 'hidden', ! open );
		$( this ).attr( 'aria-expanded', open ? 'true' : 'false' );
	} );

	$( document ).on( 'click', '.mwpwl-check', function () {
		$( this ).prop( 'disabled', true ).text( MWPWL.i18n.checking );
		refreshSite( $( this ).data( 'site' ), true );
	} );

	$( document ).on( 'click', '.mwpwl-push-one', function () {
		$( this ).prop( 'disabled', true ).text( MWPWL.i18n.working );
		pushSite( $( this ).data( 'site' ) );
	} );

	$( '#mwpwl-check-all' ).on( 'click', function () {
		var ids = $( 'tbody.mwpwl-site' ).map( function () {
			return $( this ).data( 'site' );
		} ).get();
		sequence( ids, function ( id ) {
			return refreshSite( id, true );
		} );
	} );

	$( '#mwpwl-push-needed' ).on( 'click', function () {
		var ids = $( 'tbody.mwpwl-site' ).filter( function () {
			return $( this ).data( 'branding' ) !== 'current';
		} ).map( function () {
			return $( this ).data( 'site' );
		} ).get();
		if ( ! ids.length ) {
			$( '#mwpwl-bulk-progress' ).text( MWPWL.i18n.nothing );
			return;
		}
		sequence( ids, pushSite );
	} );

	$( '#mwpwl-probe-btn' ).on( 'click', function () {
		var $btn = $( this ).prop( 'disabled', true );
		var $out = $( '#mwpwl-probe-result' ).prop( 'hidden', false ).attr( 'class', 'mwpwl-msg' ).text( MWPWL.i18n.checking );
		$.post( MWPWL.ajaxUrl, {
			action: 'mwpwl_check_url',
			nonce: MWPWL.urlNonce,
			url: $( '#mwpwl-probe-url' ).val(),
			admin: $( '#mwpwl-probe-admin' ).val(),
		} )
			.done( function ( res ) {
				var data = res && res.data ? res.data : {};
				var tone = res && res.success ? ( data.status === 'ok' ? 'ok' : ( data.status === 'no_child' ? 'warn' : 'bad' ) ) : 'bad';
				$out.addClass( 'mwpwl-msg-' + tone ).text( data.message || MWPWL.i18n.failed );
				if ( data.connected_id && siteBody( data.connected_id ).length ) {
					siteBody( data.connected_id ).addClass( 'is-highlight' )[ 0 ].scrollIntoView( { behavior: 'smooth', block: 'center' } );
				}
			} )
			.fail( function () {
				$out.addClass( 'mwpwl-msg-bad' ).text( MWPWL.i18n.failed );
			} )
			.always( function () {
				$btn.prop( 'disabled', false );
			} );
	} );

	/* ---------- Plugin Finder tab ---------- */

	var $rules = $( '#mwpwl-rules' );
	var nextRule = $rules.children( '.mwpwl-rule' ).length;

	function syncRule( $rule ) {
		var byName = $rule.find( '.mwpwl-rule-plugin' ).val() === '__name__';
		$rule.find( '.mwpwl-rule-name' ).prop( 'hidden', ! byName );
		$rule.find( '.mwpwl-rule-version' ).prop( 'hidden', $rule.find( '.mwpwl-rule-state' ).val() === 'missing' );
	}

	$( '#mwpwl-add-rule' ).on( 'click', function () {
		if ( $rules.children( '.mwpwl-rule' ).length >= Number( $rules.data( 'max' ) ) ) {
			return;
		}
		var html = $( '#mwpwl-rule-template' ).html().replace( /__i__/g, String( nextRule++ ) );
		var $rule = $( html ).appendTo( $rules );
		syncRule( $rule );
		$rule.find( '.mwpwl-rule-plugin' ).trigger( 'focus' );
	} );

	$rules.on( 'click', '.mwpwl-remove-rule', function () {
		if ( $rules.children( '.mwpwl-rule' ).length > 1 ) {
			$( this ).closest( '.mwpwl-rule' ).remove();
		}
	} );

	$rules.on( 'change', '.mwpwl-rule-plugin, .mwpwl-rule-state', function () {
		var $rule = $( this ).closest( '.mwpwl-rule' );
		syncRule( $rule );
		if ( $( this ).hasClass( 'mwpwl-rule-plugin' ) && $( this ).val() === '__name__' ) {
			$rule.find( '.mwpwl-rule-name' ).trigger( 'focus' );
		}
	} );

	$( '#mwpwl-select-all' ).on( 'change', function () {
		$( '.mwpwl-site-check' ).prop( 'checked', this.checked );
	} );

	$( '#mwpwl-bulk-apply' ).on( 'click', function () {
		var $bar = $( '#mwpwl-bulk-bar' );
		var action = $( '#mwpwl-bulk-action' ).val();
		var $plugin = $( '#mwpwl-bulk-plugin option:selected' );
		var ids = $( '.mwpwl-site-check:checked' ).map( function () {
			return this.value;
		} ).get();
		if ( ! ids.length ) {
			$( '#mwpwl-bulk-status' ).text( MWPWL.i18n.noneSelected );
			return;
		}
		var question = MWPWL.i18n.confirmBulk
			.replace( '%1$s', $( '#mwpwl-bulk-action option:selected' ).text() )
			.replace( '%2$s', $plugin.text() )
			.replace( '%3$d', ids.length );
		if ( action === 'delete' ) {
			question += '\n\n' + MWPWL.i18n.confirmDelete;
		}
		if ( ! window.confirm( question ) ) {
			return;
		}

		var $buttons = $( '#mwpwl-bulk-apply, #mwpwl-bulk-action, #mwpwl-bulk-plugin' ).prop( 'disabled', true );
		var ok = 0;
		var failed = 0;
		var i = 0;
		( function next() {
			$( '#mwpwl-bulk-status' ).text( MWPWL.i18n.progress.replace( '%1$d', i ).replace( '%2$d', ids.length ) );
			if ( i >= ids.length ) {
				$buttons.prop( 'disabled', false );
				$( '#mwpwl-bulk-status' ).text( MWPWL.i18n.done.replace( '%1$d', ok ).replace( '%2$d', failed ) + ' ' + MWPWL.i18n.reloadHint );
				return;
			}
			var id = ids[ i ];
			var $status = $( 'tr[data-site="' + id + '"] .mwpwl-row-status' ).attr( 'class', 'mwpwl-row-status' ).text( MWPWL.i18n.working );
			$.post( MWPWL.ajaxUrl, {
				action: 'mwpwl_finder_action',
				nonce: $bar.data( 'nonce' ),
				site_id: id,
				plugin_action: action,
				plugin: $plugin.val(),
				plugin_name: $plugin.text().replace( / \([^)]*\)$/, '' ),
			} )
				.done( function ( res ) {
					var msg = res && res.data && res.data.message ? res.data.message : MWPWL.i18n.failed;
					if ( res && res.success ) {
						ok++;
						$status.addClass( 'mwpwl-ok' ).text( msg );
					} else {
						failed++;
						$status.addClass( 'mwpwl-fail' ).text( msg );
					}
				} )
				.fail( function () {
					failed++;
					$status.addClass( 'mwpwl-fail' ).text( MWPWL.i18n.failed );
				} )
				.always( function () {
					i++;
					next();
				} );
		} )();
	} );

	$( '#mwpwl-push' ).on( 'click', function () {
		run( false );
	} );
	$( '#mwpwl-reset' ).on( 'click', function () {
		if ( window.confirm( MWPWL.i18n.confirmReset ) ) {
			run( true );
		}
	} );
} )( jQuery );
