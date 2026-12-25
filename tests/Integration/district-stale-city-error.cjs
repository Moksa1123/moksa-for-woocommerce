/**
 * 區塊結帳：鄉鎮下拉取代城市欄之後，填好能下單、沒填好要擋而且看得到提示（只在本機測試站）。
 *   node district-stale-city-error.cjs <JSON 檔> <webkit|chromium> <desktop|mobile> [只跑哪幾種情況，逗號隔開]
 * JSON 檔：cvs-store-button.php 和 district-stale-city-error.php 印出的兩份合併。
 * 環境變數 PLAYWRIGHT：playwright 套件的位置。
 *
 * 城市欄先出現、後來才被鄉鎮下拉取代；看不到的城市錯誤要是留著，按「確認下單」只會捲回上面。時間先後看瀏覽器，WebKit 才容易碰到。
 */
const fs = require( 'fs' );
const playwright = require( process.env.PLAYWRIGHT || 'playwright' );

const site = JSON.parse( fs.readFileSync( process.argv[ 2 ], 'utf8' ) );
const engine = process.argv[ 3 ];
const device = process.argv[ 4 ];
const only = ( process.argv[ 5 ] || '' ).split( ',' ).filter( Boolean );
const base = new URL( site.checkout ).origin;
const RATE = '.wc-block-components-shipping-rates-control input[type="radio"]';
const PLACE = '.wc-block-components-checkout-place-order-button';
const view = 'mobile' === device ? { viewport: { width: 390, height: 844 }, isMobile: true, hasTouch: true } : { viewport: { width: 1440, height: 900 } };
let bad = 0;
const say = ( ok, text, more ) => {
	if ( ! ok ) {
		bad++;
	}
	console.log( `${ ok ? 'OK  ' : 'NG  ' }${ engine } ${ device } ${ text }${ ok || undefined === more ? '' : ' ' + JSON.stringify( more ).slice( 0, 500 ) }` );
};
const look = ( page ) => page.evaluate( () => {
	const errors = wp.data.select( 'wc/store/validation' ).getValidationErrors() || {};
	const seen = ( id ) => !! ( document.getElementById( id ) || {} ).offsetHeight;
	return {
		errors: Object.fromEntries( Object.entries( errors ).map( ( [ k, v ] ) => [ k, v.hidden ? '藏' : '顯示' ] ) ),
		shown: [ ...document.querySelectorAll( '.wc-block-components-validation-error, .wc-block-components-notice-banner.is-error' ) ].filter( ( e ) => e.offsetHeight ).map( ( e ) => e.innerText.trim() ),
		city: seen( 'shipping-city' ),
		district: seen( 'shipping-moksafowo-district' ),
	};
} );

( async () => {
	const browser = await playwright[ engine ].launch();
	const open = async ( product ) => {
		const page = await ( await browser.newContext( { ...view, locale: 'zh-TW' } ) ).newPage();
		page.setDefaultTimeout( 20000 );
		page.sent = 0;
		page.order = null;
		const isOrder = ( r ) => 'POST' === r.method() && /wc\/store\/v1\/checkout(\?|$)/.test( r.url() ) && ! /calc_totals/.test( r.url() ) && ! /^(PUT|PATCH)$/i.test( r.headers()[ 'x-http-method-override' ] || '' );
		page.on( 'request', ( r ) => { if ( isOrder( r ) ) { page.sent++; } } );
		page.on( 'response', async ( r ) => { if ( isOrder( r.request() ) ) { page.order = await r.json().catch( () => null ); } } );
		await page.goto( `${ base }/?add-to-cart=${ product || site.product }` );
		await enter( page, ! product );
		return page;
	};
	const enter = async ( page, ships = true ) => {
		await page.goto( site.checkout, { waitUntil: 'load' } );
		await page.waitForSelector( ships ? RATE + ':checked' : PLACE, { state: 'attached' } );
		await page.waitForTimeout( 2500 );
	};
	const pick = async ( page, rate ) => {
		await page.locator( `${ RATE }[value="${ rate }"]` ).click( { force: true } );
		await page.waitForSelector( `${ RATE }[value="${ rate }"]:checked`, { state: 'attached', timeout: 5000 } ); // React 可能慢一拍才更新。
		await page.waitForTimeout( 2000 );
	};
	const set = async ( page, id, value ) => {
		const field = page.locator( `[id="${ id }"]` );
		if ( 'SELECT' === await field.evaluate( ( e ) => e.tagName ) ) {
			await field.selectOption( { label: value } );
		} else {
			await field.fill( value );
			await field.blur();
		}
		await page.waitForTimeout( 400 );
	};
	const person = async ( page, group ) => {
		await set( page, `${ group }-first_name`, '試' );
		await set( page, `${ group }-last_name`, '測' );
		if ( await page.locator( `#${ group }-phone` ).count() ) {
			await set( page, `${ group }-phone`, '0912345678' );
		}
	};
	const taiwan = async ( page, group, district ) => {
		await person( page, group );
		await set( page, `${ group }-state`, '桃園市' );
		await page.waitForTimeout( 1200 );
		if ( district && ! await page.locator( `[id="${ group }-moksafowo-district"]` ).count() ) {
			await set( page, `${ group }-city`, district );
		} else if ( district ) {
			await set( page, `${ group }-moksafowo-district`, district );
			await page.waitForTimeout( 1200 );
		}
		await set( page, `${ group }-address_1`, '測試路 1 號' );
		if ( await page.locator( `#${ group }-postcode` ).count() && ! await page.locator( `#${ group }-postcode` ).inputValue() ) {
			await set( page, `${ group }-postcode`, '334' );
		}
	};
	const place = async ( page ) => {
		await page.locator( 'input[value="bacs"]' ).check( { force: true } );
		await page.waitForTimeout( 1500 );
		page.before = await look( page );
		await page.locator( PLACE ).click();
		await Promise.race( [ page.waitForURL( /order-received/, { timeout: 15000 } ).catch( () => {} ), page.waitForTimeout( 5000 ).then( () => page.sent ? new Promise( () => {} ) : null ) ] );
	};
	const through = async ( page, name, city, billing ) => {
		await place( page );
		const o = page.order || {};
		const got = [ null === city ? null : ( o.shipping_address || {} ).city, ( o.billing_address || {} ).city ];
		const ok = /order-received/.test( page.url() ) && got[ 0 ] === city && got[ 1 ] === ( billing || city );
		say( ok, `${ name }：下單成功，收件城市 ${ got[ 0 ] }、帳單城市 ${ got[ 1 ] }`, { 送出: page.sent, 按之前: page.before, 回應: o.message, 之後: ok ? '' : await look( page ).catch( () => page.url() ) } );
	};
	const stopped = async ( page, name, key ) => {
		await place( page );
		const s = await look( page ).catch( () => ( { errors: {}, shown: [], url: page.url() } ) );
		const inView = await page.evaluate( () => [ ...document.querySelectorAll( '.wc-block-components-validation-error' ) ].some( ( e ) => e.offsetHeight && e.getBoundingClientRect().top >= 0 && e.getBoundingClientRect().bottom <= innerHeight ) ).catch( () => false );
		say( 0 === page.sent && '顯示' === s.errors[ key ] && s.shown.length > 0 && inView, `${ name }：擋下，畫面上看得到提示「${ s.shown.join( '、' ) }」`, { 送出: page.sent, inView, ...s } );
	};
	const cases = {
		全新訪客: async ( p, n ) => { await pick( p, site.home ); await set( p, 'email', 'c@example.com' ); await taiwan( p, 'shipping', '八德區' ); await through( p, n, '八德區' ); },
		原本選超商: async ( p, n ) => { await pick( p, site.cvs ); await enter( p ); await pick( p, site.home ); await set( p, 'email', 'c@example.com' ); await taiwan( p, 'shipping', '八德區' ); await through( p, n, '八德區' ); },
		來回切換: async ( p, n ) => {
			for ( let i = 0; i < 3; i++ ) {
				await pick( p, site.cvs );
				await pick( p, site.home );
			}
			await set( p, 'email', 'c@example.com' );
			await taiwan( p, 'shipping', '八德區' );
			await pick( p, site.cvs );
			await pick( p, site.home );
			await through( p, n, '八德區' );
		},
		鄉鎮沒選: async ( p, n ) => { await pick( p, site.cvs ); await pick( p, site.home ); await set( p, 'email', 'c@example.com' ); await taiwan( p, 'shipping', '' ); await stopped( p, n, 'shipping_moksafowo/district' ); await set( p, 'shipping-moksafowo-district', '八德區' ); await p.waitForTimeout( 1500 ); await through( p, n + '後補選', '八德區' ); },
		郵局宅配: async ( p, n ) => { await pick( p, site.post ); await set( p, 'email', 'c@example.com' ); await taiwan( p, 'shipping', '八德區' ); await through( p, n, '八德區' ); },
		虛擬商品: async ( p, n ) => { await set( p, 'email', 'c@example.com' ); await taiwan( p, 'billing', '八德區' ); await through( p, n, null, '八德區' ); },
		勾掉又勾回: async ( p, n ) => {
			const same = p.locator( '.wc-block-checkout__use-address-for-billing input' );
			await same.uncheck( { force: true } );
			await p.waitForTimeout( 1500 );
			await same.check( { force: true } );
			await p.waitForTimeout( 1000 );
			await pick( p, site.home );
			await set( p, 'email', 'c@example.com' );
			await taiwan( p, 'shipping', '八德區' );
			await through( p, n, '八德區' );
		},
		超商換自取: async ( p, n ) => {
			await p.locator( '.wc-block-checkout__shipping-method-option' ).nth( 1 ).click();
			await p.waitForTimeout( 3000 );
			await set( p, 'email', 'c@example.com' );
			await taiwan( p, 'billing', '八德區' );
			await through( p, n, null, '八德區' );
		},
		超商下單: async ( p, n ) => {
			await p.goto( `${ base }/?cvs_button=${ site.product }&store=${ site.cvs }` );
			await enter( p );
			await pick( p, site.cvs );
			await place( p );
			say( /order-received/.test( p.url() ), `${ n }：帶著選好的門市下單成功`, { 送出: p.sent, 按之前: p.before, 回應: ( p.order || {} ).message } );
		},
		空白地址: async ( p, n ) => { await set( p, 'email', 'c@example.com' ); await pick( p, site.home ); await stopped( p, n, 'shipping_address_1' ); },
		縣市沒選: async ( p, n ) => {
			await pick( p, site.home );
			await set( p, 'email', 'c@example.com' );
			await person( p, 'shipping' );
			await set( p, 'shipping-address_1', '測試路 1 號' );
			await set( p, 'shipping-postcode', '334' );
			if ( await p.locator( '#shipping-city' ).isVisible() ) {
				await set( p, 'shipping-city', '八德區' );
			}
			await stopped( p, n, 'shipping_state' );
		},
		自取換回宅配: async ( p, n ) => {
			const tab = ( i ) => p.locator( '.wc-block-checkout__shipping-method-option' ).nth( i ).click();
			await tab( 1 );
			await p.waitForTimeout( 3000 );
			await tab( 0 );
			await p.waitForTimeout( 3000 );
			await pick( p, site.home );
			await set( p, 'email', 'c@example.com' );
			await stopped( p, n + '，空白地址', 'shipping_address_1' );
			await taiwan( p, 'shipping', '八德區' );
			await through( p, n, '八德區' );
		},
		帳單分開: async ( p, n ) => {
			await pick( p, site.home );
			await set( p, 'email', 'c@example.com' );
			await taiwan( p, 'shipping', '八德區' );
			await p.locator( '.wc-block-checkout__use-address-for-billing input' ).uncheck( { force: true } );
			await p.waitForTimeout( 1500 );
			const edit = p.locator( '#billing-fields .wc-block-components-address-card__edit' );
			if ( await edit.isVisible().catch( () => false ) ) {
				await edit.click();
				await p.waitForTimeout( 800 );
			}
			await person( p, 'billing' );
			await set( p, 'billing-state', '台北市' );
			await p.waitForTimeout( 1200 );
			await set( p, 'billing-address_1', '帳單路 2 號' );
			await stopped( p, n + '，帳單鄉鎮沒選', 'billing_moksafowo/district' );
			await set( p, 'billing-moksafowo-district', '信義區' );
			await p.waitForTimeout( 1500 );
			await through( p, n, '八德區', '信義區' );
		},
		國外地址: async ( p, n ) => {
			await pick( p, site.home ); // 選超商時沒有國家欄可以換。
			await set( p, 'email', 'c@example.com' );
			await p.locator( '#shipping-country' ).selectOption( 'SG' );
			await p.waitForTimeout( 2500 );
			await p.locator( '#shipping-country' ).selectOption( 'FR' );
			await p.waitForTimeout( 2500 );
			await person( p, 'shipping' );
			await set( p, 'shipping-address_1', '1 rue Test' );
			await set( p, 'shipping-postcode', '75001' );
			await stopped( p, n + '，城市沒填', 'shipping_city' );
			await set( p, 'shipping-city', 'Paris' );
			await through( p, n, 'Paris' );
		},
		選過鄉鎮才換國外: async ( p, n ) => {
			await pick( p, site.home );
			await set( p, 'email', 'c@example.com' );
			await taiwan( p, 'shipping', '八德區' );
			await p.locator( '#shipping-country' ).selectOption( 'FR' );
			await p.waitForTimeout( 2500 );
			await set( p, 'shipping-city', 'Paris' );
			await set( p, 'shipping-postcode', '75001' );
			await through( p, n, 'Paris' );
		},
		國外換回台灣: async ( p, n ) => {
			await pick( p, site.home );
			await p.locator( '#shipping-country' ).selectOption( 'FR' );
			await p.waitForTimeout( 2500 );
			await set( p, 'shipping-city', 'Paris' );
			await p.locator( '#shipping-country' ).selectOption( 'TW' );
			await p.waitForTimeout( 2500 );
			await pick( p, site.home );
			await set( p, 'email', 'c@example.com' );
			await taiwan( p, 'shipping', '八德區' );
			await through( p, n, '八德區' );
		},
	};
	const queue = Object.entries( cases ).filter( ( [ name ] ) => ( ! only.length || only.includes( name ) ) && ( '郵局宅配' !== name || site.post ) && [ '超商換自取', '自取換回宅配' ].includes( name ) === site.pickup );
	await Promise.all( [ 0, 1 ].map( async () => {
		while ( queue.length ) {
			const [ name, run ] = queue.shift();
			let page = null;
			try {
				page = await open( '虛擬商品' === name ? site.virtual : 0 );
				await run( page, name );
			} catch ( e ) {
				say( false, `${ name }：中途停住 ${ String( e.message ).split( '\n' ).slice( 0, 3 ).join( ' ' ) }` );
			}
			if ( page ) {
				await page.screenshot( { path: `${ process.argv[ 2 ] }-${ engine }-${ device }-${ name }.png` } ).catch( () => {} );
				await page.context().close();
			}
		}
	} ) );
	await browser.close();
	process.exit( bad ? 1 : 0 );
} )();
