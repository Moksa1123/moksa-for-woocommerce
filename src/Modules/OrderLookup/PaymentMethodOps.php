<?php

declare( strict_types=1 );

namespace Moksafowo\Modules\OrderLookup;

defined( 'ABSPATH' ) || exit;

// 方式清單用反射讀各 SettingsTab 的 options，不寫死；display_mode = single 時個別開關不生效。
final class PaymentMethodOps {

	const CAP = 'manage_woocommerce';

	private static function providers(): array {
		return array(
			'ecpay'             => __( 'ECPay payments', 'moksa-for-woocommerce' ),
			'newebpay'          => __( 'NewebPay payments', 'moksa-for-woocommerce' ),
			'payuni'            => __( 'PAYUNi', 'moksa-for-woocommerce' ),
			'smilepay'          => __( 'SmilePay payments', 'moksa-for-woocommerce' ),
			'paynow'            => __( 'PayNow', 'moksa-for-woocommerce' ),
			'pchomepay'         => __( 'PChomePay', 'moksa-for-woocommerce' ),
			'shopline_payments' => __( 'Shopline Payments', 'moksa-for-woocommerce' ),
		);
	}

	private static function tab_class( string $provider ): string {
		$map = array(
			'ecpay'             => 'Moksafowo\\Modules\\Ecpay\\Settings\\SettingsTab',
			'newebpay'          => 'Moksafowo\\Modules\\Newebpay\\Settings\\SettingsTab',
			'payuni'            => 'Moksafowo\\Modules\\Payuni\\Settings\\SettingsTab',
			'smilepay'          => 'Moksafowo\\Modules\\Smilepay\\Settings\\SettingsTab',
			'paynow'            => 'Moksafowo\\Modules\\Paynow\\Settings\\SettingsTab',
			'pchomepay'         => 'Moksafowo\\Modules\\Pchomepay\\Settings\\SettingsTab',
			'shopline_payments' => 'Moksafowo\\Modules\\ShoplinePayments\\Settings\\SettingsTab',
		);
		return $map[ $provider ] ?? '';
	}

	private static function option_key( string $provider ): string {
		if ( 'shopline_payments' === $provider ) {
			return 'moksafowo_shopline_payments_payment_methods';
		}
		return 'moksafowo_' . $provider . '_enabled_methods';
	}

	private static function method_map( string $provider ): array {
		$class = self::tab_class( $provider );
		if ( '' === $class || ! class_exists( $class ) ) {
			return array();
		}
		try {
			$ref = new \ReflectionClass( $class );
			$obj = $ref->newInstanceWithoutConstructor();
		} catch ( \Throwable $e ) {
			return array();
		}

		$key = self::option_key( $provider );
		foreach ( array( 'get_settings', 'get_settings_for_payment_section' ) as $method ) {
			if ( ! method_exists( $obj, $method ) ) {
				continue;
			}
			try {
				$settings = $obj->{$method}();
			} catch ( \Throwable $e ) {
				continue;
			}
			foreach ( (array) $settings as $field ) {
				if ( is_array( $field ) && ( $field['id'] ?? '' ) === $key && ! empty( $field['options'] ) ) {
					return (array) $field['options'];
				}
			}
		}
		return array();
	}

	private static function enabled_ids( string $provider ): array {
		$val = get_option( self::option_key( $provider ), array() );
		return is_array( $val ) ? array_values( array_filter( array_map( 'strval', $val ) ) ) : array();
	}

	private static function norm( string $s ): string {
		$s = mb_strtolower( trim( $s ) );
		return str_replace( array( ' ', '　', '（', '）', '(', ')', '-', '_' ), '', $s );
	}

	// 本外掛只實作一種付款方式的金流：slug => [ label, method ]。
	private static function single_method_gateways(): array {
		return array(
			'tappay'  => array(
				'label'  => __( 'TapPay', 'moksa-for-woocommerce' ),
				'method' => __( 'Credit card', 'moksa-for-woocommerce' ),
			),
			'linepay' => array(
				'label'  => __( 'LINE Pay', 'moksa-for-woocommerce' ),
				'method' => __( 'LINE Pay', 'moksa-for-woocommerce' ),
			),
		);
	}

	// 先精確再前綴，不用子字串：「linepay」會誤中「shoplinepayments」。
	private static function match_gateway( string $input, array $map ): string {
		$ni = self::norm( trim( $input ) );
		if ( '' === $ni ) {
			return '';
		}
		foreach ( $map as $slug => $label ) {
			if ( self::norm( $slug ) === $ni || self::norm( $label ) === $ni ) {
				return $slug;
			}
		}
		foreach ( $map as $slug => $label ) {
			$ns = self::norm( $slug );
			$nl = self::norm( $label );
			if ( 0 === mb_strpos( $ns, $ni ) || 0 === mb_strpos( $nl, $ni ) || 0 === mb_strpos( $ni, $ns ) || 0 === mb_strpos( $ni, $nl ) ) {
				return $slug;
			}
		}
		return '';
	}

	private static function resolve_single( string $input ): ?array {
		$gw     = self::single_method_gateways();
		$labels = array_map( static fn( $v ) => $v['label'], $gw );
		$slug   = self::match_gateway( $input, $labels );
		if ( '' === $slug ) {
			return null;
		}
		return array(
			'slug'   => $slug,
			'label'  => $gw[ $slug ]['label'],
			'method' => $gw[ $slug ]['method'],
		);
	}

	private static function supported_list(): string {
		return implode( '、', array_values( self::providers() ) );
	}

	private static function resolve_provider( string $input ): string {
		$map = self::providers();
		$key = sanitize_key( trim( $input ) );
		if ( isset( $map[ $key ] ) ) {
			return $key;
		}
		return self::match_gateway( $input, $map );
	}

	private static function resolve_methods( array $names, array $map ): array {
		$matched   = array();
		$unmatched = array();
		foreach ( $names as $name ) {
			$n = self::norm( (string) $name );
			if ( '' === $n ) {
				continue;
			}
			$hit = '';
			foreach ( $map as $id => $label ) {
				$nl  = self::norm( $label );
				$nid = self::norm( $id );
				if ( $nl === $n || false !== mb_strpos( $nl, $n ) || false !== mb_strpos( $n, $nl ) || false !== mb_strpos( $nid, $n ) ) {
					$hit = $id;
					break;
				}
			}
			if ( '' !== $hit ) {
				$matched[ $hit ] = $map[ $hit ];
			} else {
				$unmatched[] = (string) $name;
			}
		}
		return array( $matched, $unmatched );
	}

	private static function names_arg( $raw ): array {
		if ( is_string( $raw ) ) {
			$raw = preg_split( '/[,，、]+/u', $raw ) ?: array();
		}
		return is_array( $raw ) ? $raw : array();
	}

	public static function list_methods( $input ): array {
		if ( ! current_user_can( self::CAP ) ) {
			return array( 'methods' => array() );
		}
		$raw      = is_array( $input ) && isset( $input['provider'] ) ? (string) $input['provider'] : '';
		$provider = self::resolve_provider( $raw );
		if ( '' === $provider ) {
			$single = self::resolve_single( $raw );
			if ( null !== $single ) {
				$on = 'yes' === get_option( 'moksafowo_' . $single['slug'] . '_enabled', 'no' );
				return array(
					'provider'     => $single['slug'],
					'display_mode' => 'single',
					'methods'      => array(
						array(
							'id'      => $single['slug'],
							'name'    => $single['method'],
							'enabled' => $on,
						),
					),
					/* translators: 1: gateway, 2: the only method */
					'note'         => sprintf( __( 'In this plugin %1$s offers only one payment method, “%2$s”, so there is nothing else to switch individually.', 'moksa-for-woocommerce' ), $single['label'], $single['method'] ),
				);
			}
			return array(
				'methods' => array(),
				'message' => __( 'That payment service could not be found.', 'moksa-for-woocommerce' ),
			);
		}
		$map     = self::method_map( $provider );
		$enabled = self::enabled_ids( $provider );
		$rows    = array();
		foreach ( $map as $id => $label ) {
			$rows[] = array(
				'id'      => $id,
				'name'    => $label,
				'enabled' => in_array( $id, $enabled, true ),
			);
		}
		return array(
			'provider'     => $provider,
			'display_mode' => (string) get_option( 'moksafowo_' . $provider . '_display_mode', 'multi' ),
			'methods'      => $rows,
		);
	}

	public static function toggle_prepare( $args ) {
		if ( ! current_user_can( self::CAP ) ) {
			return new \WP_Error( 'moksafowo_ai_cap', __( 'This action requires the Manage WooCommerce permission.', 'moksa-for-woocommerce' ) );
		}
		$raw      = is_array( $args ) && isset( $args['provider'] ) ? (string) $args['provider'] : '';
		$provider = self::resolve_provider( $raw );
		if ( '' === $provider ) {
			$single = self::resolve_single( $raw );
			if ( null !== $single ) {
				/* translators: 1: gateway, 2: the only method */
				return new \WP_Error( 'moksafowo_ai_single_method', sprintf( __( 'In this plugin %1$s offers only one payment method, “%2$s”, so there is nothing to switch individually. To turn it on or off entirely, use the channel switch.', 'moksa-for-woocommerce' ), $single['label'], $single['method'] ) );
			}
			/* translators: %s: supported gateway list */
			return new \WP_Error( 'moksafowo_ai_bad_provider', sprintf( __( 'That payment service could not be found. The ones with individual methods are: %s.', 'moksa-for-woocommerce' ), self::supported_list() ) );
		}
		$map = self::method_map( $provider );
		if ( empty( $map ) ) {
			return new \WP_Error( 'moksafowo_ai_no_methods', __( 'This payment service does not support settings for individual payment methods.', 'moksa-for-woocommerce' ) );
		}

		[ $matched, $unmatched ] = self::resolve_methods( self::names_arg( is_array( $args ) ? ( $args['methods'] ?? array() ) : array() ), $map );
		if ( empty( $matched ) ) {
			return new \WP_Error( 'moksafowo_ai_no_match', __( 'No matching payment method was found. Please check the name.', 'moksa-for-woocommerce' ) );
		}
		$enable = self::truthy( is_array( $args ) ? ( $args['enable'] ?? true ) : true );

		$plabel  = self::providers()[ $provider ];
		$labels  = implode( '、', array_values( $matched ) );
		$summary = sprintf(
			/* translators: 1: enable/disable, 2: provider, 3: method labels */
			__( '%1$s the %2$s payment methods: %3$s.', 'moksa-for-woocommerce' ),
			$enable ? __( 'Enable', 'moksa-for-woocommerce' ) : __( 'Disable', 'moksa-for-woocommerce' ),
			$plabel,
			$labels
		);
		if ( ! empty( $unmatched ) ) {
			$summary .= ' ' . sprintf(
				/* translators: %s: unmatched names */
				__( '(no match and skipped: %s)', 'moksa-for-woocommerce' ),
				implode( '、', $unmatched )
			);
		}
		if ( 'single' === get_option( 'moksafowo_' . $provider . '_display_mode', 'multi' ) ) {
			$summary .= ' ' . __( '⚠️ This payment service is currently shown as a single combined method, so switching individual methods has no effect. Switch it to list the methods separately first.', 'moksa-for-woocommerce' );
		}

		return array(
			'provider' => $provider,
			'ids'      => array_keys( $matched ),
			'enable'   => $enable,
			'summary'  => $summary,
		);
	}

	public static function toggle_apply( array $params ) {
		if ( ! current_user_can( self::CAP ) ) {
			return new \WP_Error( 'moksafowo_ai_cap', __( 'This action requires the Manage WooCommerce permission.', 'moksa-for-woocommerce' ) );
		}
		$provider = (string) ( $params['provider'] ?? '' );
		$ids      = is_array( $params['ids'] ?? null ) ? array_map( 'strval', $params['ids'] ) : array();
		$enable   = ! empty( $params['enable'] );
		$map      = self::method_map( $provider );
		if ( '' === $provider || empty( $map ) || empty( $ids ) ) {
			return new \WP_Error( 'moksafowo_ai_bad_input', __( 'The details are incomplete, so nothing was changed.', 'moksa-for-woocommerce' ) );
		}

		$current = self::enabled_ids( $provider );
		if ( $enable ) {
			$new = array_values( array_unique( array_merge( $current, $ids ) ) );
		} else {
			$new = array_values( array_diff( $current, $ids ) );
		}
		update_option( self::option_key( $provider ), $new );

		$labels = array();
		foreach ( $ids as $id ) {
			$labels[] = $map[ $id ] ?? $id;
		}
		return sprintf(
			/* translators: 1: enable/disable, 2: provider, 3: method labels */
			__( '✅ The %2$s payment methods are now %1$s: %3$s.', 'moksa-for-woocommerce' ),
			$enable ? __( 'enabled', 'moksa-for-woocommerce' ) : __( 'disabled', 'moksa-for-woocommerce' ),
			self::providers()[ $provider ] ?? $provider,
			implode( '、', $labels )
		);
	}

	private static function truthy( $v ): bool {
		if ( is_bool( $v ) ) {
			return $v;
		}
		$s = mb_strtolower( trim( (string) $v ) );
		return ! in_array( $s, array( '0', 'false', 'no', 'off', 'disable', 'disabled', '停用', '關', '關閉' ), true );
	}
}
