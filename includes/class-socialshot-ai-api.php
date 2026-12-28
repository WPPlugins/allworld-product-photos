<?php
/**
 * Thin client for the SocialShot merchant API (/api/v1).
 *
 * @package SocialShot_AI
 */

defined( 'ABSPATH' ) || exit;

/**
 * Every request method returns an array:
 *   array( 'ok' => bool, 'code' => int, 'body' => array, 'error' => string,
 *          'error_code' => string, 'details' => array, 'headers' => array )
 * 'code' is the HTTP status, or 0 for transport failures (DNS, timeout).
 * Errors arrive as {"error": {"status", "code", "message", "request_id", "details"?}}; 'error_code'
 * is that semantic code (e.g. "daily_cap_exceeded"), or the status as a string when there is none.
 */
class SocialShot_AI_API {

	const TIMEOUT = 30;
	// The batch POST downloads the product image and stores it before answering; at 30s a slow
	// image host made a normal reply look lost (safe to retry with the same key, but slower).
	const SUBMIT_TIMEOUT = 120;

	// Response headers the plugin reads (lower-case).
	const HEADERS = array( 'idempotency-key-status', 'x-batch-id', 'x-socialshot-error', 'retry-after' );

	// Never retried automatically, whatever the HTTP status says.
	const NEVER_RETRY = array(
		'daily_cap_exceeded',
		'free_attempt_limit', // A never-paid account's daily generation limit: Retry-After is ~24h.
		'image_unreachable',  // The product image itself must be fixed first.
		'insufficient_credits',
		'upgrade_required',
		'merchant_api_disabled',
		'shop_api_disabled',
		'invalid_api_key',
		'missing_api_key',
		'validation_error',
		'idempotency_conflict',
		'api_key_limit_reached',
		'insecure_api_base_url',
	);

	/**
	 * GET /api/v1/account.
	 *
	 * @return array
	 */
	public static function account( $credential = null ) {
		return self::request( 'GET', '/api/v1/account', null, array(), $credential );
	}

	/**
	 * GET /api/v1/options.
	 *
	 * @return array
	 */
	public static function options() {
		return self::request( 'GET', '/api/v1/options' );
	}

	/**
	 * POST /api/v1/photoshoot/batch (202 Accepted).
	 *
	 * @param array  $body            BatchPhotoshootRequest payload.
	 * @param string $idempotency_key Reused verbatim on every retry of the same submission.
	 * @return array
	 */
	public static function submit_batch( array $body, $idempotency_key, $credential = null ) {
		return self::request( 'POST', '/api/v1/photoshoot/batch', $body, array( 'Idempotency-Key' => $idempotency_key ), $credential, self::SUBMIT_TIMEOUT );
	}

	/**
	 * GET /api/v1/jobs/{batch_id}.
	 *
	 * @param string $batch_id Batch id returned by submit_batch().
	 * @return array
	 */
	public static function job( $batch_id, $credential = null ) {
		return self::request( 'GET', '/api/v1/jobs/' . rawurlencode( $batch_id ), null, array(), $credential );
	}

	/**
	 * Message for an error that rejects every request made with this key, or '' for anything else.
	 * Callers stop all work on these instead of retrying.
	 *
	 * @param array $res Result of a request.
	 * @return string
	 */
	public static function blocking_error( array $res ) {
		$code = $res['error_code'];
		if ( 401 === $res['code'] || in_array( $code, array( 'invalid_api_key', 'missing_api_key' ), true ) ) {
			return __( 'SocialShot rejected your API key; it may have been revoked. Create a new key at socialshot.ai/settings/api-keys and save it under WooCommerce > AllWorld Product Photos.', 'allworld-product-photos' );
		}
		if ( 'merchant_api_disabled' === $code || 'merchant_api_disabled' === $res['headers']['x-socialshot-error'] ) {
			return __( 'The SocialShot API is not enabled for this account yet.', 'allworld-product-photos' );
		}
		// The text match covers backends that predate the shop_api_disabled code.
		if ( 'shop_api_disabled' === $code || ( 403 === $res['code'] && false !== stripos( $res['error'], 'API access is disabled' ) ) ) {
			return __( 'API access is disabled for this shop.', 'allworld-product-photos' );
		}
		return '';
	}

	/**
	 * Message for a daily limit rejection, or '' for anything else: the shop's API credit cap, or a
	 * never-paid account's free generation limit. Never retried automatically: the merchant runs it
	 * again after the reset (or, for the free limit, after buying credits).
	 *
	 * @param array $res Result of a request.
	 * @return string
	 */
	public static function daily_cap_error( array $res ) {
		if ( 'free_attempt_limit' === $res['error_code'] ) {
			$cap = self::daily_cap( array( 'dailyCap' => $res['details'] ) );
			/* translators: 1: SocialShot's message, 2: reset time (HH:MM, site timezone). */
			return $cap && $cap['resets'] ? sprintf( __( '%1$s It resets at %2$s.', 'allworld-product-photos' ), $res['error'], wp_date( 'H:i', $cap['resets'] ) ) : $res['error'];
		}
		// The text match covers backends that predate the daily_cap_exceeded code.
		$legacy = 429 === $res['code'] && 'rate_limited' !== $res['error_code'] && false !== stripos( $res['error'], 'credit limit' );
		if ( 'daily_cap_exceeded' !== $res['error_code'] && ! $legacy ) {
			return '';
		}
		$cap = self::daily_cap( array( 'dailyCap' => $res['details'] ) );
		if ( $cap && $cap['resets'] ) {
			/* translators: %s: reset time (HH:MM, site timezone). */
			return sprintf( __( 'Daily API credit limit reached. It resets at %s; generate again after that.', 'allworld-product-photos' ), wp_date( 'H:i', $cap['resets'] ) );
		}
		return $res['error'];
	}

	/**
	 * Merchant-facing text for the batch API's product image download errors, or '' for anything
	 * else. image_unreachable is final for that image; image_fetch_failed is transient.
	 *
	 * @param array $res Result of a request.
	 * @return string
	 */
	public static function image_error( array $res ) {
		if ( 'image_unreachable' === $res['error_code'] ) {
			$reason = isset( $res['details']['reason'] ) && is_string( $res['details']['reason'] ) && '' !== $res['details']['reason'] ? $res['details']['reason'] : $res['error'];
			/* translators: %s: why the image could not be downloaded. */
			return sprintf( __( 'SocialShot could not download this product\'s main image (%s). Make sure it is publicly reachable (not behind a login, maintenance mode or bot protection) and is a JPG, PNG or WebP under 10 MB, then click Generate photos again.', 'allworld-product-photos' ), rtrim( $reason, '. ' ) );
		}
		if ( 'image_fetch_failed' === $res['error_code'] ) {
			return __( 'SocialShot could not reach your store to download the main image. It will try again; if this keeps happening, check that your store is online and publicly reachable.', 'allworld-product-photos' );
		}
		return '';
	}

	/**
	 * Whether a failed request may be retried automatically: transport errors, 5xx and
	 * per-minute rate limits only.
	 *
	 * @param array $res Result of a request.
	 * @return bool
	 */
	public static function is_retryable( array $res ) {
		if ( $res['ok'] || in_array( $res['error_code'], self::NEVER_RETRY, true ) || '' !== self::blocking_error( $res ) || '' !== self::daily_cap_error( $res ) ) {
			return false;
		}
		return 0 === $res['code'] || 429 === $res['code'] || $res['code'] >= 500;
	}

	/**
	 * Seconds from a Retry-After header (0 when absent or not a number).
	 *
	 * @param array $res Result of a request.
	 * @return int
	 */
	public static function retry_after( array $res ) {
		$value = $res['headers']['retry-after'];
		return is_numeric( $value ) ? max( 0, (int) $value ) : 0;
	}

	/**
	 * Parse `dailyCap` from a GET /account body. Null when the API does not report it.
	 *
	 * @param array $account Decoded /account body.
	 * @return array|null array( 'used' => float, 'limit' => float|null (null = no cap), 'resets' => int timestamp or 0 )
	 */
	public static function daily_cap( array $account ) {
		if ( empty( $account['dailyCap'] ) || ! is_array( $account['dailyCap'] ) ) {
			return null;
		}
		$cap    = $account['dailyCap'];
		$resets = isset( $cap['resetsAt'] ) && is_string( $cap['resetsAt'] ) ? strtotime( $cap['resetsAt'] ) : false;
		return array(
			'used'   => isset( $cap['used'] ) && is_numeric( $cap['used'] ) ? (float) $cap['used'] : 0.0,
			'limit'  => isset( $cap['limit'] ) && is_numeric( $cap['limit'] ) ? (float) $cap['limit'] : null,
			'resets' => $resets ? (int) $resets : 0,
		);
	}

	/**
	 * Credits arrive as numbers or decimal strings ("12.000"); show them without trailing zeros.
	 *
	 * @param mixed $value Credit amount.
	 * @return string
	 */
	public static function credits_text( $value ) {
		return (string) round( is_numeric( $value ) ? (float) $value : 0.0, 3 );
	}

	/**
	 * Turn a possibly-relative output URL into an absolute one.
	 *
	 * @param string $url URL from the jobs endpoint.
	 * @return string
	 */
	public static function absolute_url( $url ) {
		if ( 0 === strpos( $url, '/' ) && 0 !== strpos( $url, '//' ) ) {
			return untrailingslashit( SOCIALSHOT_AI_API_BASE ) . $url;
		}
		return $url;
	}

	/**
	 * Perform a request against the API.
	 *
	 * @param string     $method  HTTP method.
	 * @param string     $path    Path starting with /api/v1.
	 * @param array|null $body    JSON body.
	 * @param array      $headers Extra headers.
	 * @return array
	 */
	private static function request( $method, $path, $body = null, array $headers = array(), $credential = null, $timeout = self::TIMEOUT ) {
		$base_url = self::api_base_url();
		if ( false === $base_url ) {
			return self::result(
				false,
				0,
				array(),
				__( 'The SocialShot API URL must use HTTPS. Check the SOCIALSHOT_AI_API_BASE setting.', 'allworld-product-photos' ),
				array(),
				'insecure_api_base_url'
			);
		}
		$api_key = null === $credential ? SocialShot_AI_Settings::get_api_key() : $credential;
		if ( '' === $api_key ) {
			return self::result( false, 0, array(), __( 'No SocialShot API key is configured.', 'allworld-product-photos' ) );
		}

		$args = array(
			'method'  => $method,
			'timeout' => $timeout,
			'redirection' => 0,
			'headers' => array_merge(
				array(
					'Authorization'       => 'Bearer ' . $api_key,
					'Accept'              => 'application/json',
					'User-Agent'          => 'SocialShot-AI-WooCommerce/' . SOCIALSHOT_AI_VERSION,
					'X-SocialShot-Client' => 'woocommerce/' . SOCIALSHOT_AI_VERSION,
				),
				$headers
			),
		);
		if ( null !== $body ) {
			$args['headers']['Content-Type'] = 'application/json';
			$args['body']                    = wp_json_encode( $body );
		}

		$response = wp_remote_request( $base_url . $path, $args );
		if ( is_wp_error( $response ) ) {
			return self::result( false, 0, array(), $response->get_error_message() );
		}

		$code    = (int) wp_remote_retrieve_response_code( $response );
		$raw     = (string) wp_remote_retrieve_body( $response );
		$decoded = json_decode( $raw, true );
		$decoded = is_array( $decoded ) ? $decoded : array();
		$headers = array();
		foreach ( self::HEADERS as $name ) {
			$value            = wp_remote_retrieve_header( $response, $name );
			$headers[ $name ] = is_string( $value ) ? $value : '';
		}

		if ( $code >= 200 && $code < 300 ) {
			return self::result( true, $code, $decoded, '', $headers );
		}
		$error = self::parse_error( $code, $decoded, $raw );
		return self::result( false, $code, $decoded, $error['message'], $headers, $error['code'], $error['details'] );
	}

	/** Validate the configurable API origin before sending a bearer key. */
	private static function api_base_url() {
		$url   = untrailingslashit( SOCIALSHOT_AI_API_BASE );
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || empty( $parts['host'] ) || isset( $parts['user'] ) || isset( $parts['pass'] ) || isset( $parts['query'] ) || isset( $parts['fragment'] ) ) {
			return false;
		}
		$scheme    = isset( $parts['scheme'] ) ? strtolower( $parts['scheme'] ) : '';
		$host      = strtolower( $parts['host'] );
		$local_http = 'http' === $scheme && in_array( $host, array( 'localhost', '127.0.0.1', '[::1]', '::1' ), true );
		if ( 'https' !== $scheme && ! $local_http ) {
			return false;
		}
		return $url;
	}

	/**
	 * Read the backend's error envelope, falling back to FastAPI's `detail` (string, list of
	 * {msg}, or object) and then to the raw body (e.g. a proxy's HTML error page).
	 *
	 * @param int    $status  HTTP status.
	 * @param array  $decoded Decoded body.
	 * @param string $raw     Raw body.
	 * @return array array( 'message' => string, 'code' => string, 'details' => array )
	 */
	private static function parse_error( $status, array $decoded, $raw ) {
		$message    = '';
		$error_code = (string) $status;
		$details    = array();
		$request_id = '';

		if ( isset( $decoded['error'] ) && is_array( $decoded['error'] ) ) {
			$envelope   = $decoded['error'];
			$message    = isset( $envelope['message'] ) && is_string( $envelope['message'] ) ? $envelope['message'] : '';
			$error_code = isset( $envelope['code'] ) && is_scalar( $envelope['code'] ) && '' !== (string) $envelope['code'] ? (string) $envelope['code'] : $error_code;
			$details    = isset( $envelope['details'] ) && is_array( $envelope['details'] ) ? $envelope['details'] : array();
			$request_id = isset( $envelope['request_id'] ) && is_string( $envelope['request_id'] ) ? $envelope['request_id'] : '';
		} elseif ( isset( $decoded['error'] ) && is_string( $decoded['error'] ) ) {
			$message = $decoded['error'];
		} elseif ( isset( $decoded['detail'] ) ) {
			$message = self::detail_message( $decoded['detail'] );
		}
		if ( '' === $message ) {
			$message = mb_substr( trim( wp_strip_all_tags( $raw ) ), 0, 200 );
		}
		if ( '' === $message ) {
			/* translators: %d: HTTP status code. */
			$message = sprintf( __( 'SocialShot returned HTTP %d.', 'allworld-product-photos' ), $status );
		}
		if ( '' !== $request_id ) {
			/* translators: %s: request ID to quote to SocialShot support. */
			$message .= ' ' . sprintf( __( '(Request ID: %s)', 'allworld-product-photos' ), $request_id );
		}
		return array(
			'message' => $message,
			'code'    => $error_code,
			'details' => $details,
		);
	}

	/**
	 * FastAPI's `detail`: a string, a list of {msg: ...}, or an object with its own `detail`.
	 *
	 * @param mixed $detail Decoded `detail`.
	 * @return string
	 */
	private static function detail_message( $detail ) {
		if ( is_array( $detail ) && isset( $detail['detail'] ) && is_string( $detail['detail'] ) ) {
			return $detail['detail'];
		}
		if ( ! is_array( $detail ) ) {
			return is_string( $detail ) ? $detail : '';
		}
		$parts = array();
		foreach ( $detail as $entry ) {
			if ( is_array( $entry ) && isset( $entry['msg'] ) && is_string( $entry['msg'] ) ) {
				$parts[] = $entry['msg'];
			} elseif ( is_string( $entry ) ) {
				$parts[] = $entry;
			}
		}
		return implode( '; ', $parts );
	}

	/**
	 * Build a result array.
	 *
	 * @param bool   $ok         Success.
	 * @param int    $code       HTTP status (0 on transport error).
	 * @param array  $body       Decoded body.
	 * @param string $error      Error message.
	 * @param array  $headers    Selected response headers.
	 * @param string $error_code Semantic error code.
	 * @param array  $details    Error details.
	 * @return array
	 */
	private static function result( $ok, $code, array $body, $error, array $headers = array(), $error_code = '', array $details = array() ) {
		return array(
			'ok'         => $ok,
			'code'       => $code,
			'body'       => $body,
			'error'      => $error,
			'error_code' => $error_code,
			'details'    => $details,
			'headers'    => array_merge( array_fill_keys( self::HEADERS, '' ), $headers ),
		);
	}
}
