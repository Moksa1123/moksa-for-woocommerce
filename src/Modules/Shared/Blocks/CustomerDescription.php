<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\Shared\Blocks;

defined( 'ABSPATH' ) || exit;

/**
 * 店家沒填付款說明時，區塊結帳可以顯示哪些付款方式的內建說明。
 *
 * 內建說明原本是後台用的，有些寫的是店家要做的設定或申請。只有列在這裡的才給顧客看，
 * 新增的付款方式沒列進來就不顯示。
 */
final class CustomerDescription {

	private const SHOWN = [
		\Moksafowo\Modules\Ecpay\Gateways\ApplePay::class,
		\Moksafowo\Modules\Ecpay\Gateways\Atm::class,
		\Moksafowo\Modules\Ecpay\Gateways\Barcode::class,
		\Moksafowo\Modules\Ecpay\Gateways\Bnpl::class,
		\Moksafowo\Modules\Ecpay\Gateways\Credit::class,
		\Moksafowo\Modules\Ecpay\Gateways\CreditInstallment12::class,
		\Moksafowo\Modules\Ecpay\Gateways\CreditInstallment18::class,
		\Moksafowo\Modules\Ecpay\Gateways\CreditInstallment24::class,
		\Moksafowo\Modules\Ecpay\Gateways\CreditInstallment3::class,
		\Moksafowo\Modules\Ecpay\Gateways\CreditInstallment6::class,
		\Moksafowo\Modules\Ecpay\Gateways\Cvs::class,
		\Moksafowo\Modules\Ecpay\Gateways\Ipass::class,
		\Moksafowo\Modules\Ecpay\Gateways\Jkopay::class,
		\Moksafowo\Modules\Ecpay\Gateways\Twqr::class,
		\Moksafowo\Modules\Ecpay\Gateways\Unified::class,
		\Moksafowo\Modules\Ecpay\Gateways\Webatm::class,
		\Moksafowo\Modules\Ecpay\Gateways\Weixin::class,
		\Moksafowo\Modules\Newebpay\Gateways\Aftee::class,
		\Moksafowo\Modules\Newebpay\Gateways\Alipay::class,
		\Moksafowo\Modules\Newebpay\Gateways\ApplePay::class,
		\Moksafowo\Modules\Newebpay\Gateways\Atm::class,
		\Moksafowo\Modules\Newebpay\Gateways\Barcode::class,
		\Moksafowo\Modules\Newebpay\Gateways\Credit::class,
		\Moksafowo\Modules\Newebpay\Gateways\Cvs::class,
		\Moksafowo\Modules\Newebpay\Gateways\EsunWallet::class,
		\Moksafowo\Modules\Newebpay\Gateways\GooglePay::class,
		\Moksafowo\Modules\Newebpay\Gateways\LinePay::class,
		\Moksafowo\Modules\Newebpay\Gateways\SamsungPay::class,
		\Moksafowo\Modules\Newebpay\Gateways\TaiwanPay::class,
		\Moksafowo\Modules\Newebpay\Gateways\Twqr::class,
		\Moksafowo\Modules\Newebpay\Gateways\Unified::class,
		\Moksafowo\Modules\Newebpay\Gateways\UnionPay::class,
		\Moksafowo\Modules\Newebpay\Gateways\WeChatPay::class,
		\Moksafowo\Modules\Newebpay\Gateways\Webatm::class,
		\Moksafowo\Modules\Paynow\Gateways\Atm::class,
		\Moksafowo\Modules\Paynow\Gateways\Credit::class,
		\Moksafowo\Modules\Paynow\Gateways\CreditInstallment::class,
		\Moksafowo\Modules\Paynow\Gateways\Cvs::class,
		\Moksafowo\Modules\Paynow\Gateways\FamiPort::class,
		\Moksafowo\Modules\Paynow\Gateways\Ibon::class,
		\Moksafowo\Modules\Paynow\Gateways\Icash::class,
		\Moksafowo\Modules\Paynow\Gateways\Unionpay::class,
		\Moksafowo\Modules\Paynow\Gateways\Webatm::class,
		\Moksafowo\Modules\Payuni\Gateways\Aftee::class,
		\Moksafowo\Modules\Payuni\Gateways\ApplePay::class,
		\Moksafowo\Modules\Payuni\Gateways\Atm::class,
		\Moksafowo\Modules\Payuni\Gateways\Credit::class,
		\Moksafowo\Modules\Payuni\Gateways\CreditInstallment12::class,
		\Moksafowo\Modules\Payuni\Gateways\CreditInstallment18::class,
		\Moksafowo\Modules\Payuni\Gateways\CreditInstallment24::class,
		\Moksafowo\Modules\Payuni\Gateways\CreditInstallment3::class,
		\Moksafowo\Modules\Payuni\Gateways\CreditInstallment30::class,
		\Moksafowo\Modules\Payuni\Gateways\CreditInstallment6::class,
		\Moksafowo\Modules\Payuni\Gateways\CreditInstallment9::class,
		\Moksafowo\Modules\Payuni\Gateways\CreditRed::class,
		\Moksafowo\Modules\Payuni\Gateways\CreditUnionPay::class,
		\Moksafowo\Modules\Payuni\Gateways\Cvs::class,
		\Moksafowo\Modules\Payuni\Gateways\GooglePay::class,
		\Moksafowo\Modules\Payuni\Gateways\ICash::class,
		\Moksafowo\Modules\Payuni\Gateways\JKoPay::class,
		\Moksafowo\Modules\Payuni\Gateways\LinePay::class,
		\Moksafowo\Modules\Payuni\Gateways\SamsungPay::class,
		\Moksafowo\Modules\Pchomepay\Gateways\Atm::class,
		\Moksafowo\Modules\Pchomepay\Gateways\Barcode::class,
		\Moksafowo\Modules\Pchomepay\Gateways\Card::class,
		\Moksafowo\Modules\Pchomepay\Gateways\Cvs711::class,
		\Moksafowo\Modules\Pchomepay\Gateways\CvsFamily::class,
		\Moksafowo\Modules\Pchomepay\Gateways\CvsHilife::class,
		\Moksafowo\Modules\Pchomepay\Gateways\Pi::class,
		\Moksafowo\Modules\ShoplinePayments\Gateways\SessionGateway::class,
		\Moksafowo\Modules\Smilepay\Gateways\Atm::class,
		\Moksafowo\Modules\Smilepay\Gateways\Barcode::class,
		\Moksafowo\Modules\Smilepay\Gateways\Credit::class,
		\Moksafowo\Modules\Smilepay\Gateways\CreditInstallment::class,
		\Moksafowo\Modules\Smilepay\Gateways\FamiPort::class,
		\Moksafowo\Modules\Smilepay\Gateways\Ibon::class,
		\Moksafowo\Modules\Smilepay\Gateways\Unionpay::class,
		\Moksafowo\Modules\Tappay\Gateways\ApplePay::class,
		\Moksafowo\Modules\Tappay\Gateways\Credit::class,
		\Moksafowo\Modules\Tappay\Gateways\EasyWallet::class,
		\Moksafowo\Modules\Tappay\Gateways\GooglePay::class,
		\Moksafowo\Modules\Tappay\Gateways\IPassMoney::class,
		\Moksafowo\Modules\Tappay\Gateways\JkoPay::class,
		\Moksafowo\Modules\Tappay\Gateways\LinePay::class,
		\Moksafowo\Modules\Tappay\Gateways\PxPayPlus::class,
		\Moksafowo\Modules\Tappay\Gateways\SamsungPay::class,
	];

	public static function of( \WC_Payment_Gateway $gateway ): string {
		// 比對類別本身，不含子類別：子類別的說明可能是寫給店家看的。
		if ( ! in_array( get_class( $gateway ), self::SHOWN, true ) ) {
			return '';
		}
		// 說明裡寫了繳費天數，和店家的設定不同就不顯示。
		if ( method_exists( $gateway, 'description_matches_settings' ) && ! $gateway->description_matches_settings() ) {
			return '';
		}
		return (string) $gateway->method_description;
	}

	private function __construct() {}
}
