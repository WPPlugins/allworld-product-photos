<?php
/**
 * Background job lifecycle: submit -> poll -> sideload, via Action Scheduler.
 *
 * One SocialShot batch per product: the jobs endpoint does not map outputs back to
 * input items, so a multi-product batch could not be attached to the right products.
 *
 * Money rule: a request is only ever re-sent with the Idempotency-Key it was first sent
 * with, so a retry after a lost response replays the original batch instead of charging
 * again. A new key is minted only when the server has definitely not accepted the old
 * one, or when the previous batch has settled. Anything that may hold an accepted batch
 * (an unanswered submit, a batch still generating) is resumed, never re-submitted.
 *
 * @package SocialShot_AI
 */

defined( 'ABSPATH' ) || exit;

/**
 * State lives in the `_socialshot_ai_job` product meta:
 *   status          queued | processing | completed | failed
 *   idempotency_key reused on every retry of the same submission
 *   body            request payload snapshot (so retries send an identical body)
 *   batch_id, total set once the server accepts the batch
 *   ambiguous       a submit got no definitive answer (timeout, 5xx): the server may have accepted it
 *   resumable       failed, but Generate must resume it (same key or same batch), not start over
 *   halted          stopped by an account-level rejection; resuming it does not count toward MAX_RESUMES
 *   shop_id, key_hash  the SocialShot shop it was queued for, and wp_hash() of the key that proved it
 *   attempts, polls, resumes, message, imported (generation ids), attachments, set_main_image, updated
 */
class SocialShot_AI_Jobs {

	const META_KEY     = '_socialshot_ai_job';
	const ATTACH_META  = '_socialshot_ai_generation_id';
	const SUBMIT_HOOK  = 'socialshot_ai_submit';
	const POLL_HOOK    = 'socialshot_ai_poll';
	const GROUP        = 'socialshot-ai';
	const SUBMIT_GAP   = 15;  // Seconds between bulk submits; the API allows 5 batches/minute per key.
	const RETRY_DELAY  = 60;  // Plus up to the same again as jitter.
	const POLL_DELAY   = 30;
	const MAX_ATTEMPTS = 20;  // Submit retries, every kind counted: ~20-40 minutes.
	const MAX_POLLS    = 60;  // ~30 minutes.
	const MAX_RESUMES  = 3;   // Manual resumes of a job that has a batch, before giving up on importing it.
	const BUSY_DELAY   = 30;  // A product's lock is only held for one short request.

	/** MySQL connection locks are atomic and released if the PHP process dies. */
	private static function locked( $product_id, $callback ) {
		global $wpdb;
		$name = 'socialshot:' . get_current_blog_id() . ':' . (int) $product_id;
		// A named lock is per-connection server state: it must reach the database and must never be cached.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $name ) ) ) {
			return new WP_Error( 'socialshot_ai_busy', __( 'Another action is updating this product. Try again shortly.', 'allworld-product-photos' ) );
		}
		try {
			return $callback();
		} finally {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $name ) );
		}
	}

	/**
	 * @param string|null $shop_id SocialShot shop id behind the saved key, when the caller already
	 *                             resolved it (the bulk action does once per run); null to look it up.
	 */
	public static function queue( $product_id, array $overrides = array(), $delay = 0, $shop_id = null ) {
		return self::locked( $product_id, function () use ( $product_id, $overrides, $delay, $shop_id ) {
			return self::queue_locked( $product_id, $overrides, $delay, $shop_id );
		} );
	}

	private static function callback( $product_id, $token, $method ) {
		$done = self::locked( $product_id, function () use ( $product_id, $token, $method ) {
			$job = self::get_job( $product_id );
			if ( ! empty( $job['token'] ) && $job['token'] !== $token ) { return; }
			self::$method( $product_id );
		} );
		if ( ! is_wp_error( $done ) ) { return; }
		// Busy (e.g. an admin click on this product). Dropping the action would strand an open job
		// that only a manual resume could restart, so run it again shortly.
		$job = self::get_job( $product_id );
		if ( ! empty( $job['token'] ) && $job['token'] !== $token ) { return; } // Superseded by a newer job.
		$hook = 'submit_locked' === $method ? self::SUBMIT_HOOK : self::POLL_HOOK;
		$args = '' === (string) $token ? array( (int) $product_id ) : array( (int) $product_id, $token );
		as_unschedule_action( $hook, $args, self::GROUP ); // Keep one pending action per product.
		as_schedule_single_action( time() + self::BUSY_DELAY, $hook, $args, self::GROUP );
	}

	public static function submit( $product_id, $token = '' ) { self::callback( $product_id, $token, 'submit_locked' ); }
	public static function poll( $product_id, $token = '' ) { self::callback( $product_id, $token, 'poll_locked' ); }

	/**
	 * The saved key, once it is known to belong to the shop the job was queued for (an
	 * Idempotency-Key only protects against a second charge within one shop). While the key is
	 * unchanged since that was proven, no /account call is made. Otherwise returns false after
	 * rescheduling (transient /account failure), halting (revoked key, API off) or failing the job.
	 *
	 * @param int    $product_id Product id.
	 * @param array  $job        Job state; key_hash is recorded on success.
	 * @param string $hook       The action being run, to reschedule it.
	 * @return string|false
	 */
	private static function credential_for_job( $product_id, array &$job, $hook ) {
		$credential = SocialShot_AI_Settings::get_api_key();
		if ( '' === $credential ) {
			// Not transient: nothing can be sent until a key is saved (the product's status adds
			// how to resume without being charged twice).
			self::fail( $product_id, $job, __( 'No SocialShot API key is saved. Add one under WooCommerce > AllWorld Product Photos.', 'allworld-product-photos' ), true );
			return false;
		}
		$key_hash = wp_hash( $credential );
		if ( ! empty( $job['key_hash'] ) && hash_equals( (string) $job['key_hash'], $key_hash ) ) {
			return $credential;
		}
		$account = SocialShot_AI_API::account( $credential );
		if ( $account['ok'] && ! empty( $account['body']['shop']['id'] ) ) {
			if ( empty( $job['shop_id'] ) || (string) $job['shop_id'] !== (string) $account['body']['shop']['id'] ) {
				self::fail( $product_id, $job, __( 'This job belongs to a different or unverified SocialShot account. Restore its original account before resuming.', 'allworld-product-photos' ), true );
				return false;
			}
			$job['key_hash'] = $key_hash;
			return $credential;
		}
		$block = SocialShot_AI_API::blocking_error( $account );
		if ( '' !== $block ) {
			self::halt( $product_id, $job, $block );
			return false;
		}
		// Timeout, 429 (/account allows 60 a minute per shop) or 5xx: try again later, bounded by
		// the same counter as the action itself so an outage cannot reschedule forever.
		$counter = self::SUBMIT_HOOK === $hook ? 'attempts' : 'polls';
		$limit   = self::SUBMIT_HOOK === $hook ? self::MAX_ATTEMPTS : self::MAX_POLLS;
		if ( SocialShot_AI_API::is_retryable( $account ) ) {
			$job[ $counter ] = (int) $job[ $counter ] + 1;
			if ( $job[ $counter ] < $limit ) {
				$delay          = max( self::RETRY_DELAY, SocialShot_AI_API::retry_after( $account ) );
				$job['message'] = $account['error'];
				self::save( $product_id, $job );
				self::schedule( $hook, $product_id, $delay + wp_rand( 0, $delay ) );
				return false;
			}
		}
		self::fail( $product_id, $job, '' !== $account['error'] ? $account['error'] : __( 'SocialShot did not confirm your account.', 'allworld-product-photos' ), true );
		return false;
	}

	/**
	 * Hook registration.
	 */
	public static function init() {
		add_action( self::SUBMIT_HOOK, array( __CLASS__, 'submit' ), 10, 2 );
		add_action( self::POLL_HOOK, array( __CLASS__, 'poll' ), 10, 2 );
	}

	/**
	 * Deactivation: cancel pending actions. Job state is kept, so after reactivation
	 * Generate resumes each open job instead of paying for it again.
	 */
	public static function deactivate() {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( '', array(), self::GROUP );
		}
	}

	/**
	 * Current job state for a product (empty array when none).
	 *
	 * @param int $product_id Product id.
	 * @return array
	 */
	public static function get_job( $product_id ) {
		$job = get_post_meta( $product_id, self::META_KEY, true );
		return is_array( $job ) ? $job : array();
	}

	/**
	 * Whether the job is queued or processing.
	 *
	 * @param array $job Job state.
	 * @return bool
	 */
	public static function is_open( array $job ) {
		return isset( $job['status'] ) && in_array( $job['status'], array( 'queued', 'processing' ), true );
	}

	/**
	 * Whether an action for this product is pending or running.
	 *
	 * @param int $product_id Product id.
	 * @return bool
	 */
	public static function has_action( $product_id ) {
		$job = self::get_job( $product_id );
		$args = empty( $job['token'] ) ? array( (int) $product_id ) : array( (int) $product_id, $job['token'] );
		return as_has_scheduled_action( self::SUBMIT_HOOK, $args, self::GROUP ) || as_has_scheduled_action( self::POLL_HOOK, $args, self::GROUP );
	}

	/**
	 * Open with work scheduled.
	 *
	 * @param int   $product_id Product id.
	 * @param array $job        Job state.
	 * @return bool
	 */
	public static function is_active( $product_id, array $job ) {
		return self::is_open( $job ) && self::has_action( $product_id );
	}

	/**
	 * Open with nothing scheduled (plugin deactivated, or an action crashed), or failed
	 * while the server may hold an accepted batch for it.
	 *
	 * @param int   $product_id Product id.
	 * @param array $job        Job state.
	 * @return bool
	 */
	public static function is_resumable( $product_id, array $job ) {
		return ! empty( $job['resumable'] ) || ( self::is_open( $job ) && ! self::has_action( $product_id ) );
	}

	/**
	 * Queue (or resume) a generation for a product. Callers must check capabilities first.
	 *
	 * @param int   $product_id Product id.
	 * @param array $overrides  Sanitized option overrides (tier, backdrop, aspect_ratio).
	 * @param int   $delay      Seconds before submitting (used to stagger bulk submits).
	 * @param string|null $shop_id Shop id already verified for the saved key, or null.
	 * @return true|WP_Error
	 */
	private static function queue_locked( $product_id, array $overrides = array(), $delay = 0, $shop_id = null ) {
		if ( ! function_exists( 'as_schedule_single_action' ) ) {
			return new WP_Error( 'socialshot_ai_no_scheduler', __( 'Action Scheduler is unavailable. Is WooCommerce active?', 'allworld-product-photos' ) );
		}
		if ( '' === SocialShot_AI_Settings::get_api_key() ) {
			return new WP_Error( 'socialshot_ai_no_key', __( 'Add your SocialShot API key under WooCommerce > AllWorld Product Photos first.', 'allworld-product-photos' ) );
		}
		$product = wc_get_product( $product_id );
		if ( ! $product ) {
			return new WP_Error( 'socialshot_ai_no_product', __( 'Product not found.', 'allworld-product-photos' ) );
		}
		$prev = self::get_job( $product_id );
		if ( self::is_active( $product_id, $prev ) ) {
			return new WP_Error( 'socialshot_ai_busy', __( 'A generation is already in progress for this product.', 'allworld-product-photos' ) );
		}
		if ( self::is_resumable( $product_id, $prev ) ) {
			return self::resume( $product_id, $prev, $delay );
		}
		$image_url = wp_get_attachment_url( $product->get_image_id() );
		if ( ! $image_url ) {
			return new WP_Error( 'socialshot_ai_no_image', __( 'The product needs a main image to generate from.', 'allworld-product-photos' ) );
		}

		$api_key = SocialShot_AI_Settings::get_api_key();
		if ( null === $shop_id ) {
			$account = SocialShot_AI_API::account( $api_key );
			if ( ! $account['ok'] || empty( $account['body']['shop']['id'] ) ) { return new WP_Error( 'socialshot_ai_scope', $account['error'] ); }
			$shop_id = (string) $account['body']['shop']['id'];
		}
		$options = array_merge( SocialShot_AI_Settings::get_settings(), $overrides );
		$body    = self::build_body( $product, $image_url, $options );
		// No batch was accepted under the previous key, so reusing it for an identical request costs
		// nothing and replays the original if a lost response did get through.
		$reuse = empty( $prev['batch_id'] ) && isset( $prev['body'], $prev['idempotency_key'] ) && $prev['body'] === $body;
		$job   = array(
			'status'          => 'queued',
			'token'           => wp_generate_uuid4(),
			'shop_id'         => (string) $shop_id,
			'key_hash'        => wp_hash( $api_key ),
			'idempotency_key' => $reuse ? $prev['idempotency_key'] : wp_generate_uuid4(),
			'body'            => $body,
			'set_main_image'  => ! empty( $options['set_main_image'] ),
			'attempts'        => 0,
			'polls'           => 0,
			'resumes'         => 0,
			'message'         => '',
			'imported'        => array(),
			'attachments'     => array(),
		);
		self::save( $product_id, $job );
		self::schedule( self::SUBMIT_HOOK, $product_id, $delay );

		return true;
	}

	/**
	 * Pick a job up where it stopped: re-send with the same key, or keep polling the same batch.
	 *
	 * @param int   $product_id Product id.
	 * @param array $job        Job state.
	 * @param int   $delay      Seconds before the first action.
	 * @return true|WP_Error
	 */
	private static function resume( $product_id, array $job, $delay ) {
		// Only a job that has a batch counts toward the cap: the escape hatch is for an import that
		// keeps crashing. Re-sending a request that has no batch yet reuses its key, so it is always
		// free, and so is resuming after a halt (revoked key, API switched off). Otherwise transient
		// outages would exhaust the cap and lock the product out of generating again.
		if ( empty( $job['halted'] ) && ! empty( $job['batch_id'] ) ) {
			$job['resumes'] = ( isset( $job['resumes'] ) ? (int) $job['resumes'] : 0 ) + 1;
			if ( $job['resumes'] > self::MAX_RESUMES ) {
				// Escape hatch for a job that keeps crashing (e.g. an import that runs out of memory).
				$message = __( 'This generation could not be imported. Check your SocialShot dashboard for the result or contact support. The existing request will be kept so it cannot be charged again.', 'allworld-product-photos' );
				self::fail( $product_id, $job, $message, true );
				return new WP_Error( 'socialshot_ai_gave_up', $message );
			}
		}
		$job['halted']    = false;
		$has_batch        = ! empty( $job['batch_id'] );
		$job['status']    = $has_batch ? 'processing' : 'queued';
		$job['resumable'] = false;
		$job['attempts']  = 0;
		$job['polls']     = 0;
		$job['message']   = '';
		self::save( $product_id, $job );
		self::schedule( $has_batch ? self::POLL_HOOK : self::SUBMIT_HOOK, $product_id, $delay );
		return true;
	}

	/**
	 * Build the BatchPhotoshootRequest body. Only the image URL, category name and
	 * chosen options leave the site (disclosed in readme.txt).
	 *
	 * @param WC_Product $product   Product.
	 * @param string     $image_url Public URL of the main image.
	 * @param array      $options   Merged settings.
	 * @return array
	 */
	private static function build_body( $product, $image_url, array $options ) {
		$body        = array(
			'scene_type'          => 'studio',
			'items'               => array( array( 'image_url' => $image_url ) ),
			'backdrop'            => str_replace( '_', ' ', $options['backdrop'] ),
			'backdrop_id'         => $options['backdrop'],
			'aspect_ratio'        => $options['aspect_ratio'],
			'tier'                => $options['tier'],
			'include_human_model' => (bool) $options['include_human_model'],
			// Always sent: the API adds the saved brand logo when this is left out.
			'logo_enabled'        => (bool) $options['brand_logo'],
		);
		$default_cat = (int) get_option( 'default_product_cat' );
		foreach ( (array) get_the_terms( $product->get_id(), 'product_cat' ) as $term ) {
			// Skip "Uncategorized" so it never ends up in the prompt.
			if ( $term instanceof WP_Term && $term->term_id !== $default_cat ) {
				$body['product_category'] = mb_substr( wp_strip_all_tags( $term->name ), 0, 100 );
				break;
			}
		}
		return $body;
	}

	/**
	 * Action Scheduler callback: POST the batch.
	 *
	 * @param int $product_id Product id.
	 */
	private static function submit_locked( $product_id ) {
		$job = self::get_job( $product_id );
		if ( ! isset( $job['status'] ) || 'queued' !== $job['status'] ) {
			return;
		}

		$credential = self::credential_for_job( $product_id, $job, self::SUBMIT_HOOK );
		if ( false === $credential ) { return; }
		$res = SocialShot_AI_API::submit_batch( $job['body'], $job['idempotency_key'], $credential );

		if ( $res['ok'] ) {
			if ( ! empty( $res['body']['batch_id'] ) ) {
				$total = isset( $res['body']['total'] ) ? (int) $res['body']['total'] : count( $job['body']['items'] );
				self::start_polling( $product_id, $job, (string) $res['body']['batch_id'], $total );
				return;
			}
			// Accepted but untrackable: keep the key so a resume replays it instead of charging again.
			self::fail( $product_id, $job, __( 'Unexpected response from SocialShot.', 'allworld-product-photos' ), true );
			return;
		}

		$block = SocialShot_AI_API::blocking_error( $res );
		if ( '' !== $block ) {
			self::halt( $product_id, $job, $block );
			return;
		}

		// Daily credit cap or free generation limit: never retried; the merchant runs it again later.
		$cap = SocialShot_AI_API::daily_cap_error( $res );
		if ( '' !== $cap ) {
			self::fail( $product_id, $job, $cap, ! empty( $job['ambiguous'] ) );
			return;
		}

		// The product image can't be downloaded. Nothing is accepted under this key (the server
		// looks for an accepted batch before it fetches), so this is final for this request: no
		// retry and not resumable. The next Generate rebuilds the request from the current image.
		$image = SocialShot_AI_API::image_error( $res );
		if ( 'image_unreachable' === $res['error_code'] ) {
			self::fail( $product_id, $job, $image );
			return;
		}

		// A burned key: its enqueue failed (single-item batch, so nothing was queued and the
		// server refunded it). Only then is a fresh key safe to send automatically. That is a
		// new request, so it is allowed even though idempotency_conflict itself is never retried.
		$conflict = 409 === $res['code'] && in_array( $res['error_code'], array( 'idempotency_conflict', '409' ), true );
		$burned   = 'consumed' === $res['headers']['idempotency-key-status']
			|| ( $conflict && false !== stripos( $res['error'], 'failed while queuing' ) );
		if ( $conflict && ! $burned ) {
			// The key was already accepted with a different body: an untracked batch exists. Never auto-retry.
			$job['idempotency_key'] = wp_generate_uuid4();
			self::fail( $product_id, $job, __( 'SocialShot already accepted an earlier request for this product. Check your SocialShot dashboard before generating again.', 'allworld-product-photos' ) );
			return;
		}
		if ( $burned ) {
			$job['idempotency_key'] = wp_generate_uuid4();
			$job['ambiguous']       = false;
		} elseif ( 0 === $res['code'] || ( $res['code'] >= 500 && 'image_fetch_failed' !== $res['error_code'] ) ) {
			// image_fetch_failed is a definite "not accepted" (the image host failed); it is still
			// retried below with the same key.
			$job['ambiguous'] = true;
		}

		// Only transport errors, 5xx and per-minute rate limits (after Retry-After) are retried.
		$is_retry        = $burned || SocialShot_AI_API::is_retryable( $res );
		$job['attempts'] = (int) $job['attempts'] + 1;

		if ( $is_retry && $job['attempts'] < self::MAX_ATTEMPTS ) {
			$delay          = max( self::RETRY_DELAY, SocialShot_AI_API::retry_after( $res ) );
			$job['message'] = '' !== $image ? $image : $res['error'];
			self::save( $product_id, $job );
			self::schedule( self::SUBMIT_HOOK, $product_id, $delay + wp_rand( 0, $delay ) );
			return;
		}
		// If any attempt may have been accepted, the next Generate must resume with this key.
		self::fail( $product_id, $job, '' !== $image ? $image : $res['error'], ! empty( $job['ambiguous'] ) );
	}

	/**
	 * Action Scheduler callback: GET the job and import finished images.
	 *
	 * @param int $product_id Product id.
	 */
	private static function poll_locked( $product_id ) {
		$job = self::get_job( $product_id );
		if ( ! isset( $job['status'] ) || 'processing' !== $job['status'] ) {
			return;
		}

		$credential = self::credential_for_job( $product_id, $job, self::POLL_HOOK );
		if ( false === $credential ) { return; }
		$res          = SocialShot_AI_API::job( $job['batch_id'], $credential );
		$job['polls'] = (int) $job['polls'] + 1;

		$block = SocialShot_AI_API::blocking_error( $res );
		if ( '' !== $block ) {
			self::halt( $product_id, $job, $block );
			return;
		}
		if ( ! $res['ok'] && ! SocialShot_AI_API::is_retryable( $res ) ) {
			// 404: the batch is unknown, so there is nothing to resume. Anything else may clear later, and the batch is paid for.
			self::fail( $product_id, $job, $res['error'], 404 !== $res['code'] );
			return;
		}

		if ( $res['ok'] ) {
			$items   = isset( $res['body']['items'] ) && is_array( $res['body']['items'] ) ? $res['body']['items'] : array();
			$settled = isset( $res['body']['settled'] ) ? (int) $res['body']['settled'] : 0;
			// expected_total is the submitted batch size once known (null before the first row);
			// the response's own `total` only counts rows written so far.
			$expected = isset( $res['body']['expected_total'] ) ? max( 1, (int) $res['body']['expected_total'] ) : (int) $job['total'];
			if ( $settled >= $expected ) {
				$job = self::import( $product_id, $job, $items );
				if ( empty( $job['import_failed'] ) || $job['polls'] >= self::MAX_POLLS ) {
					self::close( $product_id, $job );
					return;
				}
				// A paid image failed to download: retry the import on the next poll rather than fail and invite a re-charge.
			}
		}

		if ( $job['polls'] >= self::MAX_POLLS ) {
			self::fail( $product_id, $job, $res['ok'] ? __( 'Timed out waiting for SocialShot.', 'allworld-product-photos' ) : $res['error'], true );
			return;
		}
		self::save( $product_id, $job );
		self::schedule( self::POLL_HOOK, $product_id, max( self::POLL_DELAY, SocialShot_AI_API::retry_after( $res ) ) );
	}

	/**
	 * Account-level rejection (revoked key, API disabled): stop every job instead of retrying.
	 * Jobs are failed as resumable, so once access is restored Generate picks each one up
	 * again with the same key or batch, without a second charge.
	 *
	 * ponytail: one key per site, so "every action for that key" is every action in the group;
	 * an action already running when a new key is saved can still halt the queue (re-running resumes it).
	 *
	 * @param int    $product_id Product whose request was rejected.
	 * @param array  $job        Its job state.
	 * @param string $message    Reason shown on every stopped product.
	 */
	private static function halt( $product_id, array $job, $message ) {
		SocialShot_AI_Settings::set_block( $message );
		$job['halted'] = true;
		self::fail( $product_id, $job, $message, true );

		$pending = as_get_scheduled_actions(
			array(
				'group'    => self::GROUP,
				'status'   => ActionScheduler_Store::STATUS_PENDING,
				'per_page' => -1,
			)
		);
		as_unschedule_all_actions( '', array(), self::GROUP );
		foreach ( $pending as $action ) {
			$args  = $action->get_args();
			$id    = (int) reset( $args );
			$other = self::get_job( $id );
			if ( $id !== (int) $product_id && self::is_open( $other ) ) {
				self::locked( $id, function () use ( $id, $message ) {
					$other = self::get_job( $id );
					$other['halted'] = true;
					self::fail( $id, $other, $message, true );
				} );
			}
		}
	}

	/**
	 * Move a job into the polling phase.
	 *
	 * @param int    $product_id Product id.
	 * @param array  $job        Job state.
	 * @param string $batch_id   Batch id.
	 * @param int    $total      Items submitted.
	 */
	private static function start_polling( $product_id, array $job, $batch_id, $total ) {
		$job['status']   = 'processing';
		$job['batch_id'] = sanitize_text_field( $batch_id );
		$job['total']    = max( 1, (int) $total );
		$job['polls']    = 0;
		$job['message']  = '';
		self::save( $product_id, $job );
		self::schedule( self::POLL_HOOK, $product_id, self::POLL_DELAY );
		SocialShot_AI_Settings::clear_block();
	}

	/**
	 * Import completed items not imported yet. Safe to re-run: imported generation ids are skipped.
	 *
	 * @param int   $product_id Product id.
	 * @param array $job        Job state.
	 * @param array $items      Items from the jobs endpoint.
	 * @return array Updated job, with `errors` and `import_failed` set.
	 */
	private static function import( $product_id, array $job, array $items ) {
		$errors        = array();
		$import_failed = false;
		foreach ( $items as $item ) {
			$gen_id = isset( $item['id'] ) ? (string) $item['id'] : '';
			$status = isset( $item['status'] ) ? $item['status'] : '';
			if ( 'completed' !== $status ) {
				$errors[] = ! empty( $item['error'] ) ? (string) $item['error'] : __( 'Generation failed.', 'allworld-product-photos' );
				continue;
			}
			if ( '' === $gen_id || empty( $item['output_url'] ) || in_array( $gen_id, $job['imported'], true ) ) {
				continue;
			}
			$attachment_id = self::sideload( $product_id, SocialShot_AI_API::absolute_url( (string) $item['output_url'] ), $gen_id );
			if ( is_wp_error( $attachment_id ) ) {
				$errors[]      = $attachment_id->get_error_message();
				$import_failed = true;
				continue;
			}
			self::attach_to_product( $product_id, $attachment_id, ! empty( $job['set_main_image'] ) && empty( $job['attachments'] ) );
			$job['imported'][]    = $gen_id;
			$job['attachments'][] = $attachment_id;
			// Persist after each import so a crash mid-loop never imports the same image twice.
			self::save( $product_id, $job );
		}
		$job['errors']        = $errors;
		$job['import_failed'] = $import_failed;
		return $job;
	}

	/**
	 * Close a job after import.
	 *
	 * @param int   $product_id Product id.
	 * @param array $job        Job state from import().
	 */
	private static function close( $product_id, array $job ) {
		$errors        = $job['errors'];
		$import_failed = ! empty( $job['import_failed'] );
		unset( $job['errors'], $job['import_failed'] );
		if ( $job['attachments'] ) {
			$job['status']  = 'completed';
			$job['message'] = implode( ' ', $errors );
			self::save( $product_id, $job );
			return;
		}
		// A paid image that could not be downloaded stays resumable.
		self::fail( $product_id, $job, $errors ? implode( ' ', $errors ) : __( 'SocialShot returned no images.', 'allworld-product-photos' ), $import_failed );
	}

	/**
	 * Download a generated image into the Media Library.
	 *
	 * Uses download_url() + media_handle_sideload() rather than media_sideload_image(),
	 * which rejects URLs without an image extension (e.g. signed storage URLs).
	 *
	 * @param int    $product_id Product id.
	 * @param string $url        Image URL.
	 * @param string $gen_id     SocialShot generation id.
	 * @return int|WP_Error Attachment id.
	 */
	private static function sideload( $product_id, $url, $gen_id ) {
		// Action Scheduler runs outside wp-admin, where these are not loaded.
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/media.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';

		$slug = 'socialshot-' . sanitize_title( $gen_id );
		$existing = get_posts( array( 'post_type' => 'attachment', 'post_status' => 'inherit', 'post_parent' => (int) $product_id, 'name' => $slug, 'numberposts' => 1, 'fields' => 'ids' ) );
		if ( $existing ) { return (int) $existing[0]; }
		$tmp = download_url( $url, 60 );
		if ( is_wp_error( $tmp ) ) {
			return $tmp;
		}

		$ext = strtolower( (string) pathinfo( (string) wp_parse_url( $url, PHP_URL_PATH ), PATHINFO_EXTENSION ) );
		$ext = in_array( $ext, array( 'jpg', 'jpeg', 'png', 'webp' ), true ) ? $ext : 'png';
		// WordPress corrects the extension from the real MIME type if this guess is wrong.
		$file = array(
			'name'     => sanitize_file_name( 'socialshot-' . $product_id . '-' . substr( $gen_id, 0, 8 ) . '.' . $ext ),
			'tmp_name' => $tmp,
		);

		$product = wc_get_product( $product_id );
		$title   = $product ? $product->get_name() : '';
		$id      = media_handle_sideload( $file, $product_id, $title, array( 'post_name' => $slug ) );
		if ( is_wp_error( $id ) ) {
			wp_delete_file( $tmp );
			return $id;
		}
		update_post_meta( $id, self::ATTACH_META, sanitize_text_field( $gen_id ) );
		if ( '' !== $title ) {
			update_post_meta( $id, '_wp_attachment_image_alt', sanitize_text_field( $title ) );
		}
		return (int) $id;
	}

	/**
	 * Append to the gallery; replace the main image only if the merchant opted in.
	 *
	 * @param int  $product_id    Product id.
	 * @param int  $attachment_id Attachment id.
	 * @param bool $make_main     Promote to main image (merchant opted in, first image of the job).
	 */
	private static function attach_to_product( $product_id, $attachment_id, $make_main ) {
		$product = wc_get_product( $product_id );
		if ( ! $product ) {
			throw new RuntimeException( 'The product no longer exists; the generated image remains in the Media Library.' );
		}
		if ( $product->is_type( 'variation' ) ) {
			$product->set_image_id( $attachment_id );
			$product->save();
			return;
		}
		if ( $make_main && (int) $product->get_image_id() === (int) $attachment_id ) { return; }
		if ( $make_main ) {
			$old_main = (int) $product->get_image_id();
			$product->set_image_id( $attachment_id );
			$gallery = $old_main ? array_merge( array( $old_main ), $product->get_gallery_image_ids() ) : $product->get_gallery_image_ids();
		} else {
			$gallery = array_merge( $product->get_gallery_image_ids(), array( $attachment_id ) );
		}
		$product->set_gallery_image_ids( array_values( array_unique( array_map( 'intval', $gallery ) ) ) );
		$product->save();
	}

	/**
	 * Schedule an action for a product.
	 *
	 * @param string $hook       Hook name.
	 * @param int    $product_id Product id.
	 * @param int    $delay      Seconds from now.
	 */
	private static function schedule( $hook, $product_id, $delay ) {
		$job = self::get_job( $product_id );
		$args = empty( $job['token'] ) ? array( (int) $product_id ) : array( (int) $product_id, $job['token'] );
		as_schedule_single_action( time() + max( 0, (int) $delay ), $hook, $args, self::GROUP );
	}

	/**
	 * Mark a job failed.
	 *
	 * @param int    $product_id Product id.
	 * @param array  $job        Job state.
	 * @param string $message    Error message.
	 * @param bool   $resumable  The server may hold an accepted batch for it: Generate must resume, not re-submit.
	 */
	private static function fail( $product_id, array $job, $message, $resumable = false ) {
		$job['status']    = 'failed';
		$job['message']   = (string) $message;
		$job['resumable'] = (bool) $resumable;
		self::save( $product_id, $job );
	}

	/**
	 * Persist job state.
	 *
	 * @param int   $product_id Product id.
	 * @param array $job        Job state.
	 */
	private static function save( $product_id, array $job ) {
		$job['updated'] = time();
		update_post_meta( $product_id, self::META_KEY, $job );
	}
}
