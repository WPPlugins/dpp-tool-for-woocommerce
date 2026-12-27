<?php
/**
 * Thin client for the DPP-Tool REST API.
 *
 * @package DppTool\Woo
 */

namespace DppTool\Woo;

defined( 'ABSPATH' ) || exit;

/**
 * Calls https://dpp-tool.com/api with the merchant's key. Never throws: every
 * outcome, including a timeout, comes back as an Api_Result.
 *
 * API reference: https://dpp-tool.com/en/api-docs/
 */
class Api_Client {

	const DEFAULT_BASE = 'https://dpp-tool.com/api';
	const TIMEOUT      = 15;

	/**
	 * API key in clear.
	 *
	 * @var string
	 */
	private $key;

	/**
	 * Base URL without trailing slash.
	 *
	 * @var string
	 */
	private $base;

	/**
	 * Constructor.
	 *
	 * @param string      $key  API key.
	 * @param string|null $base Base URL; defaults to DPPTOOL_API_BASE or the production API.
	 */
	public function __construct( $key, $base = null ) {
		$this->key  = (string) $key;
		$this->base = rtrim( null === $base ? self::base_url() : (string) $base, '/' );
	}

	/**
	 * The API base URL. Only overridable from wp-config.php (DPPTOOL_API_BASE), for
	 * a test server; never from the admin screens.
	 *
	 * @return string
	 */
	public static function base_url() {
		if ( defined( 'DPPTOOL_API_BASE' ) ) {
			$base = (string) constant( 'DPPTOOL_API_BASE' );
			$host = (string) wp_parse_url( $base, PHP_URL_HOST );
			$ok   = 0 === strpos( $base, 'https://' )
				|| ( 0 === strpos( $base, 'http://' ) && in_array( $host, array( '127.0.0.1', 'localhost' ), true ) );
			if ( $ok ) {
				return rtrim( $base, '/' );
			}
		}
		return self::DEFAULT_BASE;
	}

	/**
	 * Who is calling: account, plan, key scope, features, product quota and the
	 * rate-limit state (GET /api/me). It counts as one request of the hourly budget.
	 *
	 * @return Api_Result
	 */
	public function me() {
		return $this->request( 'GET', '/me' );
	}

	/**
	 * Check the key. Same call as me().
	 *
	 * @return Api_Result
	 */
	public function test_connection() {
		return $this->me();
	}

	/**
	 * Fetch one product by its DPP-Tool id.
	 *
	 * @param string $id DPP-Tool product id.
	 * @return Api_Result
	 */
	public function get_product( $id ) {
		return $this->request( 'GET', '/products/' . rawurlencode( $id ) );
	}

	/**
	 * Create a product (its passport is generated at once).
	 *
	 * @param array  $payload         Fields.
	 * @param string $idempotency_key Same key + same body = the first response is replayed.
	 * @return Api_Result
	 */
	public function create_product( array $payload, $idempotency_key = '' ) {
		$headers = array();
		if ( '' !== $idempotency_key ) {
			$headers['Idempotency-Key'] = $idempotency_key;
		}
		return $this->request( 'POST', '/products', $payload, array(), $headers );
	}

	/**
	 * Create the product, or update the one that already has this external_ref
	 * (else the same model and batch number), in a single call
	 * (POST /api/products with on_conflict "update"). The answer carries
	 * action (created|updated), matched_by (external_ref|sku, on update) and
	 * unchanged (true when nothing differed and no passport version was sealed).
	 *
	 * @param array  $payload         Fields, external_ref included.
	 * @param string $idempotency_key Same key + same body = the first response is replayed.
	 * @return Api_Result
	 */
	public function upsert_product( array $payload, $idempotency_key = '' ) {
		$payload['on_conflict'] = 'update';
		return $this->create_product( $payload, $idempotency_key );
	}

	/**
	 * Partial update of a product; its passport gets a new version, same URL.
	 *
	 * @param string $id      DPP-Tool product id.
	 * @param array  $payload Fields to change.
	 * @return Api_Result
	 */
	public function update_product( $id, array $payload ) {
		return $this->request( 'PUT', '/products/' . rawurlencode( $id ), $payload );
	}

	/**
	 * Perform a request.
	 *
	 * @param string     $method  HTTP method.
	 * @param string     $path    Path under the base, no trailing slash.
	 * @param array|null $body    JSON body.
	 * @param array      $query   Query arguments.
	 * @param array      $headers Extra headers.
	 * @return Api_Result
	 */
	public function request( $method, $path, $body = null, array $query = array(), array $headers = array() ) {
		if ( '' === $this->key ) {
			return new Api_Result( 0, array(), Api_Result::AUTH, 0, __( 'No API key is saved.', 'dpp-tool-for-woocommerce' ) );
		}
		$url = $this->base . $path;
		if ( $query ) {
			$url = add_query_arg( array_map( 'rawurlencode', $query ), $url );
		}
		$args = array(
			'method'      => $method,
			'timeout'     => self::TIMEOUT,
			'redirection' => 0,
			'user-agent'  => 'DPP-Tool-for-WooCommerce/' . ( defined( 'DPPTOOL_WC_VERSION' ) ? DPPTOOL_WC_VERSION : 'dev' ),
			'headers'     => array_merge(
				array(
					'Authorization' => 'Bearer ' . $this->key,
					'Accept'        => 'application/json',
				),
				$headers
			),
		);
		if ( null !== $body ) {
			$args['headers']['Content-Type'] = 'application/json; charset=utf-8';
			$args['body']                    = wp_json_encode( $body );
		}

		$response = wp_remote_request( $url, $args );
		return self::classify( $response );
	}

	/**
	 * Turn a wp_remote_request() response into an Api_Result.
	 *
	 * @param array|\WP_Error $response Response.
	 * @return Api_Result
	 */
	public static function classify( $response ) {
		if ( is_wp_error( $response ) ) {
			return new Api_Result(
				0,
				array(),
				Api_Result::NETWORK,
				0,
				/* translators: %s: transport error, e.g. "cURL error 28: Operation timed out". */
				sprintf( __( 'DPP-Tool could not be reached: %s', 'dpp-tool-for-woocommerce' ), $response->get_error_message() )
			);
		}
		$status  = (int) wp_remote_retrieve_response_code( $response );
		$decoded = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		$body    = is_array( $decoded ) ? $decoded : array();
		$error   = isset( $body['error'] ) && is_scalar( $body['error'] ) ? (string) $body['error'] : '';
		$code    = isset( $body['code'] ) && is_string( $body['code'] ) ? $body['code'] : '';
		$rate    = self::rate_state( $response );

		if ( $status >= 200 && $status < 300 ) {
			return new Api_Result( $status, $body, Api_Result::OK, 0, '', '', $rate );
		}
		if ( 429 === $status ) {
			// Retry-After is the real delay (latest of the 60 s block and the window).
			$retry = (int) wp_remote_retrieve_header( $response, 'retry-after' );
			if ( $retry < 1 && isset( $body['retry_after'] ) ) {
				$retry = (int) $body['retry_after'];
			}
			return new Api_Result(
				$status,
				$body,
				Api_Result::RATE_LIMITED,
				$retry > 0 ? $retry : 60,
				__( 'The hourly request limit of your DPP-Tool plan is reached. The plugin will try again automatically.', 'dpp-tool-for-woocommerce' ),
				$code,
				$rate
			);
		}
		if ( $status >= 500 || 0 === $status ) {
			return new Api_Result(
				$status,
				$body,
				Api_Result::SERVER,
				0,
				/* translators: %d: HTTP status code. */
				sprintf( __( 'DPP-Tool answered with a server error (HTTP %d). The plugin will try again automatically.', 'dpp-tool-for-woocommerce' ), $status ),
				$code,
				$rate
			);
		}
		$map  = array(
			401 => Api_Result::AUTH,
			403 => Api_Result::FORBIDDEN,
			404 => Api_Result::NOT_FOUND,
			409 => Api_Result::CONFLICT,
		);
		$kind = isset( $map[ $status ] ) ? $map[ $status ] : Api_Result::VALIDATION;
		if ( Api_Result::AUTH === $kind ) {
			$error = __( 'The API key was refused (missing, wrong or deleted). Enter a valid key in WooCommerce > DPP-Tool.', 'dpp-tool-for-woocommerce' );
		} else {
			$known = self::message_for_code( $code );
			if ( '' !== $known ) {
				$error = $known;
			} elseif ( '' === $error ) {
				/* translators: %d: HTTP status code. */
				$error = sprintf( __( 'DPP-Tool refused the request (HTTP %d).', 'dpp-tool-for-woocommerce' ), $status );
			}
		}
		return new Api_Result( $status, $body, $kind, 0, $error, $code, $rate );
	}

	/**
	 * X-RateLimit-* headers as integers (limit, remaining, reset), or an empty
	 * array when the API did not send them (401 and the 403s refused before counting).
	 *
	 * @param array $response wp_remote_request() response.
	 * @return array
	 */
	public static function rate_state( $response ) {
		$out = array();
		foreach ( array( 'limit', 'remaining', 'reset' ) as $name ) {
			$value = wp_remote_retrieve_header( $response, 'x-ratelimit-' . $name );
			if ( is_array( $value ) ) {
				$value = reset( $value );
			}
			if ( '' === (string) $value || ! is_numeric( $value ) ) {
				return array();
			}
			$out[ $name ] = (int) $value;
		}
		return $out;
	}

	/**
	 * Plain-language message for an API error code the merchant can act on. Codes
	 * not listed here keep the API's own message.
	 *
	 * @param string $code Code from the response body.
	 * @return string '' when the code has no dedicated message.
	 */
	public static function message_for_code( $code ) {
		switch ( $code ) {
			case 'read_only_key':
				return __( 'This API key is read-only. Create a key with "Read and write" access in DPP-Tool and enter it here.', 'dpp-tool-for-woocommerce' );
			case 'read_only_role':
				return __( 'Your DPP-Tool user has a read-only role on this account, so it cannot create or change passports.', 'dpp-tool-for-woocommerce' );
			case 'quota_reached':
				return __( 'The product limit of your DPP-Tool plan is reached. Change plan or remove products in DPP-Tool, then send the product again.', 'dpp-tool-for-woocommerce' );
			case 'account_over_limit':
				return __( 'Your DPP-Tool account is above the limits of its plan, so changes are paused. Deactivate products or change plan in DPP-Tool, then send the product again.', 'dpp-tool-for-woocommerce' );
			case 'ambiguous_match':
				return __( 'Several DPP-Tool products have this SKU and batch number, so the plugin cannot tell which one to update. Remove the duplicates in DPP-Tool, then send the product again.', 'dpp-tool-for-woocommerce' );
			case 'idempotency_key_reused':
				return __( 'DPP-Tool received two different requests under the same key. The plugin will use a new one on the next attempt.', 'dpp-tool-for-woocommerce' );
		}
		return '';
	}
}
