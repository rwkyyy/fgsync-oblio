( function ( $ ) {
	'use strict';

	// Scrolls a linked setting into view and pulses its row so the eye finds it.
	function reveal( target ) {
		var row = target.closest( 'tr' ) || target;
		row.scrollIntoView( { block: 'center' } );
		if ( target.matches( 'input, select, textarea, button, a, [tabindex]' ) ) {
			target.focus( { preventScroll: true } );
		}
		row.classList.remove( 'oblio-fgwoo-pulse' );
		void row.offsetWidth;
		row.classList.add( 'oblio-fgwoo-pulse' );
		clearTimeout( row.oblioPulse );
		row.oblioPulse = setTimeout( function () {
			row.classList.remove( 'oblio-fgwoo-pulse' );
		}, 1400 );
	}

	$( function () {
		var $button = $( '#oblio_fgwoo_test_connection' );
		if ( ! $button.length ) {
			return;
		}

		var $result = $( '#oblio_fgwoo_test_result' );
		var $cif    = $( '#oblio_fgwoo_cif' );

		function setResult( text, ok ) {
			$result.text( text ).css( 'color', ok ? '#157347' : '#c62d1c' );
		}

		function repopulateCif( companies, selected ) {
			if ( ! companies || ! $cif.length ) {
				return;
			}
			var current = $cif.val() || selected;
			$cif.empty().append( $( '<option/>' ).val( '' ).text( fgsyncOblio.i18n.select ) );
			$.each( companies, function ( cif, label ) {
				$cif.append( $( '<option/>' ).val( cif ).text( label ) );
			} );
			if ( current ) {
				$cif.val( current );
			}
		}

		$button.on( 'click', function () {
			setResult( fgsyncOblio.i18n.testing, true );
			$button.prop( 'disabled', true );

			$.post( fgsyncOblio.ajaxUrl, {
				action: 'oblio_fgwoo_test_connection',
				nonce: fgsyncOblio.nonce,
				email: $( '#oblio_fgwoo_email' ).val(),
				secret: $( '#oblio_fgwoo_secret' ).val()
			} ).done( function ( response ) {
				if ( response && response.success ) {
					setResult( response.data.message, true );
					repopulateCif( response.data.companies, response.data.cif );
					if ( response.data.reload ) {
						setTimeout( function () { window.location.reload(); }, 1200 );
					}
				} else {
					setResult( ( response && response.data && response.data.message ) || fgsyncOblio.i18n.error, false );
				}
			} ).fail( function () {
				setResult( fgsyncOblio.i18n.requestFailed, false );
			} ).always( function () {
				$button.prop( 'disabled', false );
			} );
		} );
	} );

	$( function () {
		$( '.oblio-fgwoo-sync-now' ).on( 'click', function () {
			var $sync = $( this );
			var $result = $sync.siblings( '.oblio-fgwoo-sync-result' ).first();

			function fail( message ) {
				$result.text( message || fgsyncOblio.i18n.error ).css( 'color', '#c62d1c' );
				$sync.prop( 'disabled', false );
			}

			function poll() {
				$.post( fgsyncOblio.ajaxUrl, {
					action: 'oblio_fgwoo_stock_sync_step',
					nonce: fgsyncOblio.nonce
				} ).done( function ( response ) {
					var data = response && response.data;
					if ( ! response || ! response.success || ! data ) {
						fail( data && data.message );
						return;
					}
					if ( data.message_html ) {
						$result.html( data.message_html );
					} else {
						$result.text( data.message );
					}
					$result.css( 'color', '#157347' );
					if ( data.done ) {
						$sync.prop( 'disabled', false );
						return;
					}
					setTimeout( poll, 2000 );
				} ).fail( function () {
					fail( fgsyncOblio.i18n.requestFailed );
				} );
			}

			$result.text( fgsyncOblio.i18n.syncing ).css( 'color', '#157347' );
			$sync.prop( 'disabled', true );
			$.post( fgsyncOblio.ajaxUrl, {
				action: 'oblio_fgwoo_stock_sync_now',
				nonce: fgsyncOblio.nonce
			} ).done( function ( response ) {
				var data = response && response.data;
				if ( ! response || ! response.success || ! data ) {
					fail( data && data.message );
					return;
				}
				setTimeout( poll, 2000 );
			} ).fail( function () {
				fail( fgsyncOblio.i18n.requestFailed );
			} );
		} );

		var logBody = document.getElementById( 'oblio-fgwoo-logbody' );
		if ( logBody ) {
			logBody.scrollTop = logBody.scrollHeight;
		}
	} );

	$( function () {
		$( '.oblio-fgwoo-sync-unlock' ).on( 'click', function () {
			var $btn = $( this );
			var $result = $btn.siblings( '.oblio-fgwoo-unlock-result' ).first();
			$btn.prop( 'disabled', true );
			$result.text( '…' ).css( 'color', '#157347' );
			$.post( fgsyncOblio.ajaxUrl, {
				action: 'oblio_fgwoo_stock_sync_unlock',
				nonce: fgsyncOblio.nonce
			} ).done( function ( response ) {
				var data = response && response.data;
				var ok = response && response.success;
				$result.text( ( data && data.message ) || '' ).css( 'color', ok ? '#157347' : '#c62d1c' );
				if ( ok ) {
					var $wrap = $btn.closest( '.oblio-fgwoo-lock-warning' );
					( $wrap.length ? $wrap : $btn ).fadeOut( 400 );
				} else {
					$btn.prop( 'disabled', false );
				}
			} ).fail( function () {
				$result.text( fgsyncOblio.i18n.requestFailed ).css( 'color', '#c62d1c' );
				$btn.prop( 'disabled', false );
			} );
		} );
	} );

	$( function () {
		var $dot = $( '#wpadminbar .oblio-fgwoo-adminbar-dot' );
		if ( ! $dot.length ) {
			return;
		}

		var TONES = [ 'green', 'yellow', 'red', 'muted' ];

		function refreshTone() {
			if ( document.hidden ) {
				return;
			}
			$.post( fgsyncOblio.ajaxUrl, {
				action: 'oblio_fgwoo_admin_bar_tone',
				nonce: fgsyncOblio.nonce
			} ).done( function ( response ) {
				var tone = response && response.success && response.data && response.data.tone;
				if ( -1 === TONES.indexOf( tone ) ) {
					return;
				}
				$.each( TONES, function ( index, name ) {
					$dot.removeClass( 'oblio-fgwoo-adminbar-dot-' + name );
				} );
				$dot.addClass( 'oblio-fgwoo-adminbar-dot-' + tone );
			} );
		}

		setInterval( refreshTone, 60000 );
		document.addEventListener( 'visibilitychange', refreshTone );
	} );

	$( function () {
		var $toggle = $( '#oblio-fgwoo-log-autoupdate' );
		var $logBody = $( '#oblio-fgwoo-logbody' );
		if ( ! $toggle.length || ! $logBody.length ) {
			return;
		}

		var STORAGE_KEY = 'fgsyncOblioLogAutoupdate';
		var timer = null;

		function poll() {
			$.post( fgsyncOblio.ajaxUrl, {
				action: 'oblio_fgwoo_log_tail',
				nonce: fgsyncOblio.nonce
			} ).done( function ( response ) {
				var data = response && response.data;
				if ( response && response.success && data && 'string' === typeof data.html ) {
					$logBody.html( data.html );
					$logBody[ 0 ].scrollTop = $logBody[ 0 ].scrollHeight;
				}
			} );
		}

		function stop() {
			if ( timer ) {
				clearInterval( timer );
				timer = null;
			}
		}

		function start() {
			stop();
			timer = setInterval( poll, 5000 );
		}

		$toggle.on( 'change', function () {
			var on = $toggle.is( ':checked' );
			try {
				window.localStorage.setItem( STORAGE_KEY, on ? '1' : '0' );
			} catch ( e ) {}
			if ( on ) {
				start();
			} else {
				stop();
			}
		} );

		var remembered = false;
		try {
			remembered = '1' === window.localStorage.getItem( STORAGE_KEY );
		} catch ( e ) {
			remembered = false;
		}
		if ( remembered ) {
			$toggle.prop( 'checked', true );
			start();
		}
	} );

	$( function () {
		$( '.oblio-fgwoo-import-now' ).on( 'click', function () {
			var $btn = $( this );
			var $result = $btn.siblings( '.oblio-fgwoo-import-result' ).first();
			if ( ! window.confirm( fgsyncOblio.i18n.confirmImport ) ) {
				return;
			}
			$result.text( '…' ).css( 'color', '#157347' );
			$btn.prop( 'disabled', true );
			$.post( fgsyncOblio.ajaxUrl, {
				action: 'oblio_fgwoo_import_legacy',
				nonce: fgsyncOblio.nonce
			} ).done( function ( response ) {
				if ( response && response.success ) {
					$result.text( response.data.message ).css( 'color', '#157347' );
					if ( response.data.warning ) {
						window.alert( response.data.warning );
					}
					setTimeout( function () { window.location.reload(); }, 1200 );
				} else {
					$result.text( ( response && response.data && response.data.message ) || fgsyncOblio.i18n.error ).css( 'color', '#c62d1c' );
					$btn.prop( 'disabled', false );
				}
			} ).fail( function () {
				$result.text( fgsyncOblio.i18n.requestFailed ).css( 'color', '#c62d1c' );
				$btn.prop( 'disabled', false );
			} );
		} );
	} );

	$( function () {
		var $page = $( '.oblio-fgwoo-page' );
		var $body = $( '.oblio-fgwoo-page-body' );
		if ( ! $page.length || ! $body.find( '.oblio-fgwoo-section' ).length ) {
			return;
		}

		var $form = $body.find( '.oblio-fgwoo-settings-form' );
		var $tabs = $page.find( '.oblio-fgwoo-tab' );
		var $nav  = $page.find( '.oblio-fgwoo-tabs' );

		$nav.attr( 'role', 'tablist' );
		$tabs.each( function () {
			var $tab   = $( this );
			var name   = $tab.data( 'section' );
			var $panel = $body.find( '.oblio-fgwoo-section[data-section="' + name + '"]' );
			$tab.attr( { role: 'tab', id: 'oblio-fgwoo-tab-' + name, 'aria-controls': 'oblio-fgwoo-panel-' + name } );
			if ( $panel.length ) {
				$panel.attr( { role: 'tabpanel', id: 'oblio-fgwoo-panel-' + name, 'aria-labelledby': 'oblio-fgwoo-tab-' + name, tabindex: '0' } );
			}
		} );

		function enhance( $scope ) {
			if ( ! $.fn.selectWoo ) {
				return;
			}
			$scope.find( 'select.wc-enhanced-select' ).each( function () {
				var $select = $( this );
				if ( null === this.offsetParent ) {
					return;
				}
				if ( $select.hasClass( 'select2-hidden-accessible' ) ) {
					$select.selectWoo( 'destroy' );
				}
				$select.selectWoo( { width: '100%', minimumResultsForSearch: 10 } ).addClass( 'enhanced' );
			} );
		}

		function toggleRow( inputId, show ) {
			var el = document.getElementById( inputId );
			if ( ! el ) {
				return;
			}
			var row = el.closest( 'tr' );
			if ( row ) {
				row.style.display = show ? '' : 'none';
			}
		}

		function applyConditionals() {
			var mode = $( '#oblio_fgwoo_email_mode' ).val() || '';
			[ 'oblio_fgwoo_email_from', 'oblio_fgwoo_email_cc', 'oblio_fgwoo_email_subject', 'oblio_fgwoo_email_message' ].forEach( function ( id ) {
				toggleRow( id, 'standalone' === mode );
			} );
			[ 'oblio_fgwoo_email_button_statuses', 'oblio_fgwoo_email_button_label', 'oblio_fgwoo_email_button_custom_color' ].forEach( function ( id ) {
				toggleRow( id, 'button' === mode );
			} );
			toggleRow( 'oblio_fgwoo_email_button_color', 'button' === mode && $( '#oblio_fgwoo_email_button_custom_color' ).is( ':checked' ) );
			var gen = $( '#oblio_fgwoo_invoice_generation' ).val() || '';
			toggleRow( 'oblio_fgwoo_invoice_batch_interval', 'batch' === gen );

			var collect = $( '#oblio_fgwoo_collect_mode' ).val() || '';
			toggleRow( 'oblio_fgwoo_collect_gateways', 'selected' === collect );
			toggleRow( 'oblio_fgwoo_collect_exceptions', 'all' === collect );

			var proformaOn       = $( '#oblio_fgwoo_proforma_autogen' ).is( ':checked' );
			var proformaReceived = $( '#oblio_fgwoo_proforma_on_received' ).is( ':checked' );
			toggleRow( 'oblio_fgwoo_proforma_on_received', proformaOn );
			toggleRow( 'oblio_fgwoo_proforma_autogen_statuses', proformaOn && ! proformaReceived );

			var trigger = $( '#oblio_fgwoo_stock_sync_trigger' ).val() || '';
			toggleRow( 'oblio_fgwoo_stock_interval', 'schedule' === trigger || 'both' === trigger );
		}

		function showSection( name ) {
			var $sections = $body.find( '.oblio-fgwoo-section' );
			var $target   = $sections.filter( '[data-section="' + name + '"]' );
			if ( ! $target.length ) {
				return false;
			}
			$sections.removeClass( 'is-active' );
			$target.addClass( 'is-active' );
			$tabs.removeClass( 'active' ).attr( { 'aria-selected': 'false', tabindex: '-1' } );
			$tabs.filter( '[data-section="' + name + '"]' ).addClass( 'active' ).attr( { 'aria-selected': 'true', tabindex: '0' } );
			enhance( $target );
			return true;
		}

		$page.addClass( 'oblio-fgwoo-has-tabs' );

		function activate( $tab, pushHistory ) {
			if ( ! showSection( $tab.data( 'section' ) ) ) {
				return false;
			}
			if ( pushHistory && window.history && history.pushState ) {
				history.pushState( { oblioSection: $tab.data( 'section' ) }, '', $tab.attr( 'href' ) );
			}
			return true;
		}

		$tabs.on( 'click', function ( e ) {
			if ( activate( $( this ), true ) ) {
				e.preventDefault();
			}
		} );

		// A target on another page (Stare has no settings form) falls through to the href.
		$( document ).on( 'click', '.oblio-fgwoo-tab-link', function ( e ) {
			var target = this.hash ? document.getElementById( this.hash.slice( 1 ) ) : null;
			var $tab   = $tabs.filter( '[data-section="' + $( this ).data( 'section' ) + '"]' );
			if ( ! target || ! $tab.length || ! activate( $tab, true ) ) {
				return;
			}
			e.preventDefault();
			reveal( target );
		} );

		$nav.on( 'keydown', '.oblio-fgwoo-tab', function ( e ) {
			var idx  = $tabs.index( this );
			var next = null;
			if ( 37 === e.which ) {
				next = ( idx - 1 + $tabs.length ) % $tabs.length;
			} else if ( 39 === e.which ) {
				next = ( idx + 1 ) % $tabs.length;
			} else if ( 36 === e.which ) {
				next = 0;
			} else if ( 35 === e.which ) {
				next = $tabs.length - 1;
			}
			if ( null === next ) {
				return;
			}
			e.preventDefault();
			var $next = $tabs.eq( next );
			$next.trigger( 'focus' );
			activate( $next, true );
		} );

		$( window ).on( 'popstate', function ( e ) {
			var state = e.originalEvent && e.originalEvent.state;
			if ( state && state.oblioSection ) {
				showSection( state.oblioSection );
			}
		} );

		$( '#oblio_fgwoo_email_mode' ).on( 'change', function () {
			applyConditionals();
			enhance( $body.find( '.oblio-fgwoo-section[data-section="email"]' ) );
		} );
		$( '#oblio_fgwoo_email_button_custom_color' ).on( 'change', applyConditionals );
		$( '#oblio_fgwoo_invoice_generation' ).on( 'change', applyConditionals );
		$( '#oblio_fgwoo_stock_sync_trigger' ).on( 'change', applyConditionals );
		$( '#oblio_fgwoo_collect_mode' ).on( 'change', function () {
			applyConditionals();
			enhance( $body.find( '.oblio-fgwoo-section[data-section="collection"]' ) );
		} );
		$( '#oblio_fgwoo_proforma_autogen, #oblio_fgwoo_proforma_on_received' ).on( 'change', function () {
			applyConditionals();
			enhance( $body.find( '.oblio-fgwoo-section[data-section="documents"]' ) );
		} );

		var initial = $body.data( 'active' ) || 'connection';
		if ( ! showSection( initial ) ) {
			initial = 'connection';
			showSection( 'connection' );
		}
		if ( window.history && history.replaceState ) {
			history.replaceState( { oblioSection: initial }, '', window.location.href );
		}
		applyConditionals();

		var baseline   = $form.serialize();
		var submitting = false;
		$form.on( 'submit', function () {
			submitting = true;
		} );
		$( window ).on( 'beforeunload', function ( e ) {
			if ( submitting || $form.serialize() === baseline ) {
				return undefined;
			}
			e.preventDefault();
			e.returnValue = '';
			return '';
		} );
	} );

	// WooCommerce initialises its color fields only on its own settings screens.
	$( function () {
		var $color = $( '.oblio-fgwoo-page .colorpick' );
		if ( ! $color.length || ! $.fn.iris ) {
			return;
		}
		$color.iris( {
			hide: true,
			border: true,
			change: function ( event, ui ) {
				$( this ).siblings( '.colorpickpreview' ).css( 'background-color', ui.color.toString() );
			}
		} ).on( 'click focus', function ( event ) {
			event.stopPropagation();
			$( '.iris-picker' ).hide();
			$( this ).closest( 'td' ).find( '.iris-picker' ).show();
		} );
		$( '.oblio-fgwoo-page .colorpickpreview' ).on( 'click', function ( event ) {
			event.stopPropagation();
			$( this ).siblings( '.colorpick' ).trigger( 'focus' );
		} );
		$( '.oblio-fgwoo-page' ).on( 'click', '.iris-picker', function ( event ) {
			event.stopPropagation();
		} );
		$( document ).on( 'click', function () {
			$( '.iris-picker' ).hide();
		} );
	} );

	$( function () {
		$( '#oblio_fgwoo_test_result, .oblio-fgwoo-sync-result, .oblio-fgwoo-import-result' )
			.attr( { role: 'status', 'aria-live': 'polite' } );
	} );

	$( function () {
		var $copy = $( '.oblio-fgwoo-config-copy' );
		var $dump = $( '#oblio-fgwoo-config-dump' );
		if ( ! $copy.length || ! $dump.length ) {
			return;
		}

		function flash( ok ) {
			var label = $copy.data( ok ? 'copied' : 'label' );
			$copy.text( label ).prop( 'disabled', true );
			setTimeout( function () {
				$copy.text( $copy.data( 'label' ) ).prop( 'disabled', false );
			}, 1500 );
		}

		$copy.on( 'click', function () {
			var text = $dump.text();

			if ( navigator.clipboard && navigator.clipboard.writeText ) {
				navigator.clipboard.writeText( text ).then( function () {
					flash( true );
				} ).catch( function () {
					flash( false );
				} );
				return;
			}

			var $temp = $( '<textarea readonly></textarea>' )
				.val( text )
				.css( { position: 'fixed', top: 0, left: 0, opacity: 0 } )
				.appendTo( 'body' );
			$temp[ 0 ].select();
			try {
				flash( document.execCommand( 'copy' ) );
			} catch ( e ) {
				flash( false );
			}
			$temp.remove();
		} );
	} );

	$( function () {
		var target = window.location.hash.length > 1 ? document.getElementById( window.location.hash.slice( 1 ) ) : null;
		if ( target && target.closest( '.oblio-fgwoo-page' ) ) {
			reveal( target );
		}
	} );

	$( function () {
		$( '#oblio-fgwoo-adminbar-toggle' ).on( 'change', function () {
			var $toggle = $( this );
			$.post( fgsyncOblio.ajaxUrl, {
				action: 'oblio_fgwoo_toggle_admin_bar',
				nonce: fgsyncOblio.nonce,
				enabled: $toggle.is( ':checked' ) ? 'yes' : 'no'
			} ).fail( function () {
				$toggle.prop( 'checked', ! $toggle.is( ':checked' ) );
			} );
		} );
	} );
}( jQuery ) );
