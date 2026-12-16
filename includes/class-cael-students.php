<?php
/**
 * Students Data Class
 *
 * Provides methods to query LearnDash enrolled students,
 * their access expiry dates, and their WooCommerce purchase history.
 *
 * @package SKFreelancers\LearnDashCourseExtension
 * @since   1.1.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class CAEL_Students
 */
class CAEL_Students {

	/**
	 * Get a paginated list of students enrolled in a LearnDash course,
	 * along with their access expiry and status.
	 *
	 * @param array $args {
	 *     Optional. Query arguments.
	 *
	 *     @type int    $course_id  Filter by course ID (0 = all courses).
	 *     @type string $search     Search by name or email.
	 *     @type string $status     'active', 'expired', 'all'. Default 'all'.
	 *     @type string $orderby    'name', 'expiry'. Default 'name'.
	 *     @type string $order      'ASC' or 'DESC'. Default 'ASC'.
	 *     @type int    $per_page   Default 20.
	 *     @type int    $paged      Default 1.
	 * }
	 * @return array { items: array, total: int }
	 */
	public static function get_enrolled_students( $args = array() ) {
		$args = wp_parse_args(
			$args,
			array(
				'course_id'     => 0,
				'search'        => '',
				'status'        => 'all',
				'orderby'       => 'name',
				'order'         => 'ASC',
				'per_page'      => 20,
				'paged'         => 1,
				'expiry_within' => 0,    // int: show only students expiring within N days.
				'enrolled_from' => '',   // YYYY-MM-DD: filter by enrollment date start.
				'enrolled_to'   => '',   // YYYY-MM-DD: filter by enrollment date end.
			)
		);

		// Gather all LearnDash courses to query.
		if ( $args['course_id'] ) {
			$course_ids = array( absint( $args['course_id'] ) );
		} else {
			$courses    = get_posts(
				array(
					'post_type'      => 'sfwd-courses',
					'post_status'    => 'publish',
					'posts_per_page' => -1,
					'fields'         => 'ids',
				)
			);
			$course_ids = array_map( 'absint', $courses );
		}

		if ( empty( $course_ids ) ) {
			return array(
				'items' => array(),
				'total' => 0,
			);
		}

		// Real Unix time: expiry timestamps are stored in UTC.
		$now      = time();
		$extender = CAEL_Access_Extender::get_instance();
		$rows     = array();
		$seen     = array(); // user_id+course_id combo to avoid duplicates.

		foreach ( $course_ids as $course_id ) {
			// LearnDash helper returns user IDs enrolled via access_from meta.
			$users = function_exists( 'learndash_get_course_users_access_from_meta' )
				? learndash_get_course_users_access_from_meta( $course_id )
				: array();

			if ( empty( $users ) || ! is_array( $users ) ) {
				// Fallback: query user meta directly.
				$users = self::get_course_users_fallback( $course_id );
			}

			if ( empty( $users ) ) {
				continue;
			}

			// B11 (since 1.2.1): load these users and all their meta in a few
			// queries instead of several queries per student.
			cache_users( array_map( 'absint', $users ) );

			foreach ( $users as $user_id ) {
				$user_id = absint( $user_id );
				$key     = $user_id . '_' . $course_id;

				if ( isset( $seen[ $key ] ) ) {
					continue;
				}
				$seen[ $key ] = true;

				$user = get_userdata( $user_id );
				if ( ! $user ) {
					continue;
				}

				// Search filter.
				if ( $args['search'] ) {
					$search = strtolower( $args['search'] );
					if (
						false === strpos( strtolower( $user->display_name ), $search ) &&
						false === strpos( strtolower( $user->user_email ), $search )
					) {
						continue;
					}
				}

				$expiry = $extender->get_user_course_access_expiry( $user_id, $course_id );

				// PHP_INT_MAX means enrolled but course has no expiry setting — treat as active.
				$no_expiry_set = ( PHP_INT_MAX === $expiry );

				// Status filter.
				if ( 'active' === $args['status'] && ! $no_expiry_set && ( ! $expiry || $expiry <= $now ) ) {
					continue;
				}
				if ( 'expired' === $args['status'] && ( $no_expiry_set || ( $expiry && $expiry > $now ) ) ) {
					continue;
				}

				// Expiry-within filter: only show students whose access expires within N days.
				if ( $args['expiry_within'] && ! $no_expiry_set ) {
					$cutoff = $now + ( absint( $args['expiry_within'] ) * DAY_IN_SECONDS );
					if ( ! $expiry || $expiry <= $now || $expiry > $cutoff ) {
						continue;
					}
				}

				// Enrollment date range filter.
				$enrolled_ts = CAEL_Access_Extender::get_enrolled_since( $user_id, $course_id );

				// Date filters are in the site timezone, like the dates shown in the table.
				$from_ts = $args['enrolled_from'] ? self::local_date_to_timestamp( $args['enrolled_from'], '00:00:00' ) : 0;
				$to_ts   = $args['enrolled_to'] ? self::local_date_to_timestamp( $args['enrolled_to'], '23:59:59' ) : 0;
				if ( $from_ts && ( ! $enrolled_ts || $enrolled_ts < $from_ts ) ) {
					continue;
				}
				if ( $to_ts && ( ! $enrolled_ts || $enrolled_ts > $to_ts ) ) {
					continue;
				}

				$days_left = ( $expiry && ! $no_expiry_set ) ? (int) ceil( ( $expiry - $now ) / DAY_IN_SECONDS ) : null;

				$rows[] = array(
					'user_id'      => $user_id,
					'course_id'    => $course_id,
					'display_name' => $user->display_name,
					'email'        => $user->user_email,
					'expiry'       => $no_expiry_set ? 0 : $expiry,
					'expiry_date'  => ( $expiry && ! $no_expiry_set ) ? wp_date( 'Y-m-d', $expiry ) : '',
					'expiry_f'     => $no_expiry_set ? __( 'No expiry', 'course-access-extender-for-learndash' ) : ( $expiry ? wp_date( 'M j, Y', $expiry ) : __( 'No expiry', 'course-access-extender-for-learndash' ) ),
					'days_left'    => $days_left,
					'is_active'    => $no_expiry_set || ( $expiry && $expiry > $now ),
					'course_title' => get_the_title( $course_id ),
				);
			}
		}

		// Sort.
		usort(
			$rows,
			function ( $a, $b ) use ( $args ) {
				$dir = 'ASC' === strtoupper( $args['order'] ) ? 1 : -1;
				if ( 'expiry' === $args['orderby'] ) {
					return $dir * ( (int) $a['expiry'] <=> (int) $b['expiry'] );
				}
				return $dir * strcasecmp( $a['display_name'], $b['display_name'] );
			}
		);

		$total  = count( $rows );
		$offset = ( absint( $args['paged'] ) - 1 ) * absint( $args['per_page'] );
		$items  = array_slice( $rows, $offset, absint( $args['per_page'] ) );

		return array(
			'items' => $items,
			'total' => $total,
		);
	}

	/**
	 * Convert a YYYY-MM-DD date in the site timezone to a Unix timestamp.
	 *
	 * @since 1.1.6
	 * @param string $date Date string.
	 * @param string $time Time of day (H:i:s).
	 * @return int Timestamp, or 0 if the date is invalid.
	 */
	private static function local_date_to_timestamp( $date, $time ) {
		$date = sanitize_text_field( $date );
		$dt   = DateTime::createFromFormat( '!Y-m-d H:i:s', $date . ' ' . $time, wp_timezone() );
		return ( $dt && $dt->format( 'Y-m-d' ) === $date ) ? $dt->getTimestamp() : 0;
	}

	/**
	 * Fallback: find users enrolled in a course via user meta query.
	 *
	 * @param int $course_id Course ID.
	 * @return int[] Array of user IDs.
	 */
	private static function get_course_users_fallback( $course_id ) {
		$users = get_users(
			array(
				'meta_key' => 'course_' . $course_id . '_access_from', // phpcs:ignore WordPress.DB.SlowDBQuery
				'fields'   => 'ID',
				'number'   => -1,
			)
		);

		if ( empty( $users ) ) {
			// Broader fallback using _sfwd-course_progress.
			global $wpdb;
			// The progress array is serialized with integer course IDs as keys
			// (e.g. i:123;a:...), so match that pattern rather than a quoted string.
			$users = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare(
					"SELECT DISTINCT user_id FROM {$wpdb->usermeta} WHERE meta_key = %s AND meta_value LIKE %s",
					'_sfwd-course_progress',
					'%' . $wpdb->esc_like( 'i:' . absint( $course_id ) . ';a:' ) . '%'
				)
			);
		}

		return array_map( 'absint', $users );
	}

	/**
	 * Get a student's WooCommerce order history for course-related products.
	 *
	 * Includes:
	 *  - Products flagged as Course Extension (_ldce_is_course_extension)
	 *  - Products linked to the course via LearnDash's own WooCommerce meta
	 *    (supports both the legacy integration and the official LD WC add-on)
	 *
	 * @param int $user_id   User ID.
	 * @param int $course_id Course ID (0 = all extension orders).
	 * @return array Array of order data arrays.
	 */
	public static function get_student_purchase_history( $user_id, $course_id = 0 ) {
		$orders = wc_get_orders(
			array(
				'customer_id' => absint( $user_id ),
				'status'      => array( 'completed', 'processing', 'on-hold', 'refunded', 'pending' ),
				'limit'       => -1,
				'orderby'     => 'date',
				'order'       => 'DESC',
			)
		);

		$history = array();

		foreach ( $orders as $order ) {
			foreach ( $order->get_items() as $item ) {
				$product_id = $item->get_product_id();

				// Is this product a Course Extension (our plugin's flag)?
				$is_extension     = CAEL_Access_Extender::is_extension_product( $product_id );
				$linked_course_id = CAEL_Access_Extender::get_linked_course_id( $product_id );

				// Detect the LearnDash courses linked to this product.
				// LD stores this differently across versions — check all known meta keys.
				$ld_course_ids = self::get_product_linked_course_ids( $product_id );

				$relevant = false;

				if ( $course_id ) {
					// Show if: product is our extension linked to this course,
					// OR product is a course product linked to it via LearnDash.
					if ( $is_extension && $linked_course_id === $course_id ) {
						$relevant = true;
					} elseif ( in_array( $course_id, $ld_course_ids, true ) ) {
						$relevant = true;
					}
				} else {
					// No course filter — show all extension products and all LD-linked products.
					$relevant = $is_extension || ! empty( $ld_course_ids );
				}

				if ( ! $relevant ) {
					continue;
				}

				$history[] = array(
					'order_id'     => $order->get_id(),
					'order_url'    => $order->get_edit_order_url(), // Works with and without HPOS.
					'date'         => $order->get_date_created() ? $order->get_date_created()->date( 'M j, Y' ) : '—',
					'date_raw'     => $order->get_date_created() ? $order->get_date_created()->getTimestamp() : 0,
					'product_name' => $item->get_name(),
					'product_id'   => $product_id,
					'qty'          => $item->get_quantity(),
					// This row is one line item, so show that item's total (incl. tax), not the whole order.
					'total'        => wc_price( (float) $item->get_total() + (float) $item->get_total_tax(), array( 'currency' => $order->get_currency() ) ),
					'status'       => $order->get_status(),
					'status_label' => wc_get_order_status_name( $order->get_status() ),
					'is_extension' => $is_extension,
				);
			}
		}

		return $history;
	}

	/**
	 * Resolve which LearnDash courses are linked to a WooCommerce product.
	 *
	 * LearnDash has changed this meta key across versions and add-ons, and
	 * the official WooCommerce integration stores _related_course as an
	 * array of course IDs. B1 (since 1.2.1): every value is read as a list,
	 * so an array is no longer turned into course ID 1.
	 *
	 * @since 1.2.1 Replaces get_product_linked_course_id().
	 * @param int $product_id WooCommerce product ID.
	 * @return int[] Course IDs (may be empty).
	 */
	private static function get_product_linked_course_ids( $product_id ) {
		$ids  = array();
		$keys = array(
			'_related_course',           // LearnDash WooCommerce integration (array of IDs).
			'_learndash_course_id',      // LearnDash legacy single key.
			'_ld_woocommerce_course_id', // LearnDash 4.x WC integration.
			'wdm_course_id',             // WisdmLabs / LD WC add-on.
		);

		foreach ( $keys as $key ) {
			foreach ( (array) get_post_meta( $product_id, $key, false ) as $value ) {
				foreach ( (array) maybe_unserialize( $value ) as $course_id ) {
					if ( is_scalar( $course_id ) && absint( $course_id ) ) {
						$ids[ absint( $course_id ) ] = absint( $course_id );
					}
				}
			}
		}

		return array_values( $ids );
	}

	/**
	 * Get all published LearnDash courses as an associative array for dropdowns.
	 *
	 * @return array { course_id => title }
	 */
	public static function get_courses_list() {
		$courses = get_posts(
			array(
				'post_type'      => 'sfwd-courses',
				'post_status'    => 'publish',
				'posts_per_page' => -1,
				'orderby'        => 'title',
				'order'          => 'ASC',
			)
		);

		$list = array();
		foreach ( $courses as $course ) {
			$list[ $course->ID ] = $course->post_title;
		}

		return $list;
	}
}
