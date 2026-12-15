<?php
declare( strict_types=1 );

namespace Moksafowo\Support;

defined( 'ABSPATH' ) || exit;

/**
 * 依這次請求的情境決定要不要啟動某個類別，沒用到的類別檔就不會載入。
 *
 * 呼叫端傳 [類別::class, 'init'] 這種陣列：寫 ::class 不會載入類別，真的要啟動才會。
 */
final class RequestScope {

	/** 訂單後台畫面的 screen id 片段（含 HPOS、舊版文章表、訂閱）。 */
	private const ORDER_SCREENS = [ 'shop_order', 'wc-orders', 'shop_subscription' ];

	/**
	 * 前台、結帳、Store API、wc-api、AJAX 才用得到的類別：一般後台頁面不啟動。
	 *
	 * @param array{0:class-string,1:string} $init 啟動函式（不宣告 callable：PHP 檢查 callable 時就會載入類別）。
	 */
	public static function front( array $init ): void {
		if ( self::is_admin_page() ) {
			return;
		}
		$init();
	}

	/**
	 * 只有訂單後台畫面（含其 AJAX、admin-post 動作）用得到的類別：
	 * AJAX 與 admin-post 請求直接啟動；後台頁面等知道畫面後，是訂單畫面才啟動；前台不啟動。
	 *
	 * @param array{0:class-string,1:string} $init 啟動函式（不宣告 callable：PHP 檢查 callable 時就會載入類別）。
	 */
	public static function order_screen( array $init ): void {
		if ( wp_doing_ajax() || self::is_admin_post() ) {
			$init();
			return;
		}
		if ( ! self::is_admin_page() ) {
			return;
		}
		if ( did_action( 'current_screen' ) ) {
			if ( self::is_order_screen( get_current_screen() ) ) {
				$init();
			}
			return;
		}
		add_action(
			'current_screen',
			static function ( $screen ) use ( $init ): void {
				if ( self::is_order_screen( $screen ) ) {
					$init();
				}
			},
			0
		);
	}

	/**
	 * 後台頁面以外都啟動；後台頁面只在訂單畫面或指定畫面啟動。
	 * 用在結帳欄位這類前台、REST、排程、寄信都要用，但一般後台頁用不到的類別。
	 *
	 * @param string[]                        $extra_screens 訂單畫面以外也要啟動的 screen id 片段。
	 * @param array{0:class-string,1:string} $init          啟動方法（類別名、方法名）。
	 */
	public static function outside_admin_or_screens( array $extra_screens, array $init ): void {
		if ( ! self::is_admin_page() || self::is_admin_post() ) {
			$init();
			return;
		}
		$parts = array_merge( self::ORDER_SCREENS, $extra_screens );
		$run   = static function ( $screen ) use ( $parts, $init ): void {
			if ( self::screen_matches( $screen, $parts ) ) {
				$init();
			}
		};
		if ( did_action( 'current_screen' ) ) {
			$run( function_exists( 'get_current_screen' ) ? get_current_screen() : null );
			return;
		}
		add_action( 'current_screen', $run, 0 );
	}

	/**
	 * 結帳欄位這類類別（結帳、訂單資料、寄信都要用）：
	 * - 後台頁面：訂單畫面與 WC 設定（信件預覽）啟動；其他後台頁遇到下面的保險 hook（寄信、訂單狀態變更等）才啟動。
	 * - REST、Store API、AJAX、wc-ajax（傳統結帳）、wc-api（金流回呼）、排程、WP-CLI：一開始就啟動。
	 * - 一般前台頁面：主查詢跑完後，是結帳（含付款頁、感謝頁）、購物車（快速結帳要欄位定義）、我的帳號，或頁面內容有結帳／購物車區塊或短碼，
	 *   或裝了會把結帳放到別頁的外掛，才啟動；判斷函式不存在就照舊啟動。
	 * - 保險：同一個請求裡只要結帳表單、結帳或購物車區塊、訂單明細、寄信、訂單狀態變更、REST 出現，就先啟動。
	 * 商家可用 moksafowo_checkout_fields_everywhere filter 回 true，每個請求都一開始就啟動。
	 *
	 * @param array{0:class-string,1:string} $init 啟動方法（類別名、方法名）；同一個請求只會跑一次。
	 */
	public static function checkout_fields( array $init ): void {
		$once     = self::once( $init );
		$fallback = static function () use ( $once ): void {
			$once();
		};
		if ( self::is_admin_page() && ! self::is_admin_post() ) {
			$parts = array_merge( self::ORDER_SCREENS, [ 'wc-settings' ] );
			$run   = static function ( $screen ) use ( $parts, $once ): void {
				if ( self::screen_matches( $screen, $parts ) ) {
					$once();
				}
			};
			if ( did_action( 'current_screen' ) ) {
				$run( function_exists( 'get_current_screen' ) ? get_current_screen() : null );
			} else {
				add_action( 'current_screen', $run, 0 );
			}
			// 其他後台頁（排程動作手動執行、別的外掛批次改狀態）寄信或改訂單狀態時，信件也要有發票資訊；
			// 舊版信件預覽在 admin_init 處理，比 current_screen 早，也靠這組啟動。
			foreach ( self::CHECKOUT_FALLBACK_HOOKS as $hook ) {
				add_action( $hook, $fallback, 0, 0 );
			}
			return;
		}
		if ( ! self::is_front_page_request() || (bool) apply_filters( 'moksafowo_checkout_fields_everywhere', false ) ) {
			$once();
			return;
		}
		add_action(
			'wp',
			static function () use ( $once ): void {
				if ( self::page_may_have_checkout() ) {
					$once();
				}
			},
			0
		);
		foreach ( self::CHECKOUT_FALLBACK_HOOKS as $hook ) {
			add_action( $hook, $fallback, 0, 0 );
		}
		add_filter(
			'pre_render_block',
			static function ( $pre, $block ) use ( $once ) {
				if ( is_array( $block ) && in_array( (string) ( $block['blockName'] ?? '' ), [ 'woocommerce/checkout', 'woocommerce/cart' ], true ) ) {
					$once();
				}
				return $pre;
			},
			0,
			2
		);
	}

	/** 前台頁面上一出現就要先啟動結帳欄位的 hook（都在讀欄位、印訂單資料或寄信之前）。 */
	private const CHECKOUT_FALLBACK_HOOKS = [
		'rest_api_init',
		'woocommerce_checkout_init',
		'woocommerce_before_checkout_form',
		'woocommerce_checkout_process',
		'woocommerce_before_pay_action',
		'woocommerce_thankyou',
		'woocommerce_order_details_before_order_table',
		'woocommerce_email_before_order_table',
		'woocommerce_email_order_meta',
		'woocommerce_order_status_changed',
		'woocommerce_payment_complete',
		'woocommerce_new_order',
	];

	/**
	 * 包成同一個請求只跑一次的函式。
	 *
	 * @param array{0:class-string,1:string} $init 啟動方法。
	 * @return \Closure
	 */
	private static function once( array $init ): \Closure {
		return static function () use ( $init ): void {
			static $done = [];
			$key         = $init[0] . '::' . $init[1];
			if ( isset( $done[ $key ] ) ) {
				return;
			}
			$done[ $key ] = true;
			$init();
		};
	}

	/** 這次請求是不是一般前台頁面（不是 REST、AJAX、wc-ajax、wc-api、排程、CLI）。 */
	private static function is_front_page_request(): bool {
		if ( is_admin() || wp_doing_ajax() || wp_doing_cron() || ( defined( 'WP_CLI' ) && WP_CLI ) || defined( 'REST_REQUEST' ) || defined( 'XMLRPC_REQUEST' ) ) {
			return false;
		}
		// 只看參數在不在，不讀值。
		foreach ( [ 'rest_route', 'wc-ajax', 'wc-api' ] as $param ) {
			if ( filter_has_var( INPUT_GET, $param ) ) {
				return false;
			}
		}
		$uri = isset( $_SERVER['REQUEST_URI'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
		if ( str_contains( $uri, '/wc-api/' ) ) {
			return false;
		}
		if ( function_exists( 'WC' ) && WC()->is_rest_api_request() ) {
			return false;
		}
		return true;
	}

	/** 主查詢跑完後判斷這頁會不會有結帳或訂單資料；判斷不了就當作有。 */
	private static function page_may_have_checkout(): bool {
		if ( ! function_exists( 'is_checkout' ) || ! function_exists( 'is_account_page' ) ) {
			return true;
		}
		if ( is_checkout() || is_cart() || is_checkout_pay_page() || is_order_received_page() || is_account_page() || is_view_order_page() ) {
			return true;
		}
		$post = is_singular() ? get_post() : null;
		if ( $post instanceof \WP_Post && ( has_block( 'woocommerce/checkout', $post ) || has_block( 'woocommerce/cart', $post ) || has_shortcode( (string) $post->post_content, 'woocommerce_checkout' ) || has_shortcode( (string) $post->post_content, 'woocommerce_cart' ) ) ) {
			return true;
		}
		// 這些外掛會把結帳放到其他頁面（自訂結帳頁、側邊購物車結帳）。
		return class_exists( 'WFACP_Core', false ) || defined( 'CARTFLOWS_VER' ) || class_exists( 'FKCart\Plugin', false );
	}

	/**
	 * 只在某些後台畫面才登記的 hook（例如只在訂單畫面載入腳本的 admin_enqueue_scripts）：
	 * 等知道畫面後才登記，其他後台頁不會為了判斷畫面而載入類別。
	 *
	 * @param string[]                        $screen_parts screen id 含有其中任一段就算。
	 * @param string                          $hook         hook 名稱。
	 * @param array{0:class-string,1:string} $callback     回呼（類別名、方法名）。
	 * @param int                             $priority     priority。
	 * @param int                             $args         參數數。
	 */
	public static function screen_hook( array $screen_parts, string $hook, array $callback, int $priority = 10, int $args = 1 ): void {
		if ( ! self::is_admin_page() ) {
			return;
		}
		// 畫面已經決定（例如在 WC 建設定頁物件時才呼叫）就直接判斷。
		if ( did_action( 'current_screen' ) ) {
			if ( self::screen_matches( function_exists( 'get_current_screen' ) ? get_current_screen() : null, $screen_parts ) ) {
				add_filter( $hook, $callback, $priority, $args );
			}
			return;
		}
		add_action(
			'current_screen',
			static function ( $screen ) use ( $screen_parts, $hook, $callback, $priority, $args ): void {
				if ( self::screen_matches( $screen, $screen_parts ) ) {
					add_filter( $hook, $callback, $priority, $args );
				}
			},
			0
		);
	}

	/**
	 * 畫面 id 是否含有其中任一段。
	 *
	 * @param mixed    $screen WP_Screen 或 null。
	 * @param string[] $parts  screen id 片段。
	 */
	public static function screen_matches( $screen, array $parts ): bool {
		if ( ! $screen instanceof \WP_Screen ) {
			return false;
		}
		foreach ( $parts as $part ) {
			if ( str_contains( (string) $screen->id, $part ) ) {
				return true;
			}
		}
		return false;
	}

	/** 一般後台頁面（不含 AJAX）。 */
	public static function is_admin_page(): bool {
		return is_admin() && ! wp_doing_ajax();
	}

	/**
	 * 是不是訂單相關的後台畫面。
	 *
	 * @param mixed $screen WP_Screen 或 null。
	 */
	public static function is_order_screen( $screen ): bool {
		return self::screen_matches( $screen, self::ORDER_SCREENS );
	}

	/**
	 * 只在訂單畫面登記的 hook。
	 *
	 * @param string                          $hook     hook 名稱。
	 * @param array{0:class-string,1:string} $callback 回呼。
	 * @param int                             $priority priority。
	 * @param int                             $args     參數數。
	 */
	public static function order_screen_hook( string $hook, array $callback, int $priority = 10, int $args = 1 ): void {
		self::screen_hook( self::ORDER_SCREENS, $hook, $callback, $priority, $args );
	}

	private static function is_admin_post(): bool {
		global $pagenow;
		return is_admin() && 'admin-post.php' === $pagenow;
	}

	private function __construct() {}
}
