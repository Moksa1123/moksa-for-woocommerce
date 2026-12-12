<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\Shared\Invoice;

use Moksafowo\Order\Meta\Keys;

defined( 'ABSPATH' ) || exit;

final class AdminIssueForm {

	// .moksafowo-inv-* 由 metabox JS 做條件顯示與收集。
	public static function render( \WC_Order $order, string $option_prefix ): void {
		$def_carrier = InvoiceChannels::default_carrier( $option_prefix );

		$cur_type    = (string) $order->get_meta( Keys::INVOICE_TYPE );
		$cur_carrier = (string) $order->get_meta( Keys::INVOICE_CARRIER_TYPE );
		$cur_cnum    = (string) $order->get_meta( Keys::INVOICE_CARRIER_NUM );
		$cur_ubn     = (string) $order->get_meta( Keys::INVOICE_BUYER_UBN );
		$cur_name    = (string) $order->get_meta( Keys::INVOICE_BUYER_NAME );
		$cur_donate  = (string) $order->get_meta( Keys::INVOICE_LOVE_CODE );

		$cur_type    = '' !== $cur_type ? $cur_type : 'b2c_carrier';
		$cur_carrier = '' !== $cur_carrier ? $cur_carrier : $def_carrier;

		$type_labels = [
			'b2c_carrier' => __( 'Individual (carrier)', 'moksa-for-woocommerce' ),
			'b2b'         => __( 'Company (tax ID)', 'moksa-for-woocommerce' ),
			'b2c_donate'  => __( 'Donation', 'moksa-for-woocommerce' ),
		];
		$type_opts   = [];
		foreach ( InvoiceChannels::enabled_types( $option_prefix ) as $t ) {
			$type_opts[ $t ] = $type_labels[ $t ];
		}
		if ( ! isset( $type_opts[ $cur_type ] ) ) {
			$cur_type = 'b2c_carrier';
		}

		$carrier_labels = [
			'member' => __( 'Member carrier', 'moksa-for-woocommerce' ),
			'mobile' => __( 'Mobile barcode', 'moksa-for-woocommerce' ),
			'cert'   => __( 'Citizen Digital Certificate', 'moksa-for-woocommerce' ),
			'paper'  => __( 'Paper', 'moksa-for-woocommerce' ),
		];
		$carrier_opts   = [];
		foreach ( InvoiceChannels::enabled_carriers( $option_prefix ) as $c ) {
			$carrier_opts[ $c ] = $carrier_labels[ $c ];
		}
		if ( ! isset( $carrier_opts[ $cur_carrier ] ) ) {
			$cur_carrier = $def_carrier;
		}

		// 伺服器端先算好初始顯示，避免重整時欄位閃現（FOUC）。
		$hide_carrier = ( 'b2c_carrier' === $cur_type ) ? '' : 'display:none;';
		$hide_cnum    = ( 'b2c_carrier' === $cur_type && in_array( $cur_carrier, [ 'mobile', 'cert' ], true ) ) ? '' : 'display:none;';
		$hide_b2b     = ( 'b2b' === $cur_type ) ? '' : 'display:none;';
		$hide_donate  = ( 'b2c_donate' === $cur_type ) ? '' : 'display:none;';
		$cnum_label   = __( 'Carrier number', 'moksa-for-woocommerce' );
		if ( 'b2c_carrier' === $cur_type && 'mobile' === $cur_carrier ) {
			$cnum_label = __( 'Mobile barcode (/ followed by 7 characters from 0-9, A-Z, ., + and -)', 'moksa-for-woocommerce' );
		} elseif ( 'b2c_carrier' === $cur_type && 'cert' === $cur_carrier ) {
			$cnum_label = __( 'Citizen Digital Certificate (2 uppercase letters followed by 14 digits)', 'moksa-for-woocommerce' );
		}

		// data-saved-* 是 meta 原值，JS 用來判斷有沒有未存的修改。
		echo '<div class="moksafowo-inv-issue-form"'
			. ' data-saved-type="' . esc_attr( (string) $order->get_meta( Keys::INVOICE_TYPE ) ) . '"'
			. ' data-saved-carrier="' . esc_attr( (string) $order->get_meta( Keys::INVOICE_CARRIER_TYPE ) ) . '"'
			. ' data-saved-cnum="' . esc_attr( $cur_cnum ) . '"'
			. ' data-saved-ubn="' . esc_attr( $cur_ubn ) . '"'
			. ' data-saved-name="' . esc_attr( $cur_name ) . '"'
			. ' data-saved-donate="' . esc_attr( $cur_donate ) . '">';

		echo '<p class="moksafowo-inv-row" style="margin:.2em 0;"><label><strong>' . esc_html__( 'Invoice type', 'moksa-for-woocommerce' ) . '</strong></label>';
		echo '<select class="moksafowo-inv-type" style="display:block;width:100%;">';
		foreach ( $type_opts as $v => $label ) {
			echo '<option value="' . esc_attr( $v ) . '"' . selected( $cur_type, $v, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select></p>';

		echo '<p class="moksafowo-inv-row moksafowo-inv-carrier" style="margin:.4em 0;' . esc_attr( $hide_carrier ) . '"><label>' . esc_html__( 'Carrier type', 'moksa-for-woocommerce' ) . '</label>';
		echo '<select class="moksafowo-inv-carrier-type" style="display:block;width:100%;">';
		foreach ( $carrier_opts as $v => $label ) {
			echo '<option value="' . esc_attr( $v ) . '"' . selected( $cur_carrier, $v, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select></p>';

		echo '<p class="moksafowo-inv-row moksafowo-inv-cnum" style="margin:.4em 0;' . esc_attr( $hide_cnum ) . '"><label class="moksafowo-inv-cnum-label">' . esc_html( $cnum_label ) . '</label>';
		echo '<input type="text" class="moksafowo-inv-carrier-num" style="display:block;width:100%;" value="' . esc_attr( $cur_cnum ) . '"></p>';

		echo '<p class="moksafowo-inv-row moksafowo-inv-ubn" style="margin:.4em 0;' . esc_attr( $hide_b2b ) . '"><label>' . esc_html__( 'Tax ID', 'moksa-for-woocommerce' ) . '</label>';
		echo '<input type="text" class="moksafowo-inv-buyer-ubn" style="display:block;width:100%;" maxlength="8" value="' . esc_attr( $cur_ubn ) . '"></p>';

		echo '<p class="moksafowo-inv-row moksafowo-inv-name" style="margin:.4em 0;' . esc_attr( $hide_b2b ) . '"><label>' . esc_html__( 'Company name', 'moksa-for-woocommerce' ) . '</label>';
		echo '<input type="text" class="moksafowo-inv-buyer-name" style="display:block;width:100%;" value="' . esc_attr( $cur_name ) . '"></p>';

		echo '<div class="moksafowo-inv-row moksafowo-inv-donate" style="margin:.4em 0;' . esc_attr( $hide_donate ) . '">';
		if ( InvoiceChannels::has_donate_orgs( $option_prefix ) ) {
			echo '<label style="display:block;">' . esc_html__( 'Charities', 'moksa-for-woocommerce' ) . '</label>';
			echo '<select class="moksafowo-inv-donate-org" style="display:block;width:100%;margin-bottom:.4em;">';
			foreach ( InvoiceChannels::donate_select_options( $option_prefix ) as $v => $label ) {
				echo '<option value="' . esc_attr( $v ) . '"' . selected( $cur_donate, $v, false ) . '>' . esc_html( $label ) . '</option>';
			}
			echo '</select>';
			echo '<label style="display:block;">' . esc_html__( 'Donation code', 'moksa-for-woocommerce' ) . '</label>';
			echo '<input type="text" class="moksafowo-inv-love-code" readonly style="display:block;width:100%;background:#f0f0f1;" value="' . esc_attr( $cur_donate ) . '">';
		} else {
			echo '<label style="display:block;">' . esc_html__( 'Donation code', 'moksa-for-woocommerce' ) . '</label>';
			echo '<input type="text" class="moksafowo-inv-love-code" style="display:block;width:100%;" value="' . esc_attr( $cur_donate ) . '" placeholder="' . esc_attr__( '3–7 digit love code', 'moksa-for-woocommerce' ) . '">';
		}
		echo '</div>';

		echo '</div>';
	}

	// 用 Ubn::is_valid 與結帳同一套 regex，不在 JS 重寫檢查碼。
	public static function validate( array $fields ): ?string {
		if ( ! isset( $fields['inv_type'] ) ) {
			return null;
		}
		$type = sanitize_text_field( (string) $fields['inv_type'] );
		if ( 'b2b' === $type ) {
			$ubn = isset( $fields['inv_ubn'] ) ? sanitize_text_field( (string) $fields['inv_ubn'] ) : '';
			if ( ! Ubn::is_valid( $ubn ) ) {
				return __( 'The tax ID format or check digit is not valid (it must be 8 digits with a valid check digit).', 'moksa-for-woocommerce' );
			}
		} elseif ( 'b2c_donate' === $type ) {
			$code = isset( $fields['inv_donate'] ) ? sanitize_text_field( (string) $fields['inv_donate'] ) : '';
			if ( ! preg_match( '/^([xX]\d{2,6}|\d{3,7})$/', $code ) ) {
				return __( 'Invalid love code (it must be 3 to 7 digits).', 'moksa-for-woocommerce' );
			}
		} elseif ( 'b2c_carrier' === $type ) {
			$carrier = isset( $fields['inv_carrier'] ) ? sanitize_text_field( (string) $fields['inv_carrier'] ) : '';
			$cnum    = isset( $fields['inv_carrier_num'] ) ? sanitize_text_field( (string) $fields['inv_carrier_num'] ) : '';
			if ( 'mobile' === $carrier && ! preg_match( '#^/[0-9A-Z+\-.]{7}$#', $cnum ) ) {
				return __( 'Invalid mobile barcode (it must start with / followed by 7 characters from 0-9, A-Z, ., + and -).', 'moksa-for-woocommerce' );
			}
			if ( 'cert' === $carrier && ! preg_match( '/^[A-Z]{2}\d{14}$/', $cnum ) ) {
				return __( 'Invalid Citizen Digital Certificate (it must be 2 uppercase letters followed by 14 digits).', 'moksa-for-woocommerce' );
			}
		}
		return null;
	}

	// 呼叫端須已驗 nonce 與權限。
	public static function save( \WC_Order $order, string $option_prefix, array $fields ): void {
		if ( ! isset( $fields['inv_type'] ) ) {
			return; // 送出時沒帶發票欄位：沿用結帳時存的 meta，不動
		}
		$enabled_types    = InvoiceChannels::enabled_types( $option_prefix );
		$enabled_carriers = InvoiceChannels::enabled_carriers( $option_prefix );

		$type = sanitize_text_field( (string) $fields['inv_type'] );
		if ( ! in_array( $type, $enabled_types, true ) ) {
			$type = 'b2c_carrier';
		}

		$carrier = isset( $fields['inv_carrier'] ) ? sanitize_text_field( (string) $fields['inv_carrier'] ) : '';
		$cnum    = isset( $fields['inv_carrier_num'] ) ? sanitize_text_field( (string) $fields['inv_carrier_num'] ) : '';
		$ubn     = isset( $fields['inv_ubn'] ) ? sanitize_text_field( (string) $fields['inv_ubn'] ) : '';
		$name    = isset( $fields['inv_name'] ) ? sanitize_text_field( (string) $fields['inv_name'] ) : '';
		$donate  = isset( $fields['inv_donate'] ) ? sanitize_text_field( (string) $fields['inv_donate'] ) : '';

		$order->update_meta_data( Keys::INVOICE_TYPE, $type );

		if ( 'b2b' === $type ) {
			$order->update_meta_data( Keys::INVOICE_BUYER_UBN, $ubn );
			$order->update_meta_data( Keys::INVOICE_BUYER_NAME, $name );
			$order->update_meta_data( Keys::INVOICE_CARRIER_TYPE, '' );
			$order->update_meta_data( Keys::INVOICE_CARRIER_NUM, '' );
			$order->update_meta_data( Keys::INVOICE_LOVE_CODE, '' );
		} elseif ( 'b2c_donate' === $type ) {
			$order->update_meta_data( Keys::INVOICE_LOVE_CODE, $donate );
			$order->update_meta_data( Keys::INVOICE_CARRIER_TYPE, '' );
			$order->update_meta_data( Keys::INVOICE_CARRIER_NUM, '' );
			$order->update_meta_data( Keys::INVOICE_BUYER_UBN, '' );
			$order->update_meta_data( Keys::INVOICE_BUYER_NAME, '' );
		} else { // b2c_carrier
			$carrier = in_array( $carrier, $enabled_carriers, true ) ? $carrier : InvoiceChannels::default_carrier( $option_prefix );
			$order->update_meta_data( Keys::INVOICE_CARRIER_TYPE, $carrier );
			$order->update_meta_data( Keys::INVOICE_CARRIER_NUM, ( 'mobile' === $carrier || 'cert' === $carrier ) ? $cnum : '' );
			$order->update_meta_data( Keys::INVOICE_BUYER_UBN, '' );
			$order->update_meta_data( Keys::INVOICE_BUYER_NAME, '' );
			$order->update_meta_data( Keys::INVOICE_LOVE_CODE, '' );
		}
		$order->save();
	}
}
