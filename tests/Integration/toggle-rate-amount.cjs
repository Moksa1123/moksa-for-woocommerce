/**
 * 區塊結帳連續切換運送方式後，畫面上的運費和總額要和最後選的那一種一致。
 * 先跑 cvs-store-button.php，再把兩種運送方式設成不同金額。NOJS=1 擋掉外掛的 JS 當對照。
 * node toggle-rate-amount.cjs '<CVSJSON>' <輪數> <webkit|chromium>
 */
const pw = require( process.env.PLAYWRIGHT || 'playwright' );
const site = JSON.parse( process.argv[ 2 ] );
const rounds = +process.argv[ 3 ];
const engine = process.argv[ 4 ] || 'chromium';
( async () => {
	const browser = await pw[ engine ].launch();
	const page = await ( await browser.newContext( { viewport: { width: 1920, height: 1080 } } ) ).newPage();
	if ( process.env.NOJS ) {
		await page.route( /plugins\/moksa-for-woocommerce\/.*\.js/, ( r ) => r.abort() );
	}
	// 回應時間隨機，才會出現先送後到。
	await page.route( /wc\/store\/v1/, async ( r ) => {
		await new Promise( ( ok ) => setTimeout( ok, Math.random() * 300 ) );
		await r.continue().catch( () => {} );
	} );
	await page.goto( `${ new URL( site.checkout ).origin }/?cvs_button=${ site.product }&store=${ site.cvs }` );
	await page.goto( site.checkout, { waitUntil: 'load' } );
	await page.waitForSelector( '.wc-block-components-shipping-rates-control input:checked', { timeout: 60000 } );
	await page.waitForTimeout( 2000 );
	const pick = ( v ) => page.evaluate( ( x ) => document.querySelector( `.wc-block-components-shipping-rates-control input[value="${ x }"]` )?.click(), v );
	const stat = { 宅配: 0, 超商: 0, 不一致: 0, 選到別種: 0, 一直載入中: 0, 最久毫秒: 0 };
	for ( let i = 0; i < rounds; i++ ) {
		const last = i % 2 ? site.cvs : site.home;
		const other = i % 2 ? site.home : site.cvs;
		for ( const v of [ last, other, last ] ) {
			await pick( v );
			await page.waitForTimeout( 60 );
		}
		await page.waitForTimeout( 500 );
		await page.waitForFunction( () => {
			const c = wp.data.select( 'wc/store/cart' );
			return ! c.isShippingRateBeingSelected() && ! c.isCustomerDataUpdating();
		}, null, { timeout: 30000 } );
		// 換運送方式時金額會先變成載入中的灰塊，等它回來再比。
		const start = Date.now();
		const back = await page.waitForFunction( () => document.querySelector( '.wc-block-components-totals-footer-item .wc-block-components-totals-item__value' )?.textContent.match( /\d/ ), null, { timeout: 8000 } ).then( () => true, () => false );
		stat[ '一直載入中' ] += back ? 0 : 1;
		stat[ '最久毫秒' ] = Math.max( stat[ '最久毫秒' ], Date.now() - start );
		if ( ! back ) {
			console.log( '   一直載入中 ' + JSON.stringify( await page.evaluate( () => {
				const c = wp.data.select( 'wc/store/cart' );
				const k = wp.data.select( 'wc/store/checkout' );
				return { selecting: c.isShippingRateBeingSelected(), customer: c.isCustomerDataUpdating(), calculating: k.isCalculating(), pending: c.hasPendingItemsOperations?.() };
			} ) ) );
			break;
		}
		await page.waitForTimeout( 300 );
		const s = await page.evaluate( () => {
			const num = ( e ) => e ? +e.textContent.replace( /[^\d]/g, '' ) : null;
			const cart = wp.data.select( 'wc/store/cart' );
			const rate = cart.getShippingRates()[ 0 ].shipping_rates.find( ( r ) => r.selected );
			const shown = [ ...document.querySelectorAll( '.wc-block-components-totals-shipping .wc-block-components-totals-item__value, .wc-block-components-totals-shipping strong' ) ].map( num ).find( ( n ) => n );
			return {
				radio: document.querySelector( '.wc-block-components-shipping-rates-control input:checked' )?.value,
				rate: rate.rate_id,
				price: +rate.price,
				shown,
				total: num( document.querySelector( '.wc-block-components-totals-footer-item .wc-block-components-totals-item__value' ) ),
				items: +cart.getCartTotals().total_items,
			};
		} );
		stat[ s.rate === site.home ? '宅配' : '超商' ]++;
		stat[ '選到別種' ] += s.rate === last ? 0 : 1;
		if ( s.radio !== s.rate || s.shown !== s.price || s.total !== s.items + s.price ) {
			stat[ '不一致' ]++;
			console.log( '   不一致 ' + JSON.stringify( s ) );
		}
	}
	if ( process.env.SHOT ) {
		await page.screenshot( { path: process.env.SHOT, fullPage: true } );
	}
	await browser.close();
	console.log( `${ engine }${ process.env.NOJS ? '（擋掉外掛 JS）' : '' } ${ rounds } 次 ${ JSON.stringify( stat ) }` );
	process.exit( stat[ '不一致' ] || stat[ '一直載入中' ] ? 1 : 0 );
} )().catch( ( e ) => {
	console.log( engine, '中斷', String( e ).slice( 0, 400 ) );
	process.exit( 2 );
} );
