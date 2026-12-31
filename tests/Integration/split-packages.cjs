/**
 * 一張單兩個包裹，直接送結帳請求：一超商一宅配要能下單且地址留著，兩包都超商則不留地址。
 * node split-packages.cjs '<cvs-store-button.php 印出的 JSON>' <印訂單的指令，%d 換成訂單編號>
 */
const { execSync } = require( 'child_process' );
const cfg = JSON.parse( process.argv[ 2 ] );
const show = process.argv[ 3 ];
const base = new URL( cfg.checkout ).origin;
let fail = 0;

function client() {
	const jar = {};
	return async ( url, opt = {} ) => {
		const res = await fetch( url, { redirect: 'manual', ...opt, headers: { ...( opt.headers || {} ), Cookie: Object.entries( jar ).map( ( [ k, v ] ) => k + '=' + v ).join( '; ' ) } } );
		res.headers.getSetCookie().forEach( ( c ) => {
			const [ pair ] = c.split( ';' );
			jar[ pair.slice( 0, pair.indexOf( '=' ) ) ] = pair.slice( pair.indexOf( '=' ) + 1 );
		} );
		return res;
	};
}
const address = { first_name: '測', last_name: '試', country: 'TW', state: 'TAIPEI CITY', city: '中正區', postcode: '100', address_1: '一路 1 號', address_2: '', company: '', phone: '0912345678' };

async function block( req, methods ) {
	const api = base + '/wp-json/wc/store/v1/';
	let nonce = ( await req( api + 'cart' ) ).headers.get( 'nonce' );
	const post = async ( path, body ) => {
		const res = await req( api + path, { method: 'POST', headers: { 'Content-Type': 'application/json', Nonce: nonce }, body: JSON.stringify( body ) } );
		nonce = res.headers.get( 'nonce' ) || nonce;
		return res.json();
	};
	for ( let i = 0; i < methods.length; i++ ) {
		const cart = await post( 'cart/select-shipping-rate', { package_id: i, rate_id: methods[ i ] } );
		if ( cart.code ) {
			return cart;
		}
	}
	return post( 'checkout', { billing_address: { ...address, email: 'c@example.com' }, shipping_address: address, payment_method: 'cod', additional_fields: {} } );
}

async function classic( req, methods ) {
	const html = await ( await req( cfg.checkout ) ).text();
	const nonce = ( html.match( /name="woocommerce-process-checkout-nonce" value="([^"]+)"/ ) || [] )[ 1 ];
	const form = new URLSearchParams( { billing_email: 'c@example.com', payment_method: 'cod', 'woocommerce-process-checkout-nonce': nonce } );
	Object.entries( address ).forEach( ( [ k, v ] ) => form.set( 'billing_' + k, v ) );
	methods.forEach( ( m, i ) => form.set( `shipping_method[${ i }]`, m ) );
	// 顧客換運送方式時，結帳頁會先送這個請求更新購物工作階段。
	const security = ( html.match( /"update_order_review_nonce":"([^"]+)"/ ) || [] )[ 1 ];
	const review = new URLSearchParams( { security, payment_method: 'cod', country: 'TW', s_country: 'TW', post_data: form.toString() } );
	methods.forEach( ( m, i ) => review.set( `shipping_method[${ i }]`, m ) );
	await req( base + '/?wc-ajax=update_order_review', { method: 'POST', headers: { 'Content-Type': 'application/x-www-form-urlencoded' }, body: review.toString() } );
	const res = await ( await req( base + '/?wc-ajax=checkout', { method: 'POST', headers: { 'Content-Type': 'application/x-www-form-urlencoded' }, body: form.toString() } ) ).json();
	return 'success' === res.result ? res : { message: String( res.messages || res.result ).replace( /<[^>]+>|\s+/g, ' ' ).trim() };
}

( async () => {
	const cases = [ [ '超商＋宅配', [ cfg.cvs, cfg.home ], true ], [ '宅配＋超商', [ cfg.home, cfg.cvs ], true ], [ '超商＋超商', [ cfg.cvs, cfg.cvs ], false ], [ '宅配＋宅配', [ cfg.home, cfg.home ], true ] ];
	const results = await Promise.all( cases.map( async ( [ , methods ] ) => {
		const req = client();
		await req( `${ base }/?cvs_button=${ cfg.product }&store=${ encodeURIComponent( cfg.cvs ) }` );
		return ( cfg.classic ? classic : block )( req, methods );
	} ) );
	const ids = results.map( ( r ) => r.order_id ).filter( Boolean );
	const out = ids.length ? execSync( show.replace( '%d', ids.join( ' ' ) ), { encoding: 'utf8', stdio: [ 'ignore', 'pipe', 'ignore' ] } ) : 'SPLITJSON{}';
	const orders = JSON.parse( out.split( 'SPLITJSON' )[ 1 ] );
	cases.forEach( ( [ label, , keep ], i ) => {
		const res = results[ i ];
		const order = orders[ res.order_id ];
		// 超商不在第一個包裹時，有的物流選不了門市：擋下來可以，不能下出沒有門市的訂單。
		const blocked = ! order && label.endsWith( '＋超商' ) && label.startsWith( '宅配' ) && /門市/.test( res.message || '' );
		const pass = blocked || ( order && 2 === order.methods.length && keep === ( '' !== order.shipping ) && label.includes( '超商' ) === order.store );
		fail += pass ? 0 : 1;
		console.log( ( pass ? 'OK  ' : 'NG  ' ) + ( cfg.classic ? '傳統' : '區塊' ) + ' ' + label + ' ' + JSON.stringify( order || res.message || res ) );
	} );
	process.exit( fail ? 1 : 0 );
} )();
