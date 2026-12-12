// 設定可能在 paymentMethodData 或舊的 `<id>_data`，兩種都讀：先新後舊。
const linepay_bundle = window.wc.wcSettings.getSetting( 'paymentMethodData', null );
const linepay_settings = ( linepay_bundle && linepay_bundle[ 'moksafowo-linepay' ] )
	|| window.wc.wcSettings.getSetting( 'moksafowo-linepay_data', {} );
const linepay_label = window.wp.htmlEntities.decodeEntities( linepay_settings.title )
	|| window.wp.i18n.__( 'LINE Pay', 'moksa-for-woocommerce' );

const linepay_content = () => {
	return window.wp.htmlEntities.decodeEntities( linepay_settings.description || '' );
};

const LINEPay_Options = {
	name: 'moksafowo-linepay',
	label: linepay_label,
	content: Object( window.wp.element.createElement )( linepay_content, null ),
	edit: Object( window.wp.element.createElement )( linepay_content, null ),
	canMakePayment: () => true,
	ariaLabel: linepay_label,
	supports: {
		features: linepay_settings.supports,
	},
};
window.wc.wcBlocksRegistry.registerPaymentMethod( LINEPay_Options );
