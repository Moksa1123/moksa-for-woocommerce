/**
 * 一張單兩個包裹，用瀏覽器從頭走一次：選運送方式 → 按「選擇門市」→ 選好門市回來 → 下單。
 * 超商排第一包或第二包都要有按鈕；兩包都宅配不能有按鈕；有一包宅配就要看得到地址欄。
 *   PLAYWRIGHT=<套件位置> SHOW=<印訂單的命令，後面接訂單編號> node split-packages-button.cjs <cvs-store-button.php 印出的 JSON 檔> <截圖資料夾>
 */
const fs = require( 'fs' );
const { execSync } = require( 'child_process' );
const { chromium, webkit, devices } = require( process.env.PLAYWRIGHT || 'playwright' );

const site = JSON.parse( fs.readFileSync( process.argv[ 2 ], 'utf8' ) );
const out = process.argv[ 3 ];
const base = new URL( site.checkout ).origin;
const BUTTON = '.moksafowo-cvs-store__btn, .moksafowo-cvs-store__carrier, .moksafowo-payuni-store-map-btn';
const mode = site.classic ? '傳統' : '區塊';
const { cvs, home } = site;
let bad = 0;

const rate = ( page, i, value ) => site.classic
	? page.locator( `input[name="shipping_method[${ i }]"][value="${ value }"]` )
	: page.locator( '.wc-block-components-shipping-rates-control__package' ).nth( i ).locator( `input[value="${ value }"]` );
const settle = async ( page ) => {
	await page.waitForTimeout( 800 );
	await page.waitForFunction( ( classic ) => {
		if ( classic ) {
			return ! document.querySelector( '.blockUI' );
		}
		const c = window.wp.data.select( 'wc/store/cart' );
		return ! c.isShippingRateBeingSelected() && ! c.isCustomerDataUpdating();
	}, site.classic, { timeout: 40000 } );
	await page.waitForTimeout( 1500 );
};
const look = async ( page ) => {
	const edit = page.locator( '#shipping-fields .wc-block-components-address-card__edit' );
	if ( await edit.isVisible().catch( () => false ) ) {
		await edit.click();
		await page.waitForTimeout( 400 );
	}
	return page.evaluate( ( [ button, classic, cvs ] ) => {
		const seen = ( e ) => !! ( e && ( e.offsetWidth || e.offsetHeight ) );
		return {
			buttons: [ ...document.querySelectorAll( button ) ].filter( seen ).length,
			address: seen( document.querySelector( classic ? '#billing_address_1' : '#shipping-address_1' ) ),
			store: document.querySelector( classic ? 'form.checkout' : '.wc-block-checkout' ).innerText.includes( '測試門市' ),
			// 傳統結帳：卡片放在某一包的運送方式裡時，要是選了超商的那一包。
			place: [ ...document.querySelectorAll( button ) ].filter( seen ).every( ( e ) => {
				const list = classic && e.closest( 'ul.woocommerce-shipping-methods' );
				const input = list && list.querySelector( 'input[name^="shipping_method["]:checked, input[type="hidden"][name^="shipping_method["]' );
				return ! input || input.value === cvs;
			} ),
			picked: classic
				? [ ...document.querySelectorAll( 'input[name^="shipping_method["]:checked' ) ].map( ( e ) => e.value )
				: window.wp.data.select( 'wc/store/cart' ).getShippingRates().map( ( p ) => ( p.shipping_rates.find( ( r ) => r.selected ) || {} ).rate_id ),
		};
	}, [ BUTTON, site.classic, site.cvs ] );
};

async function flow( browser, view, who, label, methods ) {
	const text = `${ site.name } ${ mode } ${ who } ${ label }`;
	const context = await browser.newContext( { ...view, locale: 'zh-TW' } );
	const page = await context.newPage();
	const errors = [];
	const asked = [];
	let map = null;
	const step = ( ok, what, more ) => {
		bad += ok ? 0 : 1;
		console.log( `${ ok ? 'OK  ' : 'NG  ' }${ text }：${ what }${ ok ? '' : ' ' + JSON.stringify( more ).slice( 0, 500 ) }` );
		return ok;
	};
	page.on( 'pageerror', ( e ) => errors.push( e.message.slice( 0, 200 ) ) );
	page.on( 'dialog', ( d ) => {
		errors.push( '跳出訊息：' + d.message() );
		d.dismiss().catch( () => {} );
	} );
	page.on( 'request', ( r ) => {
		const body = r.postData() || '';
		if ( /admin-ajax/.test( r.url() ) && /open_(store_)?map/.test( body ) ) {
			asked.push( ( /name="shipping_method"\s+([^\s]+)/.exec( body ) || /shipping_method=([^&]+)/.exec( body ) || [] )[ 1 ] );
		}
	} );
	await context.route( ( u ) => /^http/.test( u.protocol ) && u.origin !== base, ( route ) => {
		const r = route.request();
		if ( ! r.isNavigationRequest() ) {
			return route.abort();
		}
		map = { url: r.url(), data: Object.fromEntries( new URLSearchParams( r.postData() || '' ) ) };
		return route.fulfill( { contentType: 'text/html; charset=utf-8', body: '<h1>map</h1>' } );
	} );
	try {
		await page.goto( `${ base }/?cvs_button=${ site.product }` );
		await page.goto( site.checkout, { waitUntil: 'load' } );
		await rate( page, 1, home ).waitFor( { state: 'attached', timeout: 40000 } );
		await settle( page );
		// 先都選宅配再逐包換，確認換第二包也會更新按鈕。
		for ( const [ i, value ] of [ [ 0, home ], [ 1, home ], [ 0, methods[ 0 ] ], [ 1, methods[ 1 ] ] ] ) {
			if ( ! await rate( page, i, value ).isChecked() ) {
				await rate( page, i, value ).evaluate( ( e ) => e.click() );
				await settle( page );
			}
		}
		const need = methods.includes( cvs );
		const first = await look( page );
		await page.screenshot( { path: `${ out }/${ text }.png`, fullPage: true } );
		const ok = step( ( first.buttons > 0 ) === need && first.address === methods.includes( home ) && String( first.picked ) === String( methods ), need ? '有選門市按鈕，地址欄對' : '沒有選門市按鈕，地址欄還在', first );
		if ( ! need || ! ok ) {
			return;
		}
		await page.locator( BUTTON ).locator( 'visible=true' ).first().click();
		for ( let i = 0; i < 40 && ! map; i++ ) {
			await page.waitForTimeout( 250 );
		}
		const sent = decodeURIComponent( asked[ 0 ] || '' ).split( ':' )[ 0 ];
		if ( ! step( !! map && ( 'smilepay' === site.name || sent === cvs.split( ':' )[ 0 ] ), '按下去會開門市地圖，運送方式是超商那包', { map, asked, errors } ) ) {
			return;
		}
		await page.waitForTimeout( 500 );
		if ( 'ecpay' === site.name ) {
			await Promise.all( [ page.waitForURL( ( u ) => u.origin === base && ! u.search.includes( 'wc-api' ), { timeout: 40000 } ), page.evaluate( ( d ) => {
				const form = document.createElement( 'form' );
				form.method = 'POST';
				form.action = d.ServerReplyURL;
				Object.entries( { MerchantTradeNo: d.MerchantTradeNo, ExtraData: d.ExtraData, CVSStoreID: '123456', CVSStoreName: '測試門市', CVSAddress: '台北市一路 2 號' } ).forEach( ( [ k, v ] ) => form.append( Object.assign( document.createElement( 'input' ), { name: k, value: v } ) ) );
				document.body.append( form );
				form.submit();
			}, map.data ) ] );
		} else if ( 'smilepay' === site.name ) {
			const q = new URL( map.url ).searchParams;
			const back = [ ...q.values() ].find( ( v ) => v.includes( 'moksafowo_smilepay_shipping_emap' ) );
			await page.goto( `${ back }?${ new URLSearchParams( { storeid: '123456', storename: '測試門市', storeaddress: '台北市一路 2 號', tempvar: q.get( 'tempvar' ) || q.get( 'TempVar' ) || '' } ) }`, { waitUntil: 'load' } );
			await page.goto( site.checkout, { waitUntil: 'load' } ); // 速買配固定回到正式結帳頁，測試用的傳統結帳是另一頁。
		} else {
			await page.goto( `${ base }/?split_store=1` );
			await page.goto( site.checkout, { waitUntil: 'load' } );
		}
		await rate( page, 1, home ).waitFor( { state: 'attached', timeout: 40000 } );
		await settle( page );
		await page.waitForTimeout( 1500 );
		const back = await look( page );
		await page.screenshot( { path: `${ out }/${ text }-選好.png`, fullPage: true } );
		step( back.store && back.buttons > 0 && back.place && String( back.picked ) === String( methods ), '選好回來在超商那包看得到門市，兩包的運送方式沒變', back );
		if ( methods.includes( home ) ) {
			// 佈置放的縣市代碼不在下拉選單裡，像顧客一樣重選。
			const type = site.classic ? '#billing_' : '#shipping-';
			await page.locator( `${ type }state` ).selectOption( 'TAIPEI CITY', { force: true } );
			await settle( page );
			const district = page.locator( site.classic ? 'select#billing_city' : '#shipping-moksafowo-district' );
			if ( await district.count() ) {
				await district.selectOption( { value: await district.locator( 'option', { hasText: '信義區' } ).first().getAttribute( 'value' ) }, { force: true } );
				await settle( page );
			}
			const postcode = page.locator( `${ type }postcode` );
			if ( await postcode.isVisible() && ! await postcode.inputValue() ) {
				await postcode.fill( '110' );
			}
			await settle( page );
		}
		await page.locator( site.classic ? '#payment_method_cod' : 'input[value="cod"]' ).check( { force: true } );
		await settle( page );
		await page.locator( site.classic ? '#place_order' : '.wc-block-components-checkout-place-order-button' ).click();
		await page.waitForURL( /order-received/, { timeout: 45000 } ).catch( () => {} );
		const id = ( /order-received\/(\d+)/.exec( page.url() ) || [] )[ 1 ];
		const order = id ? Object.values( JSON.parse( execSync( `${ process.env.SHOW } ${ Number( id ) }`, { encoding: 'utf8', stdio: [ 'ignore', 'pipe', 'ignore' ] } ).split( 'SPLITJSON' )[ 1 ] ) )[ 0 ] : null;
		if ( ! order ) {
			await page.screenshot( { path: `${ out }/${ text }-沒下成.png`, fullPage: true } );
		}
		step( !! order && order.store && String( order.methods ) === String( methods.map( ( m ) => m.split( ':' )[ 0 ] ) ) && methods.includes( home ) === ( '' !== order.shipping ), '能下單，訂單有門市和兩個運送方式', order || await page.locator( '.woocommerce-error, .wc-block-components-notice-banner, .wc-block-components-validation-error' ).allInnerTexts() );
		step( ! errors.length, '沒有 JS 錯誤', errors );
	} catch ( e ) {
		step( false, '中途停住', String( e.message ).slice( 0, 300 ) );
		await page.screenshot( { path: `${ out }/${ text }-停住.png`, fullPage: true } ).catch( () => {} );
	} finally {
		await context.close();
	}
}

( async () => {
	fs.mkdirSync( out, { recursive: true } );
	const views = [ [ '電腦', chromium, { viewport: { width: 1440, height: 900 } } ], [ 'iPhone', webkit, devices[ 'iPhone 15' ] ] ];
	const cases = [ [ '宅配＋超商', [ home, cvs ] ], [ '超商＋宅配', [ cvs, home ] ], [ '宅配＋宅配', [ home, home ] ], [ '超商＋超商', [ cvs, cvs ] ] ];
	await Promise.all( views.map( async ( [ who, engine, view ] ) => {
		const browser = await engine.launch();
		for ( let i = 0; i < cases.length; i += 2 ) {
			await Promise.all( cases.slice( i, i + 2 ).map( ( [ label, methods ] ) => flow( browser, view, who, label, methods ) ) );
		}
		await browser.close();
	} ) );
	process.exit( bad ? 1 : 0 );
} )();
