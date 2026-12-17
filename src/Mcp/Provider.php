<?php

declare( strict_types=1 );

namespace Moksafowo\Mcp;

use Moksafowo\Modules\AiAssistant\Config;
use Moksafowo\Modules\OrderLookup\AddOrderNote;
use Moksafowo\Modules\OrderLookup\BatchUpdateOrderStatus;
use Moksafowo\Modules\OrderLookup\InvoiceOps;
use Moksafowo\Modules\OrderLookup\PrintShippingLabel;
use Moksafowo\Modules\OrderLookup\ResendPaymentEmail;
use Moksafowo\Modules\OrderLookup\ShipmentOps;
use Moksafowo\Modules\OrderLookup\UpdateOrderStatus;
use Moksafowo\Modules\Shared\Caps;
use Moksafowo\Modules\Shared\Lock;

defined( 'ABSPATH' ) || exit;

/**
 * 把本外掛登記到共用層 moksa-mcp：全站入口 /moksa/v1/mcp，舊網址 /moksa-for-woocommerce/v1/mcp 由共用層當別名。
 *
 * 破壞性工具只開放 OFFERED 這幾個，而且要站長逐一勾選；改商店設定的工具一律不給外部 AI。
 */
final class Provider {

	public const KEY           = 'moksa-for-woocommerce';
	public const TOOLS_OPTION  = 'moksafowo_mcp_destructive_tools';
	public const LIMIT_OPTION  = 'moksafowo_mcp_destructive_limit';
	public const DEFAULT_LIMIT = 20;

	/** 舊的「只預覽」開關；只用來判斷要不要顯示一次提示。 */
	public const LEGACY_PREVIEW_OPTION = 'moksafowo_ai_mcp_expose_destructive';
	public const NOTICE_OPTION         = 'moksafowo_mcp_preview_notice_done';

	private const PREFIX      = 'moksa-for-woocommerce/';
	private const TOOL_PREFIX = 'moksa-for-woocommerce-';

	/** 可以讓站長勾選開放給 MCP 的破壞性工具。不在清單裡的（改設定、改門市、刪物流單）永遠不開放。 */
	private const OFFERED = array(
		'update-order-status',
		'batch-update-order-status',
		'add-order-note',
		'resend-payment-email',
		'issue-invoice',
		'void-invoice',
		'issue-allowance',
		'create-shipment',
		'batch-create-shipment',
		'print-shipping-label',
	);

	/** 一次會動到多張訂單的工具：每次 apply 的筆數不能超過每小時上限。 */
	private const BATCH = array( 'batch-update-order-status', 'batch-create-shipment', 'print-shipping-label' );

	/** 每個帳號這個小時透過 MCP 改了幾張訂單（批次照張數算），後面接 user ID。 */
	private const UNITS_KEY = 'moksafowo_mcp_units_';

	/**
	 * moksa_mcp_providers 的回呼。
	 *
	 * @param mixed $providers 目前登記的 provider。
	 * @return array<string,array<string,mixed>>
	 */
	public static function register( $providers ): array {
		$providers = is_array( $providers ) ? $providers : array();
		$base      = array(
			'label'          => 'Moksa 電商工具',
			'version'        => MOKSAFOWO_VERSION,
			'ability_prefix' => self::PREFIX,
			'enabled'        => Server::enabled(),
		);
		// 每個 REST 請求都會問一次；沒開就不讀其他設定。
		if ( ! $base['enabled'] ) {
			$providers[ self::KEY ] = $base;
			return $providers;
		}
		$providers[ self::KEY ] = $base + array(
			'destructive_allow'    => self::allowed(),
			'capability'           => 'edit_shop_orders',
			'legacy_route'         => array( Server::NS, Server::ROUTE ),
			'destructive_handlers' => array( self::class, 'handlers' ),
			'destructive_limit'    => self::limit(),
			'resources'            => array( Catalog::class, 'resources' ),
			'read_resource'        => array( Catalog::class, 'read_data' ),
			'prompts'              => array( Catalog::class, 'prompts' ),
			'get_prompt'           => array( Catalog::class, 'prompt_text' ),
			// 註冊哪些 ability 只看開著的模組；tools/list 因此可以不載入 Abilities 就從快取回答。
			'signature'            => self::signature(),
		);
		return $providers;
	}

	/** 開著的模組加上 *_enabled 選項的世代；任何開關一變，快取就換掉。 */
	private static function signature(): string {
		$modules = \Moksafowo\Plugin::instance()->modules();
		$on      = array();
		foreach ( array_keys( $modules->all() ) as $slug ) {
			if ( $modules->is_enabled( $slug ) ) {
				$on[] = $slug;
			}
		}
		return implode( ',', $on ) . '|' . (string) get_option( Server::GEN_OPTION, '0' );
	}

	/**
	 * 共用層的訊息（拒絕原因、確認流程說明）沒有翻譯，由外掛用自己的 textdomain 提供。
	 * 只補還是英文預設值的鍵，別的外掛已經換過的就不蓋掉。
	 *
	 * @param mixed $strings 共用層的訊息表。
	 * @return mixed
	 */
	public static function strings( $strings ) {
		if ( ! is_array( $strings ) ) {
			return $strings;
		}
		$ours    = array(
			'noPermission'       => __( 'You do not have permission to do this.', 'moksa-for-woocommerce' ),
			'toolFailed'         => __( 'The tool failed to run. Please try again later.', 'moksa-for-woocommerce' ),
			'rateLimited'        => __( 'Too many requests. Please wait a minute and try again.', 'moksa-for-woocommerce' ),
			/* translators: %d: number of changes allowed per hour. */
			'destructiveLimited' => __( 'This account has reached its limit of %d changes per hour over MCP. Please try again later.', 'moksa-for-woocommerce' ),
			'tooLarge'           => __( 'The request is too large.', 'moksa-for-woocommerce' ),
			'notAllowed'         => __( 'This tool is not enabled for MCP on this site.', 'moksa-for-woocommerce' ),
			'notPrepared'        => __( 'The change could not be prepared.', 'moksa-for-woocommerce' ),
			'proposed'           => __( 'Nothing has been changed yet. Review the summary, then call moksa-apply with this token within 10 minutes to carry out the change.', 'moksa-for-woocommerce' ),
			'stale'              => __( 'That token has expired, has already been used, or belongs to someone else. Please propose the change again.', 'moksa-for-woocommerce' ),
			'applied'            => __( 'Done. The change has been made.', 'moksa-for-woocommerce' ),
			/* translators: %d: number of results included. */
			'truncated'          => __( 'Only the first %d results are included.', 'moksa-for-woocommerce' ),
			'applyTitle'         => __( 'Apply a proposed change', 'moksa-for-woocommerce' ),
			'applyDescription'   => __( 'Carry out a change that an earlier tool call proposed. Pass the token that call returned. A token works once, for the same user, within 10 minutes.', 'moksa-for-woocommerce' ),
			'applyToken'         => __( 'The token returned by the tool that proposed the change.', 'moksa-for-woocommerce' ),
			'privacyGroup'       => __( 'Moksa MCP activity', 'moksa-for-woocommerce' ),
		);
		$english = array(
			'noPermission'       => 'You do not have permission to do this.',
			'toolFailed'         => 'The tool failed to run. Please try again later.',
			'rateLimited'        => 'Too many requests. Please wait a minute and try again.',
			'destructiveLimited' => 'This account has reached its limit of %d changes per hour over MCP. Please try again later.',
			'tooLarge'           => 'The request is too large.',
			'notAllowed'         => 'This tool is not enabled for MCP on this site.',
			'notPrepared'        => 'The change could not be prepared.',
			'proposed'           => 'Nothing has been changed yet. Review the summary, then call moksa-apply with this token within 10 minutes to carry out the change.',
			'stale'              => 'That token has expired, has already been used, or belongs to someone else. Please propose the change again.',
			'applied'            => 'Done. The change has been made.',
			'truncated'          => 'Only the first %d results are included.',
			'applyTitle'         => 'Apply a proposed change',
			'applyDescription'   => 'Carry out a change that an earlier tool call proposed. Pass the token that call returned. A token works once, for the same user, within 10 minutes.',
			'applyToken'         => 'The token returned by the tool that proposed the change.',
			'privacyGroup'       => 'Moksa MCP activity',
		);
		foreach ( $ours as $key => $text ) {
			$current = $strings[ $key ] ?? null;
			// 共用層會拿它去 sprintf：譯文的 %d 數量要和原文一樣，也不能有別的 % 符號。
			if ( $current === $english[ $key ] && substr_count( $text, '%d' ) === substr_count( $english[ $key ], '%d' ) && false === strpos( str_replace( '%d', '', $text ), '%' ) ) {
				$strings[ $key ] = $text;
			}
		}
		return $strings;
	}

	/**
	 * 站長勾選、而且在 OFFERED 裡的破壞性 ability 名稱。
	 *
	 * @return array<int,string>
	 */
	public static function allowed(): array {
		$picked = get_option( self::TOOLS_OPTION, array() );
		if ( ! is_array( $picked ) ) {
			return array();
		}
		return array_values( array_intersect( array_map( 'strval', $picked ), self::offered_names() ) );
	}

	/** @return array<int,string> */
	private static function offered_names(): array {
		return array_map( static fn( string $s ): string => self::PREFIX . $s, self::OFFERED );
	}

	/** 每個帳號每小時最多改幾張訂單；只有明確存 0 才是不限，空白、負數、非數字都回到預設。 */
	public static function limit(): int {
		return self::sanitize_limit( get_option( self::LIMIT_OPTION, self::DEFAULT_LIMIT ) );
	}

	/**
	 * 上限欄位的值整理成非負整數。
	 *
	 * @param mixed $value 設定值。
	 */
	public static function sanitize_limit( $value ): int {
		if ( is_int( $value ) ) {
			return $value >= 0 ? $value : self::DEFAULT_LIMIT;
		}
		$value = is_string( $value ) ? trim( $value ) : '';
		return ( '' !== $value && ctype_digit( $value ) ) ? (int) $value : self::DEFAULT_LIMIT;
	}

	/**
	 * 開放給 MCP 的工具要用的權限，跟後台 AI 對話窗用同一個判斷。不在 OFFERED 裡的回空字串。
	 *
	 * @param string $name Ability 名稱。
	 */
	public static function capability_for( string $name ): string {
		if ( 0 !== strpos( $name, self::PREFIX ) ) {
			return '';
		}
		switch ( substr( $name, strlen( self::PREFIX ) ) ) {
			case 'update-order-status':
				return UpdateOrderStatus::CAP;
			case 'batch-update-order-status':
				return BatchUpdateOrderStatus::CAP;
			case 'add-order-note':
				return AddOrderNote::CAP;
			case 'resend-payment-email':
				return ResendPaymentEmail::CAP;
			case 'issue-invoice':
				return InvoiceOps::CAP;
			case 'void-invoice':
				return Caps::for( Caps::INVOICE_VOID );
			case 'issue-allowance':
				return Caps::for( Caps::INVOICE_ALLOWANCE );
			case 'create-shipment':
			case 'batch-create-shipment':
				return ShipmentOps::CAP;
			case 'print-shipping-label':
				return PrintShippingLabel::CAP;
		}
		return '';
	}

	/**
	 * 給共用層的 prepare／apply：只交出 OFFERED 的工具。
	 * 每小時上限照訂單張數算：批次 prepare 先擋張數，apply 前再看這個小時還剩幾張，成功才記帳。
	 * 共用層的上限只算 apply 次數，所以張數由這裡自己記。
	 *
	 * @return array<string,array{prepare:callable,apply:callable}>
	 */
	public static function handlers(): array {
		$all = Config::destructive_handlers();
		$out = array();
		foreach ( self::offered_names() as $name ) {
			if ( ! isset( $all[ $name ] ) ) {
				continue;
			}
			$pair            = $all[ $name ];
			$batch           = in_array( substr( $name, strlen( self::PREFIX ) ), self::BATCH, true );
			$prepare         = $pair['prepare'];
			$pair['prepare'] = static function ( $args ) use ( $prepare, $batch ) {
				if ( 0 === self::units_left() ) {
					return self::over_limit_error( 1, 0 );
				}
				$prepared = call_user_func( $prepare, $args );
				return $batch ? self::limit_batch( $prepared ) : $prepared;
			};
			$apply           = $pair['apply'];
			$pair['apply']   = static function ( $params ) use ( $apply ) {
				$units    = is_array( $params ) ? max( 1, (int) ( $params['units'] ?? 1 ) ) : 1;
				$reserved = self::reserve_units( $units );
				if ( is_wp_error( $reserved ) ) {
					return $reserved;
				}
				// 先扣張數再執行；回傳錯誤才退回。中途丟例外時前面幾張可能已經送出，所以不退。
				$result = call_user_func( $apply, $params );
				if ( $reserved && is_wp_error( $result ) ) {
					self::reserve_units( -$units );
				}
				return $result;
			};
			$out[ $name ]    = $pair;
		}
		return $out;
	}

	/**
	 * 批次的張數超過每小時上限、或超過這個小時剩下的張數，就不準備；units 記下實際張數。
	 *
	 * @param mixed $prepared prepare 的結果。
	 * @return mixed
	 */
	private static function limit_batch( $prepared ) {
		if ( ! is_array( $prepared ) ) {
			return $prepared;
		}
		$list = $prepared['orders'] ?? $prepared['order_ids'] ?? null;
		if ( ! is_array( $list ) ) {
			return $prepared;
		}
		$count = count( $list );
		$left  = self::units_left();
		if ( null !== $left && $count > $left ) {
			return self::over_limit_error( $count, $left );
		}
		$prepared['units'] = $count;
		return $prepared;
	}

	/**
	 * 張數超過上限的錯誤訊息。
	 *
	 * @param int $count 這次要處理的張數。
	 * @param int $left  這個小時還剩幾張。
	 */
	private static function over_limit_error( int $count, int $left ): \WP_Error {
		$limit = self::limit();
		if ( $count > $limit ) {
			return new \WP_Error(
				'moksafowo_mcp_batch_limit',
				sprintf(
					/* translators: 1: 這次要處理的訂單數 2: 每小時上限 */
					__( 'This would change %1$d orders, more than the %2$d changes allowed per hour over MCP. Send fewer orders at a time, or raise the limit in the Moksa AI settings.', 'moksa-for-woocommerce' ),
					$count,
					$limit
				)
			);
		}
		return new \WP_Error(
			'moksafowo_mcp_batch_limit',
			sprintf(
				/* translators: 1: 這次要處理的訂單數 2: 這個小時還能改的張數 3: 每小時上限 */
				__( 'This would change %1$d orders, but this account can change only %2$d more this hour over MCP (the limit is %3$d per hour). Try again later or send fewer orders.', 'moksa-for-woocommerce' ),
				$count,
				$left,
				$limit
			)
		);
	}

	/**
	 * 目前帳號這個小時還能改幾張；上限設 0（不限）時回 null。
	 */
	private static function units_left(): ?int {
		$limit = self::limit();
		if ( $limit <= 0 ) {
			return null;
		}
		return max( 0, $limit - self::units_used() );
	}

	/** 目前帳號這個小時已經改了幾張。 */
	private static function units_used(): int {
		$bucket = get_transient( self::UNITS_KEY . get_current_user_id() );
		if ( ! is_array( $bucket ) || time() - (int) ( $bucket['start'] ?? 0 ) >= HOUR_IN_SECONDS ) {
			return 0;
		}
		return (int) ( $bucket['n'] ?? 0 );
	}

	/**
	 * 在鎖裡檢查剩餘張數並先扣掉，同一帳號同時送出的 apply 不會都看到同一個剩餘。
	 * 負數是退回。回 true 表示有扣，false 表示不限所以沒記。
	 *
	 * @param int $units 張數。
	 * @return bool|\WP_Error
	 */
	private static function reserve_units( int $units ) {
		$user = get_current_user_id();
		if ( $user <= 0 || self::limit() <= 0 ) {
			return false;
		}
		$lock = self::UNITS_KEY . 'lock_' . $user;
		if ( ! Lock::acquire_wait( $lock, 30, 50, 100 ) ) {
			return new \WP_Error( 'moksafowo_mcp_busy', __( 'Another change from this account is still being counted. Please try again in a moment.', 'moksa-for-woocommerce' ) );
		}
		if ( $units > 0 ) {
			$left = max( 0, self::limit() - self::units_used() );
			if ( $units > $left ) {
				Lock::release( $lock );
				return self::over_limit_error( $units, $left );
			}
		}
		self::use_units( $user, $units );
		Lock::release( $lock );
		return true;
	}

	/**
	 * 記下這次改了幾張（負數是退回）。時間窗從這個小時第一次修改起算，不會每次往後延。
	 *
	 * @param int $user  帳號 ID。
	 * @param int $units 張數。
	 */
	private static function use_units( int $user, int $units ): void {
		$key    = self::UNITS_KEY . $user;
		$bucket = get_transient( $key );
		$now    = time();
		if ( ! is_array( $bucket ) || $now - (int) ( $bucket['start'] ?? 0 ) >= HOUR_IN_SECONDS ) {
			$bucket = array(
				'start' => $now,
				'n'     => 0,
			);
		}
		$bucket['n'] = max( 0, (int) $bucket['n'] + $units );
		set_transient( $key, $bucket, max( 1, HOUR_IN_SECONDS - ( $now - (int) $bucket['start'] ) ) );
	}

	/**
	 * 設定頁可以勾的工具：有 prepare／apply、也帶了權限的。名稱 => { label, capability }。
	 *
	 * @return array<string,array{label:string,capability:string}>
	 */
	public static function destructive_choices(): array {
		$out = array();
		if ( ! function_exists( 'wp_get_abilities' ) ) {
			return $out;
		}
		$handlers = self::handlers();
		foreach ( wp_get_abilities( array( 'namespace' => rtrim( self::PREFIX, '/' ) ) ) as $ability ) {
			if ( ! is_object( $ability ) || ! method_exists( $ability, 'get_name' ) ) {
				continue;
			}
			$name = (string) $ability->get_name();
			if ( ! isset( $handlers[ $name ] ) ) {
				continue;
			}
			$meta = (array) $ability->get_meta();
			$cap  = (string) ( $meta['mcp']['capability'] ?? '' );
			if ( empty( $meta['annotations']['destructive'] ) || '' === $cap ) {
				continue;
			}
			$out[ $name ] = array(
				'label'      => (string) $ability->get_label(),
				'capability' => $cap,
			);
		}
		ksort( $out );
		return $out;
	}

	/**
	 * 只留下可以勾的工具名稱。
	 *
	 * @param mixed $value 表單送來的值。
	 * @return array<int,string>
	 */
	public static function sanitize_tools( $value ): array {
		$picked = array_map( 'sanitize_text_field', array_filter( (array) $value, 'is_string' ) );
		return array_values( array_intersect( array_keys( self::destructive_choices() ), $picked ) );
	}

	/** 全站共用的 MCP 網址；共用層沒載入時是本外掛自己的舊網址。 */
	public static function endpoint_url(): string {
		return class_exists( '\Moksa\MCP\Server' ) ? \Moksa\MCP\Server::endpoint_url() : Server::endpoint_url();
	}

	/** 舊的「只預覽」開關開過、而且站長還沒看過提示。 */
	public static function needs_preview_notice(): bool {
		return 'yes' === get_option( self::LEGACY_PREVIEW_OPTION, 'no' ) && 'yes' !== get_option( self::NOTICE_OPTION, 'no' );
	}

	public static function dismiss_preview_notice(): void {
		update_option( self::NOTICE_OPTION, 'yes', false );
	}

	/**
	 * 最近透過 MCP 執行（或被擋下）的修改，給設定頁顯示。
	 *
	 * @param int $limit 筆數。
	 * @return array<int,array{time:string,user:string,tool:string,result:string}>
	 */
	public static function recent_changes( int $limit ): array {
		if ( ! class_exists( '\Moksa\MCP\Audit' ) ) {
			return array();
		}
		$labels = array(
			'applied'      => __( 'Carried out', 'moksa-for-woocommerce' ),
			'error'        => __( 'Failed', 'moksa-for-woocommerce' ),
			'exception'    => __( 'Failed', 'moksa-for-woocommerce' ),
			'denied'       => __( 'Refused: no permission', 'moksa-for-woocommerce' ),
			'rate_limited' => __( 'Refused: hourly limit reached', 'moksa-for-woocommerce' ),
			'stale'        => __( 'Refused: confirmation expired or already used', 'moksa-for-woocommerce' ),
			'not_allowed'  => __( 'Refused: tool not ticked', 'moksa-for-woocommerce' ),
		);
		$rows   = array();
		foreach ( \Moksa\MCP\Audit::recent( self::TOOL_PREFIX, array_keys( $labels ) ) as $entry ) {
			if ( empty( $entry['destr'] ) ) {
				continue;
			}
			$user   = get_userdata( (int) ( $entry['user'] ?? 0 ) );
			$rows[] = array(
				'time'   => get_date_from_gmt( (string) ( $entry['t'] ?? '' ), 'Y-m-d H:i' ),
				'user'   => $user ? (string) $user->user_login : '#' . (int) ( $entry['user'] ?? 0 ),
				'tool'   => (string) ( $entry['tool'] ?? '' ),
				'result' => $labels[ (string) ( $entry['outcome'] ?? '' ) ] ?? (string) ( $entry['outcome'] ?? '' ),
			);
			if ( count( $rows ) >= $limit ) {
				break;
			}
		}
		return $rows;
	}

	private function __construct() {}
}
