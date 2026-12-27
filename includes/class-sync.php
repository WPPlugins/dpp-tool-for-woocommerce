<?php
/**
 * Create or update the DPP-Tool passport of one WooCommerce product.
 *
 * @package DppTool\Woo
 */

namespace DppTool\Woo;

defined( 'ABSPATH' ) || exit;

/**
 * Idempotent synchronisation of one product.
 *
 * - The product's identity in DPP-Tool is its external_ref (SKU or "woo-<id>"),
 *   unique per DPP-Tool account. A product without a known DPP-Tool id is sent
 *   with on_conflict "update": one call creates it or updates the product that
 *   already holds the reference, so a lost id or a reinstall never creates a twin.
 * - A creation carries an Idempotency-Key derived from the product and its data,
 *   so a retry after a lost response replays the first answer instead of creating
 *   a second product.
 * - Unchanged data is not sent again (local hash, which saves requests of the
 *   hourly budget), and DPP-Tool itself answers "unchanged" without sealing a new
 *   passport version when a forced send carries nothing new.
 * - A clearable field (description, net weight) emptied by the merchant is sent
 *   as null to a linked product, so DPP-Tool clears it, when it may still hold a
 *   value sent earlier (META_SENT; unknown for products synced before it
 *   existed). The local hash ignores these nulls: once cleared, the next sync
 *   is skipped.
 */
class Sync {

	const META_ID        = '_dpptool_product_id';
	const META_SLUG      = '_dpptool_passport_slug';
	const META_URL       = '_dpptool_passport_url';
	const META_QR_URL    = '_dpptool_qr_url';
	const META_QR_PNG    = '_dpptool_qr_png';
	const META_HASH      = '_dpptool_hash';
	const META_STATUS    = '_dpptool_status';
	const META_ERROR     = '_dpptool_error';
	const META_WARNINGS  = '_dpptool_warnings';
	const META_SYNCED_AT = '_dpptool_synced_at';
	const META_ATTEMPTS  = '_dpptool_attempts';
	const META_SECTOR    = '_dpptool_sector';
	const META_IDEM_SALT = '_dpptool_idem_salt';
	const META_SENT      = '_dpptool_sent_fields';

	const STATUS_QUEUED   = 'queued';
	const STATUS_SYNCED   = 'synced';
	const STATUS_RETRYING = 'retrying';
	const STATUS_ERROR    = 'error';

	const AUTH_FAILED_OPTION = 'dpptool_wc_auth_failed';

	/**
	 * Delays before retries 1, 2, 3 and 4 after a server or network error.
	 */
	const BACKOFF = array( 60, 300, 900, 3600 );

	/**
	 * API client.
	 *
	 * @var Api_Client
	 */
	private $client;

	/**
	 * Field mapper.
	 *
	 * @var Field_Mapper
	 */
	private $mapper;

	/**
	 * Queue.
	 *
	 * @var Queue
	 */
	private $queue;

	/**
	 * True while running inside an Action Scheduler callback: the running action
	 * counts as "scheduled", so a retry must bypass the duplicate check.
	 *
	 * @var bool
	 */
	private $in_queue = false;

	/**
	 * Constructor.
	 *
	 * @param Api_Client   $client Client.
	 * @param Field_Mapper $mapper Mapper.
	 * @param Queue        $queue  Queue.
	 */
	public function __construct( Api_Client $client, Field_Mapper $mapper, Queue $queue ) {
		$this->client = $client;
		$this->mapper = $mapper;
		$this->queue  = $queue;
	}

	/**
	 * Whether a product type gets a passport (variations are covered by their parent in v1).
	 *
	 * @param \WC_Product|null|false $product Product.
	 * @return bool
	 */
	public static function supports( $product ) {
		return is_object( $product ) && ! $product->is_type( 'variation' ) && 'trash' !== $product->get_status();
	}

	/**
	 * Action Scheduler callback.
	 *
	 * @param int $product_id Product id.
	 * @return void
	 */
	public function handle_queued( $product_id ) {
		$this->in_queue = true;
		try {
			$this->sync( (int) $product_id );
		} finally {
			$this->in_queue = false;
		}
	}

	/**
	 * Synchronise one product.
	 *
	 * @param int  $product_id Product id.
	 * @param bool $force      Send even when nothing changed since the last sync.
	 * @return string One of: synced, unchanged, deferred, retrying, error, skipped.
	 */
	public function sync( $product_id, $force = false ) {
		$product = wc_get_product( $product_id );
		if ( ! self::supports( $product ) ) {
			return 'skipped';
		}

		$paused_until = $this->queue->paused_until();
		if ( $paused_until > 0 ) {
			$this->queue->enqueue( $product_id, $paused_until - time(), $this->in_queue );
			$this->set_status( $product_id, self::STATUS_QUEUED, __( 'Waiting for the hourly request limit of your DPP-Tool plan to reset.', 'dpp-tool-for-woocommerce' ) );
			return 'deferred';
		}

		$built    = $this->mapper->build( $product );
		$payload  = $built['payload'];
		$hash     = self::hash( $payload ); // Without the clearing nulls.
		$dpp_id   = (string) get_post_meta( $product_id, self::META_ID, true );
		$previous = $this->previously_sent( $product_id, $dpp_id );
		$clears   = array_values( array_intersect( isset( $built['emptied'] ) ? (array) $built['emptied'] : array(), $previous ) );
		$adopted  = false;

		update_post_meta( $product_id, self::META_WARNINGS, $built['warnings'] );

		// Without a record, an emptied field may still hold a value on DPP-Tool even
		// though the hash is unchanged (emptied under a version that never cleared):
		// send once, the record written on success lets later syncs skip.
		$unknown = $clears && ! is_array( get_post_meta( $product_id, self::META_SENT, true ) );

		if ( ! $force && '' !== $dpp_id && ! $unknown
			&& get_post_meta( $product_id, self::META_HASH, true ) === $hash
			&& self::STATUS_SYNCED === get_post_meta( $product_id, self::META_STATUS, true ) ) {
			return 'unchanged';
		}

		$result = null;
		if ( '' !== $dpp_id ) {
			$result = $this->client->update_product( $dpp_id, $payload + array_fill_keys( $clears, null ) );
			if ( Api_Result::NOT_FOUND === $result->kind ) {
				// Deleted in DPP-Tool: forget the id and create it again below.
				$this->note_rate_limit( $result );
				$this->forget( $product_id );
				$dpp_id   = '';
				$previous = array();
				$result   = null;
			}
		}
		if ( null === $result ) {
			// Create, or update the product that already holds this external_ref.
			$result = $this->client->upsert_product( $payload, $this->idempotency_key( $product_id, $hash ) );
			// An existing product matched by external_ref: what it holds is unknown.
			$adopted = isset( $result->body['action'] ) && 'updated' === $result->body['action'];
			if ( Api_Result::CONFLICT === $result->kind ) {
				if ( 'ambiguous_match' === $result->code || 'idempotency_key_reused' === $result->code ) {
					// Final: the merchant has to act (duplicates), nothing was changed.
					$result = $result->with_kind( Api_Result::VALIDATION );
				} elseif ( ! empty( $result->body['product_id'] ) && 'idempotency_in_progress' !== $result->code ) {
					// The external_ref was taken between the lookup and the insert: same product, update it.
					$dpp_id  = (string) $result->body['product_id'];
					$adopted = true;
					$result  = $this->client->update_product( $dpp_id, $payload );
				} else {
					// The same idempotency key is still being processed by an earlier request. Retry later.
					$result = $result->with_kind( Api_Result::SERVER );
				}
			}
		}
		$this->note_rate_limit( $result );

		if ( $result->ok() ) {
			$this->store_success( $product_id, $result->body, $hash, $dpp_id );
			$this->store_sent( $product_id, $payload, $built, $previous, $adopted );
			$this->rotate_idempotency( $product_id );
			return ! empty( $result->body['unchanged'] ) ? 'unchanged' : 'synced';
		}
		$outcome = $this->handle_failure( $product_id, $result );
		if ( 'error' === $outcome ) {
			$this->rotate_idempotency( $product_id );
		}
		return $outcome;
	}

	/**
	 * Clearable fields DPP-Tool may still hold from an earlier sync of a product.
	 * Without a record (product synced by a version that kept none, or adopted
	 * from an existing DPP-Tool product), a linked product may hold any of them.
	 *
	 * @param int    $product_id Product id.
	 * @param string $dpp_id     Known DPP-Tool id, if any.
	 * @return string[]
	 */
	private function previously_sent( $product_id, $dpp_id ) {
		if ( '' === $dpp_id ) {
			return array();
		}
		$sent = get_post_meta( $product_id, self::META_SENT, true );
		return is_array( $sent ) ? array_values( array_intersect( Field_Mapper::CLEARABLE, $sent ) ) : Field_Mapper::CLEARABLE;
	}

	/**
	 * After a successful write, record which clearable fields DPP-Tool now holds:
	 * those sent with a value, plus those it held before and that were left
	 * untouched because the new value could not be sent (an unreadable weight).
	 *
	 * @param int      $product_id Product id.
	 * @param array    $payload    Payload sent (without the clearing nulls).
	 * @param array    $built      Mapper output.
	 * @param string[] $previous   Fields held before this write.
	 * @param bool     $adopted    Whether an existing DPP-Tool product was adopted.
	 * @return void
	 */
	private function store_sent( $product_id, array $payload, array $built, array $previous, $adopted ) {
		if ( $adopted ) {
			delete_post_meta( $product_id, self::META_SENT );
			return;
		}
		$invalid = isset( $built['invalid'] ) ? (array) $built['invalid'] : array();
		$sent    = array();
		foreach ( Field_Mapper::CLEARABLE as $field ) {
			if ( isset( $payload[ $field ] ) || ( in_array( $field, $invalid, true ) && in_array( $field, $previous, true ) ) ) {
				$sent[] = $field;
			}
		}
		update_post_meta( $product_id, self::META_SENT, $sent );
	}

	/**
	 * When the hourly budget is spent (X-RateLimit-Remaining 0), pause every call
	 * until the slot DPP-Tool announced, instead of running into a 429.
	 *
	 * @param Api_Result $result Result of the last call.
	 * @return void
	 */
	private function note_rate_limit( Api_Result $result ) {
		if ( Api_Result::RATE_LIMITED === $result->kind ) {
			return; // Handled with Retry-After in handle_failure().
		}
		$wait = $result->budget_exhausted_for();
		if ( $wait > 0 ) {
			$this->queue->pause( $wait );
		}
	}

	/**
	 * Idempotency key: same product + same data + same attempt series = same key.
	 *
	 * DPP-Tool stores the response of a key for 24 hours and replays it (plan and
	 * quota refusals excepted: those release the key). The key therefore stays the
	 * same only across retries of a transient failure (timeout, 5xx), where a
	 * replay is exactly what prevents a twin; after a final answer (success or a
	 * refusal the merchant must fix), the series salt is rotated so the next
	 * attempt is a new request instead of a replay of the old answer (a passport
	 * deleted in DPP-Tool would otherwise "come back" as the stored 201).
	 *
	 * @param int    $product_id Product id.
	 * @param string $hash       Payload hash.
	 * @return string
	 */
	public function idempotency_key( $product_id, $hash ) {
		$salt = (string) get_post_meta( $product_id, self::META_IDEM_SALT, true );
		return 'wc-' . substr( hash( 'sha256', home_url() . '|' . (int) $product_id . '|' . $hash . '|' . $salt ), 0, 48 );
	}

	/**
	 * Start a new idempotency series for a product.
	 *
	 * @param int $product_id Product id.
	 * @return void
	 */
	private function rotate_idempotency( $product_id ) {
		update_post_meta( $product_id, self::META_IDEM_SALT, bin2hex( random_bytes( 6 ) ) );
	}

	/**
	 * Stable hash of a payload (key order does not matter).
	 *
	 * @param array $payload Payload.
	 * @return string
	 */
	public static function hash( array $payload ) {
		ksort( $payload );
		if ( isset( $payload['custom_fields'] ) && is_array( $payload['custom_fields'] ) ) {
			ksort( $payload['custom_fields'] );
		}
		return hash( 'sha256', (string) wp_json_encode( $payload ) );
	}

	/**
	 * Record a successful write.
	 *
	 * @param int    $product_id Product id.
	 * @param array  $body       API response.
	 * @param string $hash       Payload hash.
	 * @param string $dpp_id     Known DPP-Tool id, if any.
	 * @return void
	 */
	private function store_success( $product_id, array $body, $hash, $dpp_id ) {
		$id = isset( $body['product_id'] ) ? (string) $body['product_id'] : $dpp_id;
		update_post_meta( $product_id, self::META_ID, sanitize_text_field( $id ) );
		update_post_meta( $product_id, self::META_SLUG, isset( $body['passport_slug'] ) ? sanitize_text_field( (string) $body['passport_slug'] ) : '' );
		update_post_meta( $product_id, self::META_URL, isset( $body['passport_url'] ) ? esc_url_raw( (string) $body['passport_url'] ) : '' );
		$qr_url = isset( $body['qr_code_url'] ) ? esc_url_raw( (string) $body['qr_code_url'] ) : '';
		update_post_meta( $product_id, self::META_QR_URL, $qr_url );
		update_post_meta( $product_id, self::META_HASH, $hash );
		update_post_meta( $product_id, self::META_SYNCED_AT, time() );
		update_post_meta( $product_id, self::META_ATTEMPTS, 0 );
		delete_post_meta( $product_id, self::META_ERROR );
		update_post_meta( $product_id, self::META_STATUS, self::STATUS_SYNCED );
		delete_option( self::AUTH_FAILED_OPTION );
		$this->cache_qr( $product_id, $qr_url );
	}

	/**
	 * Keep a copy of the QR code on the shop, so that visitors' browsers never
	 * contact DPP-Tool just to show the product page.
	 *
	 * @param int    $product_id Product id.
	 * @param string $qr_url     Public QR address (no key needed).
	 * @return void
	 */
	private function cache_qr( $product_id, $qr_url ) {
		if ( '' === $qr_url ) {
			delete_post_meta( $product_id, self::META_QR_PNG );
			return;
		}
		$response = wp_remote_get(
			add_query_arg( 'size', 300, $qr_url ),
			array(
				'timeout'     => 10,
				'redirection' => 0,
				'user-agent'  => 'DPP-Tool-for-WooCommerce/' . ( defined( 'DPPTOOL_WC_VERSION' ) ? DPPTOOL_WC_VERSION : 'dev' ),
			)
		);
		if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			return; // The block then shows the link without the QR code.
		}
		$png = (string) wp_remote_retrieve_body( $response );
		if ( 0 !== strpos( $png, "\x89PNG" ) || strlen( $png ) > 200000 ) {
			return;
		}
		update_post_meta( $product_id, self::META_QR_PNG, base64_encode( $png ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- stored image, shown as a data: URI.
	}

	/**
	 * Record a failure and decide whether to retry.
	 *
	 * @param int        $product_id Product id.
	 * @param Api_Result $result     Result.
	 * @return string
	 */
	private function handle_failure( $product_id, Api_Result $result ) {
		if ( Api_Result::RATE_LIMITED === $result->kind ) {
			$this->queue->pause( $result->retry_after );
			$this->queue->enqueue( $product_id, $result->retry_after, $this->in_queue );
			$this->set_status( $product_id, self::STATUS_QUEUED, $result->message );
			return 'deferred';
		}
		if ( $result->is_transient() ) {
			$attempts = (int) get_post_meta( $product_id, self::META_ATTEMPTS, true ) + 1;
			update_post_meta( $product_id, self::META_ATTEMPTS, $attempts );
			if ( $attempts <= count( self::BACKOFF ) ) {
				$this->queue->enqueue( $product_id, self::BACKOFF[ $attempts - 1 ], $this->in_queue );
				$this->set_status( $product_id, self::STATUS_RETRYING, $result->message );
				return 'retrying';
			}
			update_post_meta( $product_id, self::META_ATTEMPTS, 0 );
			$this->set_status(
				$product_id,
				self::STATUS_ERROR,
				$result->message . ' ' . __( 'Five attempts failed; use the button in the "Digital product passport" box to try again.', 'dpp-tool-for-woocommerce' )
			);
			return 'error';
		}
		if ( Api_Result::AUTH === $result->kind ) {
			update_option( self::AUTH_FAILED_OPTION, time(), false );
		}
		$message = $result->message;
		$details = $result->details();
		if ( $details ) {
			$message .= ' (' . implode( '; ', $details ) . ')';
		}
		$this->set_status( $product_id, self::STATUS_ERROR, $message );
		return 'error';
	}

	/**
	 * Set the status and the message shown to the merchant.
	 *
	 * @param int    $product_id Product id.
	 * @param string $status     Status.
	 * @param string $message    Message ('' clears it).
	 * @return void
	 */
	public function set_status( $product_id, $status, $message = '' ) {
		update_post_meta( $product_id, self::META_STATUS, $status );
		if ( '' === $message ) {
			delete_post_meta( $product_id, self::META_ERROR );
		} else {
			update_post_meta( $product_id, self::META_ERROR, sanitize_text_field( $message ) );
		}
	}

	/**
	 * Forget the DPP-Tool link of a product (its passport is left untouched in DPP-Tool).
	 *
	 * @param int $product_id Product id.
	 * @return void
	 */
	public function forget( $product_id ) {
		foreach ( array( self::META_ID, self::META_SLUG, self::META_URL, self::META_QR_URL, self::META_QR_PNG, self::META_HASH, self::META_SYNCED_AT, self::META_SENT ) as $key ) {
			delete_post_meta( $product_id, $key );
		}
	}

	/**
	 * All meta keys written by the plugin (for uninstall).
	 *
	 * @return string[]
	 */
	public static function meta_keys() {
		return array(
			self::META_ID,
			self::META_SLUG,
			self::META_URL,
			self::META_QR_URL,
			self::META_QR_PNG,
			self::META_HASH,
			self::META_STATUS,
			self::META_ERROR,
			self::META_WARNINGS,
			self::META_SYNCED_AT,
			self::META_ATTEMPTS,
			self::META_SECTOR,
			self::META_IDEM_SALT,
			self::META_SENT,
		);
	}
}
