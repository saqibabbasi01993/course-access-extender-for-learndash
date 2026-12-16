<?php
/**
 * Reports data class.
 *
 * Read-only queries behind the Reports tab and the CSV exports:
 * access status counts, extension sales and monthly trends.
 *
 * Nothing here writes plugin data. The only stored items are short-lived
 * transients (report caches) and one cache-salt option used to expire them.
 *
 * @package SKFreelancers\LearnDashCourseExtension
 * @since   1.2.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class CAEL_Reports
 */
class CAEL_Reports {

	/**
	 * Option holding the cache salt. Changing it expires every report cache.
	 */
	const CACHE_SALT_OPTION = 'cael_reports_cache_salt';

	/**
	 * Transient name prefix for report caches.
	 */
	const CACHE_PREFIX = 'cael_rpt_';

	/**
	 * Report caches live for 5 minutes.
	 */
	const CACHE_TTL = 300;

	/**
	 * Default number of days shown in the date range.
	 */
	const DEFAULT_RANGE_DAYS = 30;

	/**
	 * Order statuses counted as extension sales.
	 */
	const SALE_STATUSES = array( 'completed', 'processing', 'on-hold', 'refunded' );

	/**
	 * Hook cache invalidation.
	 */
	public static function init() {
		// A purchase changed someone's access: expire the caches.
		add_action( 'cael_after_course_access_extended', array( __CLASS__, 'flush_cache' ) );
		// Days were taken back after a refund (since 1.2.1).
		add_action( 'cael_after_course_access_reversed', array( __CLASS__, 'flush_cache' ) );
		// An admin is about to change an expiry: expire the caches first.
		add_action( 'wp_ajax_cael_adjust_expiry', array( __CLASS__, 'flush_cache' ), 1 );
	}

	/**
	 * Expire all report caches by changing the salt.
	 */
	public static function flush_cache() {
		update_option( self::CACHE_SALT_OPTION, (string) microtime( true ), false );
	}

	/**
	 * Build a transient key for a set of arguments.
	 *
	 * @param string $name Report name.
	 * @param array  $args Arguments that change the result.
	 * @return string
	 */
	private static function cache_key( $name, $args ) {
		$salt = (string) get_option( self::CACHE_SALT_OPTION, '0' );
		return self::CACHE_PREFIX . $name . '_' . md5( $salt . wp_json_encode( $args ) );
	}

	// -------------------------------------------------------------------------
	// Dates
	// -------------------------------------------------------------------------

	/**
	 * Turn a YYYY-MM-DD date in the site timezone into a timestamp.
	 *
	 * @param string $date Date string.
	 * @param string $time Time of day (H:i:s).
	 * @return int Timestamp, or 0 when the date is invalid.
	 */
	public static function local_date_to_timestamp( $date, $time ) {
		$date = sanitize_text_field( (string) $date );
		$dt   = DateTime::createFromFormat( '!Y-m-d H:i:s', $date . ' ' . $time, wp_timezone() );
		return ( $dt && $dt->format( 'Y-m-d' ) === $date ) ? $dt->getTimestamp() : 0;
	}

	/**
	 * Resolve a reporting date range from raw input.
	 *
	 * Invalid or missing dates fall back to the last 30 days. If the dates are
	 * reversed they are swapped.
	 *
	 * @param string $from Start date, YYYY-MM-DD.
	 * @param string $to   End date, YYYY-MM-DD.
	 * @return array { from: string, to: string, from_ts: int, to_ts: int }
	 */
	public static function resolve_range( $from, $to ) {
		$today = wp_date( 'Y-m-d' );

		$to_ts = self::local_date_to_timestamp( $to, '23:59:59' );
		if ( ! $to_ts ) {
			$to    = $today;
			$to_ts = self::local_date_to_timestamp( $to, '23:59:59' );
		}

		$from_ts = self::local_date_to_timestamp( $from, '00:00:00' );
		if ( ! $from_ts ) {
			// Calendar maths in the site timezone, so a daylight-saving change
			// inside the range cannot shift the start by a day.
			$start = DateTime::createFromFormat( '!Y-m-d', $to, wp_timezone() );
			$start->modify( '-' . ( self::DEFAULT_RANGE_DAYS - 1 ) . ' days' );
			$from    = $start->format( 'Y-m-d' );
			$from_ts = self::local_date_to_timestamp( $from, '00:00:00' );
		}

		if ( $from_ts > $to_ts ) {
			list( $from, $to ) = array( $to, $from );
			$from_ts           = self::local_date_to_timestamp( $from, '00:00:00' );
			$to_ts             = self::local_date_to_timestamp( $to, '23:59:59' );
		}

		return array(
			'from'    => $from,
			'to'      => $to,
			'from_ts' => $from_ts,
			'to_ts'   => $to_ts,
		);
	}

	// -------------------------------------------------------------------------
	// Access status (who has access right now)
	// -------------------------------------------------------------------------

	/**
	 * Classify one Students row.
	 *
	 * @param array $row Row from CAEL_Students::get_enrolled_students().
	 * @return string 'active', 'expired' or 'no_expiry'.
	 */
	public static function row_status( $row ) {
		if ( empty( $row['expiry'] ) && $row['is_active'] ) {
			return 'no_expiry';
		}
		return $row['is_active'] ? 'active' : 'expired';
	}

	/**
	 * Empty counter set for access figures.
	 *
	 * @return array
	 */
	private static function empty_access_counts() {
		return array(
			'enrolled'    => 0,
			'active'      => 0,
			'no_expiry'   => 0,
			'expired'     => 0,
			'expiring_7'  => 0,
			'expiring_30' => 0,
		);
	}

	/**
	 * Access figures for all students, or one course.
	 *
	 * Reuses the Students tab query, so the numbers always match that tab.
	 *
	 * @param int  $course_id Course ID, 0 for all courses.
	 * @param bool $refresh   Skip the cache.
	 * @return array {
	 *     totals:    array  Counts (enrolled, active, no_expiry, expired, expiring_7, expiring_30).
	 *     by_course: array  course_id => counts + title.
	 *     expiring:  array  Rows expiring within 30 days, soonest first.
	 * }
	 */
	public static function get_access_report( $course_id = 0, $refresh = false ) {
		$course_id = absint( $course_id );
		$key       = self::cache_key( 'access', array( $course_id ) );

		if ( ! $refresh ) {
			$cached = get_transient( $key );
			if ( is_array( $cached ) ) {
				return $cached;
			}
		}

		$result = CAEL_Students::get_enrolled_students(
			array(
				'course_id' => $course_id,
				'status'    => 'all',
				'orderby'   => 'expiry',
				'order'     => 'ASC',
				'per_page'  => PHP_INT_MAX,
				'paged'     => 1,
			)
		);

		$totals    = self::empty_access_counts();
		$by_course = array();
		$expiring  = array();

		foreach ( $result['items'] as $row ) {
			$cid = absint( $row['course_id'] );
			if ( ! isset( $by_course[ $cid ] ) ) {
				$by_course[ $cid ]          = self::empty_access_counts();
				$by_course[ $cid ]['title'] = $row['course_title'];
			}

			$status = self::row_status( $row );

			++$totals['enrolled'];
			++$by_course[ $cid ]['enrolled'];

			if ( 'expired' === $status ) {
				++$totals['expired'];
				++$by_course[ $cid ]['expired'];
				continue;
			}

			++$totals['active'];
			++$by_course[ $cid ]['active'];

			if ( 'no_expiry' === $status ) {
				++$totals['no_expiry'];
				++$by_course[ $cid ]['no_expiry'];
				continue;
			}

			$days_left = (int) $row['days_left'];
			if ( $days_left <= 7 ) {
				++$totals['expiring_7'];
				++$by_course[ $cid ]['expiring_7'];
			}
			if ( $days_left <= 30 ) {
				++$totals['expiring_30'];
				++$by_course[ $cid ]['expiring_30'];
				$expiring[] = $row;
			}
		}

		usort(
			$expiring,
			function ( $a, $b ) {
				return (int) $a['expiry'] <=> (int) $b['expiry'];
			}
		);

		$report = array(
			'totals'    => $totals,
			'by_course' => $by_course,
			'expiring'  => $expiring,
		);

		set_transient( $key, $report, self::CACHE_TTL );

		return $report;
	}

	// -------------------------------------------------------------------------
	// Extension sales
	// -------------------------------------------------------------------------

	/**
	 * Every extension line item from orders the plugin actually processed.
	 *
	 * Only orders flagged _cael_processed (or the pre-1.1.2 _ldce_processed)
	 * count, so these are purchases that really extended access.
	 *
	 * @param int $from_ts   Start timestamp (0 = no lower bound).
	 * @param int $to_ts     End timestamp (0 = now).
	 * @param int $course_id Course ID, 0 for all.
	 * @return array[] One row per extension line item, newest first.
	 */
	public static function get_extension_sales( $from_ts = 0, $to_ts = 0, $course_id = 0 ) {
		$from_ts   = absint( $from_ts );
		$to_ts     = $to_ts ? absint( $to_ts ) : time();
		$course_id = absint( $course_id );

		$orders = wc_get_orders(
			array(
				'limit'        => -1,
				'type'         => 'shop_order',
				'status'       => self::SALE_STATUSES,
				'date_created' => $from_ts . '...' . $to_ts,
				'orderby'      => 'date',
				'order'        => 'DESC',
				'meta_query'   => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Limits the scan to orders this plugin processed.
					'relation' => 'OR',
					array(
						'key'     => '_cael_processed',
						'compare' => 'EXISTS',
					),
					array(
						'key'     => '_ldce_processed',
						'compare' => 'EXISTS',
					),
				),
			)
		);

		$rows = array();

		foreach ( $orders as $order ) {
			if ( ! $order instanceof WC_Order ) {
				continue;
			}

			$paid     = $order->get_date_paid() ? $order->get_date_paid() : $order->get_date_created();
			$order_ts = $paid ? $paid->getTimestamp() : 0;
			$user_id  = absint( $order->get_user_id() );
			$user     = $user_id ? get_userdata( $user_id ) : false;
			$refunds  = self::order_refund_breakdown( $order );

			foreach ( $order->get_items() as $item_id => $item ) {
				if ( ! $item instanceof WC_Order_Item_Product ) {
					continue;
				}

				$product_id = $item->get_product_id();
				if ( ! CAEL_Access_Extender::is_extension_product( $product_id ) ) {
					continue;
				}

				$item_course = CAEL_Access_Extender::get_linked_course_id( $product_id );
				if ( $course_id && $item_course !== $course_id ) {
					continue;
				}

				$qty = max( 1, absint( $item->get_quantity() ) );

				$rows[] = array(
					'order_id'     => $order->get_id(),
					'order_ts'     => $order_ts,
					'order_date'   => $order_ts ? wp_date( 'Y-m-d', $order_ts ) : '',
					'status'       => $order->get_status(),
					'status_label' => wc_get_order_status_name( $order->get_status() ),
					'user_id'      => $user_id,
					'name'         => $user ? $user->display_name : trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() ),
					'email'        => $user ? $user->user_email : $order->get_billing_email(),
					'course_id'    => $item_course,
					'course_title' => $item_course ? get_the_title( $item_course ) : '',
					'product_id'   => $product_id,
					'product_name' => $item->get_name(),
					'qty'          => $qty,
					'days'         => $qty * CAEL_Access_Extender::get_product_access_days( $product_id, $item->get_variation_id() ),
					'revenue'      => self::item_net_revenue( $order, $item_id, $item, $refunds ),
					'currency'     => $order->get_currency(),
					'type'         => self::purchase_type( $order, $item_course, $order_ts ),
				);
			}
		}

		return $rows;
	}

	/**
	 * Refund amounts of one order: refunded per line, and the part of the
	 * order's refunds that is not tied to any line ("Refund" by amount only).
	 *
	 * @since 1.2.2
	 * @param WC_Order $order Order.
	 * @return array { lines: array item_id => { gross, refunded }, gross: float, unallocated: float }
	 */
	private static function order_refund_breakdown( $order ) {
		$lines    = array();
		$gross    = 0.0;
		$itemized = 0.0;

		foreach ( $order->get_items() as $item_id => $item ) {
			$line_gross = (float) $item->get_total() + (float) $item->get_total_tax();
			$refunded   = abs( (float) $order->get_total_refunded_for_item( $item_id ) );

			$taxes = $item->get_taxes();
			if ( ! empty( $taxes['total'] ) && is_array( $taxes['total'] ) ) {
				foreach ( array_keys( $taxes['total'] ) as $tax_id ) {
					$refunded += abs( (float) $order->get_tax_refunded_for_item( $item_id, $tax_id ) );
				}
			}

			$lines[ $item_id ] = array(
				'gross'    => $line_gross,
				'refunded' => $refunded,
			);
			$gross            += $line_gross;
			$itemized         += $refunded;
		}

		return array(
			'lines'       => $lines,
			'gross'       => $gross,
			'unallocated' => max( 0.0, (float) $order->get_total_refunded() - $itemized ),
		);
	}

	/**
	 * Line total plus tax, minus what was refunded on that line.
	 *
	 * Since 1.2.2, refunds made by amount only (not per line) are shared
	 * across the order's lines in proportion to their value, and a fully
	 * refunded order counts as 0.
	 *
	 * @param WC_Order              $order     Order.
	 * @param int                   $item_id   Item ID.
	 * @param WC_Order_Item_Product $item      Item.
	 * @param array|null            $breakdown From order_refund_breakdown() (computed when null).
	 * @return float
	 */
	private static function item_net_revenue( $order, $item_id, $item, $breakdown = null ) {
		if ( 'refunded' === $order->get_status() ) {
			return 0.0;
		}
		if ( null === $breakdown ) {
			$breakdown = self::order_refund_breakdown( $order );
		}

		$gross    = (float) $item->get_total() + (float) $item->get_total_tax();
		$refunded = isset( $breakdown['lines'][ $item_id ] ) ? $breakdown['lines'][ $item_id ]['refunded'] : 0.0;
		if ( $breakdown['unallocated'] > 0 && $breakdown['gross'] > 0 ) {
			$refunded += $breakdown['unallocated'] * ( $gross / $breakdown['gross'] );
		}

		return max( 0.0, round( $gross - $refunded, wc_get_price_decimals() ) );
	}

	/**
	 * Was this purchase a renewal (access still active) or a re-activation?
	 *
	 * Uses the pre-purchase expiry snapshot saved since 1.1.4.
	 *
	 * @param WC_Order $order     Order.
	 * @param int      $course_id Course ID.
	 * @param int      $order_ts  When the order was paid or created.
	 * @return string 'renewal', 'reactivation' or 'unknown'.
	 */
	private static function purchase_type( $order, $course_id, $order_ts ) {
		$key = CAEL_Access_Extender::PRE_PURCHASE_EXPIRY_META_PREFIX . $course_id;
		if ( ! $course_id || ! $order->meta_exists( $key ) ) {
			return 'unknown';
		}

		$before = (string) $order->get_meta( $key, true );
		if ( ! is_numeric( $before ) || 0 === (int) $before ) {
			return 'reactivation';
		}

		return ( (float) $before > (float) $order_ts ) ? 'renewal' : 'reactivation';
	}

	/**
	 * Human label for a purchase type.
	 *
	 * @param string $type Type from purchase_type().
	 * @return string
	 */
	public static function type_label( $type ) {
		$labels = array(
			'renewal'      => __( 'Renewal (before expiry)', 'course-access-extender-for-learndash' ),
			'reactivation' => __( 'New or re-activation', 'course-access-extender-for-learndash' ),
			'unknown'      => __( 'Unknown (before 1.1.4)', 'course-access-extender-for-learndash' ),
		);
		return isset( $labels[ $type ] ) ? $labels[ $type ] : $type;
	}

	/**
	 * Totals for a list of sales rows.
	 *
	 * @param array[] $rows Rows from get_extension_sales().
	 * @return array
	 */
	public static function summarize_sales( $rows ) {
		$orders  = array();
		$summary = array(
			'orders'        => 0,
			'units'         => 0,
			'days'          => 0,
			'revenue'       => 0.0,
			'avg_order'     => 0.0,
			'renewals'      => 0,
			'reactivations' => 0,
			'unknown'       => 0,
			'renewal_rate'  => null,
		);

		foreach ( $rows as $row ) {
			$orders[ $row['order_id'] ] = true;
			$summary['units']          += $row['qty'];
			$summary['days']           += $row['days'];
			$summary['revenue']        += $row['revenue'];

			if ( 'renewal' === $row['type'] ) {
				++$summary['renewals'];
			} elseif ( 'reactivation' === $row['type'] ) {
				++$summary['reactivations'];
			} else {
				++$summary['unknown'];
			}
		}

		$summary['orders']    = count( $orders );
		$summary['avg_order'] = $summary['orders'] ? $summary['revenue'] / $summary['orders'] : 0.0;

		$known = $summary['renewals'] + $summary['reactivations'];
		if ( $known ) {
			$summary['renewal_rate'] = round( ( $summary['renewals'] / $known ) * 100 );
		}

		return $summary;
	}

	/**
	 * Sales totals per course.
	 *
	 * @param array[] $rows Rows from get_extension_sales().
	 * @return array course_id => { orders, units, revenue }.
	 */
	public static function sales_by_course( $rows ) {
		$by_course = array();
		$seen      = array();

		foreach ( $rows as $row ) {
			$cid = absint( $row['course_id'] );
			if ( ! isset( $by_course[ $cid ] ) ) {
				$by_course[ $cid ] = array(
					'orders'  => 0,
					'units'   => 0,
					'revenue' => 0.0,
				);
			}
			if ( ! isset( $seen[ $cid . '_' . $row['order_id'] ] ) ) {
				$seen[ $cid . '_' . $row['order_id'] ] = true;
				++$by_course[ $cid ]['orders'];
			}
			$by_course[ $cid ]['units']   += $row['qty'];
			$by_course[ $cid ]['revenue'] += $row['revenue'];
		}

		return $by_course;
	}

	/**
	 * Report for a date range: sales rows summary plus the per-course split.
	 *
	 * @param array $range     From resolve_range().
	 * @param int   $course_id Course ID, 0 for all.
	 * @param bool  $refresh   Skip the cache.
	 * @return array { summary: array, by_course: array }
	 */
	public static function get_sales_report( $range, $course_id = 0, $refresh = false ) {
		$args = array( $range['from_ts'], $range['to_ts'], absint( $course_id ) );
		$key  = self::cache_key( 'sales', $args );

		if ( ! $refresh ) {
			$cached = get_transient( $key );
			if ( is_array( $cached ) ) {
				return $cached;
			}
		}

		$rows   = self::get_extension_sales( $range['from_ts'], $range['to_ts'], $course_id );
		$report = array(
			'summary'   => self::summarize_sales( $rows ),
			'by_course' => self::sales_by_course( $rows ),
		);

		set_transient( $key, $report, self::CACHE_TTL );

		return $report;
	}

	/**
	 * Extension orders and revenue for each of the last 12 months.
	 *
	 * @param int  $course_id Course ID, 0 for all.
	 * @param bool $refresh   Skip the cache.
	 * @return array[] Oldest month first: { key, label, orders, revenue }.
	 */
	public static function get_monthly_trend( $course_id = 0, $refresh = false ) {
		$key = self::cache_key( 'trend', array( absint( $course_id ), wp_date( 'Y-m' ) ) );

		if ( ! $refresh ) {
			$cached = get_transient( $key );
			if ( is_array( $cached ) ) {
				return $cached;
			}
		}

		$months = array();
		$first  = new DateTime( 'first day of this month', wp_timezone() );
		$first->setTime( 0, 0, 0 );
		$first->modify( '-11 months' );

		$cursor = clone $first;
		for ( $i = 0; $i < 12; $i++ ) {
			$months[ $cursor->format( 'Y-m' ) ] = array(
				'key'     => $cursor->format( 'Y-m' ),
				'label'   => wp_date( 'M Y', $cursor->getTimestamp() ),
				'orders'  => 0,
				'revenue' => 0.0,
			);
			$cursor->modify( '+1 month' );
		}

		$rows = self::get_extension_sales( $first->getTimestamp(), time(), $course_id );
		$seen = array();

		foreach ( $rows as $row ) {
			if ( ! $row['order_ts'] ) {
				continue;
			}
			$month = wp_date( 'Y-m', $row['order_ts'] );
			if ( ! isset( $months[ $month ] ) ) {
				continue;
			}
			if ( ! isset( $seen[ $row['order_id'] ] ) ) {
				$seen[ $row['order_id'] ] = true;
				++$months[ $month ]['orders'];
			}
			$months[ $month ]['revenue'] += $row['revenue'];
		}

		$trend = array_values( $months );
		set_transient( $key, $trend, self::CACHE_TTL );

		return $trend;
	}

	/**
	 * All-time extension totals per student and course, for the Students CSV.
	 *
	 * @return array "{user_id}_{course_id}" => { count, units, revenue, last_ts }.
	 */
	public static function get_extension_stats_by_student() {
		$stats = array();

		foreach ( self::get_extension_sales( 0, time(), 0 ) as $row ) {
			if ( ! $row['user_id'] ) {
				continue;
			}
			$key = $row['user_id'] . '_' . $row['course_id'];
			if ( ! isset( $stats[ $key ] ) ) {
				$stats[ $key ] = array(
					'count'   => 0,
					'units'   => 0,
					'revenue' => 0.0,
					'last_ts' => 0,
				);
			}
			++$stats[ $key ]['count'];
			$stats[ $key ]['units']   += $row['qty'];
			$stats[ $key ]['revenue'] += $row['revenue'];
			$stats[ $key ]['last_ts']  = max( $stats[ $key ]['last_ts'], $row['order_ts'] );
		}

		return $stats;
	}

	/**
	 * Original enrollment date for a student, as the Students tab shows it.
	 *
	 * @param int $user_id   User ID.
	 * @param int $course_id Course ID.
	 * @return int Timestamp or 0.
	 */
	public static function get_enrolled_since( $user_id, $course_id ) {
		return CAEL_Access_Extender::get_enrolled_since( $user_id, $course_id );
	}
}
