<?php
/**
 * Outcome of one DPP-Tool API call.
 *
 * @package DppTool\Woo
 */

namespace DppTool\Woo;

defined( 'ABSPATH' ) || exit;

/**
 * Value object: HTTP status, decoded body and a classification the queue can act on.
 */
class Api_Result {

	const OK           = 'ok';
	const AUTH         = 'auth';          // 401: key missing, wrong or deleted.
	const FORBIDDEN    = 'forbidden';     // 403: plan without API access, read-only key or role, quota.
	const NOT_FOUND    = 'not_found';     // 404.
	const CONFLICT     = 'conflict';      // 409: external_ref already used, idempotency key reused.
	const VALIDATION   = 'validation';    // 400 / 413 / 422.
	const RATE_LIMITED = 'rate_limited';  // 429.
	const SERVER       = 'server';        // 5xx.
	const NETWORK      = 'network';       // Timeout, DNS, TLS: no HTTP response.

	/**
	 * HTTP status (0 when there was no response).
	 *
	 * @var int
	 */
	public $status;

	/**
	 * Decoded JSON body.
	 *
	 * @var array
	 */
	public $body;

	/**
	 * One of the class constants.
	 *
	 * @var string
	 */
	public $kind;

	/**
	 * Seconds to wait before retrying, from Retry-After (429) or 0.
	 *
	 * @var int
	 */
	public $retry_after;

	/**
	 * Human-readable error, empty on success.
	 *
	 * @var string
	 */
	public $message;

	/**
	 * Machine-readable error code of the API ("code" in the body, e.g.
	 * quota_reached, ambiguous_match), empty when absent.
	 *
	 * @var string
	 */
	public $code;

	/**
	 * Rate-limit state after this call, from the X-RateLimit-* headers:
	 * limit, remaining, reset (Unix time). Empty when the API sent none.
	 *
	 * @var array
	 */
	public $rate;

	/**
	 * Constructor.
	 *
	 * @param int    $status      HTTP status.
	 * @param array  $body        Decoded body.
	 * @param string $kind        Classification.
	 * @param int    $retry_after Seconds.
	 * @param string $message     Error message.
	 * @param string $code        API error code.
	 * @param array  $rate        Rate-limit state.
	 */
	public function __construct( $status, array $body, $kind, $retry_after = 0, $message = '', $code = '', array $rate = array() ) {
		$this->status      = (int) $status;
		$this->body        = $body;
		$this->kind        = $kind;
		$this->retry_after = (int) $retry_after;
		$this->message     = (string) $message;
		$this->code        = (string) $code;
		$this->rate        = $rate;
	}

	/**
	 * Same result with another classification (used to turn a 409 "key still in
	 * progress" into a retryable failure).
	 *
	 * @param string $kind Classification.
	 * @return Api_Result
	 */
	public function with_kind( $kind ) {
		return new self( $this->status, $this->body, $kind, $this->retry_after, $this->message, $this->code, $this->rate );
	}

	/**
	 * Seconds until a request slot frees up when the budget is spent, else 0.
	 *
	 * @return int
	 */
	public function budget_exhausted_for() {
		if ( isset( $this->rate['remaining'], $this->rate['reset'] ) && 0 === $this->rate['remaining'] ) {
			return max( 1, (int) $this->rate['reset'] - time() );
		}
		return 0;
	}

	/**
	 * Whether the call succeeded.
	 *
	 * @return bool
	 */
	public function ok() {
		return self::OK === $this->kind;
	}

	/**
	 * Whether a later retry may succeed without anything being changed.
	 *
	 * @return bool
	 */
	public function is_transient() {
		return in_array( $this->kind, array( self::RATE_LIMITED, self::SERVER, self::NETWORK ), true );
	}

	/**
	 * Validation details sent by the API ("details": [...]), flattened to strings.
	 *
	 * @return string[]
	 */
	public function details() {
		if ( empty( $this->body['details'] ) || ! is_array( $this->body['details'] ) ) {
			return array();
		}
		$out = array();
		foreach ( $this->body['details'] as $key => $value ) {
			if ( is_scalar( $value ) ) {
				$out[] = is_string( $key ) ? $key . ': ' . $value : (string) $value;
			}
		}
		return $out;
	}
}
