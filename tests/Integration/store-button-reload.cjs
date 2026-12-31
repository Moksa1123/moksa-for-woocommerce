/**
 * 單一包裹、已選好門市後重新載入區塊結帳，選門市按鈕和門市都要在（每種 6 次）。
 *   PLAYWRIGHT=<套件位置> node store-button-reload.cjs <cvs-store-button.php 印出的 JSON 檔>
 */
const { chromium, webkit, devices } = require( process.env.PLAYWRIGHT );
const site = JSON.parse( require( 'fs' ).readFileSync( process.argv[ 2 ], 'utf8' ) );
const base = new URL( site.checkout ).origin;
( async () => { let bad = 0; await Promise.all( [ [ '電腦', chromium, {} ], [ 'iPhone', webkit, devices[ 'iPhone 15' ] ] ].map( async ( [ who, engine, view ] ) => {
	const b = await engine.launch(); const c = await b.newContext( view ); const p = await c.newPage(); let ok = 0; const log = [];
	await p.addInitScript( () => { window.seenLog = []; let last = null; setInterval( () => { const h = document.querySelector( '.moksafowo-cvs-store' ); const s = h ? 'on' : 'off'; if ( s !== last ) { last = s; window.seenLog.push( s + '@' + Math.round( performance.now() ) ); } }, 20 ); } );
	await p.goto( `${ base }/?cvs_button=${ site.product }&store=${ encodeURIComponent( site.cvs ) }` );
	await p.goto( site.checkout ); await p.locator( `input[value="${ site.cvs }"]` ).first().waitFor( { state: 'attached', timeout: 40000 } ); await p.waitForTimeout( 2500 );
	await p.locator( `input[value="${ site.cvs }"]` ).first().evaluate( ( e ) => e.click() ); await p.waitForTimeout( 3000 );
	for ( let i = 0; i < 6; i++ ) { await p.goto( site.checkout ); await p.locator( `input[value="${ site.cvs }"]` ).first().waitFor( { state: 'attached', timeout: 40000 } ); await p.waitForTimeout( 4000 );
		const r = await p.evaluate( () => [ !! document.querySelector( '.moksafowo-cvs-store button' ) && document.querySelector( '.moksafowo-cvs-store' ).innerText.includes( '測試門市' ), window.seenLog.join( ' ' ) ] ); ok += r[ 0 ] ? 1 : 0; log.push( r[ 1 ] ); }
	console.log( `${ site.name } 單一包裹重新載入 ${ who }：${ ok }/6 有按鈕`, log.join( ' ｜ ' ) ); bad += 6 - ok; await b.close();
} ) ); process.exit( bad ? 1 : 0 ); } )();
