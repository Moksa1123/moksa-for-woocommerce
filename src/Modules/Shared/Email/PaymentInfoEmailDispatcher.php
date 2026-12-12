<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\Shared\Email;

use Moksafowo\Modules\Shared\Frontend\PaymentInfoBox;
use Moksafowo\Order\Meta\Keys;

defined( 'ABSPATH' ) || exit;

final class PaymentInfoEmailDispatcher {

	public static function maybe_dispatch( \WC_Order $order ): void {
		if ( empty( PaymentInfoBox::rows( $order ) ) ) {
			return;
		}
		if ( $order->get_meta( Keys::PAYMENT_INFO_EMAIL_SENT ) ) {
			return;
		}
		$order->update_meta_data( Keys::PAYMENT_INFO_EMAIL_SENT, '1' );
		$order->save();
		do_action( 'moksafowo_payment_info_email', $order->get_id() );
	}
}
