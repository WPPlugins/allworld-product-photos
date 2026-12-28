<?php
/**
 * Products list bulk action and per-product meta box.
 *
 * @package SocialShot_AI
 */

defined( 'ABSPATH' ) || exit;

/**
 * Admin UI on the product screens.
 */
class SocialShot_AI_Product_UI {

	const BULK_ACTION     = 'socialshot_ai_generate';
	const AJAX_ACTION     = 'socialshot_ai_generate';
	const NONCE           = 'socialshot_ai_generate';
	const ESTIMATE_ACTION = 'socialshot_ai_estimate';
	const ESTIMATE_NONCE  = 'socialshot_ai_estimate';
	const MAX_ESTIMATE    = 1000;
	// ponytail: matches CREDIT_COSTS['photoshoot'] at 1k for every tier; read it from /options once the API exposes prices.
	const CREDITS_PER_PHOTO = 1;
	// Products one bulk run queues, so a large selection never risks PHP's time limit (the rest are
	// reported; running the action again picks them up). The API's daily credit cap is 100 anyway.
	// ponytail: a re-run, not a background continuation; add one if merchants routinely exceed it.
	const BULK_MAX = 100;
	// Why products were skipped, as `socialshot_ai_s_<reason>` counts on the redirect.
	const SKIP_REASONS = array( 'no_image', 'busy', 'gave_up', 'permission', 'not_found', 'other', 'later' );

	/**
	 * Hook registration.
	 */
	public static function init() {
		add_filter( 'bulk_actions-edit-product', array( __CLASS__, 'register_bulk_action' ) );
		add_filter( 'handle_bulk_actions-edit-product', array( __CLASS__, 'handle_bulk_action' ), 10, 3 );
		add_action( 'admin_notices', array( __CLASS__, 'bulk_notice' ) );
		add_action( 'add_meta_boxes_product', array( __CLASS__, 'add_meta_box' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
		add_action( 'wp_ajax_' . self::AJAX_ACTION, array( __CLASS__, 'ajax_generate' ) );
		add_action( 'wp_ajax_' . self::ESTIMATE_ACTION, array( __CLASS__, 'ajax_estimate' ) );
	}

	/**
	 * Add the bulk action to Products > All Products.
	 *
	 * @param array $actions Bulk actions.
	 * @return array
	 */
	public static function register_bulk_action( $actions ) {
		if ( current_user_can( 'edit_products' ) ) {
			$actions[ self::BULK_ACTION ] = __( 'Generate photos with SocialShot', 'allworld-product-photos' );
		}
		return $actions;
	}

	/**
	 * Queue one job per selected product, staggered to respect the API rate limit.
	 * Core has already verified the bulk-posts nonce before this filter runs.
	 *
	 * @param string $redirect_to Redirect URL.
	 * @param string $action      Chosen action.
	 * @param array  $post_ids    Selected product ids.
	 * @return string
	 */
	public static function handle_bulk_action( $redirect_to, $action, $post_ids ) {
		if ( self::BULK_ACTION !== $action ) {
			return $redirect_to;
		}
		$args = array( 'socialshot_ai_queued', 'socialshot_ai_skipped', 'socialshot_ai_error' );
		foreach ( self::SKIP_REASONS as $reason ) {
			$args[] = 'socialshot_ai_s_' . $reason;
		}
		$redirect_to = remove_query_arg( $args, $redirect_to );

		// One /account call for the whole run (it used to be one per product, which hit /account's
		// 60/minute limit on large selections and misreported those products as skipped).
		$shop_id = self::bulk_shop_id();
		if ( is_wp_error( $shop_id ) ) {
			return add_query_arg( array( 'socialshot_ai_queued' => 0, 'socialshot_ai_error' => $shop_id->get_error_code() ), $redirect_to );
		}

		$ids    = array_values( array_unique( array_filter( array_map( 'absint', (array) $post_ids ) ) ) );
		$queued = 0;
		$skips  = array_fill_keys( self::SKIP_REASONS, 0 );
		foreach ( $ids as $product_id ) {
			// Cap what one run queues, not what it looks at: skips are cheap (no HTTP), and running
			// the action again on the same selection then reaches the products left over.
			if ( $queued >= self::BULK_MAX ) {
				++$skips['later'];
				continue;
			}
			if ( ! current_user_can( 'edit_post', $product_id ) ) {
				++$skips['permission'];
				continue;
			}
			$result = SocialShot_AI_Jobs::queue( $product_id, array(), $queued * SocialShot_AI_Jobs::SUBMIT_GAP, $shop_id );
			if ( true === $result ) {
				++$queued;
				continue;
			}
			++$skips[ self::skip_reason( $result ) ];
		}

		$query = array( 'socialshot_ai_queued' => $queued );
		foreach ( array_filter( $skips ) as $reason => $count ) {
			$query[ 'socialshot_ai_s_' . $reason ] = $count;
		}
		return add_query_arg( $query, $redirect_to );
	}

	/**
	 * The SocialShot shop behind the saved key, or a WP_Error whose code says why the run stopped
	 * before queuing anything.
	 *
	 * @return string|WP_Error
	 */
	private static function bulk_shop_id() {
		if ( ! function_exists( 'as_schedule_single_action' ) ) {
			return new WP_Error( 'no_scheduler' );
		}
		if ( '' === SocialShot_AI_Settings::get_api_key() ) {
			return new WP_Error( 'no_key' );
		}
		$account = SocialShot_AI_API::account();
		if ( $account['ok'] && ! empty( $account['body']['shop']['id'] ) ) {
			return (string) $account['body']['shop']['id'];
		}
		if ( '' !== SocialShot_AI_API::blocking_error( $account ) ) {
			return new WP_Error( 'blocked' );
		}
		return new WP_Error( SocialShot_AI_API::is_retryable( $account ) ? 'unavailable' : 'account' );
	}

	/**
	 * Skip reason for a product queue() refused.
	 *
	 * @param WP_Error $error Why queue() refused.
	 * @return string One of SKIP_REASONS.
	 */
	private static function skip_reason( $error ) {
		$reasons = array(
			'socialshot_ai_no_image'   => 'no_image',
			'socialshot_ai_busy'       => 'busy',
			'socialshot_ai_gave_up'    => 'gave_up',
			'socialshot_ai_no_product' => 'not_found',
		);
		$code = is_wp_error( $error ) ? $error->get_error_code() : '';
		return isset( $reasons[ $code ] ) ? $reasons[ $code ] : 'other';
	}

	/**
	 * Result notice after the bulk action.
	 */
	public static function bulk_notice() {
		// Read-only display of counts and a reason code set by handle_bulk_action(); no state change,
		// so no nonce. Only integers and whitelisted codes are read: no text comes from the URL.
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		if ( ! isset( $_GET['socialshot_ai_queued'] ) || ! current_user_can( 'edit_products' ) ) {
			return;
		}
		$queued = absint( wp_unslash( $_GET['socialshot_ai_queued'] ) );
		$error  = isset( $_GET['socialshot_ai_error'] ) ? sanitize_key( wp_unslash( $_GET['socialshot_ai_error'] ) ) : '';
		$skips  = array();
		foreach ( self::SKIP_REASONS as $reason ) {
			$key              = 'socialshot_ai_s_' . $reason;
			$skips[ $reason ] = isset( $_GET[ $key ] ) ? absint( wp_unslash( $_GET[ $key ] ) ) : 0;
		}
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		$stopped = self::bulk_error_text( $error );
		if ( '' !== $stopped ) {
			printf( '<div class="notice notice-error is-dismissible"><p>%s</p></div>', esc_html( $stopped ) );
			return;
		}
		/* translators: %d: number of products queued. */
		$message = sprintf( _n( 'SocialShot: %d product queued. Photos are added to each product gallery when ready.', 'SocialShot: %d products queued. Photos are added to each product gallery when ready.', $queued, 'allworld-product-photos' ), $queued );
		foreach ( array_filter( $skips ) as $reason => $count ) {
			$message .= ' ' . self::skip_text( $reason, $count );
		}
		printf( '<div class="notice notice-%s is-dismissible"><p>%s</p></div>', esc_attr( $queued ? 'success' : 'warning' ), esc_html( $message ) );
	}

	/**
	 * Why a bulk run queued nothing, or '' for an unknown code.
	 *
	 * @param string $code Error code from bulk_shop_id().
	 * @return string
	 */
	private static function bulk_error_text( $code ) {
		switch ( $code ) {
			case 'no_key':
				return __( 'SocialShot: nothing was queued. Add your SocialShot API key under WooCommerce > AllWorld Product Photos first.', 'allworld-product-photos' );
			case 'blocked':
				return __( 'SocialShot: nothing was queued. SocialShot rejected your API key, or API access is switched off for your account. Check WooCommerce > AllWorld Product Photos.', 'allworld-product-photos' );
			case 'unavailable':
				return __( 'SocialShot: nothing was queued. SocialShot is busy or did not respond. Run the bulk action again in a minute.', 'allworld-product-photos' );
			case 'account':
				return __( 'SocialShot: nothing was queued. SocialShot could not confirm your account. Use Test connection under WooCommerce > AllWorld Product Photos.', 'allworld-product-photos' );
			case 'no_scheduler':
				return __( 'SocialShot: nothing was queued. Action Scheduler is unavailable. Is WooCommerce active?', 'allworld-product-photos' );
		}
		return '';
	}

	/**
	 * "3 skipped: ..." for one skip reason.
	 *
	 * @param string $reason One of SKIP_REASONS.
	 * @param int    $count  Products.
	 * @return string
	 */
	private static function skip_text( $reason, $count ) {
		switch ( $reason ) {
			case 'no_image':
				/* translators: %d: number of products. */
				return sprintf( _n( '%d skipped: no main image.', '%d skipped: no main image.', $count, 'allworld-product-photos' ), $count );
			case 'busy':
				/* translators: %d: number of products. */
				return sprintf( _n( '%d skipped: already generating.', '%d skipped: already generating.', $count, 'allworld-product-photos' ), $count );
			case 'gave_up':
				/* translators: %d: number of products. */
				return sprintf( _n( '%d skipped: an earlier generation could not be imported. Check your SocialShot dashboard.', '%d skipped: earlier generations could not be imported. Check your SocialShot dashboard.', $count, 'allworld-product-photos' ), $count );
			case 'permission':
				/* translators: %d: number of products. */
				return sprintf( _n( '%d skipped: you cannot edit it.', '%d skipped: you cannot edit them.', $count, 'allworld-product-photos' ), $count );
			case 'not_found':
				/* translators: %d: number of products. */
				return sprintf( _n( '%d skipped: product not found.', '%d skipped: products not found.', $count, 'allworld-product-photos' ), $count );
			case 'later':
				/* translators: 1: number of products, 2: products per run. */
				return sprintf( _n( '%1$d not processed: one run queues up to %2$d products. Run the bulk action again for the rest.', '%1$d not processed: one run queues up to %2$d products. Run the bulk action again for the rest.', $count, 'allworld-product-photos' ), $count, self::BULK_MAX );
		}
		/* translators: %d: number of products. */
		return sprintf( _n( '%d skipped: could not be queued.', '%d skipped: could not be queued.', $count, 'allworld-product-photos' ), $count );
	}

	/**
	 * Register the meta box.
	 */
	public static function add_meta_box() {
		if ( ! current_user_can( 'edit_products' ) ) {
			return;
		}
		add_meta_box( 'socialshot-ai', __( 'AllWorld product photos', 'allworld-product-photos' ), array( __CLASS__, 'render_meta_box' ), 'product', 'side' );
	}

	/**
	 * Enqueue the script on the product list (bulk credit check) and edit screen (meta box).
	 */
	public static function enqueue() {
		$screen = get_current_screen();
		if ( ! $screen || ! in_array( $screen->id, array( 'product', 'edit-product' ), true ) || ! current_user_can( 'edit_products' ) ) {
			return;
		}
		wp_enqueue_script( 'socialshot-ai-admin', SOCIALSHOT_AI_URL . 'assets/js/admin.js', array(), SOCIALSHOT_AI_VERSION, true );
		wp_localize_script(
			'socialshot-ai-admin',
			'socialshotAi',
			array(
				'ajaxUrl'        => admin_url( 'admin-ajax.php' ),
				'action'         => self::AJAX_ACTION,
				'nonce'          => wp_create_nonce( self::NONCE ),
				'bulkAction'     => self::BULK_ACTION,
				'estimateAction' => self::ESTIMATE_ACTION,
				'estimateNonce'  => wp_create_nonce( self::ESTIMATE_NONCE ),
				'working'        => __( 'Queuing...', 'allworld-product-photos' ),
				'failed'         => __( 'Request failed. Please try again.', 'allworld-product-photos' ),
				/* translators: %s: error message. */
				'checkFailed'    => __( 'Could not check your SocialShot balance (%s). Queue the selected products anyway?', 'allworld-product-photos' ),
			)
		);
	}

	/**
	 * Render the meta box: options, generate button, status and results.
	 * Fields are deliberately not part of the post save; the script posts them via AJAX.
	 *
	 * @param WP_Post $post Product post.
	 */
	public static function render_meta_box( $post ) {
		$job      = SocialShot_AI_Jobs::get_job( $post->ID );
		$settings = SocialShot_AI_Settings::get_settings();
		$product  = wc_get_product( $post->ID );
		$has_key  = '' !== SocialShot_AI_Settings::get_api_key();
		$has_img  = $product && $product->get_image_id();
		$active   = SocialShot_AI_Jobs::is_active( $post->ID, $job );

		if ( ! $has_key ) {
			$url = admin_url( 'admin.php?page=' . SocialShot_AI_Settings::PAGE_SLUG );
			printf(
				'<p>%s <a href="%s">%s</a></p>',
				esc_html__( 'Connect your SocialShot account to generate photos.', 'allworld-product-photos' ),
				esc_url( $url ),
				esc_html__( 'Settings', 'allworld-product-photos' )
			);
			return;
		}
		?>
		<div id="socialshot-ai-box" data-product-id="<?php echo esc_attr( (string) $post->ID ); ?>">
			<p>
				<label for="socialshot-ai-mb-tier"><?php esc_html_e( 'Quality tier', 'allworld-product-photos' ); ?></label><br />
				<?php SocialShot_AI_Settings::render_select( 'socialshot-ai-mb-tier', 'socialshot_ai_mb_tier', array_combine( SocialShot_AI_Settings::tiers(), array_map( 'ucfirst', SocialShot_AI_Settings::tiers() ) ), $settings['tier'] ); ?>
			</p>
			<p>
				<label for="socialshot-ai-mb-backdrop"><?php esc_html_e( 'Studio backdrop', 'allworld-product-photos' ); ?></label><br />
				<?php SocialShot_AI_Settings::render_select( 'socialshot-ai-mb-backdrop', 'socialshot_ai_mb_backdrop', SocialShot_AI_Settings::backdrops(), $settings['backdrop'] ); ?>
			</p>
			<p>
				<label for="socialshot-ai-mb-ratio"><?php esc_html_e( 'Aspect ratio', 'allworld-product-photos' ); ?></label><br />
				<?php SocialShot_AI_Settings::render_select( 'socialshot-ai-mb-ratio', 'socialshot_ai_mb_ratio', array_combine( SocialShot_AI_Settings::ASPECT_RATIOS, SocialShot_AI_Settings::ASPECT_RATIOS ), $settings['aspect_ratio'] ); ?>
			</p>
			<p>
				<button type="button" class="button button-primary" id="socialshot-ai-generate" <?php disabled( $active || ! $has_img ); ?>><?php esc_html_e( 'Generate photos', 'allworld-product-photos' ); ?></button>
			</p>
			<p id="socialshot-ai-status" aria-live="polite">
				<?php
				if ( ! $has_img ) {
					esc_html_e( 'Set a main product image (and save) to generate from it.', 'allworld-product-photos' );
				} else {
					echo esc_html( self::status_text( $post->ID, $job ) );
				}
				?>
			</p>
			<?php self::render_results( $job ); ?>
		</div>
		<?php
	}

	/**
	 * Human-readable job status.
	 *
	 * @param int   $product_id Product id.
	 * @param array $job        Job state.
	 * @return string
	 */
	private static function status_text( $product_id, array $job ) {
		$status  = isset( $job['status'] ) ? $job['status'] : '';
		$message = isset( $job['message'] ) ? (string) $job['message'] : '';
		$resume  = __( 'Click Generate photos to resume it; you will not be charged twice.', 'allworld-product-photos' );

		if ( SocialShot_AI_Jobs::is_open( $job ) && ! SocialShot_AI_Jobs::has_action( $product_id ) ) {
			return __( 'Stopped before finishing (for example, the plugin was deactivated).', 'allworld-product-photos' ) . ' ' . $resume;
		}
		switch ( $status ) {
			case 'queued':
				return __( 'Queued. Waiting to send to SocialShot.', 'allworld-product-photos' ) . ( '' !== $message ? ' ' . $message : '' );
			case 'processing':
				return __( 'Generating. Refresh this page in a minute to see the result.', 'allworld-product-photos' );
			case 'completed':
				return __( 'Done. Generated photos were added to the product gallery.', 'allworld-product-photos' ) . ( '' !== $message ? ' ' . $message : '' );
			case 'failed':
				/* translators: %s: error message. */
				$text = sprintf( __( 'Failed: %s', 'allworld-product-photos' ), $message );
				return empty( $job['resumable'] ) ? $text : $text . ' ' . $resume;
			default:
				return __( 'Generates new photos from the main product image and adds them to the gallery.', 'allworld-product-photos' );
		}
	}

	/**
	 * Thumbnails of images imported by the last job.
	 *
	 * @param array $job Job state.
	 */
	private static function render_results( array $job ) {
		if ( empty( $job['attachments'] ) ) {
			return;
		}
		echo '<p>';
		foreach ( $job['attachments'] as $attachment_id ) {
			$link = get_edit_post_link( (int) $attachment_id );
			if ( ! $link ) {
				continue;
			}
			printf( '<a href="%s">%s</a> ', esc_url( $link ), wp_get_attachment_image( (int) $attachment_id, array( 60, 60 ) ) );
		}
		echo '</p>';
	}

	/**
	 * AJAX: queue a generation for one product with the meta box options.
	 */
	public static function ajax_generate() {
		check_ajax_referer( self::NONCE, 'nonce' );
		$product_id = isset( $_POST['product_id'] ) ? absint( wp_unslash( $_POST['product_id'] ) ) : 0;
		if ( ! $product_id || ! current_user_can( 'edit_post', $product_id ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to edit this product.', 'allworld-product-photos' ) ), 403 );
		}

		// Unrecognised values are dropped and fall back to the saved defaults.
		$overrides = array();
		$tier      = isset( $_POST['tier'] ) ? sanitize_key( wp_unslash( $_POST['tier'] ) ) : '';
		$backdrop  = isset( $_POST['backdrop'] ) ? sanitize_key( wp_unslash( $_POST['backdrop'] ) ) : '';
		$ratio     = isset( $_POST['aspect_ratio'] ) ? sanitize_text_field( wp_unslash( $_POST['aspect_ratio'] ) ) : '';
		if ( in_array( $tier, SocialShot_AI_Settings::tiers(), true ) ) {
			$overrides['tier'] = $tier;
		}
		if ( array_key_exists( $backdrop, SocialShot_AI_Settings::backdrops() ) ) {
			$overrides['backdrop'] = $backdrop;
		}
		if ( in_array( $ratio, SocialShot_AI_Settings::ASPECT_RATIOS, true ) ) {
			$overrides['aspect_ratio'] = $ratio;
		}

		$result = SocialShot_AI_Jobs::queue( $product_id, $overrides );
		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ), 400 );
		}
		wp_send_json_success( array( 'message' => __( 'Queued. Generated photos will be added to the gallery in a few minutes; refresh to see them.', 'allworld-product-photos' ) ) );
	}

	/**
	 * AJAX, before the bulk action submits: does the selection fit the credit balance and
	 * the remaining daily API cap? Read-only; the API still enforces both.
	 */
	public static function ajax_estimate() {
		check_ajax_referer( self::ESTIMATE_NONCE, 'nonce' );
		if ( ! current_user_can( 'edit_products' ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to edit products.', 'allworld-product-photos' ) ), 403 );
		}
		$ids = isset( $_POST['ids'] ) ? array_slice( array_values( array_unique( array_map( 'absint', (array) wp_unslash( $_POST['ids'] ) ) ) ), 0, self::MAX_ESTIMATE ) : array();

		// Same skips as the bulk action; resumed jobs are counted, so this errs high.
		$count = 0;
		foreach ( $ids as $id ) {
			if ( $count >= self::BULK_MAX ) {
				break; // One run queues at most BULK_MAX; the notice reports the rest.
			}
			$product = $id && current_user_can( 'edit_post', $id ) ? wc_get_product( $id ) : null;
			if ( $product && $product->get_image_id() && ! SocialShot_AI_Jobs::is_active( $id, SocialShot_AI_Jobs::get_job( $id ) ) ) {
				++$count;
			}
		}
		if ( ! $count ) {
			wp_send_json_success( array( 'warn' => false ) );
		}

		$account = SocialShot_AI_API::account();
		if ( ! $account['ok'] ) {
			$block = SocialShot_AI_API::blocking_error( $account );
			wp_send_json_error(
				array(
					'message'  => '' !== $block ? $block : $account['error'],
					'blocking' => '' !== $block,
				)
			);
		}

		$needed   = $count * self::CREDITS_PER_PHOTO;
		$problems = array();
		$balance  = isset( $account['body']['credits'] ) && is_numeric( $account['body']['credits'] ) ? (float) $account['body']['credits'] : null;
		if ( null !== $balance && $needed > $balance ) {
			/* translators: %s: credit balance. */
			$problems[] = sprintf( __( 'Your SocialShot balance is %s credits.', 'allworld-product-photos' ), SocialShot_AI_API::credits_text( $balance ) );
		}
		$cap = SocialShot_AI_API::daily_cap( $account['body'] );
		if ( $cap && null !== $cap['limit'] && $needed > $cap['limit'] - $cap['used'] ) {
			$remaining = SocialShot_AI_API::credits_text( max( 0, $cap['limit'] - $cap['used'] ) );
			$limit     = SocialShot_AI_API::credits_text( $cap['limit'] );
			if ( $cap['resets'] ) {
				/* translators: 1: credits left today, 2: daily credit limit, 3: reset time (HH:MM, site timezone). */
				$problems[] = sprintf( __( 'Only %1$s of your %2$s daily API credits remain (resets %3$s).', 'allworld-product-photos' ), $remaining, $limit, wp_date( 'H:i', $cap['resets'] ) );
			} else {
				/* translators: 1: credits left today, 2: daily credit limit. */
				$problems[] = sprintf( __( 'Only %1$s of your %2$s daily API credits remain.', 'allworld-product-photos' ), $remaining, $limit );
			}
		}
		if ( ! $problems ) {
			wp_send_json_success( array( 'warn' => false ) );
		}

		/* translators: 1: number of products, 2: estimated credits. */
		$intro = sprintf( _n( 'Generating photos for %1$d product needs about %2$s credits.', 'Generating photos for %1$d products needs about %2$s credits.', $count, 'allworld-product-photos' ), $count, SocialShot_AI_API::credits_text( $needed ) );
		wp_send_json_success(
			array(
				'warn'    => true,
				'message' => $intro . "\n\n" . implode( "\n", $problems ) . "\n\n" . __( 'Products over the limit will fail without being charged. Continue?', 'allworld-product-photos' ),
			)
		);
	}
}
