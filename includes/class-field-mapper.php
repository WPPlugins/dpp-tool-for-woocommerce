<?php
/**
 * Maps WooCommerce product data to DPP-Tool product fields.
 *
 * @package DppTool\Woo
 */

namespace DppTool\Woo;

defined( 'ABSPATH' ) || exit;

/**
 * Builds the JSON body sent to POST/PUT /api/products from a WC_Product and the
 * merchant's mapping. Pure logic: no HTTP, no database writes.
 */
class Field_Mapper {

	/**
	 * DPP-Tool sectors accepted by the API.
	 */
	const SECTORS = array( 'textiles', 'electronics', 'furniture', 'construction', 'other' );

	/**
	 * Maximum length per DPP-Tool field (database column sizes of the API).
	 */
	const MAX_LENGTH = array(
		'name'              => 255,
		'model'             => 255,
		'manufacturer_name' => 255,
		'external_ref'      => 100,
		'description'       => 5000,
	);

	/**
	 * Weight units the API accepts for net_weight ("lbs", WooCommerce's name for
	 * pounds, is accepted as lb).
	 */
	const WEIGHT_UNITS = array( 'g', 'kg', 'lb', 'oz', 't' );

	/**
	 * Standard fields the plugin can clear on DPP-Tool (sent as null) once the
	 * merchant empties them in WooCommerce. Other fields are never cleared.
	 */
	const CLEARABLE = array( 'description', 'net_weight' );

	/**
	 * Merchant settings (see Settings::get()).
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
	 * DPP-Tool fields a WooCommerce value can be mapped to, with their labels.
	 * Battery fields are deliberately absent: battery passports are out of scope.
	 *
	 * @return array<string,string>
	 */
	public static function targets() {
		return array(
			'name'                 => __( 'Product name', 'dpp-tool-for-woocommerce' ),
			'model'                => __( 'Model / reference', 'dpp-tool-for-woocommerce' ),
			'gtin'                 => __( 'GTIN (EAN, UPC)', 'dpp-tool-for-woocommerce' ),
			'manufacturer_name'    => __( 'Manufacturer name', 'dpp-tool-for-woocommerce' ),
			'manufacturer_country' => __( 'Manufacturer country', 'dpp-tool-for-woocommerce' ),
			'origin_country'       => __( 'Country of origin', 'dpp-tool-for-woocommerce' ),
			'material_composition' => __( 'Materials', 'dpp-tool-for-woocommerce' ),
			'certifications'       => __( 'Certifications (comma-separated)', 'dpp-tool-for-woocommerce' ),
			'recycled_content'     => __( 'Recycled content (%)', 'dpp-tool-for-woocommerce' ),
			'recyclability'        => __( 'Recyclability (%)', 'dpp-tool-for-woocommerce' ),
			'warranty_years'       => __( 'Warranty (years)', 'dpp-tool-for-woocommerce' ),
			'expected_lifetime'    => __( 'Expected lifetime', 'dpp-tool-for-woocommerce' ),
			'image_url'            => __( 'Product image', 'dpp-tool-for-woocommerce' ),
			'description'          => __( 'Description (text, 5000 characters at most)', 'dpp-tool-for-woocommerce' ),
			'net_weight'           => __( 'Net weight (a Weight source, or a "0.85 kg" value)', 'dpp-tool-for-woocommerce' ),
		);
	}

	/**
	 * Default mapping for a new installation.
	 *
	 * @return array<string,string>
	 */
	public static function default_mapping() {
		return array(
			'name'              => 'name',
			'model'             => 'sku',
			'gtin'              => 'gtin',
			'manufacturer_name' => 'brand',
			'image_url'         => 'image',
		);
	}

	/**
	 * WooCommerce sources offered in the mapping screen.
	 *
	 * @return array<string,string> source id => label.
	 */
	public static function sources() {
		$sources = array(
			''                  => __( '(not sent)', 'dpp-tool-for-woocommerce' ),
			'name'              => __( 'Product name', 'dpp-tool-for-woocommerce' ),
			'sku'               => __( 'SKU', 'dpp-tool-for-woocommerce' ),
			'gtin'              => __( 'GTIN, UPC, EAN or ISBN (WooCommerce field)', 'dpp-tool-for-woocommerce' ),
			'brand'             => __( 'Brand (WooCommerce Brands)', 'dpp-tool-for-woocommerce' ),
			'description'       => __( 'Description (text only)', 'dpp-tool-for-woocommerce' ),
			'short_description' => __( 'Short description (text only)', 'dpp-tool-for-woocommerce' ),
			'weight'            => __( 'Weight', 'dpp-tool-for-woocommerce' ),
			'dimensions'        => __( 'Dimensions', 'dpp-tool-for-woocommerce' ),
			'image'             => __( 'Main product image', 'dpp-tool-for-woocommerce' ),
		);
		if ( function_exists( 'wc_get_attribute_taxonomies' ) ) {
			foreach ( (array) wc_get_attribute_taxonomies() as $tax ) {
				$name = 'pa_' . $tax->attribute_name;
				/* translators: %s: attribute name, e.g. "Material". */
				$sources[ 'attribute:' . $name ] = sprintf( __( 'Attribute: %s', 'dpp-tool-for-woocommerce' ), $tax->attribute_label );
			}
		}
		return $sources;
	}

	/**
	 * Build the API body for a product.
	 *
	 * The payload never carries null: "emptied" lists the clearable fields
	 * (see CLEARABLE) that are mapped but now empty, and "invalid" those that are
	 * mapped but whose value could not be sent; Sync decides whether an emptied
	 * field must be cleared on DPP-Tool.
	 *
	 * @param \WC_Product $product Product.
	 * @return array{payload: array, warnings: string[], emptied: string[], invalid: string[]}
	 */
	public function build( $product ) {
		$mapping  = isset( $this->settings['mapping'] ) && is_array( $this->settings['mapping'] ) ? $this->settings['mapping'] : self::default_mapping();
		$payload  = array();
		$warnings = array();
		$emptied  = array();
		$invalid  = array();

		foreach ( array_keys( self::targets() ) as $target ) {
			$source = isset( $mapping[ $target ] ) ? (string) $mapping[ $target ] : '';
			if ( '' === $source ) {
				continue;
			}
			$value = $this->read( $product, $source );
			if ( '' === $value ) {
				if ( in_array( $target, self::CLEARABLE, true ) ) {
					$emptied[] = $target;
				}
				continue;
			}
			if ( 'net_weight' === $target ) {
				$weight = self::parse_weight( $value );
				if ( null === $weight ) {
					/* translators: %s: the weight as read from WooCommerce. */
					$warnings[] = sprintf( __( 'The weight "%s" is not a number with a unit (g, kg, lb, oz or t) and was not sent.', 'dpp-tool-for-woocommerce' ), $value );
					$invalid[]  = $target;
					continue;
				}
				$value = $weight;
			}
			$payload[ $target ] = $value;
		}

		// Manufacturer: required by the API. A brand is not always the legal
		// manufacturer, so the merchant can set the right name in the settings.
		if ( empty( $payload['manufacturer_name'] ) && ! empty( $this->settings['manufacturer_name'] ) ) {
			$payload['manufacturer_name'] = (string) $this->settings['manufacturer_name'];
		}
		if ( empty( $payload['name'] ) ) {
			$payload['name'] = $this->clean( $product->get_name() );
		}

		// GTIN: send only a value that passes the GS1 check, so a typo never blocks
		// the passport. The merchant sees a warning instead.
		if ( isset( $payload['gtin'] ) ) {
			$gtin = preg_replace( '/\s+/', '', $payload['gtin'] );
			if ( self::gtin_is_valid( $gtin ) ) {
				$payload['gtin'] = $gtin;
			} else {
				unset( $payload['gtin'] );
				/* translators: %s: the GTIN as typed by the merchant. */
				$warnings[] = sprintf( __( 'The GTIN "%s" failed the GS1 check digit test and was not sent.', 'dpp-tool-for-woocommerce' ), $gtin );
			}
		}

		// Image: DPP-Tool downloads it once and serves its own copy; it must be a
		// public https:// address.
		if ( isset( $payload['image_url'] ) && 0 !== strpos( $payload['image_url'], 'https://' ) ) {
			unset( $payload['image_url'] );
			$warnings[] = __( 'The product image was not sent: DPP-Tool only accepts images at a public https:// address.', 'dpp-tool-for-woocommerce' );
		}

		$sector = $this->sector_for( $product );
		if ( '' !== $sector ) {
			$payload['sector'] = $sector;
		}

		// Custom fields (DPP-Tool Pro plan and above): key => source.
		$custom = array();
		if ( ! empty( $this->settings['custom_fields'] ) && is_array( $this->settings['custom_fields'] ) ) {
			foreach ( $this->settings['custom_fields'] as $row ) {
				if ( empty( $row['key'] ) || empty( $row['source'] ) ) {
					continue;
				}
				$value = $this->read( $product, (string) $row['source'] );
				if ( '' !== $value ) {
					$custom[ sanitize_key( $row['key'] ) ] = mb_substr( $value, 0, 5000 );
				}
			}
		}
		if ( $custom ) {
			$payload['custom_fields'] = $custom;
		}

		$payload['external_ref'] = $this->external_ref( $product );

		foreach ( self::MAX_LENGTH as $field => $max ) {
			if ( isset( $payload[ $field ] ) && is_string( $payload[ $field ] ) && mb_strlen( $payload[ $field ] ) > $max ) {
				$payload[ $field ] = mb_substr( $payload[ $field ], 0, $max );
			}
		}

		return array(
			'payload'  => $payload,
			'warnings' => $warnings,
			'emptied'  => $emptied,
			'invalid'  => $invalid,
		);
	}

	/**
	 * Turn "0.85 kg" (or "850 g", "2,5 lbs") into the API's net_weight object.
	 *
	 * @param string $text Value and unit.
	 * @return array{value: float|int, unit: string}|null Null when it is not a weight.
	 */
	public static function parse_weight( $text ) {
		if ( ! preg_match( '/^\s*(\d+(?:[.,]\d+)?)\s*([a-z]+)\s*$/i', (string) $text, $m ) ) {
			return null;
		}
		$unit = strtolower( $m[2] );
		if ( 'lbs' === $unit ) {
			$unit = 'lb';
		}
		if ( ! in_array( $unit, self::WEIGHT_UNITS, true ) ) {
			return null;
		}
		$value = (float) str_replace( ',', '.', $m[1] );
		return array(
			'value' => $value,
			'unit'  => $unit,
		);
	}

	/**
	 * The product's identity in DPP-Tool (external_ref, unique per account): the
	 * SKU when there is one, otherwise "woo-" and the product id.
	 *
	 * @param \WC_Product $product Product.
	 * @return string
	 */
	public function external_ref( $product ) {
		$mode = isset( $this->settings['identity'] ) ? $this->settings['identity'] : 'sku';
		$sku  = trim( (string) $product->get_sku() );
		if ( 'sku' === $mode && '' !== $sku ) {
			return mb_substr( $sku, 0, 100 );
		}
		return 'woo-' . (int) $product->get_id();
	}

	/**
	 * Sector of a product: its own choice, or the shop default.
	 *
	 * @param \WC_Product $product Product.
	 * @return string
	 */
	public function sector_for( $product ) {
		$own = (string) get_post_meta( $product->get_id(), Sync::META_SECTOR, true );
		if ( in_array( $own, self::SECTORS, true ) ) {
			return $own;
		}
		$default = isset( $this->settings['sector'] ) ? (string) $this->settings['sector'] : 'other';
		return in_array( $default, self::SECTORS, true ) ? $default : 'other';
	}

	/**
	 * Read one source value from a product, as plain text.
	 *
	 * @param \WC_Product $product Product.
	 * @param string      $source  Source id.
	 * @return string
	 */
	public function read( $product, $source ) {
		switch ( $source ) {
			case 'name':
				return $this->clean( $product->get_name() );
			case 'sku':
				return $this->clean( $product->get_sku() );
			case 'gtin':
				return method_exists( $product, 'get_global_unique_id' ) ? $this->clean( $product->get_global_unique_id() ) : '';
			case 'brand':
				return $this->brand( $product );
			case 'description':
				return $this->clean( $product->get_description() );
			case 'short_description':
				return $this->clean( $product->get_short_description() );
			case 'weight':
				$weight = (string) $product->get_weight();
				return '' === $weight ? '' : $weight . ' ' . get_option( 'woocommerce_weight_unit', 'kg' );
			case 'dimensions':
				$dims = array_filter( array( (string) $product->get_length(), (string) $product->get_width(), (string) $product->get_height() ), 'strlen' );
				return $dims ? implode( ' × ', $dims ) . ' ' . get_option( 'woocommerce_dimension_unit', 'cm' ) : '';
			case 'image':
				$image_id = (int) $product->get_image_id();
				if ( ! $image_id ) {
					return '';
				}
				$url = wp_get_attachment_image_url( $image_id, 'full' );
				return $url ? (string) $url : '';
		}
		if ( 0 === strpos( $source, 'attribute:' ) ) {
			return $this->clean( $product->get_attribute( substr( $source, 10 ) ) );
		}
		return '';
	}

	/**
	 * Brand names from the WooCommerce Brands taxonomy (core since WooCommerce 9.6).
	 *
	 * @param \WC_Product $product Product.
	 * @return string
	 */
	private function brand( $product ) {
		if ( ! taxonomy_exists( 'product_brand' ) ) {
			return '';
		}
		$terms = get_the_terms( $product->get_id(), 'product_brand' );
		if ( ! is_array( $terms ) || ! $terms ) {
			return '';
		}
		return $this->clean( implode( ', ', wp_list_pluck( $terms, 'name' ) ) );
	}

	/**
	 * Plain text: tags removed, entities decoded, whitespace collapsed (line breaks kept).
	 *
	 * @param mixed $value Value.
	 * @return string
	 */
	private function clean( $value ) {
		if ( ! is_scalar( $value ) ) {
			return '';
		}
		$text = wp_strip_all_tags( strip_shortcodes( (string) $value ) );
		$text = html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$text = preg_replace( "/[ \t]+/", ' ', $text );
		$text = preg_replace( "/\n{3,}/", "\n\n", $text );
		return trim( (string) $text );
	}

	/**
	 * GS1 GTIN check: 8, 12, 13 or 14 digits with a valid mod-10 check digit.
	 *
	 * @param string $gtin Candidate.
	 * @return bool
	 */
	public static function gtin_is_valid( $gtin ) {
		if ( ! preg_match( '/^(\d{8}|\d{12}|\d{13}|\d{14})$/', $gtin ) ) {
			return false;
		}
		$digits = str_pad( $gtin, 14, '0', STR_PAD_LEFT );
		$sum    = 0;
		for ( $i = 0; $i < 13; $i++ ) {
			$sum += (int) $digits[ $i ] * ( 0 === $i % 2 ? 3 : 1 );
		}
		return ( ( 10 - ( $sum % 10 ) ) % 10 ) === (int) $digits[13];
	}
}
