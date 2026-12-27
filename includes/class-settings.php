<?php
/**
 * Settings storage and the WooCommerce > DPP-Tool screen.
 *
 * @package DppTool\Woo
 */

namespace DppTool\Woo;

defined( 'ABSPATH' ) || exit;

/**
 * Three tabs: Connection, Field mapping, Product page.
 */
class Settings {

	const OPTION     = 'dpptool_wc_settings';
	const PAGE       = 'dpptool-wc';
	const CAPABILITY = 'manage_woocommerce';
	const MAX_CUSTOM = 10;

	const PLACEMENTS = array( 'summary', 'after_cart', 'meta', 'tab', 'none' );

	/**
	 * Default values.
	 *
	 * @return array
	 */
	public static function defaults() {
		return array(
			'sector'            => 'other',
			'manufacturer_name' => '',
			'identity'          => 'sku',
			'auto_sync'         => false,
			'per_hour'          => 100,
			'display'           => false,
			'placement'         => 'summary',
			'show_qr'           => true,
			'mapping'           => Field_Mapper::default_mapping(),
			'custom_fields'     => array(),
		);
	}

	/**
	 * Current settings merged with the defaults.
	 *
	 * @return array
	 */
	public static function get() {
		$stored = get_option( self::OPTION, array() );
		return array_merge( self::defaults(), is_array( $stored ) ? $stored : array() );
	}

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'admin_menu', array( $this, 'menu' ), 60 );
		add_action( 'admin_post_dpptool_wc_save', array( $this, 'save' ) );
		add_action( 'admin_post_dpptool_wc_test', array( $this, 'test_connection' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( DPPTOOL_WC_FILE ), array( $this, 'action_links' ) );
	}

	/**
	 * Settings link on the Plugins screen.
	 *
	 * @param array $links Links.
	 * @return array
	 */
	public function action_links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( self::url() ) . '">' . esc_html__( 'Settings', 'dpp-tool-for-woocommerce' ) . '</a>' );
		return $links;
	}

	/**
	 * Address of a tab.
	 *
	 * @param string $tab Tab.
	 * @return string
	 */
	public static function url( $tab = 'connection' ) {
		return add_query_arg(
			array(
				'page' => self::PAGE,
				'tab'  => $tab,
			),
			admin_url( 'admin.php' )
		);
	}

	/**
	 * Submenu under WooCommerce.
	 *
	 * @return void
	 */
	public function menu() {
		add_submenu_page(
			'woocommerce',
			__( 'DPP-Tool digital product passports', 'dpp-tool-for-woocommerce' ),
			__( 'DPP-Tool', 'dpp-tool-for-woocommerce' ),
			self::CAPABILITY,
			self::PAGE,
			array( $this, 'render' )
		);
	}

	/**
	 * Current tab from the query string.
	 *
	 * @return string
	 */
	private function tab() {
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'connection'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- navigation only.
		return in_array( $tab, array( 'connection', 'mapping', 'display' ), true ) ? $tab : 'connection';
	}

	/**
	 * Render the screen.
	 *
	 * @return void
	 */
	public function render() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You are not allowed to manage these settings.', 'dpp-tool-for-woocommerce' ) );
		}
		$tab      = $this->tab();
		$settings = self::get();
		$tabs     = array(
			'connection' => __( 'Connection', 'dpp-tool-for-woocommerce' ),
			'mapping'    => __( 'Field mapping', 'dpp-tool-for-woocommerce' ),
			'display'    => __( 'Product page', 'dpp-tool-for-woocommerce' ),
		);
		?>
		<div class="wrap dpptool-wc">
			<h1><?php esc_html_e( 'DPP-Tool digital product passports', 'dpp-tool-for-woocommerce' ); ?></h1>
			<?php $this->notices(); ?>
			<nav class="nav-tab-wrapper">
				<?php foreach ( $tabs as $id => $label ) : ?>
					<a href="<?php echo esc_url( self::url( $id ) ); ?>" class="nav-tab <?php echo $id === $tab ? 'nav-tab-active' : ''; ?>"><?php echo esc_html( $label ); ?></a>
				<?php endforeach; ?>
			</nav>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="dpptool_wc_save" />
				<input type="hidden" name="tab" value="<?php echo esc_attr( $tab ); ?>" />
				<?php wp_nonce_field( 'dpptool_wc_save' ); ?>
				<?php
				if ( 'mapping' === $tab ) {
					$this->render_mapping( $settings );
				} elseif ( 'display' === $tab ) {
					$this->render_display( $settings );
				} else {
					$this->render_connection( $settings );
				}
				submit_button();
				?>
			</form>
			<?php if ( 'connection' === $tab && Key_Store::has_key() ) : ?>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="dpptool_wc_test" />
					<?php wp_nonce_field( 'dpptool_wc_test' ); ?>
					<?php submit_button( __( 'Test the connection', 'dpp-tool-for-woocommerce' ), 'secondary', 'submit', false ); ?>
				</form>
			<?php endif; ?>
			<p class="description" style="margin-top:2em;max-width:60em">
				<?php esc_html_e( 'This plugin sends the product data you choose to your DPP-Tool account, which publishes the passports. It does not check whether a passport meets any legal requirement: the content of each passport remains your responsibility.', 'dpp-tool-for-woocommerce' ); ?>
			</p>
		</div>
		<?php
	}

	/**
	 * Connection tab.
	 *
	 * @param array $settings Settings.
	 * @return void
	 */
	private function render_connection( array $settings ) {
		?>
		<table class="form-table" role="presentation">
			<tr>
				<th scope="row"><label for="dpptool-key"><?php esc_html_e( 'API key', 'dpp-tool-for-woocommerce' ); ?></label></th>
				<td>
					<?php if ( Key_Store::is_constant() ) : ?>
						<p><?php esc_html_e( 'The key is set by the DPPTOOL_API_KEY constant in wp-config.php.', 'dpp-tool-for-woocommerce' ); ?></p>
					<?php else : ?>
						<input type="password" id="dpptool-key" name="api_key" value="" class="regular-text" autocomplete="new-password" spellcheck="false"
							placeholder="<?php echo esc_attr( Key_Store::has_key() ? Key_Store::hint() : '' ); ?>" />
						<?php if ( Key_Store::has_key() ) : ?>
							<label style="margin-left:1em"><input type="checkbox" name="delete_key" value="1" /> <?php esc_html_e( 'Delete the saved key', 'dpp-tool-for-woocommerce' ); ?></label>
							<p class="description"><?php esc_html_e( 'A key is saved. It is never shown again; leave the field empty to keep it, or type a new one to replace it.', 'dpp-tool-for-woocommerce' ); ?></p>
						<?php endif; ?>
						<p class="description">
							<?php
							printf(
								/* translators: %s: link to the DPP-Tool dashboard. */
								esc_html__( 'Create a key with "Read and write" access in %s (Dashboard > Settings). API access needs a paid DPP-Tool plan (Micro or higher).', 'dpp-tool-for-woocommerce' ),
								'<a href="https://dpp-tool.com/en/dashboard/" target="_blank" rel="noopener noreferrer">DPP-Tool</a>'
							);
							?>
						</p>
					<?php endif; ?>
				</td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'Automatic sync', 'dpp-tool-for-woocommerce' ); ?></th>
				<td>
					<label><input type="checkbox" name="auto_sync" value="1" <?php checked( ! empty( $settings['auto_sync'] ) ); ?> />
					<?php esc_html_e( 'Create or update the passport in the background each time a published product is saved', 'dpp-tool-for-woocommerce' ); ?></label>
					<p class="description"><?php esc_html_e( 'Saving a product never waits for DPP-Tool. Each change seals a new passport version; unchanged products are not sent again.', 'dpp-tool-for-woocommerce' ); ?></p>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="dpptool-per-hour"><?php esc_html_e( 'Requests per hour', 'dpp-tool-for-woocommerce' ); ?></label></th>
				<td>
					<input type="number" id="dpptool-per-hour" name="per_hour" min="1" max="5000" value="<?php echo esc_attr( (string) (int) $settings['per_hour'] ); ?>" class="small-text" />
					<p class="description"><?php esc_html_e( 'Background syncs are spaced to stay under this number. Keep it below the hourly limit of your DPP-Tool plan (120 on Micro and Starter).', 'dpp-tool-for-woocommerce' ); ?></p>
				</td>
			</tr>
		</table>
		<?php
	}

	/**
	 * Mapping tab.
	 *
	 * @param array $settings Settings.
	 * @return void
	 */
	private function render_mapping( array $settings ) {
		$sources = Field_Mapper::sources();
		$mapping = (array) $settings['mapping'];
		$sectors = self::sector_labels();
		?>
		<h2><?php esc_html_e( 'Passport defaults', 'dpp-tool-for-woocommerce' ); ?></h2>
		<table class="form-table" role="presentation">
			<tr>
				<th scope="row"><label for="dpptool-sector"><?php esc_html_e( 'Default sector', 'dpp-tool-for-woocommerce' ); ?></label></th>
				<td><select id="dpptool-sector" name="sector">
					<?php foreach ( $sectors as $value => $label ) : ?>
						<option value="<?php echo esc_attr( $value ); ?>" <?php selected( $settings['sector'], $value ); ?>><?php echo esc_html( $label ); ?></option>
					<?php endforeach; ?>
				</select>
				<p class="description"><?php esc_html_e( 'Each product can override it in its "Digital product passport" box.', 'dpp-tool-for-woocommerce' ); ?></p></td>
			</tr>
			<tr>
				<th scope="row"><label for="dpptool-manufacturer"><?php esc_html_e( 'Manufacturer name', 'dpp-tool-for-woocommerce' ); ?></label></th>
				<td><input type="text" id="dpptool-manufacturer" name="manufacturer_name" class="regular-text" value="<?php echo esc_attr( $settings['manufacturer_name'] ); ?>" />
				<p class="description"><?php esc_html_e( 'Required by DPP-Tool. Used when the mapped field below is empty. A brand is not always the legal manufacturer: check it.', 'dpp-tool-for-woocommerce' ); ?></p></td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'Product identity', 'dpp-tool-for-woocommerce' ); ?></th>
				<td>
					<label><input type="radio" name="identity" value="sku" <?php checked( $settings['identity'], 'sku' ); ?> /> <?php esc_html_e( 'SKU (product id when there is no SKU)', 'dpp-tool-for-woocommerce' ); ?></label><br />
					<label><input type="radio" name="identity" value="id" <?php checked( $settings['identity'], 'id' ); ?> /> <?php esc_html_e( 'WooCommerce product id', 'dpp-tool-for-woocommerce' ); ?></label>
					<p class="description"><?php esc_html_e( 'Sent as the DPP-Tool "external_ref", unique in your DPP-Tool account, so a product is never created twice.', 'dpp-tool-for-woocommerce' ); ?></p>
				</td>
			</tr>
		</table>

		<h2><?php esc_html_e( 'Field mapping', 'dpp-tool-for-woocommerce' ); ?></h2>
		<table class="widefat striped" style="max-width:60em">
			<thead><tr><th><?php esc_html_e( 'DPP-Tool field', 'dpp-tool-for-woocommerce' ); ?></th><th><?php esc_html_e( 'WooCommerce value', 'dpp-tool-for-woocommerce' ); ?></th></tr></thead>
			<tbody>
			<?php foreach ( Field_Mapper::targets() as $target => $label ) : ?>
				<tr>
					<td><label for="dpptool-map-<?php echo esc_attr( $target ); ?>"><?php echo esc_html( $label ); ?></label></td>
					<td><?php $this->source_select( 'mapping[' . $target . ']', 'dpptool-map-' . $target, isset( $mapping[ $target ] ) ? $mapping[ $target ] : '', $sources ); ?></td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>

		<h2><?php esc_html_e( 'DPP-Tool custom fields', 'dpp-tool-for-woocommerce' ); ?></h2>
		<p class="description" style="max-width:60em"><?php esc_html_e( 'Description and net weight are standard fields (see the table above, every plan with API access). Dimensions and any other value go to custom fields you created in DPP-Tool (Pro plan and above). Enter the field key exactly as shown in DPP-Tool.', 'dpp-tool-for-woocommerce' ); ?></p>
		<table class="widefat striped" style="max-width:60em">
			<thead><tr><th><?php esc_html_e( 'Custom field key', 'dpp-tool-for-woocommerce' ); ?></th><th><?php esc_html_e( 'WooCommerce value', 'dpp-tool-for-woocommerce' ); ?></th></tr></thead>
			<tbody>
			<?php
			$rows = array_values( (array) $settings['custom_fields'] );
			for ( $i = 0; $i < self::MAX_CUSTOM; $i++ ) :
				$row = isset( $rows[ $i ] ) ? $rows[ $i ] : array(
					'key'    => '',
					'source' => '',
				);
				?>
				<tr>
					<td><input type="text" name="custom_fields[<?php echo (int) $i; ?>][key]" value="<?php echo esc_attr( $row['key'] ); ?>" aria-label="<?php esc_attr_e( 'Custom field key', 'dpp-tool-for-woocommerce' ); ?>" /></td>
					<td><?php $this->source_select( 'custom_fields[' . $i . '][source]', 'dpptool-cf-' . $i, $row['source'], $sources ); ?></td>
				</tr>
			<?php endfor; ?>
			</tbody>
		</table>
		<?php
	}

	/**
	 * A select of WooCommerce sources.
	 *
	 * @param string $name     Field name.
	 * @param string $id       Element id.
	 * @param string $selected Current value.
	 * @param array  $sources  Options.
	 * @return void
	 */
	private function source_select( $name, $id, $selected, array $sources ) {
		echo '<select name="' . esc_attr( $name ) . '" id="' . esc_attr( $id ) . '">';
		foreach ( $sources as $value => $label ) {
			echo '<option value="' . esc_attr( $value ) . '" ' . selected( (string) $selected, (string) $value, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select>';
	}

	/**
	 * Product page tab.
	 *
	 * @param array $settings Settings.
	 * @return void
	 */
	private function render_display( array $settings ) {
		$placements = array(
			'summary'    => __( 'In the product summary, after the excerpt', 'dpp-tool-for-woocommerce' ),
			'after_cart' => __( 'After the add to cart button', 'dpp-tool-for-woocommerce' ),
			'meta'       => __( 'After the product meta (SKU, categories)', 'dpp-tool-for-woocommerce' ),
			'tab'        => __( 'In a "Product passport" tab', 'dpp-tool-for-woocommerce' ),
			'none'       => __( 'Nowhere automatically (block or shortcode only)', 'dpp-tool-for-woocommerce' ),
		);
		?>
		<table class="form-table" role="presentation">
			<tr>
				<th scope="row"><?php esc_html_e( 'Show on product pages', 'dpp-tool-for-woocommerce' ); ?></th>
				<td><label><input type="checkbox" name="display" value="1" <?php checked( ! empty( $settings['display'] ) ); ?> />
				<?php esc_html_e( 'Show a "Digital product passport" box with the link and the QR code on products that have a passport', 'dpp-tool-for-woocommerce' ); ?></label>
				<p class="description"><?php esc_html_e( 'Off by default. The "DPP-Tool passport" block and the [dpptool_passport] shortcode work only when this is on.', 'dpp-tool-for-woocommerce' ); ?></p></td>
			</tr>
			<tr>
				<th scope="row"><label for="dpptool-placement"><?php esc_html_e( 'Position', 'dpp-tool-for-woocommerce' ); ?></label></th>
				<td><select id="dpptool-placement" name="placement">
					<?php foreach ( $placements as $value => $label ) : ?>
						<option value="<?php echo esc_attr( $value ); ?>" <?php selected( $settings['placement'], $value ); ?>><?php echo esc_html( $label ); ?></option>
					<?php endforeach; ?>
				</select>
				<p class="description"><?php esc_html_e( 'Works with classic themes and with the WooCommerce single product template of block themes. To place the "DPP-Tool passport" block yourself, choose "Nowhere automatically".', 'dpp-tool-for-woocommerce' ); ?></p></td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'QR code', 'dpp-tool-for-woocommerce' ); ?></th>
				<td><label><input type="checkbox" name="show_qr" value="1" <?php checked( ! empty( $settings['show_qr'] ) ); ?> />
				<?php esc_html_e( 'Show the QR code next to the link (served from your site, not loaded from DPP-Tool)', 'dpp-tool-for-woocommerce' ); ?></label></td>
			</tr>
		</table>
		<?php
	}

	/**
	 * Sector labels. Batteries are not offered: battery passports per serial
	 * number are outside this plugin.
	 *
	 * @return array<string,string>
	 */
	public static function sector_labels() {
		return array(
			'textiles'     => __( 'Textiles and apparel', 'dpp-tool-for-woocommerce' ),
			'electronics'  => __( 'Electronics', 'dpp-tool-for-woocommerce' ),
			'furniture'    => __( 'Furniture', 'dpp-tool-for-woocommerce' ),
			'construction' => __( 'Construction products', 'dpp-tool-for-woocommerce' ),
			'other'        => __( 'Other products', 'dpp-tool-for-woocommerce' ),
		);
	}

	/**
	 * Save handler.
	 *
	 * @return void
	 */
	public function save() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You are not allowed to manage these settings.', 'dpp-tool-for-woocommerce' ), 403 );
		}
		check_admin_referer( 'dpptool_wc_save' );

		$tab      = isset( $_POST['tab'] ) ? sanitize_key( wp_unslash( $_POST['tab'] ) ) : 'connection';
		$settings = self::get();

		if ( 'connection' === $tab ) {
			if ( ! Key_Store::is_constant() ) {
				if ( ! empty( $_POST['delete_key'] ) ) {
					Key_Store::set( '' );
				} else {
					// The key is opaque: only control characters and whitespace are removed.
					$key = isset( $_POST['api_key'] ) ? preg_replace( '/[^\x21-\x7E]/', '', (string) wp_unslash( $_POST['api_key'] ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitised by the printable-ASCII filter.
					if ( '' !== $key ) {
						Key_Store::set( $key );
						delete_option( Sync::AUTH_FAILED_OPTION );
					}
				}
			}
			$settings['auto_sync'] = ! empty( $_POST['auto_sync'] );
			$settings['per_hour']  = isset( $_POST['per_hour'] ) ? min( 5000, max( 1, absint( $_POST['per_hour'] ) ) ) : 100;
		} elseif ( 'mapping' === $tab ) {
			$settings = array_merge( $settings, self::sanitize_mapping( wp_unslash( $_POST ) ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitised field by field in sanitize_mapping().
		} elseif ( 'display' === $tab ) {
			$placement             = isset( $_POST['placement'] ) ? sanitize_key( wp_unslash( $_POST['placement'] ) ) : 'summary';
			$settings['display']   = ! empty( $_POST['display'] );
			$settings['show_qr']   = ! empty( $_POST['show_qr'] );
			$settings['placement'] = in_array( $placement, self::PLACEMENTS, true ) ? $placement : 'summary';
		}

		update_option( self::OPTION, $settings, false );
		wp_safe_redirect( add_query_arg( 'dpptool_msg', 'saved', self::url( $tab ) ) );
		exit;
	}

	/**
	 * Sanitise the mapping tab.
	 *
	 * @param array $input Raw, unslashed input.
	 * @return array
	 */
	public static function sanitize_mapping( array $input ) {
		$sources = Field_Mapper::sources();
		$out     = array();

		$sector        = isset( $input['sector'] ) ? sanitize_key( $input['sector'] ) : 'other';
		$out['sector'] = in_array( $sector, Field_Mapper::SECTORS, true ) ? $sector : 'other';

		$out['manufacturer_name'] = isset( $input['manufacturer_name'] ) ? sanitize_text_field( $input['manufacturer_name'] ) : '';
		$out['identity']          = ( isset( $input['identity'] ) && 'id' === $input['identity'] ) ? 'id' : 'sku';

		$out['mapping'] = array();
		$raw            = isset( $input['mapping'] ) && is_array( $input['mapping'] ) ? $input['mapping'] : array();
		foreach ( array_keys( Field_Mapper::targets() ) as $target ) {
			$source = isset( $raw[ $target ] ) ? sanitize_text_field( $raw[ $target ] ) : '';
			if ( '' !== $source && isset( $sources[ $source ] ) ) {
				$out['mapping'][ $target ] = $source;
			}
		}

		$out['custom_fields'] = array();
		$rows                 = isset( $input['custom_fields'] ) && is_array( $input['custom_fields'] ) ? $input['custom_fields'] : array();
		foreach ( array_slice( $rows, 0, self::MAX_CUSTOM ) as $row ) {
			$key    = isset( $row['key'] ) ? sanitize_key( $row['key'] ) : '';
			$source = isset( $row['source'] ) ? sanitize_text_field( $row['source'] ) : '';
			if ( '' !== $key && '' !== $source && isset( $sources[ $source ] ) ) {
				$out['custom_fields'][] = array(
					'key'    => $key,
					'source' => $source,
				);
			}
		}
		return $out;
	}

	/**
	 * "Test the connection" handler.
	 *
	 * @return void
	 */
	public function test_connection() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You are not allowed to manage these settings.', 'dpp-tool-for-woocommerce' ), 403 );
		}
		check_admin_referer( 'dpptool_wc_test' );
		$result = ( new Api_Client( Key_Store::get() ) )->test_connection();
		if ( $result->ok() ) {
			delete_option( Sync::AUTH_FAILED_OPTION );
			$info = self::describe_account( $result->body );
			if ( 'read' === $info['scope'] ) {
				$code = 'test_readonly';
			} else {
				$code = 'test_ok';
			}
			set_transient( 'dpptool_wc_test_' . get_current_user_id(), $info['text'], 300 );
		} else {
			$code = 'test_' . $result->kind;
			set_transient( 'dpptool_wc_test_' . get_current_user_id(), $result->message, 300 );
		}
		wp_safe_redirect( add_query_arg( 'dpptool_msg', $code, self::url( 'connection' ) ) );
		exit;
	}

	/**
	 * One line about the account behind the key, from the GET /api/me answer.
	 *
	 * @param array $me Decoded body.
	 * @return array{scope: string, text: string}
	 */
	public static function describe_account( array $me ) {
		$scope = isset( $me['key']['scope'] ) && 'read' === $me['key']['scope'] ? 'read' : 'write';
		$role  = isset( $me['role'] ) && 'viewer' === $me['role'];
		$plan  = isset( $me['plan'] ) && is_string( $me['plan'] ) ? $me['plan'] : '';
		$parts = array();
		if ( '' !== $plan ) {
			/* translators: %s: DPP-Tool plan id, e.g. "pro". */
			$parts[] = sprintf( __( 'plan: %s', 'dpp-tool-for-woocommerce' ), $plan );
		}
		if ( isset( $me['limits']['products_used'] ) ) {
			$used = (int) $me['limits']['products_used'];
			$max  = isset( $me['limits']['products'] ) && null !== $me['limits']['products'] ? (int) $me['limits']['products'] : 0;
			if ( $max > 0 ) {
				/* translators: 1: products used, 2: products allowed by the plan. */
				$parts[] = sprintf( __( 'products: %1$d of %2$d', 'dpp-tool-for-woocommerce' ), $used, $max );
			} else {
				/* translators: %d: products used. */
				$parts[] = sprintf( __( 'products: %d (no limit)', 'dpp-tool-for-woocommerce' ), $used );
			}
		}
		if ( isset( $me['rate_limit']['limit'] ) ) {
			/* translators: %d: requests per hour allowed by the plan. */
			$parts[] = sprintf( __( '%d requests per hour', 'dpp-tool-for-woocommerce' ), (int) $me['rate_limit']['limit'] );
		}
		$detail = $parts ? ' (' . implode( ', ', $parts ) . ')' : '';
		if ( 'write' === $scope && $role ) {
			$scope = 'read';
			$text  = __( 'DPP-Tool accepted the key, but your user has a read-only role on this account: the plugin cannot create or update passports. Use a key of a user who can edit.', 'dpp-tool-for-woocommerce' ) . $detail;
		} elseif ( 'read' === $scope ) {
			$text = __( 'DPP-Tool accepted the key, but it is read-only: the plugin cannot create or update passports with it. Create a key with "Read and write" access.', 'dpp-tool-for-woocommerce' ) . $detail;
		} else {
			$text = __( 'Connected: DPP-Tool accepted the key, with write access.', 'dpp-tool-for-woocommerce' ) . $detail;
		}
		return array(
			'scope' => $scope,
			'text'  => $text,
		);
	}

	/**
	 * Messages after a redirect.
	 *
	 * @return void
	 */
	private function notices() {
		$code = isset( $_GET['dpptool_msg'] ) ? sanitize_key( wp_unslash( $_GET['dpptool_msg'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only.
		if ( '' === $code ) {
			return;
		}
		if ( 'saved' === $code ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Settings saved.', 'dpp-tool-for-woocommerce' ) . '</p></div>';
			return;
		}
		$message = get_transient( 'dpptool_wc_test_' . get_current_user_id() );
		delete_transient( 'dpptool_wc_test_' . get_current_user_id() );
		if ( 'test_ok' === $code ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html( false !== $message ? (string) $message : __( 'Connected: DPP-Tool accepted the key.', 'dpp-tool-for-woocommerce' ) ) . '</p></div>';
			return;
		}
		if ( 'test_readonly' === $code ) {
			echo '<div class="notice notice-warning is-dismissible"><p>' . esc_html( (string) $message ) . '</p></div>';
			return;
		}
		if ( 'test_forbidden' === $code ) {
			/* translators: %s: reason given by DPP-Tool, e.g. "API access requires a paid plan (Micro or higher)". */
			$message = sprintf( __( 'DPP-Tool recognised the key but refused access: %s', 'dpp-tool-for-woocommerce' ), $message );
		}
		echo '<div class="notice notice-error is-dismissible"><p>' . esc_html( (string) $message ) . '</p></div>';
	}
}
