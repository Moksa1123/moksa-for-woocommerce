<?php
declare( strict_types=1 );

namespace Moksafowo\Modules\Ktj\Local;

use Moksafowo\Modules\Ktj\Api\Client;
use Moksafowo\Modules\Ktj\Module;
use Moksafowo\Modules\Ktj\Shipment;
use Moksafowo\Modules\Ktj\Support\Bln;
use Moksafowo\Modules\Ktj\Support\Range;
use Moksafowo\Modules\Shared\FreshOrder;
use Moksafowo\Modules\Shared\Lock;
use Moksafowo\Order\Meta\Keys;

defined( 'ABSPATH' ) || exit;

/**
 * 本站開單的後台動作：建立託運單、修改、作廢、取地址標籤。
 *
 * 嘉里大榮沒有作廢 API：作廢只在本站標記，那個號碼不會再發給別張訂單。
 */
final class Actions {

	public const NONCE_ACTION = 'moksafowo_ktj_local';
	private const CAPABILITY  = 'edit_shop_orders';
	private const TRIES       = 3;

	/** 批次列印：每次呼叫幾筆、一次最多選幾張訂單（太多會逾時）。 */
	private const BATCH = [
		'a4'     => [
			'chunk' => Client::LABEL_A4_MAX,
			'max'   => 30,
		],
		'10x10'  => [
			'chunk' => 1,
			'max'   => 8,
		],
		'detail' => [
			'chunk' => Client::DETAIL_MAX,
			'max'   => Client::DETAIL_MAX,
		],
	];

	public static function init(): void {
		add_action( 'wp_ajax_moksafowo_ktj_create', [ __CLASS__, 'ajax_create' ] );
		add_action( 'wp_ajax_moksafowo_ktj_update', [ __CLASS__, 'ajax_update' ] );
		add_action( 'wp_ajax_moksafowo_ktj_void', [ __CLASS__, 'ajax_void' ] );
		add_action( 'wp_ajax_moksafowo_ktj_label', [ __CLASS__, 'label' ] );
		add_action( 'wp_ajax_moksafowo_ktj_return', [ __CLASS__, 'ajax_return' ] );
		add_action( 'wp_ajax_moksafowo_ktj_batch', [ __CLASS__, 'batch' ] );
		add_action( 'wp_ajax_moksafowo_ktj_register', [ __CLASS__, 'ajax_register' ] );
	}

	/**
	 * 常溫三方取件（退貨）：用區間裡的下一個常溫號碼，請司機到顧客的配送地址取回貨品送回商店。
	 */
	public static function ajax_return(): void {
		[ $order, $input ] = self::guard();
		$order             = self::lock_order( $order );
		if ( ! Shipment::has_active( $order ) ) {
			wp_send_json_error( [ 'message' => __( 'This order has no active Kerry TJ waybill.', 'moksa-for-woocommerce' ) ] );
		}
		if ( Bln::is_cold( (string) $order->get_meta( Keys::KTJ_TEMPERATURE ) ) ) {
			wp_send_json_error( [ 'message' => __( 'Kerry TJ only picks up ambient parcels for returns.', 'moksa-for-woocommerce' ) ] );
		}
		$customer = Waybill::receiver( $order );
		$store    = Waybill::sender();
		$check    = Waybill::pickup_compose( $customer, $store, self::placeholder( '1' ), $input['pieces'], $input['remark'] );
		if ( ! $check['ok'] ) {
			wp_send_json_error( [ 'message' => (string) $check['error'] ] );
		}

		$last_error = '';
		for ( $i = 0; $i < self::TRIES; $i++ ) {
			$bln = Range::take( '1' );
			if ( is_wp_error( $bln ) ) {
				wp_send_json_error( [ 'message' => $bln->get_error_message() ] );
			}
			$built = Waybill::pickup_compose( $customer, $store, $bln, $input['pieces'], $input['remark'] );
			$resp  = Client::pickup( (array) ( $built['row'] ?? [] ) );
			if ( $resp['ok'] ) {
				$returns   = $order->get_meta( Keys::KTJ_RETURNS );
				$returns   = is_array( $returns ) ? $returns : [];
				$returns[] = [
					'bln'          => $bln,
					'pieces'       => $input['pieces'],
					'requested_at' => gmdate( 'Y-m-d\TH:i:s\Z' ),
				];
				$order->update_meta_data( Keys::KTJ_RETURNS, $returns );
				$order->save();
				$order->add_order_note(
					sprintf(
						/* translators: %s: waybill number */
						__( 'Kerry TJ return pickup requested, waybill %s. The driver collects the parcel from the shipping address (requests after 12:00 are dispatched the next day).', 'moksa-for-woocommerce' ),
						$bln
					)
				);
				wp_send_json_success(
					[
						'message' => sprintf(
							/* translators: %s: waybill number */
							__( 'Return pickup requested, waybill %s.', 'moksa-for-woocommerce' ),
							$bln
						),
					]
				);
			}
			$last_error = (string) ( $resp['error'] ?? '' );
			if ( ! empty( $resp['uncertain'] ) ) {
				self::note_uncertain( $order, $bln, 'return', $input, (array) ( $built['row'] ?? [] ) );
				wp_send_json_error( [ 'message' => self::uncertain_message( $bln ) ] );
			}
			if ( empty( $resp['duplicate'] ) ) {
				break;
			}
		}
		wp_send_json_error(
			[
				'message' => sprintf(
					/* translators: %s: error from Kerry TJ */
					__( 'Kerry TJ did not accept the return pickup: %s', 'moksa-for-woocommerce' ),
					$last_error
				),
			]
		);
	}

	/**
	 * 訂單列表一次印多張：A4 標籤（每張 6 筆）、10x10 標籤（每張 1 筆）、託運明細表。
	 * 沒有本站有效託運單的訂單跳過並列出來；回傳一個或多個 PDF（base64）。
	 */
	public static function batch(): void {
		check_ajax_referer( self::NONCE_ACTION );
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_send_json_error( [ 'message' => __( 'You do not have permission to do this.', 'moksa-for-woocommerce' ) ] );
		}
		$raw  = isset( $_POST['order_ids'] ) ? sanitize_text_field( wp_unslash( $_POST['order_ids'] ) ) : '';
		$kind = isset( $_POST['kind'] ) ? sanitize_key( wp_unslash( $_POST['kind'] ) ) : '';
		$ids  = array_values( array_unique( array_filter( array_map( 'absint', explode( ',', $raw ) ) ) ) );
		$plan = self::BATCH[ $kind ] ?? null;
		if ( null === $plan || [] === $ids ) {
			wp_send_json_error( [ 'message' => __( 'Select the orders to print first.', 'moksa-for-woocommerce' ) ] );
		}
		if ( count( $ids ) > $plan['max'] ) {
			wp_send_json_error(
				[
					'message' => sprintf(
						/* translators: %d: maximum number of orders */
						__( 'Select at most %d orders at a time.', 'moksa-for-woocommerce' ),
						$plan['max']
					),
				]
			);
		}
		$rows    = [];
		$skipped = [];
		foreach ( $ids as $id ) {
			$order = wc_get_order( $id );
			$row   = $order instanceof \WC_Order ? self::label_payload( $order ) : null;
			if ( null === $row ) {
				$skipped[] = $order instanceof \WC_Order ? (string) $order->get_order_number() : (string) $id;
				continue;
			}
			$rows[ $id ] = $row;
		}
		if ( [] === $rows ) {
			wp_send_json_error( [ 'message' => __( 'None of the selected orders has an active waybill created on this site.', 'moksa-for-woocommerce' ) ] );
		}
		$files = [];
		foreach ( array_chunk( $rows, $plan['chunk'], true ) as $n => $chunk ) {
			$resp = 'detail' === $kind ? Client::detail( array_values( $chunk ) ) : Client::label( array_values( $chunk ), 'a4' === $kind );
			if ( ! $resp['ok'] ) {
				wp_send_json_error(
					[
						'message' => sprintf(
							/* translators: %s: error from Kerry TJ */
							__( 'Kerry TJ could not produce the PDF: %s', 'moksa-for-woocommerce' ),
							(string) ( $resp['error'] ?? '' )
						),
					]
				);
			}
			$files[] = [
				'pdf'      => base64_encode( (string) $resp['pdf'] ),
				'filename' => 'ktj-' . $kind . '-' . ( $n + 1 ) . '.pdf',
				'orders'   => implode( ', ', array_map( static fn( $oid ) => (string) wc_get_order( $oid )->get_order_number(), array_keys( $chunk ) ) ),
			];
		}
		wp_send_json_success(
			[
				'files'   => $files,
				'skipped' => $skipped,
			]
		);
	}

	public static function ajax_create(): void {
		[ $order, $input ] = self::guard();
		// 只有開單要選溫層；修改、作廢、退貨收件用不到，不能一起擋。
		if ( '' === $input['temperature'] ) {
			wp_send_json_error(
				[
					'message' => sprintf(
						/* translators: %s: product names */
						__( 'These items have no matching product (it was deleted, or the item was added by hand), so their temperature zone is unknown: %s. Choose the temperature before creating the waybill.', 'moksa-for-woocommerce' ),
						implode( ', ', \Moksafowo\Modules\Shipping\Temp\ProductTemp::unknown_items( $order ) )
					),
				]
			);
		}
		$order = self::lock_order( $order );
		if ( Shipment::has_active( $order ) ) {
			wp_send_json_error( [ 'message' => __( 'This order already has an active waybill. Void it first to create a new one.', 'moksa-for-woocommerce' ) ] );
		}

		// 先用假號碼檢查訂單資料，資料有缺就不浪費區間裡的號碼。
		$check = Waybill::build( $order, self::placeholder( $input['temperature'] ), $input );
		if ( ! $check['ok'] ) {
			wp_send_json_error( [ 'message' => (string) $check['error'] ] );
		}

		$last_error = '';
		for ( $i = 0; $i < self::TRIES; $i++ ) {
			$bln = Range::take( $input['temperature'] );
			if ( is_wp_error( $bln ) ) {
				wp_send_json_error( [ 'message' => $bln->get_error_message() ] );
			}
			$built = Waybill::build( $order, $bln, $input );
			$row   = (array) ( $built['row'] ?? [] );
			$resp  = Client::upload( $row );
			if ( $resp['ok'] ) {
				self::store_created( $order, $bln, $input, $row );
				wp_send_json_success(
					[
						'message'  => sprintf(
							/* translators: %s: waybill number */
							__( 'Waybill %s has been created.', 'moksa-for-woocommerce' ),
							$bln
						),
						'warnings' => (array) ( $built['warnings'] ?? [] ),
					]
				);
			}
			$last_error = (string) ( $resp['error'] ?? '' );
			if ( ! empty( $resp['uncertain'] ) ) {
				self::note_uncertain( $order, $bln, 'create', $input, $row );
				wp_send_json_error( [ 'message' => self::uncertain_message( $bln ) ] );
			}
			// 單號已經被用過（例如區間有一部分在別的系統開過）就換下一號；其他錯誤不重試。
			if ( empty( $resp['duplicate'] ) ) {
				break;
			}
		}
		wp_send_json_error(
			[
				'message' => sprintf(
					/* translators: %s: error from Kerry TJ */
					__( 'Kerry TJ did not accept the waybill: %s', 'moksa-for-woocommerce' ),
					$last_error
				),
			]
		);
	}

	public static function ajax_update(): void {
		[ $order, $input ] = self::guard();
		$order             = self::lock_order( $order );
		if ( ! self::is_local_active( $order ) ) {
			wp_send_json_error( [ 'message' => __( 'Only waybills created on this site can be changed here.', 'moksa-for-woocommerce' ) ] );
		}
		$input['temperature'] = (string) $order->get_meta( Keys::KTJ_TEMPERATURE );
		$bln                  = (string) $order->get_meta( Keys::KTJ_BLN );
		$built                = Waybill::build( $order, $bln, $input );
		if ( ! $built['ok'] ) {
			wp_send_json_error( [ 'message' => (string) $built['error'] ] );
		}
		$row     = (array) $built['row'];
		$payload = $order->get_meta( Keys::KTJ_PAYLOAD );
		// 出貨單號沿用開單時送出的，不重算。
		if ( is_array( $payload ) && '' !== (string) ( $payload['CON'] ?? '' ) ) {
			$row['CON'] = (string) $payload['CON'];
		}
		$resp = Client::update( $row );
		if ( ! $resp['ok'] ) {
			wp_send_json_error(
				[
					'message' => sprintf(
						/* translators: %s: error from Kerry TJ */
						__( 'Kerry TJ did not accept the change (it can only be changed before the driver picks the parcel up): %s', 'moksa-for-woocommerce' ),
						(string) ( $resp['error'] ?? '' )
					),
				]
			);
		}
		$order->update_meta_data( Keys::KTJ_PAYLOAD, $row );
		$order->update_meta_data( Keys::KTJ_PIECES, (string) $input['pieces'] );
		$order->update_meta_data( Keys::KTJ_SHIP_DATE, $input['ship_date'] );
		$order->save();
		$order->add_order_note(
			sprintf(
				/* translators: %s: waybill number */
				__( 'Kerry TJ waybill %s was updated with the current order details.', 'moksa-for-woocommerce' ),
				$bln
			)
		);
		wp_send_json_success(
			[
				'message'  => __( 'The waybill has been updated.', 'moksa-for-woocommerce' ),
				'warnings' => (array) ( $built['warnings'] ?? [] ),
			]
		);
	}

	public static function ajax_void(): void {
		[ $order ] = self::guard();
		$order     = self::lock_order( $order );
		if ( ! self::is_local_active( $order ) ) {
			wp_send_json_error( [ 'message' => __( 'Only waybills created on this site can be voided here.', 'moksa-for-woocommerce' ) ] );
		}
		if ( self::picked_up( $order ) ) {
			wp_send_json_error( [ 'message' => __( 'Kerry TJ already has this parcel (there is a delivery status), so the waybill cannot be voided here. Contact Kerry TJ if the parcel should not be delivered.', 'moksa-for-woocommerce' ) ] );
		}
		$bln = (string) $order->get_meta( Keys::KTJ_BLN );
		Shipment::void( $order, time() );
		$order->save();
		$order->add_order_note(
			sprintf(
				/* translators: %s: waybill number */
				__( 'Kerry TJ waybill %s was voided on this site. Kerry TJ has no void API: do not hand this parcel to the driver, and throw away its label. The number will not be used again.', 'moksa-for-woocommerce' ),
				$bln
			)
		);
		wp_send_json_success( [ 'message' => __( 'The waybill has been voided.', 'moksa-for-woocommerce' ) ] );
	}

	/**
	 * 地址標籤 PDF（10x10 一筆，A4 一張最多 6 筆）。PDF 用 base64 包在 JSON 裡回，瀏覽器端轉成檔案開啟。
	 */
	public static function label(): void {
		check_ajax_referer( self::NONCE_ACTION );
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_send_json_error( [ 'message' => __( 'You do not have permission to do this.', 'moksa-for-woocommerce' ) ] );
		}
		$raw = isset( $_POST['order_ids'] ) ? sanitize_text_field( wp_unslash( $_POST['order_ids'] ) ) : '';
		$a4  = isset( $_POST['size'] ) && 'a4' === sanitize_key( wp_unslash( $_POST['size'] ) );
		$ids = array_values( array_unique( array_filter( array_map( 'absint', explode( ',', $raw ) ) ) ) );
		$max = $a4 ? Client::LABEL_A4_MAX : 1;
		if ( [] === $ids || count( $ids ) > $max ) {
			wp_send_json_error( [ 'message' => __( 'Choose one order for a 10x10 label, or up to 6 orders for an A4 sheet.', 'moksa-for-woocommerce' ) ] );
		}
		$rows = [];
		foreach ( $ids as $id ) {
			$order = wc_get_order( $id );
			$row   = $order instanceof \WC_Order ? self::label_payload( $order ) : null;
			if ( null === $row ) {
				wp_send_json_error( [ 'message' => __( 'Labels can only be printed for orders with an active waybill created on this site.', 'moksa-for-woocommerce' ) ] );
			}
			$rows[] = $row;
		}
		$resp = Client::label( $rows, $a4 );
		if ( ! $resp['ok'] ) {
			wp_send_json_error(
				[
					'message' => sprintf(
						/* translators: %s: error from Kerry TJ */
						__( 'Kerry TJ could not produce the label: %s', 'moksa-for-woocommerce' ),
						(string) ( $resp['error'] ?? '' )
					),
				]
			);
		}
		wp_send_json_success(
			[
				'pdf'      => base64_encode( (string) $resp['pdf'] ),
				'filename' => 'ktj-label-' . implode( '-', $ids ) . ( $a4 ? '-a4' : '' ) . '.pdf',
			]
		);
	}

	/**
	 * 標籤、明細表用的資料；不是本站開的有效託運單就回 null。
	 *
	 * @return array<string,string>|null
	 */
	private static function label_payload( \WC_Order $order ): ?array {
		if ( ! self::is_local_active( $order ) ) {
			return null;
		}
		$payload = $order->get_meta( Keys::KTJ_PAYLOAD );
		if ( ! is_array( $payload ) || [] === $payload ) {
			return null;
		}
		return Waybill::label_row( array_map( 'strval', $payload ) );
	}

	/**
	 * 嘉里大榮已有貨況、包裹還在路上或已送達：這時本站不能作廢。
	 * 已退回、已結案（結束且不是送達）的可以作廢，好重開一張寄出。
	 */
	public static function picked_up( \WC_Order $order ): bool {
		$tracking = $order->get_meta( Keys::KTJ_TRACKING );
		if ( ! is_array( $tracking ) || '' === (string) ( $tracking['status'] ?? '' ) ) {
			return false;
		}
		return empty( $tracking['final'] ) || ! empty( $tracking['delivered'] );
	}

	/**
	 * 同一張訂單同時只處理一個動作（兩個分頁同時按開單不會開出兩張）。鎖住後重新讀訂單。
	 * wp_send_json 會直接結束請求，所以鎖在請求結束時放開。
	 */
	private static function lock_order( \WC_Order $order ): \WC_Order {
		$name = 'moksafowo_lock_ktj_order_' . $order->get_id();
		if ( ! Lock::acquire( $name, 120 ) ) {
			wp_send_json_error( [ 'message' => __( 'This order is being processed in another window. Please wait a moment and reload the page.', 'moksa-for-woocommerce' ) ] );
		}
		register_shutdown_function( [ Lock::class, 'release' ], $name );
		return FreshOrder::get( $order );
	}

	/**
	 * 沒收到回應時，對方可能已經收下：把試過的號碼和送出的資料記在訂單上，確認後可以登記回訂單。
	 *
	 * @param \WC_Order                                                           $order 訂單。
	 * @param string                                                              $bln   託運單號。
	 * @param string                                                              $kind  create（開單）或 return（退貨取件）。
	 * @param array{temperature:string,pieces:int,remark:string,ship_date:string} $input 表單。
	 * @param array<string,mixed>                                                 $row   送出的資料。
	 */
	private static function note_uncertain( \WC_Order $order, string $bln, string $kind, array $input, array $row ): void {
		$list   = self::uncertain( $order );
		$list[] = [
			'bln'   => $bln,
			'kind'  => $kind,
			'at'    => gmdate( 'Y-m-d\TH:i:s\Z' ),
			'input' => $input,
			'row'   => $row,
		];
		$order->update_meta_data( Keys::KTJ_UNCERTAIN, array_slice( $list, -10 ) );
		$order->save();
		$order->add_order_note(
			sprintf(
				/* translators: %s: waybill number */
				__( 'Kerry TJ did not answer when waybill %s was sent. Check in the Kerry TJ system whether it was received before trying again.', 'moksa-for-woocommerce' ),
				$bln
			)
		);
	}

	/**
	 * 訂單上等確認的單號。
	 *
	 * @param \WC_Order $order 訂單。
	 * @return array<int,array{bln:string,kind:string,at:string,input:array<string,mixed>,row:array<string,mixed>}>
	 */
	public static function uncertain( \WC_Order $order ): array {
		$list = $order->get_meta( Keys::KTJ_UNCERTAIN );
		$out  = [];
		foreach ( is_array( $list ) ? $list : [] as $item ) {
			if ( is_array( $item ) && isset( $item['bln'], $item['kind'] ) && in_array( $item['kind'], [ 'create', 'return' ], true ) ) {
				$out[] = [
					'bln'   => (string) $item['bln'],
					'kind'  => (string) $item['kind'],
					'at'    => (string) ( $item['at'] ?? '' ),
					'input' => is_array( $item['input'] ?? null ) ? $item['input'] : [],
					'row'   => is_array( $item['row'] ?? null ) ? $item['row'] : [],
				];
			}
		}
		return $out;
	}

	/**
	 * 清掉等確認的單號：給了單號只清那一筆（退貨可能好幾筆都被收下）；沒給就清掉同一種全部（開單已經有有效託運單）。
	 *
	 * @param \WC_Order $order 訂單。
	 * @param string    $kind  create 或 return。
	 * @param string    $bln   只清這個單號；空白就清同一種全部。
	 */
	private static function clear_uncertain( \WC_Order $order, string $kind, string $bln = '' ): void {
		$left = array_values(
			array_filter(
				self::uncertain( $order ),
				static fn( array $u ): bool => $u['kind'] !== $kind || ( '' !== $bln && $u['bln'] !== $bln )
			)
		);
		if ( $left ) {
			$order->update_meta_data( Keys::KTJ_UNCERTAIN, $left );
		} else {
			$order->delete_meta_data( Keys::KTJ_UNCERTAIN );
		}
	}

	/**
	 * 店家在嘉里大榮系統確認逾時那次其實有收下，把那個號碼登記回訂單：開單就當作這張訂單的託運單，退貨就記進退貨取件。
	 * 只收訂單上記過的號碼，資料用當時送出的那份。
	 */
	public static function ajax_register(): void {
		check_ajax_referer( self::NONCE_ACTION );
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_send_json_error( [ 'message' => __( 'You do not have permission to do this.', 'moksa-for-woocommerce' ) ] );
		}
		if ( Module::MODE_LOCAL !== Module::mode() ) {
			wp_send_json_error( [ 'message' => __( 'Waybills are created by an external system on this store.', 'moksa-for-woocommerce' ) ] );
		}
		$order_id = isset( $_POST['order_id'] ) ? absint( wp_unslash( $_POST['order_id'] ) ) : 0;
		$bln      = isset( $_POST['bln'] ) ? (string) preg_replace( '/\D/', '', sanitize_text_field( wp_unslash( $_POST['bln'] ) ) ) : '';
		$order    = $order_id ? wc_get_order( $order_id ) : null;
		if ( ! $order instanceof \WC_Order ) {
			wp_send_json_error( [ 'message' => __( 'Order not found.', 'moksa-for-woocommerce' ) ] );
		}
		$order = self::lock_order( $order );
		$item  = null;
		foreach ( self::uncertain( $order ) as $u ) {
			if ( '' !== $bln && hash_equals( $u['bln'], $bln ) ) {
				$item = $u;
			}
		}
		if ( null === $item ) {
			wp_send_json_error( [ 'message' => __( 'This waybill number is not waiting for confirmation on this order.', 'moksa-for-woocommerce' ) ] );
		}

		if ( 'return' === $item['kind'] ) {
			$returns   = $order->get_meta( Keys::KTJ_RETURNS );
			$returns   = is_array( $returns ) ? $returns : [];
			$returns[] = [
				'bln'          => $bln,
				'pieces'       => absint( $item['input']['pieces'] ?? 1 ),
				'requested_at' => $item['at'],
			];
			$order->update_meta_data( Keys::KTJ_RETURNS, $returns );
			self::clear_uncertain( $order, 'return', $bln );
			$order->save();
			$order->add_order_note(
				sprintf(
					/* translators: %s: waybill number */
					__( 'Return pickup waybill %s was confirmed in the Kerry TJ system and registered to this order.', 'moksa-for-woocommerce' ),
					$bln
				)
			);
			wp_send_json_success( [ 'message' => __( 'Registered to this order.', 'moksa-for-woocommerce' ) ] );
		}

		if ( Shipment::has_active( $order ) ) {
			wp_send_json_error( [ 'message' => __( 'This order already has an active waybill. Void it first to register another one.', 'moksa-for-woocommerce' ) ] );
		}
		$input = $item['input'];
		self::store_created(
			$order,
			$bln,
			[
				'temperature' => Bln::is_temperature( (string) ( $input['temperature'] ?? '' ) ) ? (string) $input['temperature'] : Waybill::default_temperature( $order ),
				'pieces'      => max( 1, absint( $input['pieces'] ?? 1 ) ),
				'remark'      => sanitize_text_field( (string) ( $input['remark'] ?? '' ) ),
				'ship_date'   => (string) preg_replace( '/\D/', '', (string) ( $input['ship_date'] ?? '' ) ),
			],
			array_map( static fn( $v ): string => is_scalar( $v ) ? (string) $v : '', $item['row'] )
		);
		wp_send_json_success( [ 'message' => __( 'Registered to this order.', 'moksa-for-woocommerce' ) ] );
	}

	private static function uncertain_message( string $bln ): string {
		return sprintf(
			/* translators: %s: waybill number */
			__( 'Kerry TJ did not answer, so it is not known whether waybill %s was received. It has been noted on the order; check in the Kerry TJ system before trying again.', 'moksa-for-woocommerce' ),
			$bln
		);
	}

	public static function is_local_active( \WC_Order $order ): bool {
		return Shipment::has_active( $order ) && Shipment::SOURCE_LOCAL === (string) $order->get_meta( Keys::KTJ_SOURCE );
	}

	/**
	 * @param \WC_Order                                                           $order 訂單。
	 * @param string                                                              $bln   託運單號。
	 * @param array{temperature:string,pieces:int,remark:string,ship_date:string} $input 表單。
	 * @param array<string,string>                                                $row   送出的託運資料。
	 */
	private static function store_created( \WC_Order $order, string $bln, array $input, array $row ): void {
		$now = time();
		Shipment::apply(
			$order,
			[
				'action' => 'create',
				'data'   => [
					'bln'         => $bln,
					'temperature' => $input['temperature'],
					'created_at'  => gmdate( 'Y-m-d\TH:i:s\Z', $now ),
					'ship_date'   => $input['ship_date'],
					'con'         => (string) ( $row['CON'] ?? '' ),
					'pieces'      => $input['pieces'],
				],
			],
			Shipment::SOURCE_LOCAL,
			$now
		);
		$order->update_meta_data( Keys::KTJ_PAYLOAD, $row );
		self::clear_uncertain( $order, 'create' );
		$order->save();
		$order->add_order_note(
			sprintf(
				/* translators: 1: waybill number, 2: temperature */
				__( 'Kerry TJ waybill %1$s (%2$s) was created on this site.', 'moksa-for-woocommerce' ),
				$bln,
				Bln::temperature_label( $input['temperature'] )
			)
		);
	}

	/**
	 * nonce、權限、模式、訂單都對才往下；表單欄位在這裡一起讀進來。
	 *
	 * @return array{0:\WC_Order,1:array{temperature:string,pieces:int,remark:string,ship_date:string}}
	 */
	private static function guard(): array {
		check_ajax_referer( self::NONCE_ACTION );
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_send_json_error( [ 'message' => __( 'You do not have permission to do this.', 'moksa-for-woocommerce' ) ] );
		}
		if ( Module::MODE_LOCAL !== Module::mode() ) {
			wp_send_json_error( [ 'message' => __( 'Waybills are created by an external system on this store.', 'moksa-for-woocommerce' ) ] );
		}
		$order_id = isset( $_POST['order_id'] ) ? absint( wp_unslash( $_POST['order_id'] ) ) : 0;
		$order    = $order_id ? wc_get_order( $order_id ) : null;
		if ( ! $order instanceof \WC_Order ) {
			wp_send_json_error( [ 'message' => __( 'Order not found.', 'moksa-for-woocommerce' ) ] );
		}
		$temperature = isset( $_POST['temperature'] ) ? sanitize_key( wp_unslash( $_POST['temperature'] ) ) : '';
		if ( ! Bln::is_temperature( $temperature ) ) {
			$temperature = Waybill::default_temperature( $order );
		}
		$ship_date = isset( $_POST['ship_date'] ) ? (string) preg_replace( '/\D/', '', sanitize_text_field( wp_unslash( $_POST['ship_date'] ) ) ) : '';
		$input     = [
			'temperature' => $temperature,
			'pieces'      => isset( $_POST['pieces'] ) ? absint( wp_unslash( $_POST['pieces'] ) ) : 1,
			'remark'      => isset( $_POST['remark'] ) ? sanitize_text_field( wp_unslash( $_POST['remark'] ) ) : '',
			'ship_date'   => '' === $ship_date ? wp_date( 'Ymd' ) : $ship_date,
		];
		return [ $order, $input ];
	}

	private static function placeholder( string $temperature ): string {
		return Bln::is_cold( $temperature ) ? '0000000000' : '00000000000';
	}

	private function __construct() {}
}
