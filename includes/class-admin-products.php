<?php
/**
 * Product screens: passport box, list column, bulk action, automatic sync.
 *
 * @package DppTool\Woo
 */

namespace DppTool\Woo;

defined( 'ABSPATH' ) || exit;

/**
 * Everything the merchant sees on the product edit and list screens.
 */
class Admin_Products {

	const CAPABILITY = 'edit_products';

	/**
	 * Sync service factory (built lazily: it needs the key).
	 *
	 * @var callable
	 */
	private $sync_factory;

	/**
	 * Queue.
	 *
	 * @var Queue
	 */
	private $queue;

	/**
	 * Constructor.
	 *
	 * @param callable $sync_factory Returns a Sync.
	 * @param Queue    $queue        Queue.
	 */
	public function __construct( callable $sync_factory, Queue $queue ) {
		$this->sync_factory = $sync_factory;
		$this->queue        = $queue;
	}

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'add_meta_boxes', array( $this, 'add_box' ) );
		add_action( 'woocommerce_process_product_meta', array( $this, 'save_box' ), 20 );
		add_action( 'admin_post_dpptool_wc_sync_one', array( $this, 'sync_one' ) );
		add_filter( 'manage_edit-product_columns', array( $this, 'add_column' ), 20 );
		add_action( 'manage_product_posts_custom_column', array( $this, 'render_column' ), 10, 2 );
		add_filter( 'bulk_actions-edit-product', array( $this, 'add_bulk_action' ) );
		add_filter( 'handle_bulk_actions-edit-product', array( $this, 'handle_bulk_action' ), 10, 3 );
		add_action( 'admin_enqueue_scripts', array( $this, 'list_style' ) );
		add_action( 'admin_notices', array( $this, 'notices' ) );
		add_action( 'woocommerce_update_product', array( $this, 'maybe_auto_sync' ), 20 );
		add_action( 'woocommerce_new_product', array( $this, 'maybe_auto_sync' ), 20 );
	}

	/**
	 * Passport box in the product sidebar.
	 *
	 * @return void
	 */
	public function add_box() {
		add_meta_box( 'dpptool-passport', __( 'Digital product passport', 'dpp-tool-for-woocommerce' ), array( $this, 'render_box' ), 'product', 'side', 'default' );
	}

	/**
	 * Render the box.
	 *
	 * @param \WP_Post $post Product post.
	 * @return void
	 */
	public function render_box( $post ) {
		$id      = (int) $post->ID;
		$url     = (string) get_post_meta( $id, Sync::META_URL, true );
		$sector  = (string) get_post_meta( $id, Sync::META_SECTOR, true );
		$sectors = Settings::sector_labels();

		self::render_status( $id, true );
		if ( $url ) {
			echo '<p><a href="' . esc_url( $url ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Open the passport', 'dpp-tool-for-woocommerce' ) . '</a></p>';
		}
		$warnings = get_post_meta( $id, Sync::META_WARNINGS, true );
		if ( is_array( $warnings ) && $warnings ) {
			echo '<ul style="color:#996800">';
			foreach ( $warnings as $warning ) {
				echo '<li>' . esc_html( (string) $warning ) . '</li>';
			}
			echo '</ul>';
		}
		wp_nonce_field( 'dpptool_wc_box', 'dpptool_wc_box_nonce' );
		?>
		<p>
			<label for="dpptool-sector-own"><?php esc_html_e( 'Sector', 'dpp-tool-for-woocommerce' ); ?></label><br />
			<select id="dpptool-sector-own" name="dpptool_sector" style="width:100%">
				<option value=""><?php esc_html_e( 'Shop default', 'dpp-tool-for-woocommerce' ); ?></option>
				<?php foreach ( $sectors as $value => $label ) : ?>
					<option value="<?php echo esc_attr( $value ); ?>" <?php selected( $sector, $value ); ?>><?php echo esc_html( $label ); ?></option>
				<?php endforeach; ?>
			</select>
		</p>
		<?php if ( 'auto-draft' !== $post->post_status ) : ?>
			<p>
				<a class="button" href="<?php echo esc_url( self::sync_url( $id ) ); ?>"><?php echo esc_html( get_post_meta( $id, Sync::META_ID, true ) ? __( 'Update passport now', 'dpp-tool-for-woocommerce' ) : __( 'Create passport now', 'dpp-tool-for-woocommerce' ) ); ?></a>
			</p>
			<p class="description"><?php esc_html_e( 'Save your changes first: the passport is built from the saved product.', 'dpp-tool-for-woocommerce' ); ?></p>
		<?php endif; ?>
		<?php
		if ( ! Key_Store::has_key() ) {
			echo '<p><a href="' . esc_url( Settings::url() ) . '">' . esc_html__( 'Connect your DPP-Tool account first.', 'dpp-tool-for-woocommerce' ) . '</a></p>';
		}
	}

	/**
	 * Address of the "create / update now" action.
	 *
	 * @param int $product_id Product id.
	 * @return string
	 */
	public static function sync_url( $product_id ) {
		return wp_nonce_url(
			add_query_arg(
				array(
					'action'  => 'dpptool_wc_sync_one',
					'product' => (int) $product_id,
				),
				admin_url( 'admin-post.php' )
			),
			'dpptool_wc_sync_one_' . (int) $product_id
		);
	}

	/**
	 * Status line.
	 *
	 * @param int  $product_id Product id.
	 * @param bool $long       Include the date and the error text.
	 * @return void
	 */
	public static function render_status( $product_id, $long ) {
		$status = (string) get_post_meta( $product_id, Sync::META_STATUS, true );
		$error  = (string) get_post_meta( $product_id, Sync::META_ERROR, true );
		$labels = array(
			''                    => array( __( 'No passport', 'dpp-tool-for-woocommerce' ), '#646970' ),
			Sync::STATUS_QUEUED   => array( __( 'Queued', 'dpp-tool-for-woocommerce' ), '#2271b1' ),
			Sync::STATUS_RETRYING => array( __( 'Retrying', 'dpp-tool-for-woocommerce' ), '#996800' ),
			Sync::STATUS_SYNCED   => array( __( 'Up to date', 'dpp-tool-for-woocommerce' ), '#008a20' ),
			Sync::STATUS_ERROR    => array( __( 'Error', 'dpp-tool-for-woocommerce' ), '#d63638' ),
		);
		$label  = isset( $labels[ $status ] ) ? $labels[ $status ] : $labels[''];
		echo '<span style="color:' . esc_attr( $label[1] ) . ';font-weight:600">' . esc_html( $label[0] ) . '</span>';
		if ( ! $long ) {
			if ( '' !== $error ) {
				echo '<br /><span class="description">' . esc_html( wp_trim_words( $error, 12 ) ) . '</span>';
			}
			return;
		}
		$at = (int) get_post_meta( $product_id, Sync::META_SYNCED_AT, true );
		if ( $at ) {
			/* translators: %s: date and time. */
			echo '<br /><span class="description">' . esc_html( sprintf( __( 'Last sent: %s', 'dpp-tool-for-woocommerce' ), wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $at ) ) ) . '</span>';
		}
		if ( '' !== $error ) {
			echo '<p style="color:#d63638">' . esc_html( $error ) . '</p>';
		}
	}

	/**
	 * Save the sector chosen in the box.
	 *
	 * @param int $product_id Product id.
	 * @return void
	 */
	public function save_box( $product_id ) {
		if ( ! isset( $_POST['dpptool_wc_box_nonce'] ) || ! wp_verify_nonce( sanitize_key( wp_unslash( $_POST['dpptool_wc_box_nonce'] ) ), 'dpptool_wc_box' ) ) {
			return;
		}
		if ( ! current_user_can( 'edit_post', $product_id ) ) {
			return;
		}
		$sector = isset( $_POST['dpptool_sector'] ) ? sanitize_key( wp_unslash( $_POST['dpptool_sector'] ) ) : '';
		if ( in_array( $sector, Field_Mapper::SECTORS, true ) ) {
			update_post_meta( $product_id, Sync::META_SECTOR, $sector );
		} else {
			delete_post_meta( $product_id, Sync::META_SECTOR );
		}
	}

	/**
	 * "Create / update now": runs at once (one API call), retries go to the queue.
	 *
	 * @return void
	 */
	public function sync_one() {
		$product_id = isset( $_GET['product'] ) ? absint( $_GET['product'] ) : 0;
		check_admin_referer( 'dpptool_wc_sync_one_' . $product_id );
		if ( ! $product_id || ! current_user_can( 'edit_post', $product_id ) ) {
			wp_die( esc_html__( 'You are not allowed to edit this product.', 'dpp-tool-for-woocommerce' ), 403 );
		}
		$outcome = call_user_func( $this->sync_factory )->sync( $product_id, true );
		$back    = add_query_arg( 'dpptool_result', $outcome, get_edit_post_link( $product_id, 'url' ) );
		wp_safe_redirect( $back );
		exit;
	}

	/**
	 * Products list column.
	 *
	 * @param array $columns Columns.
	 * @return array
	 */
	public function add_column( $columns ) {
		$columns['dpptool_passport'] = __( 'Passport', 'dpp-tool-for-woocommerce' );
		return $columns;
	}

	/**
	 * Give the passport column a readable width: without it the fixed table layout of
	 * the product list squeezes a column added by a plugin to a few pixels.
	 *
	 * @param string $hook Admin page hook.
	 * @return void
	 */
	public function list_style( $hook ) {
		if ( 'edit.php' !== $hook || ! isset( $_GET['post_type'] ) || 'product' !== sanitize_key( wp_unslash( $_GET['post_type'] ) ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- screen detection only.
			return;
		}
		wp_register_style( 'dpptool-wc-admin-list', false, array(), DPPTOOL_WC_VERSION );
		wp_enqueue_style( 'dpptool-wc-admin-list' );
		wp_add_inline_style( 'dpptool-wc-admin-list', '.wp-list-table th.column-dpptool_passport,.wp-list-table td.column-dpptool_passport{width:14ch;min-width:120px;overflow-wrap:anywhere}' );
	}

	/**
	 * Render the column.
	 *
	 * @param string $column  Column id.
	 * @param int    $post_id Product id.
	 * @return void
	 */
	public function render_column( $column, $post_id ) {
		if ( 'dpptool_passport' !== $column ) {
			return;
		}
		self::render_status( (int) $post_id, false );
		$url = (string) get_post_meta( $post_id, Sync::META_URL, true );
		if ( $url ) {
			echo ' <a href="' . esc_url( $url ) . '" target="_blank" rel="noopener noreferrer" aria-label="' . esc_attr__( 'Open the passport', 'dpp-tool-for-woocommerce' ) . '">&#8599;</a>';
		}
	}

	/**
	 * Bulk action entry.
	 *
	 * @param array $actions Actions.
	 * @return array
	 */
	public function add_bulk_action( $actions ) {
		$actions['dpptool_sync'] = __( 'Create or update digital passports', 'dpp-tool-for-woocommerce' );
		return $actions;
	}

	/**
	 * Queue the selected products (never synchronous: a list can be long).
	 *
	 * @param string $redirect Redirect address.
	 * @param string $action   Action.
	 * @param int[]  $ids      Product ids.
	 * @return string
	 */
	public function handle_bulk_action( $redirect, $action, $ids ) {
		if ( 'dpptool_sync' !== $action ) {
			return $redirect;
		}
		$queued = 0;
		$sync   = call_user_func( $this->sync_factory );
		foreach ( array_map( 'absint', (array) $ids ) as $id ) {
			if ( ! current_user_can( 'edit_post', $id ) ) {
				continue;
			}
			if ( $this->queue->enqueue( $id ) ) {
				$sync->set_status( $id, Sync::STATUS_QUEUED );
				++$queued;
			}
		}
		return add_query_arg( 'dpptool_queued', $queued, remove_query_arg( 'dpptool_queued', $redirect ) );
	}

	/**
	 * Background sync on save, when enabled. Never calls the API here.
	 *
	 * @param int $product_id Product id.
	 * @return void
	 */
	public function maybe_auto_sync( $product_id ) {
		$settings = Settings::get();
		if ( empty( $settings['auto_sync'] ) || ! Key_Store::has_key() ) {
			return;
		}
		$product = wc_get_product( $product_id );
		if ( ! Sync::supports( $product ) || 'publish' !== $product->get_status() ) {
			return;
		}
		// A short delay lets several saves of the same product collapse into one call.
		if ( $this->queue->enqueue( $product_id, 15 ) ) {
			update_post_meta( $product_id, Sync::META_STATUS, Sync::STATUS_QUEUED );
		}
	}

	/**
	 * Notices: result of an action, and a refused key (on the plugin's screens only).
	 *
	 * @return void
	 */
	public function notices() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			return;
		}
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		$ours   = $screen && in_array( $screen->id, array( 'product', 'edit-product', 'woocommerce_page_' . Settings::PAGE ), true );
		if ( ! $ours ) {
			return;
		}
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- display of a redirect result.
		if ( isset( $_GET['dpptool_queued'] ) ) {
			$count = absint( $_GET['dpptool_queued'] );
			/* translators: %d: number of products. */
			$text = sprintf( _n( '%d product queued for its digital passport.', '%d products queued for their digital passports.', $count, 'dpp-tool-for-woocommerce' ), $count );
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html( $text ) . '</p></div>';
		}
		if ( isset( $_GET['dpptool_result'] ) ) {
			$result   = sanitize_key( wp_unslash( $_GET['dpptool_result'] ) );
			$messages = array(
				'synced'    => array( 'success', __( 'The digital passport is up to date.', 'dpp-tool-for-woocommerce' ) ),
				'unchanged' => array( 'success', __( 'Nothing changed since the last update.', 'dpp-tool-for-woocommerce' ) ),
				'deferred'  => array( 'warning', __( 'The hourly request limit of your DPP-Tool plan is reached; the passport will be sent automatically later.', 'dpp-tool-for-woocommerce' ) ),
				'retrying'  => array( 'warning', __( 'DPP-Tool did not answer; the plugin will try again automatically.', 'dpp-tool-for-woocommerce' ) ),
				'error'     => array( 'error', __( 'The passport could not be created or updated. See the "Digital product passport" box for the reason.', 'dpp-tool-for-woocommerce' ) ),
				'skipped'   => array( 'warning', __( 'This product type does not get a passport (variations are covered by their parent product).', 'dpp-tool-for-woocommerce' ) ),
			);
			if ( isset( $messages[ $result ] ) ) {
				echo '<div class="notice notice-' . esc_attr( $messages[ $result ][0] ) . ' is-dismissible"><p>' . esc_html( $messages[ $result ][1] ) . '</p></div>';
			}
		}
		// phpcs:enable
		if ( get_option( Sync::AUTH_FAILED_OPTION ) ) {
			echo '<div class="notice notice-error is-dismissible"><p>' . esc_html__( 'DPP-Tool refused the API key. Passports are not being updated.', 'dpp-tool-for-woocommerce' ) . ' <a href="' . esc_url( Settings::url() ) . '">' . esc_html__( 'Check the key', 'dpp-tool-for-woocommerce' ) . '</a></p></div>';
		}
	}
}
