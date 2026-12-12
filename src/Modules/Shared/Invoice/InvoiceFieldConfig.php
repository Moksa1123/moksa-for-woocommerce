<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\Shared\Invoice;

defined( 'ABSPATH' ) || exit;

final class InvoiceFieldConfig {

	public function __construct(
		public readonly string $provider_slug,
		public readonly string $option_prefix,
		public readonly string $member_label = '',
		public readonly mixed $carrier_api_validator = null,
	) {}
}
