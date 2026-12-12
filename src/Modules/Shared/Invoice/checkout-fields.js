( function () {
	'use strict';

	// 區塊結帳的顯示／必填由 WC JSON Schema 處理，這裡只做預設值、捐贈碼帶入、標題改名；傳統結帳由 classicVisibility() 處理。

	function findField( namePart ) {
		const dashed    = namePart.replace( /_/g, '-' );
		const selectors = [
			'[name="moksafowo_' + namePart + '"]', // classic
			'[id$="-moksafowo-' + dashed + '"]',        // block（location group prefix）
			'[name$="-moksafowo-' + dashed + '"]',
			'[name*="moksafowo/' + dashed + '"]',
		];
		for ( let i = 0; i < selectors.length; i++ ) {
			const el = document.querySelector( selectors[ i ] );
			if ( el ) {
				return el;
			}
		}
		return null;
	}

	function setVal( el, val ) {
		const proto = 'SELECT' === el.tagName
			? HTMLSelectElement.prototype
			: ( 'TEXTAREA' === el.tagName ? HTMLTextAreaElement.prototype : HTMLInputElement.prototype );
		Object.getOwnPropertyDescriptor( proto, 'value' ).set.call( el, val );
		el.dispatchEvent( new Event( 'input', { bubbles: true } ) );
		el.dispatchEvent( new Event( 'change', { bubbles: true } ) );
	}

	// 區塊不吃欄位的 default，空值會被 required 擋下，所以在這裡預選。
	function preselect() {
		const typeSel = findField( 'invoice_type' );
		if ( typeSel && '' === typeSel.value ) {
			setVal( typeSel, 'b2c_carrier' );
		}
		const carrierSel = findField( 'invoice_carrier_type' );
		if ( carrierSel && '' === carrierSel.value ) {
			const first = Array.prototype.find.call( carrierSel.options, function ( o ) {
				return '' !== o.value;
			} );
			if ( first ) {
				setVal( carrierSel, first.value );
			}
		}
	}

	function syncDonate() {
		const orgSel    = findField( 'invoice_donate_org' );
		const loveInput = findField( 'invoice_love_code' );
		if ( ! loveInput ) {
			return;
		}
		if ( ! orgSel ) {
			loveInput.readOnly = false;
			return;
		}
		loveInput.readOnly = true;
		const code = orgSel.value || '';
		if ( loveInput.value !== code ) {
			setVal( loveInput, code );
		}
	}

	// 只在這一區全是發票欄位時才改標題，免得別人的欄位被說成發票。
	function renameHeading() {
		const label = ( window.moksafowoInvoiceCheckout && window.moksafowoInvoiceCheckout.heading ) || '';
		document.querySelectorAll( '.wp-block-woocommerce-checkout-additional-information-block' ).forEach( function ( block ) {
			const fields = block.querySelectorAll( 'input[id], select[id], textarea[id]' );
			if ( ! label || ! fields.length ) {
				return;
			}
			for ( let i = 0; i < fields.length; i++ ) {
				if ( fields[ i ].id.indexOf( 'moksafowo' ) === -1 ) {
					return;
				}
			}
			block.querySelectorAll( 'h2, .wc-block-components-checkout-step__title' ).forEach( function ( h ) {
				if ( h.innerText !== label ) {
					h.innerText = label;
				}
			} );
		} );
	}

	// 只選 classic 命名欄位，區塊欄位維持由 JSON Schema 控制。
	function classicRow( namePart ) {
		const el = document.querySelector( '[name="moksafowo_' + namePart + '"]' );
		return el ? ( el.closest( '.form-row, p' ) || el.parentElement ) : null;
	}

	function showRow( row, visible ) {
		if ( row ) {
			row.style.display = visible ? '' : 'none';
		}
	}

	// 借用頁面上既有的必填／選填標記：文案是 WC 核心的翻譯，自己拼會混進英文。
	const markers = { required: null, optional: null };
	function markerTemplates() {
		// 抓到才快取：表單會 AJAX 重繪，第一次可能還沒存在。
		if ( ! markers.required ) {
			// 用 class 選：WC 舊版是 <abbr>，新版是 <span>。
			const req = document.querySelector( '.form-row label .required' );
			if ( req ) {
				markers.required = req.cloneNode( true );
			}
		}
		if ( ! markers.optional ) {
			const opt = document.querySelector( '.form-row label .optional' );
			if ( opt ) {
				markers.optional = opt.cloneNode( true );
			}
		}
		return markers;
	}

	// 不動原生 required：藏起來的欄位帶 required 會讓瀏覽器靜默擋下整張表單；真正把關在伺服器端。
	function setRequired( row, required ) {
		if ( ! row ) {
			return;
		}
		row.classList.toggle( 'validate-required', required );

		const label = row.querySelector( 'label' );
		if ( ! label ) {
			return;
		}
		const tpl     = markerTemplates();
		const reqNode = label.querySelector( '.required' );
		const optNode = label.querySelector( '.optional' );

		if ( required ) {
			if ( optNode ) {
				optNode.remove();
			}
			if ( ! reqNode && tpl.required ) {
				label.appendChild( document.createTextNode( ' ' ) );
				label.appendChild( tpl.required.cloneNode( true ) );
			}
			return;
		}
		if ( reqNode ) {
			reqNode.remove();
		}
		if ( ! optNode && tpl.optional ) {
			label.appendChild( document.createTextNode( ' ' ) );
			label.appendChild( tpl.optional.cloneNode( true ) );
		}
	}

	function classicVisibility() {
		const typeSel = document.querySelector( '[name="moksafowo_invoice_type"]' );
		if ( ! typeSel ) {
			return; // 非 classic（Block 走 JSON Schema）
		}
		const carrierSel = document.querySelector( '[name="moksafowo_invoice_carrier_type"]' );
		const type       = typeSel.value || 'b2c_carrier';
		const carrier    = carrierSel ? carrierSel.value : '';
		const isCarrier  = 'b2c_carrier' === type;
		const needNum    = isCarrier && ( 'mobile' === carrier || 'cert' === carrier );
		const isB2b      = 'b2b' === type;
		const isDonate   = 'b2c_donate' === type;

		// 條件與必填對應 Block 的 JSON Schema；捐贈單位是便利下拉，兩邊都不必填。
		const rows = [
			[ 'invoice_carrier_type', isCarrier, isCarrier ],
			[ 'invoice_carrier_num', needNum, needNum ],
			[ 'invoice_buyer_ubn', isB2b, isB2b ],
			[ 'invoice_buyer_name', isB2b, isB2b ],
			[ 'invoice_donate_org', isDonate, false ],
			[ 'invoice_love_code', isDonate, isDonate ],
		];
		rows.forEach( function ( item ) {
			const row = classicRow( item[ 0 ] );
			showRow( row, item[ 1 ] );
			setRequired( row, item[ 2 ] );
		} );
	}

	function tick() {
		preselect();
		classicVisibility();
		syncDonate();
		renameHeading();
	}

	let scheduled = null;
	function schedule() {
		if ( scheduled ) {
			return;
		}
		scheduled = window.requestAnimationFrame( function () {
			scheduled = null;
			tick();
		} );
	}

	function start() {
		tick();
		setTimeout( tick, 300 );
		setTimeout( tick, 1000 );

		document.addEventListener( 'change', function ( e ) {
			const t = e.target;
			if ( ! t || ! t.matches ) {
				return;
			}
			if (
				t.matches( '[name*="invoice_type"]' ) ||
				t.matches( '[name*="invoice_carrier_type"]' ) ||
				t.matches( '[id*="invoice-type"]' ) ||
				t.matches( '[name*="moksafowo/invoice-type"]' ) ||
				t.matches( '[name*="invoice_donate_org"]' ) ||
				t.matches( '[id*="invoice-donate-org"]' ) ||
				t.matches( '[name*="moksafowo/invoice-donate-org"]' )
			) {
				schedule();
			}
		} );

		if ( window.jQuery ) {
			window.jQuery( document.body ).on( 'updated_checkout', schedule );
		}

		const root = document.querySelector( '.wp-block-woocommerce-checkout, form.checkout, .wc-block-components-checkout-form' );
		if ( root ) {
			new MutationObserver( schedule ).observe( root, { childList: true, subtree: true } );
		}
	}

	if ( 'loading' === document.readyState ) {
		document.addEventListener( 'DOMContentLoaded', start );
	} else {
		start();
	}
} )();
