/**
 * 手機走完區塊結帳：宅配、超商取貨、只有虛擬商品，各用 iPhone（WebKit）和 Android（Chromium）下單，
 * 攔下送往綠界的表單、核對金額，再送付款成功通知，回到感謝頁看訂單已付款。不連金流商。
 *   PLAYWRIGHT=<套件位置> SITE=<命令，後面接訂單編號會印現況> node phone-checkout.cjs <佈置 JSON 檔> <門市佈置 JSON 檔> <截圖資料夾> [iphone|android]
 */
const fs = require( 'fs' );
const crypto = require( 'crypto' );
const { execSync } = require( 'child_process' );
const { chromium, webkit, devices } = require( process.env.PLAYWRIGHT || 'playwright' );

const site = JSON.parse( fs.readFileSync( process.argv[ 2 ], 'utf8' ) );
const cvs = JSON.parse( fs.readFileSync( process.argv[ 3 ], 'utf8' ) );
const out = process.argv[ 4 ];
const only = process.argv[ 5 ] || '';
let bad = 0;
const say = ( pass, text, more ) => {
	bad += pass ? 0 : 1;
	console.log( ( pass ? 'OK  ' : 'NG  ' ) + text + ( pass || undefined === more ? '' : ' ' + JSON.stringify( more ).slice( 0, 600 ) ) );
};
const order = ( id ) => JSON.parse( /PHONEJSON(.*)/.exec( execSync( `${ process.env.SITE } ${ Number( id ) }`, { encoding: 'utf8' } ) )[ 1 ] );
const sign = ( data ) => {
	const text = Object.keys( data ).filter( ( k ) => 'CheckMacValue' !== k ).sort( ( a, b ) => a.toLowerCase() < b.toLowerCase() ? -1 : 1 ).map( ( k ) => `${ k }=${ data[ k ] }` ).join( '&' );
	const enc = encodeURIComponent( `HashKey=${ site.keys.hash_key }&${ text }&HashIV=${ site.keys.hash_iv }` ).toLowerCase().replace( /%20/g, '+' ).replace( /'/g, '%27' ).replace( /~/g, '%7e' );
	return crypto.createHash( 'sha256' ).update( enc ).digest( 'hex' ).toUpperCase();
};
const PLACE = '.wc-block-components-checkout-place-order-button';

const flow = async ( browser, device, phone, kind ) => {
	const label = `${ phone } ${ kind }`;
	const context = await browser.newContext( { ...device, locale: 'zh-TW' } );
	const page = await context.newPage();
	const errors = [];
	let form = null;
	page.on( 'pageerror', ( e ) => errors.push( e.message.slice( 0, 200 ) ) );
	page.on( 'response', ( r ) => r.status() >= 500 && errors.push( `${ r.status() } ${ r.url() }` ) );
	await context.route( ( u ) => ! u.href.startsWith( site.home ) && /^http/.test( u.protocol ), ( route ) => {
		const r = route.request();
		if ( r.isNavigationRequest() && 'POST' === r.method() ) {
			form = { url: r.url(), data: Object.fromEntries( new URLSearchParams( r.postData() || '' ) ) };
			return route.fulfill( { contentType: 'text/html', body: '<h1>stop</h1>' } );
		}
		return route.abort();
	} );
	const isCvs = '超商' === kind;
	if ( '虛擬' === kind ) {
		await page.goto( `${ site.home }/?add-to-cart=${ site.virtual }`, { waitUntil: 'load' } );
	} else if ( isCvs ) {
		await page.goto( `${ site.home }/?cvs_button=${ site.product }&store=${ encodeURIComponent( cvs.cvs ) }` );
	} else {
		await page.goto( `${ site.home }/?add-to-cart=${ site.product }`, { waitUntil: 'load' } );
	}
	await page.goto( site.checkout, { waitUntil: 'load' } );
	const place = page.locator( PLACE );
	await place.waitFor( { timeout: 60000 } );
	await page.waitForTimeout( 2500 );
	const fill = async ( id, value ) => {
		const field = page.locator( id );
		if ( await field.isVisible().catch( () => false ) ) {
			await field.fill( value );
		}
	};
	const type = '虛擬' === kind ? 'billing' : 'shipping';
	await fill( '#email', 'c@example.com' );
	if ( ! isCvs ) {
		await fill( `#${ type }-first_name`, '小明' );
		await fill( `#${ type }-last_name`, '測' );
		await fill( `#${ type }-address_1`, '測試路 1 號' );
		const state = page.locator( `#${ type }-state` );
		if ( await state.isVisible().catch( () => false ) ) {
			await state.selectOption( 'TAIPEI CITY' );
		}
		const district = page.locator( `#${ type }-moksafowo-district` );
		if ( await district.isVisible().catch( () => false ) ) {
			await page.waitForTimeout( 500 );
			await district.selectOption( { value: await district.locator( 'option', { hasText: '信義區' } ).first().getAttribute( 'value' ) } );
		}
		await fill( `#${ type }-city`, '信義區' );
		await fill( `#${ type }-postcode`, '110' );
		await fill( `#${ type }-phone`, '0912345678' );
		await page.waitForTimeout( 2000 );
	}
	if ( '虛擬' !== kind ) {
		await page.locator( `input[value="${ isCvs ? cvs.cvs : cvs.home }"]` ).check( { force: true } );
		await page.waitForTimeout( 2500 );
	}
	await page.locator( 'input[value="moksafowo_ecpay_credit"]' ).check( { force: true } );
	await page.waitForTimeout( 1000 );
	await page.screenshot( { path: `${ out }/${ label }-結帳.png`, fullPage: true } );
	await place.scrollIntoViewIfNeeded();
	await place.tap();
	for ( let i = 0; i < 80 && ! form; i++ ) {
		await page.waitForTimeout( 500 );
	}
	if ( ! form ) {
		await page.screenshot( { path: `${ out }/${ label }-沒送出.png`, fullPage: true } );
		say( false, `${ label }：能下單並送往綠界`, { errors, red: await page.locator( '.wc-block-components-validation-error, .wc-block-components-notice-banner' ).allInnerTexts() } );
		return context.close();
	}
	const sent = form.data;
	const id = parseInt( ( sent.MerchantTradeNo || '0' ).slice( 0, 6 ), 10 );
	const was = order( id );
	const total = '虛擬' === kind ? 100 : 160;
	say( /ecpay\.com\.tw/.test( form.url ) && Number( sent.TotalAmount ) === total && was.total === total && sent.CheckMacValue === sign( sent ), `${ label }：能下單，送往綠界的金額 ${ total } 和簽章都對`, { sent, was } );
	say( 'pending' === was.status && ( '虛擬' === kind ? 0 === was.shipping.length : 1 === was.shipping.length && cvs[ isCvs ? 'cvs' : 'home' ].startsWith( was.shipping[ 0 ] ) ) && ( ! isCvs || was.store ), `${ label }：訂單的運送方式${ isCvs ? '和門市' : '' }對`, was );
	const data = { MerchantID: site.keys.merchant_id, MerchantTradeNo: sent.MerchantTradeNo, StoreID: '', RtnCode: '1', RtnMsg: 'ok', TradeNo: `P${ id }`, TradeAmt: String( total ), PaymentDate: '2026/01/02 03:04:05', PaymentType: 'Credit_CreditCard', PaymentTypeChargeFee: '1', TradeDate: '2026/01/02 03:00:00', SimulatePaid: '0' };
	data.CheckMacValue = sign( data );
	const reply = await fetch( sent.ReturnURL, { method: 'POST', body: new URLSearchParams( data ) } );
	const text = ( await reply.text() ).trim();
	const now = order( id );
	say( '1|OK' === text && now.paid && `P${ id }` === now.trade, `${ label }：付款通知後訂單已付款`, { text, now } );
	await page.goto( now.thanks, { waitUntil: 'load' } );
	const body = await page.locator( 'body' ).innerText();
	await page.screenshot( { path: `${ out }/${ label }-感謝頁.png`, fullPage: true } );
	say( body.includes( String( id ) ) && ! /Fatal error|Warning: |嚴重錯誤|critical error/.test( body ) && ! errors.length, `${ label }：感謝頁看得到訂單，沒有錯誤`, errors );
	await context.close();
};

( async () => {
	fs.mkdirSync( out, { recursive: true } );
	const phones = [ [ 'iPhone', webkit, devices[ 'iPhone 15' ] ], [ 'Android', chromium, devices[ 'Pixel 7' ] ] ];
	await Promise.all( phones.filter( ( [ n ] ) => ! only || n.toLowerCase() === only ).map( async ( [ name, engine, device ] ) => {
		const browser = await engine.launch();
		for ( const kind of [ '宅配', '超商', '虛擬' ] ) {
			await flow( browser, device, name, kind ).catch( ( e ) => say( false, `${ name } ${ kind }：中途停住`, e.message ) );
		}
		await browser.close();
	} ) );
	console.log( bad ? `${ bad } 項沒過` : '全部通過' );
	process.exit( bad ? 1 : 0 );
} )();
