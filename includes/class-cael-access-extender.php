<?php
/**
 * Core Access Extender Class
 *
 * @package SKFreelancers\LearnDashCourseExtension
 * @since   1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class CAEL_Access_Extender
 */
class CAEL_Access_Extender {

	/**
	 * Single instance.
	 *
	 * @var CAEL_Access_Extender|null
	 */
	private static $instance = null;

	/**
	 * Flag set to true while write_expiry_to_learndash() is running.
	 * Prevents sync_on_learndash_enrollment_date_change() from treating
	 * our own meta writes as external enrollment date changes.
	 *
	 * @var bool
	 */
	private $writing_learndash_expiry = false;

	/**
	 * Meta key: admin-set expiry override (read by Students tab, used for extension stacking).
	 * Format: _ldce_admin_expiry_{course_id}
	 */
	const ADMIN_EXPIRY_META_PREFIX = '_cael_admin_expiry_';

	/**
	 * Meta key: preserves the original enrollment timestamp so the LearnDash
	 * "Since" date can be restored after an admin expiry adjustment shifts access_from.
	 * Format: _ldce_enrolled_since_{course_id}
	 */
	const ENROLLED_SINCE_META_PREFIX = '_cael_enrolled_since_';

	/**
	 * Order meta key: the student's access expiry captured BEFORE any plugin
	 * (e.g. LearnDash's WooCommerce integration) re-enrolls them for this order.
	 * Format: _cael_pre_purchase_expiry_{course_id}
	 *
	 * @since 1.1.4
	 */
	const PRE_PURCHASE_EXPIRY_META_PREFIX = '_cael_pre_purchase_expiry_';

	/**
	 * Order meta key per order item: what an extension granted (JSON with
	 * user, course, qty, days_per_unit, days, old_expiry, new_expiry, at).
	 * Used to take back exactly those days on a refund.
	 * Format: _cael_grant_{order_item_id}
	 *
	 * @since 1.2.1
	 */
	const GRANT_META_PREFIX = '_cael_grant_';

	/**
	 * User meta key: the enrollment date before the first checkout extension
	 * moved access_from. Read only by this plugin's screens and exports.
	 * Format: _cael_first_enrolled_{course_id}
	 *
	 * @since 1.2.1
	 */
	const FIRST_ENROLLED_META_PREFIX = '_cael_first_enrolled_';

	/**
	 * Option name prefix for the short per-order processing lock.
	 *
	 * @since 1.2.1
	 */
	const ORDER_LOCK_PREFIX = 'cael_order_lock_';

	/**
	 * Course expiry days cache for this request.
	 *
	 * @var int[]
	 */
	private static $course_days_cache = array();

	/**
	 * Get the single instance.
	 *
	 * @return CAEL_Access_Extender
	 */
	public static function get_instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Register hooks.
	 */
	private function __construct() {
		add_action( 'woocommerce_order_status_completed', array( $this, 'process_order' ), 20, 1 );
		add_action( 'woocommerce_payment_complete', array( $this, 'maybe_process_on_payment' ), 20, 1 );

		// B6 (since 1.2.1): optionally apply extensions as soon as an order is Processing.
		// Off by default, so existing sites keep "Completed only".
		if ( get_option( 'cael_apply_on_processing', 0 ) ) {
			add_action( 'woocommerce_order_status_processing', array( $this, 'process_order' ), 20, 1 );
		}

		/*
		 * Pre-purchase expiry snapshot (since 1.1.4).
		 *
		 * When the extension product is ALSO linked to the course under
		 * General → "LearnDash Courses", LearnDash's WooCommerce integration
		 * re-enrolls an expired student (access_from = now) at priority 10 on
		 * the same status hooks — before process_order() runs at priority 20.
		 * process_order() then saw a brand-new "active" 90 days and stacked
		 * another 90 on top (180 total). We record the real expiry first, at
		 * checkout and at priority 1 on each paid status, so the extension
		 * logic knows what the student had before this order touched anything.
		 */
		add_action( 'woocommerce_checkout_order_processed', array( $this, 'snapshot_pre_purchase_expiry' ), 1, 1 );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( $this, 'snapshot_pre_purchase_expiry' ), 1, 1 );
		add_action( 'woocommerce_order_status_on-hold', array( $this, 'snapshot_pre_purchase_expiry' ), 1, 1 );
		add_action( 'woocommerce_order_status_processing', array( $this, 'snapshot_pre_purchase_expiry' ), 1, 1 );
		add_action( 'woocommerce_order_status_completed', array( $this, 'snapshot_pre_purchase_expiry' ), 1, 1 );
		add_action( 'woocommerce_payment_complete', array( $this, 'snapshot_pre_purchase_expiry' ), 1, 1 );
		add_action( 'cael_cleanup_logs', array( $this, 'cleanup_logs' ) );
		add_action( 'wp_ajax_cael_adjust_expiry', array( $this, 'ajax_adjust_expiry' ) );

		/*
		 * LearnDash profile "Since" date filter.
		 *
		 * When an admin adjusts expiry, we must shift access_from so LearnDash
		 * displays the correct "expires" date. This means access_from no longer
		 * equals the real enrollment date. We save the original enrollment date
		 * in _ldce_enrolled_since_{course_id} and restore it here so the user
		 * profile always shows the real "Since" date.
		 */
		add_filter( 'learndash_user_course_access_from_time', array( $this, 'filter_course_access_from_time' ), 10, 3 );

		/*
		 * Sync hook: when admin manually changes the enrollment date on the
		 * LearnDash user profile page ("Set Enrolled Date" field), LearnDash
		 * writes a new value to course_{id}_access_from user meta. We hook into
		 * user_meta updates for that key and clear our overrides so the Students
		 * tab immediately re-reads from LearnDash instead of stale cached values.
		 */
		add_action( 'updated_user_meta', array( $this, 'sync_on_learndash_enrollment_date_change' ), 10, 4 );
		add_action( 'added_user_meta', array( $this, 'sync_on_learndash_enrollment_date_change' ), 10, 4 );
	}

	// -------------------------------------------------------------------------
	// LearnDash "Since" date filter
	// -------------------------------------------------------------------------

	/**
	 * Restore the original enrollment "Since" date on the user profile.
	 *
	 * LearnDash fires this filter when building the "Since: ..." display string.
	 * If we have saved an original enrollment timestamp for this user+course,
	 * we return that instead of the shifted access_from value.
	 *
	 * @param int $access_from Current access_from timestamp.
	 * @param int $user_id     User ID.
	 * @param int $course_id   Course ID.
	 * @return int Original enrollment timestamp if saved, otherwise unchanged.
	 */
	public function filter_course_access_from_time( $access_from, $user_id, $course_id ) {
		$original = get_user_meta( $user_id, self::ENROLLED_SINCE_META_PREFIX . $course_id, true );
		if ( $original ) {
			return absint( $original );
		}
		return $access_from;
	}

	// -------------------------------------------------------------------------
	// LearnDash enrollment date sync
	// -------------------------------------------------------------------------

	/**
	 * Detect when LearnDash writes a new enrollment date on the user profile.
	 *
	 * LearnDash stores the enrollment start timestamp in two meta keys:
	 *   course_{course_id}_access_from
	 *
	 * When an admin edits a user profile and changes the "Set Enrolled Date"
	 * field, LearnDash updates this meta. We hook into the WP meta update
	 * actions, detect the pattern, and:
	 *
	 *  1. Clear _ldce_admin_expiry_{course_id} — our override is now stale
	 *     because LearnDash has a new access_from. The Students tab will
	 *     re-read from LearnDash and show the correct dates.
	 *  2. Update _ldce_enrolled_since_{course_id} to the new enrollment date
	 *     so our "Since" filter shows the freshly set date going forward.
	 *  3. Log the change to the Activity Log.
	 *
	 * @param int    $meta_id   Meta row ID (unused).
	 * @param int    $user_id   WordPress user ID.
	 * @param string $meta_key  Meta key being written.
	 * @param mixed  $meta_value New meta value.
	 */
	public function sync_on_learndash_enrollment_date_change( $meta_id, $user_id, $meta_key, $meta_value ) {
		// We only care about LearnDash's course access_from meta keys.
		// Pattern: course_{numeric_id}_access_from.
		if ( ! preg_match( '/^course_(\d+)_access_from$/', $meta_key, $matches ) ) {
			return;
		}

		$course_id = absint( $matches[1] );
		$new_from  = absint( $meta_value );

		// Skip if this was written by our own plugin (prevent infinite loops).
		// We set a flag before calling write_expiry_to_learndash() and clear it after.
		if ( $this->writing_learndash_expiry ) {
			return;
		}

		/*
		 * B5 (since 1.2.1): only a save of the user profile screen is a manual
		 * enrollment-date change. Other writes (LearnDash enrolling a buyer at
		 * checkout, group enrollment, imports) only clear our now-stale admin
		 * override, without resetting the enrollment date or logging a
		 * "profile updated" entry.
		 */
		if ( ! self::is_profile_save() ) {
			if ( metadata_exists( 'user', $user_id, self::ADMIN_EXPIRY_META_PREFIX . $course_id ) ) {
				delete_user_meta( $user_id, self::ADMIN_EXPIRY_META_PREFIX . $course_id );
			}
			$this->flush_cache( $user_id, $course_id );
			return;
		}

		// Retrieve the previous expiry before clearing the override.
		$prev_admin_expiry = get_user_meta( $user_id, self::ADMIN_EXPIRY_META_PREFIX . $course_id, true );

		// 1. Clear our admin override — LearnDash now has authoritative data.
		delete_user_meta( $user_id, self::ADMIN_EXPIRY_META_PREFIX . $course_id );

		// 2. Update enrolled-since to the new enrollment date set on the profile.
		update_user_meta( $user_id, self::ENROLLED_SINCE_META_PREFIX . $course_id, $new_from );

		// 3. Flush caches.
		$this->flush_cache( $user_id, $course_id );

		// 4. Calculate new expiry for the log message.
		$expire_days = self::course_expiry_days( $course_id );
		$new_expiry  = $expire_days ? $new_from + ( $expire_days * DAY_IN_SECONDS ) : 0;

		$old_expiry_str = $prev_admin_expiry
			? wp_date( 'M j, Y', absint( $prev_admin_expiry ) )
			: __( 'plugin override cleared', 'course-access-extender-for-learndash' );

		$new_enrolled_str = wp_date( 'M j, Y g:i a', $new_from );
		$new_expiry_str   = $new_expiry ? wp_date( 'M j, Y', $new_expiry ) : __( 'no expiry', 'course-access-extender-for-learndash' );

		CAEL_Logger::log(
			$user_id,
			0,
			0,
			'profile_updated',
			sprintf(
				/* translators: 1: new enrollment date, 2: new expiry date, 3: old plugin override date */
				__( 'LearnDash enrollment date changed on user profile. New enrollment date: %1$s. New expiry: %2$s (was: %3$s). Plugin overrides cleared — Students tab now reflects LearnDash data.', 'course-access-extender-for-learndash' ),
				$new_enrolled_str,
				$new_expiry_str,
				$old_expiry_str
			),
			$course_id
		);
	}

	// -------------------------------------------------------------------------
	// Order processing
	// -------------------------------------------------------------------------

	/**
	 * Process a completed WooCommerce order.
	 *
	 * @param int $order_id Order ID.
	 */
	public function process_order( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof WC_Order ) {
			return;
		}

		if ( self::order_already_processed( $order ) ) {
			return;
		}

		// B8 (since 1.2.1): one request at a time per order.
		if ( ! self::acquire_order_lock( $order->get_id() ) ) {
			return;
		}

		try {
			// Re-read the flag from the database now that we hold the lock.
			$order->read_meta_data( true );
			if ( ! self::order_already_processed( $order ) ) {
				$this->process_locked_order( $order );
			}
		} finally {
			self::release_order_lock( $order->get_id() );
		}
	}

	/**
	 * Apply every extension item of an order. Caller holds the order lock.
	 *
	 * @since 1.2.1 (body moved from process_order()).
	 * @param WC_Order $order Order.
	 */
	private function process_locked_order( $order ) {
		$order_id = $order->get_id();
		$user_id  = self::resolve_order_user( $order, true );
		if ( ! $user_id ) {
			if ( self::order_has_extension( $order ) ) {
				CAEL_Logger::log( 0, $order_id, 0, 'skipped', __( 'Guest order — no user account.', 'course-access-extender-for-learndash' ) );
			}
			return;
		}

		$extended = false;

		foreach ( $order->get_items() as $item_id => $item ) {
			$product_id = $item->get_product_id();

			if ( ! self::is_extension_product( $product_id ) ) {
				continue;
			}

			$linked_course_id = self::get_linked_course_id( $product_id );

			if ( ! $linked_course_id ) {
				CAEL_Logger::log( $user_id, $order_id, $product_id, 'skipped', __( 'No linked course configured on product.', 'course-access-extender-for-learndash' ) );
				continue;
			}

			// Per-product (or per-variation) days; falls back to global setting (never 0).
			$product_days = self::get_product_access_days( $product_id, $item->get_variation_id() );

			$quantity    = max( 1, absint( $item->get_quantity() ) );
			$days_to_add = $product_days * $quantity;

			// Expiry as it was before this order (null if no snapshot was taken).
			$snapshot_key        = self::PRE_PURCHASE_EXPIRY_META_PREFIX . $linked_course_id;
			$pre_purchase_expiry = $order->meta_exists( $snapshot_key )
				? absint( $order->get_meta( $snapshot_key, true ) )
				: null;

			$result   = $this->extend_course_access( $user_id, $linked_course_id, $days_to_add, $order_id, $product_id, $pre_purchase_expiry );
			$extended = true;

			// Record exactly what was granted, so a refund can take back only these days.
			if ( is_array( $result ) ) {
				$order->update_meta_data(
					self::GRANT_META_PREFIX . $item_id,
					wp_json_encode(
						array(
							'user'          => (int) $user_id,
							'course'        => (int) $linked_course_id,
							'product'       => (int) $product_id,
							'qty'           => (int) $quantity,
							'days_per_unit' => (int) $product_days,
							'days'          => (int) $days_to_add,
							'old_expiry'    => (int) $result['old_expiry'],
							'new_expiry'    => (int) $result['new_expiry'],
							'action'        => $result['action'],
							'at'            => time(),
						)
					)
				);
			}
		}

		if ( $extended ) {
			$order->update_meta_data( '_cael_processed', true );
			$order->save();
		}
	}

	/**
	 * Does the order contain at least one Course Extension product?
	 *
	 * @since 1.2.1
	 * @param WC_Order $order Order.
	 * @return bool
	 */
	private static function order_has_extension( $order ) {
		foreach ( $order->get_items() as $item ) {
			if ( self::is_extension_product( $item->get_product_id() ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The WordPress user an order belongs to.
	 *
	 * B14 (since 1.2.1): a guest order can be matched to an existing account
	 * with the same billing email when "Match guest orders by email" is on
	 * (off by default). The order itself is not changed.
	 *
	 * @since 1.2.1
	 * @param WC_Order $order Order.
	 * @param bool     $log   Write a log entry when a guest order is matched.
	 * @return int User ID or 0.
	 */
	public static function resolve_order_user( $order, $log = false ) {
		$user_id = absint( $order->get_user_id() );
		if ( $user_id || ! get_option( 'cael_guest_match_email', 0 ) ) {
			return $user_id;
		}

		$email = sanitize_email( $order->get_billing_email() );
		$user  = $email ? get_user_by( 'email', $email ) : false;
		if ( ! $user ) {
			return 0;
		}

		if ( $log && self::order_has_extension( $order ) ) {
			CAEL_Logger::log(
				$user->ID,
				$order->get_id(),
				0,
				'guest_matched',
				__( 'Guest order matched to the existing account with the same billing email.', 'course-access-extender-for-learndash' )
			);
		}

		return (int) $user->ID;
	}

	/**
	 * Take a short lock for one order (atomic add_option).
	 *
	 * @since 1.2.1
	 * @param int $order_id Order ID.
	 * @return bool True when the lock is ours.
	 */
	public static function acquire_order_lock( $order_id ) {
		$name = self::ORDER_LOCK_PREFIX . absint( $order_id );
		if ( add_option( $name, time(), '', false ) ) {
			return true;
		}
		// A lock older than 5 minutes belongs to a request that died: take it over.
		$since = absint( get_option( $name ) );
		if ( $since && ( time() - $since ) > 5 * MINUTE_IN_SECONDS ) {
			update_option( $name, time(), false );
			return true;
		}
		return false;
	}

	/**
	 * Release an order lock.
	 *
	 * @since 1.2.1
	 * @param int $order_id Order ID.
	 */
	public static function release_order_lock( $order_id ) {
		delete_option( self::ORDER_LOCK_PREFIX . absint( $order_id ) );
	}

	/**
	 * Is this request a save of the user profile screen?
	 *
	 * @since 1.2.1
	 * @return bool
	 */
	private static function is_profile_save() {
		global $pagenow;
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : '';
		return is_admin()
			&& 'post' === $method
			&& in_array( $pagenow, array( 'user-edit.php', 'profile.php' ), true );
	}

	/**
	 * Access days a LearnDash course grants, or 0 when it has no expiry.
	 *
	 * B3 (since 1.2.1): follows LearnDash's own rule, which ignores the day
	 * count when the course's "expire access" switch is off.
	 *
	 * @since 1.2.1
	 * @param int $course_id Course ID.
	 * @return int
	 */
	public static function course_expiry_days( $course_id ) {
		$course_id = absint( $course_id );
		if ( ! isset( self::$course_days_cache[ $course_id ] ) ) {
			$days = 0;
			if ( function_exists( 'learndash_get_setting' ) ) {
				$enabled = learndash_get_setting( $course_id, 'expire_access' );
				if ( ! empty( $enabled ) && 'off' !== $enabled ) {
					$days = absint( learndash_get_setting( $course_id, 'expire_access_days' ) );
				}
			}
			/**
			 * Filters the access days of a course (0 = no expiry).
			 *
			 * @since 1.2.1
			 * @param int $days      Days.
			 * @param int $course_id Course ID.
			 */
			self::$course_days_cache[ $course_id ] = absint( apply_filters( 'cael_course_expiry_days', $days, $course_id ) );
		}
		return self::$course_days_cache[ $course_id ];
	}

	/**
	 * The real enrollment date as this plugin shows it.
	 *
	 * Order: date saved by an admin adjustment, date saved before the first
	 * checkout extension (1.2.1+), then LearnDash's access_from.
	 *
	 * @since 1.2.1
	 * @param int $user_id   User ID.
	 * @param int $course_id Course ID.
	 * @return int Timestamp or 0.
	 */
	public static function get_enrolled_since( $user_id, $course_id ) {
		foreach ( array( self::ENROLLED_SINCE_META_PREFIX . $course_id, self::FIRST_ENROLLED_META_PREFIX . $course_id, 'course_' . $course_id . '_access_from' ) as $key ) {
			$value = absint( get_user_meta( $user_id, $key, true ) );
			if ( $value ) {
				return $value;
			}
		}
		return 0;
	}

	/**
	 * Save the current enrollment date before a checkout extension moves it.
	 *
	 * B4 (since 1.2.1). Stored in its own key, which LearnDash never reads,
	 * so LearnDash's access calculation is not affected. Saved only once.
	 *
	 * @since 1.2.1
	 * @param int $user_id   User ID.
	 * @param int $course_id Course ID.
	 */
	private function remember_first_enrolled( $user_id, $course_id ) {
		$key = self::FIRST_ENROLLED_META_PREFIX . $course_id;
		if ( metadata_exists( 'user', $user_id, $key ) || metadata_exists( 'user', $user_id, self::ENROLLED_SINCE_META_PREFIX . $course_id ) ) {
			return;
		}
		$access_from = absint( get_user_meta( $user_id, 'course_' . $course_id . '_access_from', true ) );
		if ( $access_from ) {
			add_user_meta( $user_id, $key, $access_from, true );
		}
	}

	/**
	 * Record each linked course's expiry before this order changes anything.
	 *
	 * Runs at priority 1 so it fires ahead of LearnDash's WooCommerce
	 * integration. Only the FIRST snapshot per course is kept, so later status
	 * hooks (after LearnDash has already re-enrolled the student) cannot
	 * overwrite the true pre-purchase value.
	 *
	 * @since 1.1.4
	 * @param int|WC_Order $order_or_id Order ID or object (Store API passes the object).
	 */
	public function snapshot_pre_purchase_expiry( $order_or_id ) {
		$order = $order_or_id instanceof WC_Order ? $order_or_id : wc_get_order( $order_or_id );
		if ( ! $order instanceof WC_Order || self::order_already_processed( $order ) ) {
			return;
		}

		$user_id = self::resolve_order_user( $order );
		if ( ! $user_id ) {
			return;
		}

		$changed = false;
		foreach ( $order->get_items() as $item ) {
			$product_id = $item->get_product_id();
			if ( ! self::is_extension_product( $product_id ) ) {
				continue;
			}

			$course_id = self::get_linked_course_id( $product_id );
			$key       = self::PRE_PURCHASE_EXPIRY_META_PREFIX . $course_id;
			if ( ! $course_id || $order->meta_exists( $key ) ) {
				continue;
			}

			// B4: keep the enrollment date before LearnDash or this plugin moves it.
			$this->remember_first_enrolled( $user_id, $course_id );

			$expiry = $this->get_user_course_access_expiry( $user_id, $course_id );
			// 0 = not enrolled. PHP_INT_MAX (lifetime) is stored as-is.
			$order->update_meta_data( $key, $expiry ? (string) $expiry : '0' );
			$changed = true;
		}

		if ( $changed ) {
			$order->save();
		}
	}

	/**
	 * Has this order already been processed (by this or the pre-1.1.2 plugin)?
	 *
	 * @since 1.1.6
	 * @param WC_Order $order Order.
	 * @return bool
	 */
	private static function order_already_processed( $order ) {
		return (bool) ( $order->get_meta( '_cael_processed', true ) || $order->get_meta( '_ldce_processed', true ) );
	}

	/**
	 * Is the product flagged as a Course Extension?
	 *
	 * Falls back to the pre-1.1.2 _ldce_ key for products that were never
	 * re-saved after the rename.
	 *
	 * @since 1.1.6
	 * @param int $product_id Product ID.
	 * @return bool
	 */
	public static function is_extension_product( $product_id ) {
		if ( metadata_exists( 'post', $product_id, '_cael_is_course_extension' ) ) {
			return 'yes' === get_post_meta( $product_id, '_cael_is_course_extension', true );
		}
		return 'yes' === get_post_meta( $product_id, '_ldce_is_course_extension', true );
	}

	/**
	 * Days of access one unit of this product grants.
	 *
	 * Order of preference: product setting, legacy product setting,
	 * global setting, 90. Never returns 0, so a paid extension can never
	 * add zero days.
	 *
	 * @since 1.1.6
	 * @since 1.2.1 Optional variation ID: a variation's own Access Days win (B14).
	 * @param int $product_id   Product ID.
	 * @param int $variation_id Variation ID (0 = none).
	 * @return int
	 */
	public static function get_product_access_days( $product_id, $variation_id = 0 ) {
		if ( $variation_id ) {
			$variation_days = absint( get_post_meta( $variation_id, '_cael_access_days', true ) );
			if ( $variation_days ) {
				return $variation_days;
			}
		}

		$days = absint( get_post_meta( $product_id, '_cael_access_days', true ) );
		if ( ! $days ) {
			$days = absint( get_post_meta( $product_id, '_ldce_access_days', true ) );
		}
		if ( ! $days ) {
			$days = absint( get_option( 'cael_extension_days', 90 ) );
		}
		return $days ? $days : 90;
	}

	/**
	 * Resolve the LearnDash course linked to an extension product.
	 *
	 * @since 1.1.4
	 * @param int $product_id Product ID.
	 * @return int Course ID or 0.
	 */
	public static function get_linked_course_id( $product_id ) {
		$linked_course_id = absint( get_post_meta( $product_id, '_cael_linked_course_id', true ) );

		// Migration fallback: support products saved under the old _ldce_ prefix before v1.1.2.
		if ( ! $linked_course_id ) {
			$linked_course_id = absint( get_post_meta( $product_id, '_ldce_linked_course_id', true ) );
			if ( $linked_course_id ) {
				// Migrate the value to the new key so future reads use the correct key.
				update_post_meta( $product_id, '_cael_linked_course_id', $linked_course_id );
			}
		}

		return $linked_course_id;
	}

	/**
	 * Handle virtual products that auto-complete on payment.
	 *
	 * @param int $order_id Order ID.
	 */
	public function maybe_process_on_payment( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( $order instanceof WC_Order && 'completed' === $order->get_status() ) {
			$this->process_order( $order_id );
		}
	}

	// -------------------------------------------------------------------------
	// Checkout-triggered access extension
	// -------------------------------------------------------------------------

	/**
	 * Extend course access after a purchase.
	 *
	 * Extension logic:
	 *  ACTIVE ACCESS  → new expiry = current expiry + days_to_add (additive, never resets).
	 *    Example: 3 days left + 30-day product = 33 days total remaining. ✅
	 *  EXPIRED / NONE → new expiry = today + days_to_add.
	 *
	 * @param int      $user_id     User ID.
	 * @param int      $course_id   Course ID.
	 * @param int      $days_to_add Days to add.
	 * @param int      $order_id    Order ID (for log).
	 * @param int      $product_id  Product ID (for log).
	 * @param int|null $pre_purchase_expiry Expiry captured before the order was
	 *                                      processed (null = no snapshot). Since 1.1.4.
	 * @return array|false Since 1.2.1: { action, old_expiry, new_expiry } or false when nothing was changed.
	 */
	public function extend_course_access( $user_id, $course_id, $days_to_add, $order_id = 0, $product_id = 0, $pre_purchase_expiry = null ) {
		/*
		 * B2 (since 1.2.1): a course with no access expiry already gives
		 * unlimited access. Never rewrite its enrollment date; only make sure
		 * the student is enrolled.
		 */
		if ( ! self::course_expiry_days( $course_id ) ) {
			$this->ensure_enrollment( $user_id, $course_id );
			CAEL_Logger::log(
				$user_id,
				$order_id,
				$product_id,
				'skipped',
				__( 'The course has no access expiry in LearnDash, so the student already has unlimited access. No days were added; enrollment confirmed.', 'course-access-extender-for-learndash' ),
				$course_id
			);
			return false;
		}

		// B4: keep the enrollment date before it is moved (once).
		$this->remember_first_enrolled( $user_id, $course_id );

		// Real Unix timestamp — LearnDash and wp_date() both expect UTC, not
		// the offset-shifted value from current_time( 'timestamp' ).
		$now            = time();
		$current_expiry = $this->get_user_course_access_expiry( $user_id, $course_id );

		/*
		 * If the snapshot shows the student had NO active access before this
		 * order, any "active" expiry we read now was created by another plugin
		 * re-enrolling them for this same order. Ignore it and grant fresh
		 * access (now + days) instead of stacking on top of it.
		 */
		if ( null !== $pre_purchase_expiry ) {
			$was_active_before = (
				$pre_purchase_expiry &&
				PHP_INT_MAX !== $pre_purchase_expiry &&
				$pre_purchase_expiry > $now
			);
			if ( ! $was_active_before && PHP_INT_MAX !== $pre_purchase_expiry ) {
				$current_expiry = $pre_purchase_expiry ? $pre_purchase_expiry : false;
			}
		}

		$has_active_expiry = (
			$current_expiry &&
			PHP_INT_MAX !== $current_expiry &&
			$current_expiry > $now
		);

		$old_expiry_str = ( $current_expiry && PHP_INT_MAX !== $current_expiry )
			? wp_date( 'M j, Y', $current_expiry )
			: __( 'none', 'course-access-extender-for-learndash' );

		if ( $has_active_expiry ) {
			$new_expiry = $current_expiry + ( $days_to_add * DAY_IN_SECONDS );
			$action     = 'extended';
			$message    = sprintf(
				/* translators: 1: old expiry, 2: new expiry, 3: days added */
				__( 'Access extended via purchase. Was: %1$s → Now: %2$s (+%3$d days stacked on existing expiry).', 'course-access-extender-for-learndash' ),
				$old_expiry_str,
				wp_date( 'M j, Y', $new_expiry ),
				$days_to_add
			);
		} else {
			$new_expiry = $now + ( $days_to_add * DAY_IN_SECONDS );
			$action     = 'granted';
			$message    = sprintf(
				/* translators: 1: new expiry, 2: days added */
				__( 'Fresh access granted via purchase. Was: no active access → Now: expires %1$s (%2$d days from today).', 'course-access-extender-for-learndash' ),
				wp_date( 'M j, Y', $new_expiry ),
				$days_to_add
			);
		}

		// Checkout path: update LearnDash native fields + clear any admin override.
		// write_expiry_to_learndash() also enrolls the student (ld_update_course_access),
		// so the separate ensure_enrollment() call is no longer repeated here (B15).
		$this->write_expiry_to_learndash( $user_id, $course_id, $new_expiry );
		delete_user_meta( $user_id, self::ADMIN_EXPIRY_META_PREFIX . $course_id );

		CAEL_Logger::log( $user_id, $order_id, $product_id, $action, $message, $course_id );

		/**
		 * Fires after course access is extended via checkout.
		 *
		 * @param int    $user_id    User ID.
		 * @param int    $course_id  Course ID.
		 * @param int    $new_expiry New expiry timestamp.
		 * @param int    $order_id   Order ID.
		 * @param string $action     'extended' or 'granted'.
		 */
		do_action( 'cael_after_course_access_extended', $user_id, $course_id, $new_expiry, $order_id, $action );

		return array(
			'action'     => $action,
			'old_expiry' => ( $current_expiry && PHP_INT_MAX !== $current_expiry ) ? (int) $current_expiry : 0,
			'new_expiry' => (int) $new_expiry,
		);
	}

	/**
	 * Take days back after a refund or cancellation (B7, since 1.2.1).
	 *
	 * Subtracts exactly the given days from the student's current expiry,
	 * so days bought by other orders are kept.
	 *
	 * @since 1.2.1
	 * @param int $user_id    User ID.
	 * @param int $course_id  Course ID.
	 * @param int $days       Days to remove.
	 * @param int $order_id   Order ID (for the log).
	 * @param int $product_id Product ID (for the log).
	 * @return bool True when the expiry was changed.
	 */
	public function reverse_days( $user_id, $course_id, $days, $order_id = 0, $product_id = 0 ) {
		$days = absint( $days );
		if ( ! $days || ! self::course_expiry_days( $course_id ) ) {
			return false;
		}

		$current = $this->get_user_course_access_expiry( $user_id, $course_id );
		if ( ! $current || PHP_INT_MAX === $current ) {
			CAEL_Logger::log(
				$user_id,
				$order_id,
				$product_id,
				'skipped',
				/* translators: %d: number of days */
				sprintf( __( 'Refund or cancellation: %d days could not be taken back because the student has no access date for this course any more.', 'course-access-extender-for-learndash' ), $days ),
				$course_id
			);
			return false;
		}

		$new_expiry = $current - ( $days * DAY_IN_SECONDS );

		$this->write_expiry_to_learndash( $user_id, $course_id, $new_expiry );
		delete_user_meta( $user_id, self::ADMIN_EXPIRY_META_PREFIX . $course_id );

		CAEL_Logger::log(
			$user_id,
			$order_id,
			$product_id,
			'reversed',
			sprintf(
				/* translators: 1: days removed, 2: old expiry, 3: new expiry */
				__( 'Order refunded or cancelled: %1$d days taken back. Was: %2$s → Now: %3$s.', 'course-access-extender-for-learndash' ),
				$days,
				wp_date( 'M j, Y', $current ),
				wp_date( 'M j, Y', $new_expiry )
			),
			$course_id
		);

		/**
		 * Fires after days were taken back because of a refund or cancellation.
		 *
		 * @since 1.2.1
		 * @param int $user_id    User ID.
		 * @param int $course_id  Course ID.
		 * @param int $new_expiry New expiry timestamp.
		 * @param int $order_id   Order ID.
		 * @param int $days       Days removed.
		 */
		do_action( 'cael_after_course_access_reversed', $user_id, $course_id, $new_expiry, $order_id, $days );

		return true;
	}

	// -------------------------------------------------------------------------
	// Admin manual expiry adjustment
	// -------------------------------------------------------------------------

	/**
	 * AJAX: admin sets an absolute expiry date from the Students tab.
	 *
	 * Strategy to keep "Since" unchanged on the user profile:
	 *
	 *  1. Save the original access_from as _ldce_enrolled_since_{course_id}
	 *     (only on the first admin adjustment — never overwrite it).
	 *  2. Update access_from to (new_expiry - expire_access_days) so LearnDash
	 *     calculates and displays the correct "expires" date natively.
	 *  3. The filter_course_access_from_time() hook intercepts LearnDash's
	 *     "Since" display and returns the saved original timestamp instead.
	 *  4. Also store in _ldce_admin_expiry_{course_id} so our Students tab
	 *     and the checkout extension stacking logic use the correct base date.
	 */
	public function ajax_adjust_expiry() {
		if ( ! check_ajax_referer( 'cael_adjust_expiry_nonce', 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'Security check failed. Please refresh the page and try again.', 'course-access-extender-for-learndash' ) ) );
			return;
		}

		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'course-access-extender-for-learndash' ) ) );
			return;
		}

		$user_id   = absint( isset( $_POST['user_id'] ) ? $_POST['user_id'] : 0 );              // phpcs:ignore WordPress.Security.NonceVerification
		$course_id = absint( isset( $_POST['course_id'] ) ? $_POST['course_id'] : 0 );             // phpcs:ignore WordPress.Security.NonceVerification
		$new_date  = isset( $_POST['new_expiry'] ) ? sanitize_text_field( wp_unslash( $_POST['new_expiry'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification

		if ( ! $user_id || ! $course_id || ! $new_date ) {
			wp_send_json_error( array( 'message' => __( 'Missing required fields.', 'course-access-extender-for-learndash' ) ) );
			return;
		}

		// B12 (since 1.2.1): LearnDash gives unlimited access on courses without an expiry,
		// so a date set here would never be enforced.
		if ( ! self::course_expiry_days( $course_id ) ) {
			wp_send_json_error( array( 'message' => __( 'This course has no access expiry in LearnDash, so its students have unlimited access. Turn on "Course access expiration" on the course to use expiry dates.', 'course-access-extender-for-learndash' ) ) );
			return;
		}

		// Parse the date as the end of that day in the site timezone.
		// wp_timezone() covers both named zones and manual UTC offsets.
		// createFromFormat() returns false on bad input instead of throwing.
		$dt        = DateTime::createFromFormat( '!Y-m-d H:i:s', $new_date . ' 23:59:59', wp_timezone() );
		$timestamp = ( $dt && $dt->format( 'Y-m-d' ) === $new_date ) ? $dt->getTimestamp() : 0;

		if ( ! $timestamp ) {
			wp_send_json_error( array( 'message' => __( 'Invalid date format.', 'course-access-extender-for-learndash' ) ) );
			return;
		}

		/*
		 * Preserve the original enrollment "Since" date before we touch access_from.
		 * We only save it once — subsequent adjustments don't overwrite it so the
		 * real enrollment date is never lost.
		 */
		$existing_since = get_user_meta( $user_id, self::ENROLLED_SINCE_META_PREFIX . $course_id, true );
		if ( ! $existing_since ) {
			// Since 1.2.2: after a checkout extension access_from has already been moved,
			// so prefer the date saved before the first extension (B4).
			$original_access_from = get_user_meta( $user_id, self::FIRST_ENROLLED_META_PREFIX . $course_id, true );
			if ( ! $original_access_from ) {
				$original_access_from = get_user_meta( $user_id, 'course_' . $course_id . '_access_from', true );
			}
			if ( $original_access_from ) {
				update_user_meta( $user_id, self::ENROLLED_SINCE_META_PREFIX . $course_id, absint( $original_access_from ) );
			}
		}

		// Capture the PREVIOUS effective expiry BEFORE writing anything — used in log message.
		$prev_expiry     = $this->get_user_course_access_expiry( $user_id, $course_id );
		$prev_expiry_str = ( $prev_expiry && PHP_INT_MAX !== $prev_expiry )
			? wp_date( 'M j, Y', absint( $prev_expiry ) )
			: __( 'none', 'course-access-extender-for-learndash' );

		// Store in our override meta (used by Students tab and checkout stacking).
		update_user_meta( $user_id, self::ADMIN_EXPIRY_META_PREFIX . $course_id, $timestamp );

		/*
		 * Update LearnDash's native fields so the user profile "expires" date
		 * updates to match. We must touch access_from because that is what
		 * LearnDash reads to display the expiry (access_from + expire_access_days).
		 * The "Since" date is protected by filter_course_access_from_time() above.
		 */
		$this->write_expiry_to_learndash( $user_id, $course_id, $timestamp );

		$this->flush_cache( $user_id, $course_id );

		// Recalculate for JS row update (real Unix time, same as the stored expiry).
		$now       = time();
		$days_left = (int) ceil( ( $timestamp - $now ) / DAY_IN_SECONDS );
		$is_active = $timestamp > $now;

		$display_date = wp_date( 'M j, Y', $timestamp );
		$input_date   = wp_date( 'Y-m-d', $timestamp );

		// Resolve the real enrollment date for the log message.
		$enrolled_since_meta = get_user_meta( $user_id, self::ENROLLED_SINCE_META_PREFIX . $course_id, true );
		if ( $enrolled_since_meta ) {
			$enrolled_since_str = wp_date( 'M j, Y g:i a', absint( $enrolled_since_meta ) );
		} else {
			$raw_access_from    = get_user_meta( $user_id, 'course_' . $course_id . '_access_from', true );
			$enrolled_since_str = $raw_access_from
				? wp_date( 'M j, Y g:i a', absint( $raw_access_from ) )
				: __( 'unknown', 'course-access-extender-for-learndash' );
		}

		CAEL_Logger::log(
			$user_id,
			0,
			0,
			'admin_adjusted',
			sprintf(
				/* translators: 1: new expiry date, 2: original enrollment date, 3: previous expiry */
				__( 'Admin manually adjusted expiry. Was: %3$s → Now: %1$s. Student originally enrolled: %2$s.', 'course-access-extender-for-learndash' ),
				$display_date,
				$enrolled_since_str,
				$prev_expiry_str
			),
			$course_id
		);

		wp_send_json_success(
			array(
				'message'      => __( 'Expiry date updated successfully.', 'course-access-extender-for-learndash' ),
				'new_expiry'   => $input_date,
				'new_expiry_f' => $display_date,
				'days_left'    => $days_left,
				'is_active'    => $is_active,
			)
		);
	}

	// -------------------------------------------------------------------------
	// Expiry read / write
	// -------------------------------------------------------------------------

	/**
	 * Get the effective access expiry for a user/course.
	 *
	 * Priority:
	 *  1. Admin override  (_ldce_admin_expiry_{course_id})
	 *  2. LearnDash canonical meta (course_{id}_access_from + expire_access_days)
	 *  3. LearnDash activity table
	 *  4. Legacy _sfwd-course_progress meta
	 *
	 * @param int $user_id   User ID.
	 * @param int $course_id Course ID.
	 * @return int|false Expiry timestamp, PHP_INT_MAX for no-expiry, false if not enrolled.
	 */
	public function get_user_course_access_expiry( $user_id, $course_id ) {

		// B3 (since 1.2.1): LearnDash's own rule decides whether the course expires.
		$course_days = self::course_expiry_days( $course_id );

		// 1. Admin override (kept, but not used while the course has no expiry).
		$admin_expiry = get_user_meta( $user_id, self::ADMIN_EXPIRY_META_PREFIX . $course_id, true );
		if ( $admin_expiry ) {
			return $course_days ? absint( $admin_expiry ) : PHP_INT_MAX;
		}

		// 2. LearnDash canonical.
		$access_from = get_user_meta( $user_id, 'course_' . $course_id . '_access_from', true );
		if ( $access_from ) {
			if ( $course_days ) {
				return absint( $access_from ) + ( $course_days * DAY_IN_SECONDS );
			}
			return PHP_INT_MAX;
		}

		// 3. Activity table.
		if ( function_exists( 'learndash_get_user_activity' ) ) {
			$activity = learndash_get_user_activity(
				array(
					'post_id'         => $course_id,
					'user_id'         => $user_id,
					'activity_type'   => 'access',
					'activity_status' => 'IN_PROGRESS',
				)
			);
			if ( ! empty( $activity ) && is_object( $activity ) && ! empty( $activity->activity_expiry ) ) {
				return $course_days ? absint( $activity->activity_expiry ) : PHP_INT_MAX;
			}
		}

		// 4. Legacy _sfwd-course_progress.
		$progress = get_user_meta( $user_id, '_sfwd-course_progress', true );
		if ( is_array( $progress ) && isset( $progress[ $course_id ]['access_from'] ) ) {
			if ( $course_days ) {
				return absint( $progress[ $course_id ]['access_from'] ) + ( $course_days * DAY_IN_SECONDS );
			}
			return PHP_INT_MAX;
		}

		return false;
	}

	/**
	 * Write a new expiry into all LearnDash storage locations.
	 *
	 * Used by BOTH the checkout path and the admin adjustment path.
	 * LearnDash computes displayed expiry as: access_from + expire_access_days.
	 * We reverse-calculate: access_from = new_expiry - expire_access_days.
	 *
	 * @param int $user_id    User ID.
	 * @param int $course_id  Course ID.
	 * @param int $new_expiry Target expiry Unix timestamp.
	 */
	private function write_expiry_to_learndash( $user_id, $course_id, $new_expiry ) {
		// Set flag so our meta update hooks know this write is internal.
		// try/finally guarantees the flag is cleared even if LearnDash throws.
		$this->writing_learndash_expiry = true;
		try {
			$this->do_write_expiry_to_learndash( $user_id, $course_id, $new_expiry );
		} finally {
			$this->writing_learndash_expiry = false;
		}
	}

	/**
	 * Performs the writes for write_expiry_to_learndash().
	 *
	 * @param int $user_id    User ID.
	 * @param int $course_id  Course ID.
	 * @param int $new_expiry Target expiry Unix timestamp.
	 */
	private function do_write_expiry_to_learndash( $user_id, $course_id, $new_expiry ) {
		global $wpdb;

		// B2 (since 1.2.1): no expiry on the course = nothing to write. The old
		// fallback to the global days moved the enrollment date of unlimited students.
		$expire_days = self::course_expiry_days( $course_id );
		if ( ! $expire_days ) {
			return;
		}

		// access_from = new_expiry - expire_access_days.
		$new_access_from = $new_expiry - ( $expire_days * DAY_IN_SECONDS );

		// 1. Primary LD user meta.
		update_user_meta( $user_id, 'course_' . $course_id . '_access_from', $new_access_from );

		// 2. Activity table — resolve table name with fallback.
		// esc_sql() is applied to the table name because it may come from
		// LD_QuizPro::get_activity_table_name() (external code). The value
		// is used via interpolation inside prepare() queries below.
		$ldce_raw_table = null;
		if ( class_exists( 'LD_QuizPro' ) && method_exists( 'LD_QuizPro', 'get_activity_table_name' ) ) {
			$ldce_raw_table = LD_QuizPro::get_activity_table_name();
		}
		if ( ! $ldce_raw_table ) {
			$ldce_raw_table = $wpdb->prefix . 'learndash_user_activity';
		}
		$table = esc_sql( $ldce_raw_table );

		/*
		 * All queries below target the LearnDash activity table.
		 * - NoCaching is suppressed: this data must always be read fresh since
		 *   we are about to write it; serving cached access-expiry data could
		 *   incorrectly block or grant course access.
		 * - $table is esc_sql()-escaped (see above) before interpolation.
		 */
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $ldce_raw_table ) ) === $ldce_raw_table ) {
			$existing = $wpdb->get_row(
				$wpdb->prepare(
					"SELECT * FROM {$table} WHERE user_id = %d AND post_id = %d AND activity_type = 'access'",
					$user_id,
					$course_id
				)
			);

			if ( $existing ) {
				$wpdb->update(
					$table,
					array( 'activity_expiry' => $new_expiry ),
					array(
						'user_id'       => $user_id,
						'post_id'       => $course_id,
						'activity_type' => 'access',
					),
					array( '%d' ),
					array( '%d', '%d', '%s' )
				);
			} else {
				// Insert minimal access row if none exists. LearnDash stores real Unix time.
				$now = time();
				$wpdb->insert(
					$table,
					array(
						'user_id'            => $user_id,
						'post_id'            => $course_id,
						'course_id'          => $course_id,
						'activity_type'      => 'access',
						'activity_status'    => 1,
						'activity_started'   => $now,
						'activity_completed' => 0,
						'activity_expiry'    => $new_expiry,
					),
					array( '%d', '%d', '%d', '%s', '%d', '%d', '%d', '%d' )
				);
			}
		}
		// phpcs:enable

		// 3. Legacy _sfwd-course_progress meta.
		$progress = get_user_meta( $user_id, '_sfwd-course_progress', true );
		$progress = is_array( $progress ) ? $progress : array();
		if ( ! isset( $progress[ $course_id ] ) ) {
			$progress[ $course_id ] = array();
		}
		$progress[ $course_id ]['access_from'] = $new_access_from;
		update_user_meta( $user_id, '_sfwd-course_progress', $progress );

		// Trigger LearnDash enrollment refresh.
		if ( function_exists( 'ld_update_course_access' ) ) {
			ld_update_course_access( $user_id, $course_id, false );
		}

		$this->flush_cache( $user_id, $course_id );
	}

	/**
	 * Ensure the user is enrolled in the course.
	 *
	 * @param int $user_id   User ID.
	 * @param int $course_id Course ID.
	 */
	private function ensure_enrollment( $user_id, $course_id ) {
		if ( ! function_exists( 'ld_update_course_access' ) ) {
			return;
		}
		// Internal write: must not be mistaken for a profile edit by the sync hook.
		$this->writing_learndash_expiry = true;
		try {
			ld_update_course_access( $user_id, $course_id, false );
		} finally {
			$this->writing_learndash_expiry = false;
		}
	}

	/**
	 * Flush LearnDash caches for a user/course.
	 *
	 * @param int $user_id   User ID.
	 * @param int $course_id Course ID.
	 */
	private function flush_cache( $user_id, $course_id ) {
		delete_transient( 'learndash_course_access_' . $user_id . '_' . $course_id );
		delete_transient( 'learndash_user_' . $user_id . '_courses' );
		wp_cache_delete( 'learndash_course_access_' . $user_id . '_' . $course_id, 'learndash' );
		if ( function_exists( 'learndash_clear_user_activity_transients' ) ) {
			learndash_clear_user_activity_transients( $user_id );
		}
	}

	/** Run cron log cleanup. */
	public function cleanup_logs() {
		CAEL_Logger::cleanup();
	}
}
