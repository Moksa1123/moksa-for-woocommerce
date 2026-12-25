<?php
declare( strict_types=1 );

namespace Moksafowo\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * 登記 hook 的地方有些直接寫字串，不讀類別常數（讀常數會載入整個類別檔）。
 * 這裡讀原始碼確認：常數值沒變，而且用字串的檔案真的寫著同一個字串（可能接在 wp_ajax_ 這類前綴後面）。
 */
final class HookNameLiteralTest extends TestCase {

	private const SRC = __DIR__ . '/../../src/';

	/**
	 * 常數所在檔、常數名、值、哪些檔用字串寫它。
	 *
	 * @return array<string,array{0:string,1:string,2:string,3:string[]}>
	 */
	public static function literals(): array {
		return [
			'cvs store editor providers' => [ 'Modules/Shipping/Admin/CvsStoreEditor.php', 'PROVIDERS_FILTER', 'moksafowo_cvs_store_editor_providers', [ 'Modules/EcpayShipping/Module.php', 'Modules/NewebpayShipping/Module.php' ] ],
			'paid order retry'           => [ 'Modules/Shared/Gateways/PaidOrder.php', 'RETRY_HOOK', 'moksafowo_paid_order_retry', [ 'Plugin.php' ] ],
			'refund invoice'             => [ 'Refund/InvoiceSync.php', 'HOOK', 'moksafowo_refund_invoice', [ 'Plugin.php' ] ],
			'refund list retry'          => [ 'Refund/PendingPage.php', 'RETRY_HOOK', 'moksafowo_refund_open_retry', [ 'Plugin.php' ] ],
			'refund token ajax'          => [ 'Refund/Guard.php', 'AJAX_TOKEN', 'moksafowo_refund_token', [ 'Plugin.php' ] ],
			'payment query ajax'         => [ 'Modules/Shared/Admin/PaymentQuery.php', 'ACTION', 'moksafowo_payment_query', [ 'Plugin.php' ] ],
			'ai hub page'                => [ 'Modules/AiAssistant/Admin/Hub.php', 'PAGE', 'moksafowo-ai', [ 'Plugin.php' ] ],
			'single country option'      => [ 'Modules/Address/SingleCountryDefault.php', 'OPTION', 'moksafowo_single_country_default', [ 'Plugin.php' ] ],
			'secret field type'          => [ 'Settings/SecretFields.php', 'TYPE', 'moksafowo_secret', [ 'Plugin.php' ] ],
			'vault unreadable'           => [ 'Crypto/Vault.php', 'UNREADABLE', 'moksafowo_vault_unreadable', [ 'Plugin.php' ] ],
			'option registry backfilled' => [ 'Settings/OptionRegistry.php', 'BACKFILLED', 'moksafowo_option_registry_backfilled', [ 'Plugin.php' ] ],
			'status reconcile hook'      => [ 'Modules/Shipping/Webhook/StatusReconciler.php', 'HOOK', 'moksafowo_shipping_reconcile_statuses', [ 'Modules/Shipping/Module.php' ] ],
			'broken cost list'           => [ 'Modules/Shipping/Admin/BrokenCostNotice.php', 'OPTION', 'moksafowo_shipping_broken_costs', [ 'Modules/Shipping/Module.php' ] ],
			'ecpay invoice auto invalid' => [ 'Modules/EcpayInvoice/Operations/AutoInvalid.php', 'HOOK', 'moksafowo_ecpay_invoice_auto_invalid', [ 'Modules/EcpayInvoice/Module.php' ] ],
			'admin order list phone'     => [ 'Modules/Address/AdminAddressDisplay.php', 'OPTION_PHONE', 'moksafowo_admin_order_list_phone', [ 'Modules/Address/TwAddress.php' ] ],
			'admin one line address'     => [ 'Modules/Address/AdminAddressDisplay.php', 'OPTION_ONE_LINE', 'moksafowo_admin_order_one_line_address', [ 'Modules/Address/TwAddress.php' ] ],
			'phone validate option'      => [ 'Modules/Address/PhoneRule.php', 'OPTION', 'moksafowo_tw_address_phone_validate', [ 'Modules/Address/TwAddress.php' ] ],
			'legacy reorder toggle'      => [ 'Modules/Address/FieldManager.php', 'LEGACY_TOGGLE', 'moksafowo_tw_address_reorder_fields', [ 'Modules/Address/TwAddress.php' ] ],
			'ai hub name'                => [ 'Modules/AiAssistant/Config.php', 'NAME', 'Moksa AI', [ 'Plugin.php' ] ],
			'ai hub capability'          => [ 'Modules/AiAssistant/Config.php', 'CAP', 'edit_shop_orders', [ 'Plugin.php' ] ],
			'hide downloads option'      => [ 'Settings/MyAccountMenu.php', 'HIDE_DOWNLOADS', 'moksafowo_myaccount_hide_downloads', [ 'Plugin.php' ] ],
			'cost scan version'          => [ 'Modules/Shipping/Admin/BrokenCostNotice.php', 'SCAN_VERSION', 'moksafowo_shipping_cost_scan_version', [ 'Modules/Shipping/Module.php' ] ],
		];
	}

	/**
	 * @dataProvider literals
	 * @param string   $file  常數所在檔。
	 * @param string   $name  常數名。
	 * @param string   $value 常數值。
	 * @param string[] $users 用字串寫它的檔。
	 */
	public function test_literal_matches_constant( string $file, string $name, string $value, array $users ): void {
		$src = (string) file_get_contents( self::SRC . $file );
		$this->assertSame( 1, preg_match( '/const\s+' . $name . '\s*=\s*\'([^\']*)\'/', $src, $m ), $file . ' 找不到 ' . $name );
		$this->assertSame( $value, $m[1], $file . '::' . $name . ' 的值變了，用字串的地方也要改' );
		foreach ( $users as $user ) {
			$this->assertStringContainsString( $value . "'", (string) file_get_contents( self::SRC . $user ), $user . ' 沒有用同一個字串' );
		}
	}
}
