<?php

declare( strict_types=1 );

namespace Moksafowo\Modules\AiAssistant\Admin;

use Moksafowo\Mcp\Provider;
use Moksafowo\Modules\AiAssistant\Config;
use Moksafowo\Modules\CustomerService\Admin\Inbox;
use Moksafowo\Modules\CustomerService\Threads;
use Moksafowo\Modules\CustomerService\Module as CustomerServiceModule;

defined( 'ABSPATH' ) || exit;

/** Moksa AI 後台頁：設定、客服訊息兩個分頁；只在 AI 或客服模組啟用時出現在選單。 */
final class Hub {

	const PAGE = 'moksafowo-ai';
	const CAP  = Config::CAP;

	/** 逐一勾選 MCP 破壞性工具的欄位類型。 */
	const TOOLS_FIELD = 'moksafowo_mcp_tools';

	public static function enqueue_assets(): void {
		$screen = get_current_screen();
		if ( null === $screen || 'woocommerce_page_' . self::PAGE !== $screen->id ) {
			return;
		}
		// 跟電商工具各分頁共用同一組視覺。
		foreach ( array( 'settings-polish.css', 'settings-shell.css' ) as $file ) {
			$rel = 'assets/admin/' . $file;
			wp_enqueue_style(
				'moksafowo-' . str_replace( '.css', '', $file ),
				MOKSAFOWO_PLUGIN_URL . $rel,
				array(),
				file_exists( MOKSAFOWO_PLUGIN_DIR . $rel ) ? (string) filemtime( MOKSAFOWO_PLUGIN_DIR . $rel ) : MOKSAFOWO_VERSION
			);
		}
		$js = 'assets/admin/settings-polish.js';
		wp_enqueue_script(
			'moksafowo-settings-polish',
			MOKSAFOWO_PLUGIN_URL . $js,
			array(),
			file_exists( MOKSAFOWO_PLUGIN_DIR . $js ) ? (string) filemtime( MOKSAFOWO_PLUGIN_DIR . $js ) : MOKSAFOWO_VERSION,
			true
		);

		$rel = 'assets/admin/css/moksafowo-ai-hub.css';
		wp_enqueue_style(
			'moksafowo-ai-hub',
			MOKSAFOWO_PLUGIN_URL . $rel,
			array( 'moksafowo-settings-polish' ),
			file_exists( MOKSAFOWO_PLUGIN_DIR . $rel ) ? (string) filemtime( MOKSAFOWO_PLUGIN_DIR . $rel ) : MOKSAFOWO_VERSION
		);
	}

	/** 模組沒開時掛 null parent：頁面仍可路由（不會出現像權限錯誤的「頁面沒註冊」訊息），但不佔側邊欄。 */
	public static function menu(): void {
		$visible = \Moksafowo\Plugin::instance()->modules()->is_enabled( 'ai_assistant' )
			|| \Moksafowo\Plugin::instance()->modules()->is_enabled( 'customer_service' );

		if ( $visible ) {
			\Moksafowo\Modules\CustomerService\ThreadPosts::boot();
		}
		$unread = $visible ? Threads::count_unread() : 0;
		$label  = Config::NAME;
		if ( $unread > 0 ) {
			$label .= ' <span class="awaiting-mod">' . esc_html( (string) $unread ) . '</span>';
		}
		add_submenu_page(
			$visible ? 'woocommerce' : null,
			Config::NAME,
			$label,
			self::CAP,
			self::PAGE,
			array( self::class, 'render' )
		);
	}

	private static function render_disabled_notice(): void {
		$url = admin_url( 'admin.php?page=wc-settings&tab=' . \Moksafowo\Settings\SettingsTab::TAB_ID );
		echo '<div class="wrap woocommerce"><h1>' . esc_html( Config::NAME ) . '</h1>';
		echo '<div class="notice notice-info"><p>';
		echo esc_html__( 'Moksa AI and Storefront support are both switched off, so there is nothing to configure here yet.', 'moksa-for-woocommerce' );
		echo '</p><p><a class="button button-primary" href="' . esc_url( $url ) . '">'
			. esc_html__( 'Go to the module list', 'moksa-for-woocommerce' ) . '</a></p></div></div>';
	}

	public static function render(): void {
		if ( ! current_user_can( self::CAP ) ) {
			return;
		}
		$modules = \Moksafowo\Plugin::instance()->modules();
		if ( ! $modules->is_enabled( 'ai_assistant' ) && ! $modules->is_enabled( 'customer_service' ) ) {
			self::render_disabled_notice();
			return;
		}
		\Moksafowo\Modules\CustomerService\ThreadPosts::boot();
		// 店員只處理客服訊息；其他設定只有店長能改。
		$can_manage = current_user_can( 'manage_woocommerce' );
		if ( $can_manage && isset( $_POST['moksafowo_mcp_notice_dismiss'] ) ) {
			check_admin_referer( 'moksafowo_mcp_notice' );
			Provider::dismiss_preview_notice();
		}
		if ( $can_manage && isset( $_POST['moksafowo_ai_hub_save'] ) ) {
			check_admin_referer( 'moksafowo_ai_hub_save' );
			\WC_Admin_Settings::save_fields( self::fields() );
			$tools = isset( $_POST[ Provider::TOOLS_OPTION ] ) ? map_deep( wp_unslash( (array) $_POST[ Provider::TOOLS_OPTION ] ), 'sanitize_text_field' ) : array();
			update_option( Provider::TOOLS_OPTION, Provider::sanitize_tools( $tools ), false );
			// 空白、負數、非數字存回預設值，只有明確填 0 才是不限。
			update_option( Provider::LIMIT_OPTION, (string) Provider::limit() );
			// 存過一次就代表站長看過新的勾選清單。
			Provider::dismiss_preview_notice();
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Settings saved.', 'moksa-for-woocommerce' ) . '</p></div>';
		}

		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'settings';
		if ( ! $can_manage ) {
			$tab = 'inbox';
		}
		$unread = Threads::count_unread();
		$base   = admin_url( 'admin.php?page=' . self::PAGE );

		echo '<div class="wrap woocommerce moksafowo-ai-wrap"><h1>' . esc_html( Config::NAME ) . '</h1>';
		echo '<h2 class="nav-tab-wrapper">';
		if ( $can_manage ) {
			printf(
				'<a href="%s" class="nav-tab %s">%s</a>',
				esc_url( $base . '&tab=settings' ),
				'inbox' === $tab ? '' : 'nav-tab-active',
				esc_html__( 'Settings', 'moksa-for-woocommerce' )
			);
		}
		printf(
			'<a href="%s" class="nav-tab %s">%s%s</a>',
			esc_url( $base . '&tab=inbox' ),
			'inbox' === $tab ? 'nav-tab-active' : '',
			esc_html__( 'Support messages', 'moksa-for-woocommerce' ),
			$unread > 0 ? ' <span class="awaiting-mod">' . esc_html( (string) $unread ) . '</span>' : ''
		);
		echo '</h2>';

		if ( 'inbox' === $tab ) {
			Inbox::render_inbox( self::PAGE );
		} else {
			self::render_settings();
		}
		echo '</div>';
	}

	private static function render_settings(): void {
		$has_client = function_exists( 'wp_ai_client_prompt' );
		$badge      = $has_client
			? '<span class="moksafowo-ai-ok">' . esc_html__( 'The WordPress 7.0 AI Client was found', 'moksa-for-woocommerce' ) . '</span>'
			: '<span class="moksafowo-ai-warn">' . esc_html__( 'The WordPress 7.0 AI Client was not found', 'moksa-for-woocommerce' ) . '</span>';

		echo '<div class="moksafowo-ai-card">';
		echo '<p class="moksafowo-ai-card-t">' . esc_html__( 'About Moksa AI', 'moksa-for-woocommerce' ) . ' — ' . wp_kses_post( $badge ) . '</p>';
		echo '<p class="moksafowo-ai-card-d">' . wp_kses_post(
			__( 'The admin AI assistant and the automatic replies on the storefront both need the AI Client built into <strong>WordPress 7.0</strong>. Upgrade to 7.0, then add an OpenAI, Anthropic or Google key under Settings → Connectors. Usage is billed to your own key. Order lookup and messaging on the storefront work without a key.', 'moksa-for-woocommerce' )
		) . '</p>';
		echo '</div>';

		self::render_preview_notice();

		if ( ! has_action( 'woocommerce_admin_field_' . self::TOOLS_FIELD, array( self::class, 'render_tools_field' ) ) ) {
			add_action( 'woocommerce_admin_field_' . self::TOOLS_FIELD, array( self::class, 'render_tools_field' ) );
		}

		// id="mainform" 讓 settings-polish.js 綁定收合。
		echo '<div class="moksafowo-ai-settings"><form id="mainform" method="post" action="">';
		\WC_Admin_Settings::output_fields( \Moksafowo\Settings\Ui::as_cards( self::fields() ) );
		wp_nonce_field( 'moksafowo_ai_hub_save' );
		echo '<p class="submit"><button type="submit" class="button button-primary" name="moksafowo_ai_hub_save" value="1">' . esc_html__( 'Save settings', 'moksa-for-woocommerce' ) . '</button></p>';
		echo '</form></div>';

		self::render_mcp_help();
	}

	/** 開過「只預覽」設定的站提示一次：新清單預設全不勾，要站長自己選。 */
	private static function render_preview_notice(): void {
		if ( ! Provider::needs_preview_notice() ) {
			return;
		}
		echo '<div class="notice notice-warning"><p>';
		echo esc_html__( 'External AI over MCP no longer has a preview-only mode. Each change it may make, such as changing an order status or issuing an invoice, is now carried out for real after a confirmation step, so every one starts switched off. If you want external AI to make changes, tick the ones you allow under “Changes external AI may carry out (MCP)” below.', 'moksa-for-woocommerce' );
		echo '</p><form method="post" action="" style="margin:0 0 8px;">';
		wp_nonce_field( 'moksafowo_mcp_notice' );
		echo '<button type="submit" class="button" name="moksafowo_mcp_notice_dismiss" value="1">' . esc_html__( 'Got it, hide this', 'moksa-for-woocommerce' ) . '</button>';
		echo '</form></div>';
	}

	/**
	 * 逐一勾選開放給 MCP 的破壞性工具。
	 *
	 * @param array<string,mixed> $field 欄位設定。
	 */
	public static function render_tools_field( array $field ): void {
		$choices = Provider::destructive_choices();
		$picked  = Provider::allowed();
		echo '<tr valign="top"><th scope="row" class="titledesc">' . esc_html( (string) ( $field['title'] ?? '' ) ) . '</th><td class="forminp">';
		if ( array() === $choices ) {
			echo '<p class="description">' . esc_html__( 'No changes can be offered right now. Turn on order lookup to see the list.', 'moksa-for-woocommerce' ) . '</p>';
		} else {
			echo '<fieldset>';
			foreach ( $choices as $name => $choice ) {
				printf(
					'<label style="display:block;margin:0 0 6px;"><input type="checkbox" name="%1$s[]" value="%2$s" %3$s /> %4$s</label>',
					esc_attr( Provider::TOOLS_OPTION ),
					esc_attr( $name ),
					checked( in_array( $name, $picked, true ), true, false ),
					esc_html( $choice['label'] )
				);
			}
			echo '</fieldset>';
		}
		echo '<p class="description">' . esc_html__( 'All off by default. A ticked change is carried out only after the AI asks for it, gets a one-time confirmation and sends it back within 10 minutes, and only for accounts with the permission that change needs. E-invoices and shipments created this way go to your provider and cannot be taken back. Changes to store settings are never offered.', 'moksa-for-woocommerce' ) . '</p>';
		echo '</td></tr>';
	}

	private static function render_mcp_help(): void {
		if ( ! \Moksafowo\Mcp\Server::enabled() ) {
			return;
		}
		echo '<div class="moksafowo-ai-card">';
		echo '<p class="moksafowo-ai-card-t">' . esc_html__( 'Connecting over MCP', 'moksa-for-woocommerce' ) . '</p>';
		echo '<p class="moksafowo-ai-card-d">' . esc_html__( 'External AI tools such as mcp-remote, Claude and other standard MCP clients can connect straight to the endpoint below. No bridge is needed, and the endpoint is stateless so there is no session to manage:', 'moksa-for-woocommerce' ) . '</p>';
		echo '<p><code>' . esc_html( Provider::endpoint_url() ) . '</code></p>';
		if ( Provider::endpoint_url() !== \Moksafowo\Mcp\Server::endpoint_url() ) {
			echo '<p class="moksafowo-ai-card-d">' . esc_html(
				sprintf(
					/* translators: %s: 舊的 MCP 網址 */
					__( 'This one address serves every Moksa plugin on the site. The old address %s keeps working and lists only this plugin’s tools.', 'moksa-for-woocommerce' ),
					\Moksafowo\Mcp\Server::endpoint_url()
				)
			) . '</p>';
		}
		echo '<ol class="moksafowo-ai-card-d" style="margin:6px 0 0 18px;line-height:1.9;">';
		echo '<li>' . wp_kses_post( __( 'Use an account that can edit orders — ideally a <strong>dedicated, limited account rather than an administrator</strong> — and create a password under Users → Profile → Application Passwords.', 'moksa-for-woocommerce' ) ) . '</li>';
		echo '<li>' . wp_kses_post( __( 'Base64-encode “username:application password” with the spaces removed, and send it as an <code>Authorization: Basic &lt;base64&gt;</code> header.', 'moksa-for-woocommerce' ) ) . '</li>';
		echo '<li>' . esc_html__( 'Enter that endpoint and header in the MCP client and the tools will be listed.', 'moksa-for-woocommerce' ) . '</li>';
		echo '</ol>';
		echo '<p class="moksafowo-ai-card-d" style="margin-top:8px;">' . wp_kses_post( __( 'Only <strong>read-only</strong> tools are exposed by default: order lookups, reports and a settings summary. A change you tick above is listed too; the AI first gets a summary and a one-time confirmation, and the change is carried out only when it sends that confirmation back.', 'moksa-for-woocommerce' ) ) . '</p>';
		echo '</div>';

		$rows = Provider::recent_changes( 20 );
		if ( array() === $rows ) {
			return;
		}
		echo '<div class="moksafowo-ai-card">';
		echo '<p class="moksafowo-ai-card-t">' . esc_html__( 'Recent changes over MCP', 'moksa-for-woocommerce' ) . '</p>';
		echo '<table class="widefat striped"><thead><tr>';
		echo '<th>' . esc_html__( 'Time', 'moksa-for-woocommerce' ) . '</th>';
		echo '<th>' . esc_html__( 'Account', 'moksa-for-woocommerce' ) . '</th>';
		echo '<th>' . esc_html__( 'Tool', 'moksa-for-woocommerce' ) . '</th>';
		echo '<th>' . esc_html__( 'Result', 'moksa-for-woocommerce' ) . '</th>';
		echo '</tr></thead><tbody>';
		foreach ( $rows as $row ) {
			echo '<tr><td>' . esc_html( $row['time'] ) . '</td><td>' . esc_html( $row['user'] ) . '</td><td><code>' . esc_html( $row['tool'] ) . '</code></td><td>' . esc_html( $row['result'] ) . '</td></tr>';
		}
		echo '</tbody></table>';
		echo '<p class="moksafowo-ai-card-d">' . esc_html__( 'Only a fingerprint of what the AI sent is kept, not the values themselves.', 'moksa-for-woocommerce' ) . '</p>';
		echo '</div>';
	}

	private static function fields(): array {
		return array(
			array(
				'title' => __( 'Admin AI assistant', 'moksa-for-woocommerce' ),
				'type'  => 'title',
				'desc'  => __( 'A floating chat window in the bottom-right of the admin, where one sentence gets you an order, a count or a status. Requires WordPress 7.0.', 'moksa-for-woocommerce' ),
				'id'    => 'moksafowo_ai_hub_back',
			),
			array(
				'title'   => __( 'Enable the admin AI assistant', 'moksa-for-woocommerce' ),
				'id'      => 'moksafowo_ai_assistant_enabled',
				'type'    => 'checkbox',
				'default' => 'no',
				'desc'    => __( 'Show the Moksa AI chat window in the admin.', 'moksa-for-woocommerce' ),
			),
			array(
				'title'   => __( 'Greeting', 'moksa-for-woocommerce' ),
				'id'      => 'moksafowo_ai_greeting',
				'type'    => 'textarea',
				'css'     => 'min-height:60px;width:100%;max-width:520px;',
				'default' => __( 'Hi, I\'m Moksa AI. Ask me things like how many orders are awaiting shipment, or look up an invoice or tracking number.', 'moksa-for-woocommerce' ),
				'desc'    => __( 'The first thing shown when the chat window opens.', 'moksa-for-woocommerce' ),
			),
			array(
				'title'    => __( 'Example questions', 'moksa-for-woocommerce' ),
				'id'       => 'moksafowo_ai_examples',
				'type'     => 'text',
				'css'      => 'width:100%;max-width:520px;',
				'default'  => __( 'How many orders are awaiting shipment?,Order counts by status', 'moksa-for-woocommerce' ),
				'desc'     => __( 'Shortcut questions shown under the chat window, separated by commas.', 'moksa-for-woocommerce' ),
				'desc_tip' => true,
			),
			array(
				'title'   => __( 'Enable the MCP server', 'moksa-for-woocommerce' ),
				'id'      => 'moksafowo_ai_mcp_server_enabled',
				'type'    => 'checkbox',
				'default' => 'no',
				'desc'    => sprintf(
					/* translators: %s: MCP 端點網址 */
					__( 'Lets external AI tools connect over MCP to look up orders and reports. They sign in with a WordPress application password and get the same permissions as editing orders. Endpoint: %s', 'moksa-for-woocommerce' ),
					'<code>' . esc_url( Provider::endpoint_url() ) . '</code>'
				),
			),
			array(
				'title'     => __( 'Changes external AI may carry out (MCP)', 'moksa-for-woocommerce' ),
				'id'        => Provider::TOOLS_OPTION,
				'type'      => self::TOOLS_FIELD,
				'is_option' => false,
			),
			array(
				'title'             => __( 'Changes carried out per hour (per account)', 'moksa-for-woocommerce' ),
				'id'                => Provider::LIMIT_OPTION,
				'type'              => 'number',
				'default'           => (string) Provider::DEFAULT_LIMIT,
				'desc'              => __( 'Cap on how many changes one account may carry out over MCP per hour. A batch counts every order in it. 0 means no limit. When several Moksa plugins set a cap, the strictest one applies.', 'moksa-for-woocommerce' ),
				'custom_attributes' => array(
					'min'  => '0',
					'step' => '1',
				),
			),
			array(
				'type' => 'sectionend',
				'id'   => 'moksafowo_ai_hub_back',
			),

			array(
				'title' => __( 'Storefront support (customer self-service)', 'moksa-for-woocommerce' ),
				'type'  => 'title',
				'desc'  => __( 'A floating window on the storefront where customers look up their order with an order number, the last three digits of their billing phone and their billing email, and leave a message. It follows fixed rules and needs no AI key.', 'moksa-for-woocommerce' ),
				'id'    => 'moksafowo_ai_hub_front',
			),
			array(
				'title'   => __( 'Enable the storefront support window', 'moksa-for-woocommerce' ),
				'id'      => 'moksafowo_customer_service_enabled',
				'type'    => 'checkbox',
				'default' => 'no',
				'desc'    => __( 'Show the floating order lookup window on the storefront.', 'moksa-for-woocommerce' ),
			),
			array(
				'title'   => __( 'Window title', 'moksa-for-woocommerce' ),
				'id'      => 'moksafowo_customer_service_title',
				'type'    => 'text',
				'default' => __( 'Order lookup', 'moksa-for-woocommerce' ),
			),
			array(
				'title'             => __( 'Maximum verification attempts', 'moksa-for-woocommerce' ),
				'id'                => 'moksafowo_customer_service_max_attempts',
				'type'              => 'number',
				'default'           => '5',
				'desc'              => __( 'After this many failures from the same order and IP address, lookups are locked for a while, so the last three digits cannot be guessed by brute force.', 'moksa-for-woocommerce' ),
				'custom_attributes' => array( 'min' => '1' ),
			),
			array(
				'title'             => __( 'Lockout time (minutes)', 'moksa-for-woocommerce' ),
				'id'                => 'moksafowo_customer_service_lockout_minutes',
				'type'              => 'number',
				'default'           => '60',
				'custom_attributes' => array( 'min' => '1' ),
			),
			array(
				'title'   => __( 'Where to show it', 'moksa-for-woocommerce' ),
				'id'      => 'moksafowo_customer_service_display_mode',
				'type'    => 'select',
				'default' => CustomerServiceModule::DISPLAY_ALL,
				'options' => array(
					CustomerServiceModule::DISPLAY_ALL     => __( 'Every page', 'moksa-for-woocommerce' ),
					CustomerServiceModule::DISPLAY_INCLUDE => __( 'Only the listed pages', 'moksa-for-woocommerce' ),
					CustomerServiceModule::DISPLAY_EXCLUDE => __( 'Every page except the listed ones', 'moksa-for-woocommerce' ),
				),
			),
			array(
				'title'       => __( 'Page IDs', 'moksa-for-woocommerce' ),
				'id'          => 'moksafowo_customer_service_pages',
				'type'        => 'text',
				'placeholder' => '12, 34, 56',
				'desc'        => __( 'Page or post IDs separated by commas, used with the setting above.', 'moksa-for-woocommerce' ),
			),
			array(
				'title'   => __( 'Enable automatic AI replies on the storefront', 'moksa-for-woocommerce' ),
				'id'      => 'moksafowo_cs_ai_enabled',
				'type'    => 'checkbox',
				'default' => 'no',
				'desc'    => __( 'When a customer leaves a message, the AI answers straight away using that order and the FAQ below, and hands over to a person whenever it cannot. Requires WordPress 7.0. With this off, messages are simply passed on.', 'moksa-for-woocommerce' ),
			),
			array(
				'title'   => __( 'Frequently asked questions', 'moksa-for-woocommerce' ),
				'id'      => 'moksafowo_cs_faq',
				'type'    => 'textarea',
				'css'     => 'min-height:120px;width:100%;max-width:560px;',
				'default' => '',
				'desc'    => __( 'What the AI draws on when answering customers — dispatch times, returns and shipping rules, for example. One per line.', 'moksa-for-woocommerce' ),
			),
			array(
				'title'             => __( 'AI replies per hour', 'moksa-for-woocommerce' ),
				'id'                => 'moksafowo_cs_ai_rate',
				'type'              => 'number',
				'default'           => '20',
				'desc'              => __( 'Keeps usage and cost in check. Once the limit is reached, messages are simply passed on.', 'moksa-for-woocommerce' ),
				'custom_attributes' => array( 'min' => '1' ),
			),
			array(
				'type' => 'sectionend',
				'id'   => 'moksafowo_ai_hub_front',
			),
		);
	}
}
