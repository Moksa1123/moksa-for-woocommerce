/**
 * 區塊結帳切換運送方式後，「選擇門市」按鈕和地址欄要跟著對（只在本機測試站）。
 *   node cvs-store-button.cjs <佈置印出的 JSON 檔> <desktop|mobile> <每種情況次數>
 * 環境變數 PLAYWRIGHT：playwright 套件的位置。ENGINE：chromium（預設）或 webkit，兩種都要跑。
 *
 * 情況：
 *   一般      宅配 → 超商
 *   更新地址  點超商後 WooCommerce 正在更新地址，運送選項整組換成載入中（0、100、300 毫秒後開始，2 秒才回）
 *   連切      超商 → 宅配 → 超商，間隔 60 毫秒
 *   連切回宅  宅配 → 超商 → 宅配，間隔 60 毫秒
 *   慢網路    結帳和 admin-ajax 的回應都延遲 0.5～2.5 秒，再連切
 *   換失敗    伺服器拒絕換成宅配，WooCommerce 改回超商
 */
const fs = require( 'fs' );
const playwright = require( process.env.PLAYWRIGHT || 'playwright' );

const site = JSON.parse( fs.readFileSync( process.argv[ 2 ], 'utf8' ) );
const engine = process.env.ENGINE || 'chromium';
const device = process.argv[ 3 ];
const times = Number( process.argv[ 4 ] );
const only = process.argv[ 5 ] || '';
const HOST = { payuni: '#moksafowo-payuni-block-store-host', ecpay: '#moksafowo-ecpay-shipping-store-host', newebpay: '#moksafowo-newebpay-shipping-store-host', smilepay: '#moksafowo-smilepay-shipping-store-host' }[ site.name ];
const view = 'mobile' === device ? { viewport: { width: 390, height: 844 }, isMobile: true, hasTouch: true } : { viewport: { width: 1440, height: 900 } };
let bad = 0;
const say = ( ok, text ) => {
	if ( ! ok ) {
		bad++;
	}
	console.log( ( ok ? 'OK  ' : 'NG  ' ) + engine + ' ' + text );
};

// 地址填好時 WooCommerce 會收成摘要卡片，要打開表單才看得出欄位有沒有藏。
const look = async ( page ) => {
	const edit = page.locator( '#shipping-fields .wc-block-components-address-card__edit' );
	if ( await edit.isVisible().catch( () => false ) ) {
		await edit.click();
		await page.waitForTimeout( 400 );
	}
	return state( page );
};
const state = ( page ) => page.evaluate( ( [ host, cvs ] ) => {
	const box = document.querySelector( host );
	const seen = ( e ) => !! ( e && ( e.offsetWidth || e.offsetHeight ) );
	const radio = document.querySelector( '.wc-block-components-shipping-rates-control input:checked' );
	const picked = wp.data.select( 'wc/store/cart' ).getShippingRates()[ 0 ].shipping_rates.find( ( r ) => r.selected );
	return {
		button: !! box && [ ...box.querySelectorAll( 'button' ) ].some( seen ),
		text: box ? box.innerText.replace( /\s+/g, ' ' ) : '',
		hosts: document.querySelectorAll( host ).length,
		hidden: document.body.classList.contains( 'moksafowo-cvs-shipping-active' ),
		form: [ ...document.querySelectorAll( '#shipping-first_name, #shipping-last_name' ) ].some( seen ),
		address: [ ...document.querySelectorAll( '#shipping-address_1, #shipping-city' ) ].some( seen ),
		radio: radio ? radio.value : '',
		cvs: !! picked && picked.rate_id === cvs,
	};
}, [ HOST, site.cvs ] );

( async () => {
	const browser = await playwright[ engine ].launch();
	const errors = [];
	const lookup = ( r ) => /admin-ajax/.test( r.url() ) && /get_store/.test( r.postData() || '' );
	const open = async ( store ) => {
		const context = await browser.newContext( view );
		const page = await context.newPage();
		page.on( 'pageerror', ( e ) => errors.push( String( e ).slice( 0, 200 ) ) );
		page.slow = null;
		page.refuse = false;
		page.ajax = 0;
		page.pending = 0;
		page.on( 'request', ( r ) => { if ( lookup( r ) ) { page.pending++; } } );
		for ( const end of [ 'requestfinished', 'requestfailed' ] ) {
			page.on( end, ( r ) => { if ( lookup( r ) ) { page.pending--; } } );
		}
		await page.route( /wc\/store\/v1|admin-ajax\.php/, async ( route ) => {
			const url = decodeURIComponent( route.request().url() );
			const body = route.request().postData() || '';
			if ( /admin-ajax/.test( url ) && /get_store/.test( body ) ) {
				page.ajax++;
			}
			const wait = page.slow ? page.slow( url, body ) : 0;
			if ( wait ) {
				await new Promise( ( r ) => setTimeout( r, wait ) );
			}
			if ( page.refuse && /select-shipping-rate/.test( url + body ) ) {
				await route.fulfill( { status: 500, contentType: 'application/json', body: '{"code":"test","message":"test","data":{"status":500}}' } ).catch( () => {} );
				return;
			}
			await route.continue().catch( () => {} );
		} );
		const base = new URL( site.checkout ).origin;
		await page.goto( `${ base }/?cvs_button=${ site.product }${ store ? '&store=' + site.cvs : '' }` );
		await page.goto( site.checkout, { waitUntil: 'load' } );
		if ( site.classic ) {
			await page.waitForTimeout( 3000 );
			return page;
		}
		await page.waitForSelector( '.wc-block-components-shipping-rates-control input:checked', { timeout: 30000 } );
		await page.waitForTimeout( 2500 );
		return page;
	};
	// 直接在頁面裡點，時間才準；after 是點完幾毫秒後開始更新地址。
	const pick = ( page, rate, after ) => page.evaluate( ( [ value, ms ] ) => {
		document.querySelector( `.wc-block-components-shipping-rates-control input[value="${ value }"]` ).click();
		if ( null !== ms ) {
			window.cvsN = ( window.cvsN || 0 ) + 1;
			const address = { ...wp.data.select( 'wc/store/cart' ).getCustomerData().shippingAddress, address_1: `一路 ${ window.cvsN } 號` };
			setTimeout( () => wp.data.dispatch( 'wc/store/cart' ).updateCustomerData( { shipping_address: address }, true, true ), ms );
		}
	}, [ rate, undefined === after ? null : after ] );
	const idle = async ( page ) => {
		await page.waitForTimeout( 700 );
		await page.waitForFunction( () => {
			const c = wp.data.select( 'wc/store/cart' );
			return ! c.isShippingRateBeingSelected() && ! c.isCustomerDataUpdating() && document.querySelector( '.wc-block-components-shipping-rates-control input:checked' );
		}, null, { timeout: 30000 } );
		// 最後一次通知到送出查門市最多幾百毫秒；查門市都回來後再留 300 毫秒重畫。
		await page.waitForTimeout( 1200 );
		for ( let quiet = 0, n = 0; quiet < 3 && n < 300; n++ ) {
			await page.waitForTimeout( 100 );
			quiet = page.pending ? 0 : quiet + 1;
		}
	};
	const right = ( s, cvs, store ) => s.cvs === cvs && s.button === ( cvs && ! site.front ) && ( 'payuni' !== site.name || s.hidden === cvs ) && s.form && s.address === ! cvs && s.hosts <= 1 && ( ! store || site.front || ! cvs || s.text.includes( '測試門市' ) );

	const slowAll = () => 500 + Math.floor( Math.random() * 2000 );
	const slowAddress = ( url, body ) => /update-customer/.test( url + body ) ? 2000 : 0;
	const cases = {
		一般: async ( p ) => { await pick( p, site.cvs ); return true; },
		更新地址: async ( p, i ) => { p.slow = slowAddress; await pick( p, site.cvs, [ 0, 100, 300 ][ i % 3 ] ); return true; },
		連切: async ( p ) => { await pick( p, site.cvs ); await p.waitForTimeout( 60 ); await pick( p, site.home ); await p.waitForTimeout( 60 ); await pick( p, site.cvs ); return true; },
		連切回宅: async ( p ) => { await pick( p, site.cvs ); await p.waitForTimeout( 60 ); await pick( p, site.home ); return false; },
		慢網路: async ( p ) => { p.slow = slowAll; await pick( p, site.cvs ); await p.waitForTimeout( 300 ); await pick( p, site.home ); await p.waitForTimeout( 300 ); await pick( p, site.cvs ); return true; },
		換失敗: async ( p ) => { await pick( p, site.cvs ); await idle( p ); p.refuse = true; await pick( p, site.home ); return true; },
	};
	// 每種情況用自己的瀏覽器工作階段，互不影響，三種同時跑。
	const run = async ( name, act ) => {
		const store = '連切' === name || '慢網路' === name;
		const page = await open( store );
		const count = '換失敗' === name ? Math.min( times, 3 ) : times;
		const wrong = [];
		const missed = new Set();
		let ajax = 0;
		for ( let i = 0; i < count; i++ ) {
			page.slow = null;
			page.refuse = false;
			await pick( page, site.home );
			await idle( page );
			const start = await look( page );
			if ( ! right( start, false, false ) ) {
				missed.add( i );
				wrong.push( `第 ${ i + 1 } 次先切宅配就不對 ${ JSON.stringify( start ) }` );
			}
			page.ajax = 0;
			const cvs = await act( page, i );
			await idle( page );
			ajax += page.ajax;
			const state = await look( page );
			if ( ! right( state, cvs, store ) ) {
				missed.add( i );
				wrong.push( `第 ${ i + 1 } 次 ${ JSON.stringify( state ) }` );
			}
		}
		say( ! wrong.length, `${ site.name }${ site.front ? '（付款頁選門市）' : '' } ${ device } ${ name }：${ count - missed.size }/${ count } 次對，平均查門市 ${ ( ajax / count ).toFixed( 1 ) } 次` );
		wrong.slice( 0, 2 ).forEach( ( w ) => console.log( '      ' + w ) );
		await page.screenshot( { path: `${ process.argv[ 2 ] }-${ engine }-${ device }-${ name }.png` } );
		await page.context().close();
	};
	if ( site.classic ) {
		const page = await open( true );
		const wrong = [];
		const seen = new Set();
		for ( let i = 0; i < times * 2; i++ ) {
			const cvs = 1 === i % 2;
			const done = page.waitForResponse( ( r ) => /update_order_review/.test( r.url() ), { timeout: 20000 } ).catch( () => null );
			await page.evaluate( ( v ) => document.querySelector( `input[name^="shipping_method["][value="${ v }"]` ).click(), cvs ? site.cvs : site.home );
			await done;
			await page.waitForTimeout( 900 );
			const s = await page.evaluate( () => {
				const vis = ( e ) => !! e && !! ( e.offsetWidth || e.offsetHeight );
				return {
					button: [ ...document.querySelectorAll( 'form.checkout button, form.checkout a.button' ) ].some( ( b ) => vis( b ) && /門市|7-11|7-ELEVEN/.test( b.innerText ) ),
					store: document.querySelector( 'form.checkout' ).innerText.includes( '測試門市' ),
					address: vis( document.querySelector( '#billing_address_1' ) ),
				};
			} );
			seen.add( `${ cvs ? '超商' : '宅配' } ${ JSON.stringify( s ) }` );
			if ( s.button !== cvs ) {
				wrong.push( `第 ${ i + 1 } 次 ${ JSON.stringify( s ) }` );
			}
		}
		say( ! wrong.length, `${ site.name } ${ device } 傳統結帳：${ times * 2 - wrong.length }/${ times * 2 } 次對；看到的狀態 ${ [ ...seen ].sort().join( ' ／ ' ) }` );
		wrong.slice( 0, 2 ).forEach( ( w ) => console.log( '      ' + w ) );
		await page.screenshot( { path: `${ process.argv[ 2 ] }-${ engine }-${ device }-傳統.png`, fullPage: true } );
		await page.context().close();
	}
	const queue = site.classic ? [] : Object.entries( cases ).filter( ( [ name ] ) => ! only || only === name );
	await Promise.all( [ 0, 1, 2 ].map( async () => {
		while ( queue.length ) {
			await run( ...queue.shift() );
		}
	} ) );

	if ( site.pickup && ( ! only || '取貨分頁' === only ) ) {
		const page = await open( false );
		const tab = ( n ) => page.locator( '.wc-block-checkout__shipping-method-option' ).nth( n ).click();
		const wrong = [];
		for ( let i = 0; i < Math.min( times, 5 ); i++ ) {
			await pick( page, site.cvs );
			await idle( page );
			await tab( 1 );
			await page.waitForTimeout( 2500 );
			const away = await page.evaluate( ( h ) => { const e = document.querySelector( h ); return !! e && e.offsetHeight > 0; }, HOST );
			await tab( 0 );
			await idle( page );
			await pick( page, site.cvs );
			await idle( page );
			const back = await look( page );
			if ( away || ! right( back, true, false ) ) {
				wrong.push( `第 ${ i + 1 } 次 取貨分頁還有按鈕=${ away } 回來 ${ JSON.stringify( back ) }` );
			}
		}
		say( ! wrong.length, `${ site.name } ${ device } 取貨分頁：切過去沒有按鈕、切回來有` );
		wrong.slice( 0, 2 ).forEach( ( w ) => console.log( '      ' + w ) );
		await page.context().close();
	}
	say( ! errors.length, `${ site.name } ${ device } JS 錯誤 ${ errors.length } 個 ${ errors[ 0 ] || '' }` );
	await browser.close();
	process.exit( bad ? 1 : 0 );
} )();
