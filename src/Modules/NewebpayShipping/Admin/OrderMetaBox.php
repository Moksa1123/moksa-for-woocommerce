<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\NewebpayShipping\Admin;

use Moksafowo\Modules\Shared\Admin\CardRenderers;

defined( 'ABSPATH' ) || exit;

final class OrderMetaBox {

	public static function init(): void {
		CardRenderers::boot();
	}
}
