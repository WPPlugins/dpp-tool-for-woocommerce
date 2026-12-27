<?php
/**
 * Public product page: passport box via hook, shortcode or block.
 *
 * @package DppTool\Woo
 */

namespace DppTool\Woo;

defined( 'ABSPATH' ) || exit;

/**
 * Renders the "Digital product passport" box. Shows nothing unless the merchant
 * turned display on and the product has a passport. No request to DPP-Tool is
 * made from the visitor's browser: the QR code is a copy stored on the shop.
 */
class Frontend {

	/**
	 * Settings.
	 *
	 * @var array
	 */
	private $settings;

	/**
	 * Constructor.
	 *
	 * @param array $settings Settings.
	 */
	public function __construct( array $settings ) {
		$this->settings = $settings;
	}

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public function register() {
		add_shortcode( 'dpptool_passport', array( $this, 'shortcode' ) );
		add_action( 'init', array( $this, 'register_block' ) );
		add_action( 'wp_enqueue_scripts', array( $this, 'register_style' ) );

		if ( empty( $this->settings['display'] ) ) {
			return;
		}
		// Block themes: WooCommerce's compatibility layer runs these classic hooks
		// around the blocks of its single product template, so the same positions work.
		switch ( $this->settings['placement'] ) {
			case 'summary':
				add_action( 'woocommerce_single_product_summary', array( $this, 'echo_box' ), 25 );
				break;
			case 'after_cart':
				add_action( 'woocommerce_single_product_summary', array( $this, 'echo_box' ), 35 );
				break;
			case 'meta':
				add_action( 'woocommerce_product_meta_end', array( $this, 'echo_box' ) );
				break;
			case 'tab':
				add_filter( 'woocommerce_product_tabs', array( $this, 'add_tab' ) );
				break;
		}
	}

	/**
	 * Register the small stylesheet (enqueued only when a box is printed).
	 *
	 * @return void
	 */
	public function register_style() {
		wp_register_style( 'dpptool-wc-passport', DPPTOOL_WC_URL . 'assets/passport.css', array(), DPPTOOL_WC_VERSION );
	}

	/**
	 * Register the dynamic block (block.json, rendered by PHP, no build step).
	 *
	 * @return void
	 */
	public function register_block() {
		register_block_type(
			DPPTOOL_WC_DIR . 'blocks/passport',
			array(
				'render_callback' => array( $this, 'render_block' ),
			)
		);
		if ( function_exists( 'wp_set_script_translations' ) ) {
			wp_set_script_translations( 'dpp-tool-passport-editor-script', 'dpp-tool-for-woocommerce', DPPTOOL_WC_DIR . 'languages' );
		}
	}

	/**
	 * Block callback.
	 *
	 * @param array          $attributes Block attributes.
	 * @param string         $content    Inner content (none).
	 * @param \WP_Block|null $block      Block instance (carries the postId context in templates).
	 * @return string
	 */
	public function render_block( $attributes, $content = '', $block = null ) {
		$product_id = isset( $attributes['productId'] ) ? absint( $attributes['productId'] ) : 0;
		if ( ! $product_id && is_object( $block ) && ! empty( $block->context['postId'] ) && 'product' === get_post_type( (int) $block->context['postId'] ) ) {
			$product_id = (int) $block->context['postId'];
		}
		$html = $this->box( $product_id ? $product_id : $this->current_product_id(), isset( $attributes['showQr'] ) ? (bool) $attributes['showQr'] : null );
		if ( '' === $html ) {
			return '';
		}
		return '<div ' . get_block_wrapper_attributes() . '>' . $html . '</div>';
	}

	/**
	 * Shortcode [dpptool_passport id="123" qr="yes"].
	 *
	 * @param array|string $atts Attributes.
	 * @return string
	 */
	public function shortcode( $atts ) {
		$atts = shortcode_atts(
			array(
				'id' => 0,
				'qr' => '',
			),
			$atts,
			'dpptool_passport'
		);
		$id   = absint( $atts['id'] );
		$qr   = '' === $atts['qr'] ? null : in_array( strtolower( (string) $atts['qr'] ), array( 'yes', '1', 'true' ), true );
		return $this->box( $id ? $id : $this->current_product_id(), $qr );
	}

	/**
	 * Hook callback.
	 *
	 * @return void
	 */
	public function echo_box() {
		echo $this->box( $this->current_product_id() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from escaped parts in box().
	}

	/**
	 * Add the product tab when the product has a passport.
	 *
	 * @param array $tabs Tabs.
	 * @return array
	 */
	public function add_tab( $tabs ) {
		$id = $this->current_product_id();
		if ( $id && get_post_meta( $id, Sync::META_URL, true ) ) {
			$tabs['dpptool_passport'] = array(
				'title'    => __( 'Product passport', 'dpp-tool-for-woocommerce' ),
				'priority' => 40,
				'callback' => array( $this, 'echo_box' ),
			);
		}
		return $tabs;
	}

	/**
	 * Id of the product being displayed.
	 *
	 * @return int
	 */
	private function current_product_id() {
		global $product;
		if ( is_object( $product ) && method_exists( $product, 'get_id' ) ) {
			return (int) $product->get_id();
		}
		$id = get_the_ID();
		return ( $id && 'product' === get_post_type( $id ) ) ? (int) $id : 0;
	}

	/**
	 * The box HTML, or an empty string.
	 *
	 * @param int       $product_id Product id.
	 * @param bool|null $show_qr    Override of the QR setting.
	 * @return string
	 */
	public function box( $product_id, $show_qr = null ) {
		if ( empty( $this->settings['display'] ) || ! $product_id || 'publish' !== get_post_status( $product_id ) ) {
			return '';
		}
		$url = (string) get_post_meta( $product_id, Sync::META_URL, true );
		if ( '' === $url ) {
			return '';
		}
		$show_qr = null === $show_qr ? ! empty( $this->settings['show_qr'] ) : $show_qr;
		$png     = $show_qr ? (string) get_post_meta( $product_id, Sync::META_QR_PNG, true ) : '';
		if ( '' !== $png && ! preg_match( '#^[A-Za-z0-9+/=]+$#', $png ) ) {
			$png = '';
		}
		wp_enqueue_style( 'dpptool-wc-passport' );

		$html  = '<section class="dpptool-passport" aria-labelledby="dpptool-passport-title-' . (int) $product_id . '">';
		$html .= '<h2 class="dpptool-passport__title" id="dpptool-passport-title-' . (int) $product_id . '">' . esc_html__( 'Digital product passport', 'dpp-tool-for-woocommerce' ) . '</h2>';
		$html .= '<div class="dpptool-passport__body">';
		if ( '' !== $png ) {
			$html .= '<a href="' . esc_url( $url ) . '" class="dpptool-passport__qr"><img src="' . esc_attr( 'data:image/png;base64,' . $png ) . '" width="120" height="120" alt="' . esc_attr__( 'QR code of the digital product passport', 'dpp-tool-for-woocommerce' ) . '" loading="lazy" /></a>';
		}
		$html .= '<p class="dpptool-passport__text">' . esc_html__( 'Scan the QR code or follow the link to see the digital passport of this product.', 'dpp-tool-for-woocommerce' ) . '<br />';
		$html .= '<a href="' . esc_url( $url ) . '" class="dpptool-passport__link">' . esc_html__( 'View the passport', 'dpp-tool-for-woocommerce' ) . '</a></p>';
		$html .= '</div></section>';

		/**
		 * Filter the passport box HTML.
		 *
		 * @param string $html       Box HTML.
		 * @param int    $product_id Product id.
		 */
		return (string) apply_filters( 'dpptool_wc_passport_box_html', $html, $product_id );
	}
}
