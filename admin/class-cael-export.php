<?php
/**
 * CSV exports.
 *
 * Streams CSV downloads through admin-post.php. Every export checks the
 * manage_woocommerce capability and its own nonce, and only reads data.
 *
 * @package SKFreelancers\LearnDashCourseExtension
 * @since   1.2.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class CAEL_Export
 */
class CAEL_Export {

	/** Export action: Students tab list. */
	const ACTION_STUDENTS = 'cael_export_students';

	/** Export action: extension sales in a date range. */
	const ACTION_SALES = 'cael_export_sales';

	/** Export action: per-course summary. */
	const ACTION_COURSES = 'cael_export_courses';

	/** Export action: students expiring in the next 30 days. */
	const ACTION_EXPIRING = 'cael_export_expiring';

	/**
	 * Single instance.
	 *
	 * @var CAEL_Export|null
	 */
	private static $instance = null;

	/**
	 * Get the single instance.
	 *
	 * @return CAEL_Export
	 */
	public static function get_instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Register the admin-post handlers.
	 */
	private function __construct() {
		add_action( 'admin_post_' . self::ACTION_STUDENTS, array( $this, 'export_students' ) );
		add_action( 'admin_post_' . self::ACTION_SALES, array( $this, 'export_sales' ) );
		add_action( 'admin_post_' . self::ACTION_COURSES, array( $this, 'export_courses' ) );
		add_action( 'admin_post_' . self::ACTION_EXPIRING, array( $this, 'export_expiring' ) );
	}

	/**
	 * Build a nonce-protected download URL.
	 *
	 * @param string $action Export action constant.
	 * @param array  $args   Extra query arguments (filters).
	 * @return string
	 */
	public static function url( $action, $args = array() ) {
		$args = array_filter(
			$args,
			function ( $value ) {
				return '' !== $value && null !== $value && 0 !== $value && 'all' !== $value;
			}
		);
		$url  = add_query_arg( array_merge( array( 'action' => $action ), $args ), admin_url( 'admin-post.php' ) );
		return wp_nonce_url( $url, $action );
	}

	/**
	 * Stop unless the current user may export and the nonce is valid.
	 *
	 * @param string $action Export action constant.
	 */
	private function guard( $action ) {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You are not allowed to export this data.', 'course-access-extender-for-learndash' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( $action );
	}

	/**
	 * Read a GET value as plain text.
	 *
	 * @param string $key Query key.
	 * @return string
	 */
	private function get_text( $key ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- The nonce is checked in guard() before any value is used.
		return isset( $_GET[ $key ] ) ? sanitize_text_field( wp_unslash( $_GET[ $key ] ) ) : '';
	}

	/**
	 * Read a GET value as a positive integer.
	 *
	 * @param string $key Query key.
	 * @return int
	 */
	private function get_int( $key ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- The nonce is checked in guard() before any value is used.
		return isset( $_GET[ $key ] ) ? absint( $_GET[ $key ] ) : 0;
	}

	/**
	 * Make a cell safe for spreadsheets.
	 *
	 * Text starting with =, +, -, @, tab or carriage return could run as a
	 * formula in Excel or Sheets, so it gets a leading apostrophe. Numbers
	 * are left alone.
	 *
	 * @param mixed $value Cell value.
	 * @return mixed
	 */
	public static function safe_cell( $value ) {
		if ( is_int( $value ) || is_float( $value ) ) {
			return $value;
		}
		$value = (string) $value;
		if ( '' !== $value && preg_match( '/^[=+\-@\t\r]/', $value ) && ! is_numeric( $value ) ) {
			return "'" . $value;
		}
		return $value;
	}

	/**
	 * Format a money amount for CSV (no currency symbol).
	 *
	 * @param float $amount Amount.
	 * @return string
	 */
	private function money( $amount ) {
		return wc_format_decimal( $amount, wc_get_price_decimals() );
	}

	/**
	 * Send a CSV file and end the request.
	 *
	 * @param string  $name   File name without extension or date.
	 * @param array   $header Column headings.
	 * @param array[] $rows   Rows of cells.
	 */
	private function send( $name, $header, $rows ) {
		$filename = sanitize_file_name( $name . '-' . wp_date( 'Y-m-d' ) . '.csv' );

		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="' . $filename . '"' );
		header( 'X-Content-Type-Options: nosniff' );

		// phpcs:disable WordPress.WP.AlternativeFunctions -- Streaming to php://output; WP_Filesystem does not support output streams.
		$out = fopen( 'php://output', 'w' );
		fwrite( $out, "\xEF\xBB\xBF" ); // UTF-8 byte order mark so Excel reads names correctly.
		fputcsv( $out, array_map( array( __CLASS__, 'safe_cell' ), $header ) );
		foreach ( $rows as $row ) {
			fputcsv( $out, array_map( array( __CLASS__, 'safe_cell' ), $row ) );
		}
		fclose( $out );
		// phpcs:enable

		exit;
	}

	/**
	 * Students tab export: every row that matches the tab's filters.
	 */
	public function export_students() {
		$this->guard( self::ACTION_STUDENTS );

		$status = sanitize_key( $this->get_text( 'ldce_status' ) );
		$order  = 'desc' === strtolower( $this->get_text( 'ldce_order' ) ) ? 'DESC' : 'ASC';

		$result = CAEL_Students::get_enrolled_students(
			array(
				'course_id'     => $this->get_int( 'ldce_course' ),
				'status'        => in_array( $status, array( 'active', 'expired' ), true ) ? $status : 'all',
				'search'        => $this->get_text( 'ldce_search' ),
				'orderby'       => 'expiry' === sanitize_key( $this->get_text( 'ldce_orderby' ) ) ? 'expiry' : 'name',
				'order'         => $order,
				'per_page'      => PHP_INT_MAX,
				'paged'         => 1,
				'expiry_within' => $this->get_int( 'ldce_expiry_within' ),
				'enrolled_from' => $this->get_text( 'ldce_enrolled_from' ),
				'enrolled_to'   => $this->get_text( 'ldce_enrolled_to' ),
			)
		);

		$stats  = CAEL_Reports::get_extension_stats_by_student();
		$labels = array(
			'active'    => __( 'Active', 'course-access-extender-for-learndash' ),
			'expired'   => __( 'Expired', 'course-access-extender-for-learndash' ),
			'no_expiry' => __( 'No expiry', 'course-access-extender-for-learndash' ),
		);

		$rows = array();
		foreach ( $result['items'] as $student ) {
			$key    = $student['user_id'] . '_' . $student['course_id'];
			$since  = CAEL_Reports::get_enrolled_since( $student['user_id'], $student['course_id'] );
			$stat   = isset( $stats[ $key ] ) ? $stats[ $key ] : null;
			$status = CAEL_Reports::row_status( $student );

			$rows[] = array(
				(int) $student['user_id'],
				$student['display_name'],
				$student['email'],
				(int) $student['course_id'],
				$student['course_title'],
				$since ? wp_date( 'Y-m-d', $since ) : '',
				$student['expiry_date'],
				null === $student['days_left'] ? '' : (int) $student['days_left'],
				$labels[ $status ],
				$stat ? (int) $stat['count'] : 0,
				$stat ? (int) $stat['units'] : 0,
				$this->money( $stat ? $stat['revenue'] : 0 ),
				( $stat && $stat['last_ts'] ) ? wp_date( 'Y-m-d', $stat['last_ts'] ) : '',
			);
		}

		$this->send(
			'cael-students',
			array(
				__( 'User ID', 'course-access-extender-for-learndash' ),
				__( 'Name', 'course-access-extender-for-learndash' ),
				__( 'Email', 'course-access-extender-for-learndash' ),
				__( 'Course ID', 'course-access-extender-for-learndash' ),
				__( 'Course', 'course-access-extender-for-learndash' ),
				__( 'Enrolled since', 'course-access-extender-for-learndash' ),
				__( 'Access expiry', 'course-access-extender-for-learndash' ),
				__( 'Days left', 'course-access-extender-for-learndash' ),
				__( 'Status', 'course-access-extender-for-learndash' ),
				__( 'Extensions bought', 'course-access-extender-for-learndash' ),
				__( 'Extension units', 'course-access-extender-for-learndash' ),
				/* translators: %s: store currency code, e.g. USD */
				sprintf( __( 'Extension revenue (%s)', 'course-access-extender-for-learndash' ), get_woocommerce_currency() ),
				__( 'Last extension', 'course-access-extender-for-learndash' ),
			),
			$rows
		);
	}

	/**
	 * Reports tab export: extension sales in the chosen date range.
	 */
	public function export_sales() {
		$this->guard( self::ACTION_SALES );

		$range = CAEL_Reports::resolve_range( $this->get_text( 'from' ), $this->get_text( 'to' ) );
		$sales = CAEL_Reports::get_extension_sales( $range['from_ts'], $range['to_ts'], $this->get_int( 'course' ) );

		$rows = array();
		foreach ( $sales as $sale ) {
			$rows[] = array(
				$sale['order_date'],
				(int) $sale['order_id'],
				$sale['status_label'],
				(int) $sale['user_id'],
				$sale['name'],
				$sale['email'],
				(int) $sale['course_id'],
				$sale['course_title'],
				$sale['product_name'],
				(int) $sale['qty'],
				(int) $sale['days'],
				$this->money( $sale['revenue'] ),
				$sale['currency'],
				CAEL_Reports::type_label( $sale['type'] ),
			);
		}

		$this->send(
			'cael-extension-sales-' . $range['from'] . '-to-' . $range['to'],
			array(
				__( 'Date', 'course-access-extender-for-learndash' ),
				__( 'Order', 'course-access-extender-for-learndash' ),
				__( 'Order status', 'course-access-extender-for-learndash' ),
				__( 'User ID', 'course-access-extender-for-learndash' ),
				__( 'Name', 'course-access-extender-for-learndash' ),
				__( 'Email', 'course-access-extender-for-learndash' ),
				__( 'Course ID', 'course-access-extender-for-learndash' ),
				__( 'Course', 'course-access-extender-for-learndash' ),
				__( 'Product', 'course-access-extender-for-learndash' ),
				__( 'Quantity', 'course-access-extender-for-learndash' ),
				__( 'Days (current product setting)', 'course-access-extender-for-learndash' ),
				__( 'Revenue after refunds', 'course-access-extender-for-learndash' ),
				__( 'Currency', 'course-access-extender-for-learndash' ),
				__( 'Type', 'course-access-extender-for-learndash' ),
			),
			$rows
		);
	}

	/**
	 * Reports tab export: one row per course.
	 */
	public function export_courses() {
		$this->guard( self::ACTION_COURSES );

		$course_id = $this->get_int( 'course' );
		$range     = CAEL_Reports::resolve_range( $this->get_text( 'from' ), $this->get_text( 'to' ) );
		$access    = CAEL_Reports::get_access_report( $course_id, true );
		$sales     = CAEL_Reports::sales_by_course( CAEL_Reports::get_extension_sales( $range['from_ts'], $range['to_ts'], $course_id ) );

		$rows = array();
		foreach ( CAEL_Reports_Page::course_rows( $course_id, $access['by_course'], $sales ) as $cid => $row ) {
			$rows[] = array(
				(int) $cid,
				$row['title'],
				(int) $row['enrolled'],
				(int) $row['active'],
				(int) $row['expired'],
				(int) $row['expiring_30'],
				(int) $row['orders'],
				(int) $row['units'],
				$this->money( $row['revenue'] ),
			);
		}

		$this->send(
			'cael-courses-' . $range['from'] . '-to-' . $range['to'],
			array(
				__( 'Course ID', 'course-access-extender-for-learndash' ),
				__( 'Course', 'course-access-extender-for-learndash' ),
				__( 'Enrolled', 'course-access-extender-for-learndash' ),
				__( 'Active', 'course-access-extender-for-learndash' ),
				__( 'Expired', 'course-access-extender-for-learndash' ),
				__( 'Expiring in 30 days', 'course-access-extender-for-learndash' ),
				__( 'Extension orders (period)', 'course-access-extender-for-learndash' ),
				__( 'Extension units (period)', 'course-access-extender-for-learndash' ),
				/* translators: %s: store currency code, e.g. USD */
				sprintf( __( 'Extension revenue (period, %s)', 'course-access-extender-for-learndash' ), get_woocommerce_currency() ),
			),
			$rows
		);
	}

	/**
	 * Reports tab export: students expiring in the next 30 days.
	 */
	public function export_expiring() {
		$this->guard( self::ACTION_EXPIRING );

		$access = CAEL_Reports::get_access_report( $this->get_int( 'course' ), true );

		$rows = array();
		foreach ( $access['expiring'] as $student ) {
			$rows[] = array(
				(int) $student['user_id'],
				$student['display_name'],
				$student['email'],
				(int) $student['course_id'],
				$student['course_title'],
				$student['expiry_date'],
				(int) $student['days_left'],
			);
		}

		$this->send(
			'cael-expiring-30-days',
			array(
				__( 'User ID', 'course-access-extender-for-learndash' ),
				__( 'Name', 'course-access-extender-for-learndash' ),
				__( 'Email', 'course-access-extender-for-learndash' ),
				__( 'Course ID', 'course-access-extender-for-learndash' ),
				__( 'Course', 'course-access-extender-for-learndash' ),
				__( 'Access expiry', 'course-access-extender-for-learndash' ),
				__( 'Days left', 'course-access-extender-for-learndash' ),
			),
			$rows
		);
	}
}
