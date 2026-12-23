( function ( $ ) {
	'use strict';
	if ( ! window.moksafowo_shipping_batch_print ) {
		return;
	}
	const cfg = window.moksafowo_shipping_batch_print;

	$( function () {
		injectButtons();
	} );

	function injectButtons() {
		const $anchor = $( '.wrap .page-title-action' ).first();
		if ( ! $anchor.length ) {
			return;
		}
		// 當 .page-title-action 的兄弟節點，跟「新增訂單」對齊。
		let $cursor = $anchor;
		cfg.providers.forEach( function ( p ) {
			const icon = p.category === 'cvs' ? 'dashicons-store' : 'dashicons-car';
			const $btn = $( '<button type="button" class="page-title-action moksafowo-batch-btn"></button>' )
				.attr( 'data-provider', p.key )
				.html( '<span class="dashicons ' + icon + '"></span> ' + escapeHtml( p.label ) );
			$cursor.after( $btn );
			$cursor = $btn;
		} );
		$( document ).on( 'click', '.moksafowo-batch-btn', onClickProvider );
	}

	function escapeHtml( s ) {
		return String( s == null ? '' : s )
			.replace( /&/g, '&amp;' )
			.replace( /</g, '&lt;' )
			.replace( />/g, '&gt;' )
			.replace( /"/g, '&quot;' );
	}

	function onClickProvider( e ) {
		e.preventDefault();
		const $btn     = $( this );
		const provider = $btn.attr( 'data-provider' );
		const label    = $btn.text().trim();
		openModal( provider, label );
	}

	let currentProvider = null;
	let currentRows     = [];

	function openModal( provider, label ) {
		currentProvider = provider;
		const $modal = $( '#moksafowo-shipping-batch-print-modal' );
		$modal.find( '.moksafowo-batch-modal__title' ).text( cfg.i18n.modal_title + '：' + label );
		$modal.find( '.moksafowo-batch-modal__cancel' ).text( cfg.i18n.cancel );
		$modal.find( '.moksafowo-batch-modal__print' ).text( cfg.i18n.print.replace( '%d', '0' ) ).prop( 'disabled', true );
		$modal.find( '.moksafowo-batch-modal__body' ).html( '<p>' + escapeHtml( cfg.i18n.loading ) + '</p>' );

		// 依 provider 的 paper_modes 反灰選項（A4=1、A6=2）。
		const meta = ( cfg.providers || [] ).find( function ( p ) { return p.key === provider; } );
		const allowed = meta && meta.paper_modes ? meta.paper_modes : [ '1', '2' ];
		const $sel = $modal.find( '.moksafowo-batch-mode__select' );
		const unsupportedSuffix = cfg.i18n.unsupported;
		$sel.find( 'option' ).each( function () {
			const $opt = $( this );
			const v = $opt.attr( 'value' );
			const disabled = allowed.indexOf( v ) === -1;
			$opt.prop( 'disabled', disabled );
			if ( ! $opt.attr( 'data-base' ) ) {
				$opt.attr( 'data-base', $opt.text() );
			}
			$opt.text( disabled ? $opt.attr( 'data-base' ) + unsupportedSuffix : $opt.attr( 'data-base' ) );
		} );
		if ( allowed.indexOf( $sel.val() ) === -1 ) {
			$sel.val( allowed[ 0 ] || '1' );
		}

		$modal.show();

		$.post( cfg.ajax_url, {
			action:   'moksafowo_shipping_batch_print_list',
			nonce:    cfg.nonce,
			provider: provider,
		} ).done( function ( resp ) {
			if ( ! resp || ! resp.success ) {
				$modal.find( '.moksafowo-batch-modal__body' ).html( '<p>' + escapeHtml( ( resp && resp.data && resp.data.message ) || cfg.i18n.error ) + '</p>' );
				return;
			}
			currentRows = resp.data.rows || [];
			renderRows( currentRows );
		} ).fail( function () {
			$modal.find( '.moksafowo-batch-modal__body' ).html( '<p>' + escapeHtml( cfg.i18n.error ) + '</p>' );
		} );
	}

	function renderRows( rows ) {
		const $body = $( '#moksafowo-shipping-batch-print-modal .moksafowo-batch-modal__body' );
		if ( ! rows.length ) {
			$body.html( '<p>' + escapeHtml( cfg.i18n.no_orders ) + '</p>' );
			return;
		}
		const currentMode = $( '.moksafowo-batch-mode__select' ).val() || '1';
		let html = '<table class="widefat striped moksafowo-batch-table"><thead><tr>';
		html += '<th class="check-col"><input type="checkbox" class="moksafowo-batch-all"></th>';
		html += '<th style="width:80px;">' + escapeHtml( cfg.i18n.order_no ) + '</th>';
		html += '<th>' + escapeHtml( cfg.i18n.recipient ) + '</th>';
		html += '<th>' + escapeHtml( cfg.i18n.method ) + '</th>';
		html += '<th style="width:80px;">' + escapeHtml( cfg.i18n.status ) + '</th>';
		html += '<th class="printable-col">' + escapeHtml( cfg.i18n.printable ) + '</th>';
		html += '</tr></thead><tbody>';
		const TEMP_LABELS = { 1: cfg.i18n.ambient, 2: cfg.i18n.chilled, 3: cfg.i18n.frozen };
		const TEMP_BG     = { 1: '#e5e7eb', 2: '#dbeafe', 3: '#ede9fe' };
		const TEMP_FG     = { 1: '#374151', 2: '#1e40af', 3: '#6d28d9' };
		const tempPill = function ( t ) {
			const label = TEMP_LABELS[ t ] || '';
			if ( ! label ) return '';
			return '<span style="background:' + TEMP_BG[ t ] + ';color:' + TEMP_FG[ t ] + ';padding:1px 6px;border-radius:3px;font-size:10px;margin-left:4px;white-space:nowrap;">' + escapeHtml( label ) + '</span>';
		};

		rows.forEach( function ( r ) {
			const rowModes      = r.paper_modes || [ '1', '2' ];
			const supportsPaper = rowModes.indexOf( currentMode ) !== -1;
			const printable     = r.printable && supportsPaper;
			const disabled      = ! printable ? 'disabled' : '';
			const records       = r.records | 0;
			const mark = printable
				? ( records > 1 ? cfg.i18n.yes + ' ' + cfg.i18n.parcels.replace( '%d', records ) : cfg.i18n.yes )
				: cfg.i18n.no;
			const markStyle = printable ? 'color:#00a32a;font-weight:600;' : 'color:#a7aaad;';
			let methodCell = escapeHtml( r.method );
			const temps = ( r.temps || [] ).filter( function ( t ) { return TEMP_LABELS[ t ]; } );
			if ( temps.length > 0 ) {
				methodCell += ' ' + temps.map( tempPill ).join( '' );
			}
			if ( r.printable && ! supportsPaper ) {
				methodCell += ' <span style="color:#d63638;font-size:11px;">' + escapeHtml( cfg.i18n.no_paper.replace( '%s', currentMode === '2' ? 'A6' : 'A4' ) ) + '</span>';
			}
			html += '<tr class="' + ( printable ? '' : 'moksafowo-batch-disabled' ) + '" data-paper-modes="' + escapeHtml( rowModes.join( ',' ) ) + '">';
			html += '<td class="check-col"><input type="checkbox" class="moksafowo-batch-row" value="' + r.id + '" ' + disabled + '></td>';
			html += '<td>#' + escapeHtml( r.id ) + '</td>';
			html += '<td>' + escapeHtml( r.name ) + '</td>';
			html += '<td>' + methodCell + '</td>';
			html += '<td>' + escapeHtml( r.status || '' ) + '</td>';
			html += '<td class="printable-col" style="' + markStyle + '">' + mark + '</td>';
			html += '</tr>';
		} );
		html += '</tbody></table>';
		$body.html( html );
	}

	$( document ).on( 'change', '.moksafowo-batch-mode__select', function () {
		renderRows( currentRows );
		const $btn = $( '.moksafowo-batch-modal__print' );
		$btn.text( cfg.i18n.print.replace( '%d', '0' ) ).prop( 'disabled', true );
	} );

	$( document ).on( 'change', '.moksafowo-batch-all', function () {
		const checked = $( this ).prop( 'checked' );
		$( '.moksafowo-batch-row:not(:disabled)' ).prop( 'checked', checked ).trigger( 'change' );
	} );

	$( document ).on( 'change', '.moksafowo-batch-row', function () {
		const n = $( '.moksafowo-batch-row:checked' ).length;
		const $btn = $( '.moksafowo-batch-modal__print' );
		$btn.text( cfg.i18n.print.replace( '%d', n ) ).prop( 'disabled', n === 0 );
	} );

	$( document ).on( 'click', '.moksafowo-batch-modal__close, .moksafowo-batch-modal__cancel', function () {
		$( '#moksafowo-shipping-batch-print-modal' ).hide();
		currentProvider = null;
	} );

	$( document ).on( 'click', '.moksafowo-batch-modal__print', function () {
		const ids = $( '.moksafowo-batch-row:checked' ).map( function () { return $( this ).val(); } ).get();
		if ( ! ids.length ) {
			alert( cfg.i18n.select_one );
			return;
		}
		const $btn = $( this ).prop( 'disabled', true );
		const mode = $( '.moksafowo-batch-mode__select' ).val() || '1';
		// 等伺服器回應後才開分頁，會被瀏覽器當成彈出視窗擋掉，所以點下去就先開一個。
		const first = window.open( '', '_blank' );
		$.post( cfg.ajax_url, {
			action:    'moksafowo_shipping_batch_print_run',
			nonce:     cfg.nonce,
			provider:  currentProvider,
			order_ids: ids,
			mode:      mode,
		} ).done( function ( resp ) {
			if ( resp && resp.success && resp.data && Array.isArray( resp.data.forms ) ) {
				const blocked = resp.data.forms.filter( function ( spec, i ) {
					return ! submitInWindow( spec, 0 === i ? first : null );
				} ).length;
				if ( blocked ) {
					// 沒說的話店家會以為全部印好了；視窗留著，允許後可以直接再按一次。
					alert( cfg.i18n.blocked.replace( '%d', blocked ) );
					return;
				}
				$( '#moksafowo-shipping-batch-print-modal' ).hide();
			} else {
				showError( resp, first );
			}
		} ).fail( function ( xhr ) {
			showError( xhr.responseJSON, first );
		} ).always( function () {
			$btn.prop( 'disabled', false );
		} );
	} );

	function showError( resp, opened ) {
		if ( opened ) {
			opened.close();
		}
		alert( ( resp && resp.data && resp.data.message ) || cfg.i18n.error );
	}

	function submitInWindow( spec, opened ) {
		const w = opened || window.open( '', '_blank' );
		if ( ! w ) {
			return false;
		}
		let html = '<!DOCTYPE html><html><head><meta charset="utf-8"><title>printing…</title></head><body>';
		html += '<form id="f" method="post" action="' + escapeAttr( spec.api_url ) + '">';
		Object.keys( spec.form_data || {} ).forEach( function ( k ) {
			html += '<input type="hidden" name="' + escapeAttr( k ) + '" value="' + escapeAttr( spec.form_data[ k ] ) + '">';
		} );
		html += '</form><script>document.getElementById("f").submit();<\/script></body></html>';
		w.document.open();
		w.document.write( html );
		w.document.close();
		return true;
	}

	function escapeAttr( s ) {
		return String( s == null ? '' : s ).replace( /"/g, '&quot;' ).replace( /</g, '&lt;' );
	}
} )( jQuery );
