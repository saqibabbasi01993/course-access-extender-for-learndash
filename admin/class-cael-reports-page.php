<?php
/**
 * Reports tab screen.
 *
 * Renders the Reports tab: access cards, sales cards, a 12-month trend,
 * a per-course table and the students expiring soon. Read-only.
 *
 * @package SKFreelancers\LearnDashCourseExtension
 * @since   1.2.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class CAEL_Reports_Page
 */
class CAEL_Reports_Page {

	/**
	 * Rows shown in the "Expiring soon" table (the CSV has all of them).
	 */
	const EXPIRING_LIMIT = 25;

	/**
	 * Merge access counts and sales into one row per course.
	 *
	 * Every published course is listed (or only the filtered one), even with
	 * no students, so the table always shows the full catalogue.
	 *
	 * @param int   $course_id Course filter, 0 for all.
	 * @param array $access    By-course access counts from CAEL_Reports::get_access_report().
	 * @param array $sales     By-course sales from CAEL_Reports::sales_by_course().
	 * @return array course_id => row.
	 */
	public static function course_rows( $course_id, $access, $sales ) {
		$titles = $course_id ? array( $course_id => get_the_title( $course_id ) ) : CAEL_Students::get_courses_list();

		// Courses that have data but are not published any more.
		foreach ( array_keys( $access + $sales ) as $cid ) {
			if ( $cid && ! isset( $titles[ $cid ] ) && ( ! $course_id || $cid === $course_id ) ) {
				$titles[ $cid ] = get_the_title( $cid );
			}
		}

		$rows = array();
		foreach ( $titles as $cid => $title ) {
			$a = isset( $access[ $cid ] ) ? $access[ $cid ] : array();
			$s = isset( $sales[ $cid ] ) ? $sales[ $cid ] : array();

			$rows[ $cid ] = array(
				'title'       => $title ? $title : '#' . $cid,
				'enrolled'    => isset( $a['enrolled'] ) ? $a['enrolled'] : 0,
				'active'      => isset( $a['active'] ) ? $a['active'] : 0,
				'expired'     => isset( $a['expired'] ) ? $a['expired'] : 0,
				'expiring_30' => isset( $a['expiring_30'] ) ? $a['expiring_30'] : 0,
				'orders'      => isset( $s['orders'] ) ? $s['orders'] : 0,
				'units'       => isset( $s['units'] ) ? $s['units'] : 0,
				'revenue'     => isset( $s['revenue'] ) ? $s['revenue'] : 0.0,
			);
		}

		return $rows;
	}

	/**
	 * Print one summary card.
	 *
	 * @param string $label Card label.
	 * @param string $value Already-formatted value (may contain price HTML).
	 * @param string $note  Small text under the value.
	 * @param string $tone  Optional tone class suffix: good, warn, bad.
	 */
	private static function card( $label, $value, $note = '', $tone = '' ) {
		printf(
			'<div class="cael-card%1$s"><div class="cael-card__label">%2$s</div><div class="cael-card__value">%3$s</div>%4$s</div>',
			$tone ? ' cael-card--' . esc_attr( $tone ) : '',
			esc_html( $label ),
			wp_kses_post( $value ),
			$note ? '<div class="cael-card__note">' . esc_html( $note ) . '</div>' : ''
		);
	}

	/**
	 * Render the Reports tab.
	 */
	public static function render() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only report filters.
		$course_id = isset( $_GET['report_course'] ) ? absint( $_GET['report_course'] ) : 0;
		$from      = isset( $_GET['report_from'] ) ? sanitize_text_field( wp_unslash( $_GET['report_from'] ) ) : '';
		$to        = isset( $_GET['report_to'] ) ? sanitize_text_field( wp_unslash( $_GET['report_to'] ) ) : '';
		$refresh   = ! empty( $_GET['report_refresh'] );
		// phpcs:enable

		$range   = CAEL_Reports::resolve_range( $from, $to );
		$courses = CAEL_Students::get_courses_list();
		$access  = CAEL_Reports::get_access_report( $course_id, $refresh );
		$sales   = CAEL_Reports::get_sales_report( $range, $course_id, $refresh );
		$trend   = CAEL_Reports::get_monthly_trend( $course_id, $refresh );

		$totals   = $access['totals'];
		$summary  = $sales['summary'];
		$base_url = admin_url( 'admin.php?page=cael-settings&tab=reports' );
		$filters  = array(
			'report_course' => $course_id,
			'report_from'   => $range['from'],
			'report_to'     => $range['to'],
		);
		$export   = array(
			'course' => $course_id,
			'from'   => $range['from'],
			'to'     => $range['to'],
		);
		?>
		<div class="ldce-students-header">
			<h2><?php esc_html_e( 'Reports', 'course-access-extender-for-learndash' ); ?></h2>
			<p class="description"><?php esc_html_e( 'Who has access now, what extensions have sold, and who is about to expire. Sales count only orders this plugin applied, after refunds.', 'course-access-extender-for-learndash' ); ?></p>
		</div>

		<form method="get" class="ldce-filters">
			<input type="hidden" name="page" value="cael-settings">
			<input type="hidden" name="tab" value="reports">
			<div class="ldce-filter-row">
				<select name="report_course">
					<option value="0"><?php esc_html_e( 'All Courses', 'course-access-extender-for-learndash' ); ?></option>
					<?php foreach ( $courses as $cid => $ctitle ) : ?>
						<option value="<?php echo esc_attr( $cid ); ?>" <?php selected( $course_id, $cid ); ?>><?php echo esc_html( $ctitle ); ?></option>
					<?php endforeach; ?>
				</select>
				<span class="ldce-filter-sep"><?php esc_html_e( 'Sales from', 'course-access-extender-for-learndash' ); ?></span>
				<input type="date" name="report_from" value="<?php echo esc_attr( $range['from'] ); ?>" class="ldce-date-filter">
				<span class="ldce-filter-sep"><?php esc_html_e( 'to', 'course-access-extender-for-learndash' ); ?></span>
				<input type="date" name="report_to" value="<?php echo esc_attr( $range['to'] ); ?>" class="ldce-date-filter">
				<?php submit_button( __( 'Apply', 'course-access-extender-for-learndash' ), 'secondary', '', false ); ?>
				<a class="button" href="<?php echo esc_url( add_query_arg( array_merge( $filters, array( 'report_refresh' => 1 ) ), $base_url ) ); ?>"><?php esc_html_e( 'Refresh numbers', 'course-access-extender-for-learndash' ); ?></a>
			</div>
		</form>

		<h3 class="cael-report-heading"><?php esc_html_e( 'Access right now', 'course-access-extender-for-learndash' ); ?></h3>
		<div class="cael-cards">
			<?php
			self::card( __( 'Enrolled', 'course-access-extender-for-learndash' ), number_format_i18n( $totals['enrolled'] ), __( 'Student and course pairs', 'course-access-extender-for-learndash' ) );
			self::card(
				__( 'Active', 'course-access-extender-for-learndash' ),
				number_format_i18n( $totals['active'] ),
				/* translators: %s: number of students with no expiry */
				sprintf( __( 'Includes %s with no expiry', 'course-access-extender-for-learndash' ), number_format_i18n( $totals['no_expiry'] ) ),
				'good'
			);
			self::card( __( 'Expired', 'course-access-extender-for-learndash' ), number_format_i18n( $totals['expired'] ), __( 'Possible re-activations', 'course-access-extender-for-learndash' ), 'bad' );
			self::card( __( 'Expiring in 7 days', 'course-access-extender-for-learndash' ), number_format_i18n( $totals['expiring_7'] ), '', 'warn' );
			self::card( __( 'Expiring in 30 days', 'course-access-extender-for-learndash' ), number_format_i18n( $totals['expiring_30'] ), __( 'Your renewal pipeline', 'course-access-extender-for-learndash' ), 'warn' );
			?>
		</div>

		<h3 class="cael-report-heading">
			<?php
			printf(
				/* translators: 1: start date, 2: end date */
				esc_html__( 'Extension sales, %1$s to %2$s', 'course-access-extender-for-learndash' ),
				esc_html( wp_date( 'M j, Y', $range['from_ts'] ) ),
				esc_html( wp_date( 'M j, Y', $range['to_ts'] ) )
			);
			?>
		</h3>
		<div class="cael-cards">
			<?php
			self::card( __( 'Orders', 'course-access-extender-for-learndash' ), number_format_i18n( $summary['orders'] ) );
			self::card(
				__( 'Units', 'course-access-extender-for-learndash' ),
				number_format_i18n( $summary['units'] ),
				/* translators: %s: number of days */
				sprintf( __( '%s days of access', 'course-access-extender-for-learndash' ), number_format_i18n( $summary['days'] ) )
			);
			self::card( __( 'Revenue', 'course-access-extender-for-learndash' ), wc_price( $summary['revenue'] ), __( 'After refunds, incl. tax', 'course-access-extender-for-learndash' ), 'good' );
			self::card( __( 'Average order', 'course-access-extender-for-learndash' ), wc_price( $summary['avg_order'] ) );
			self::card(
				__( 'Renewals before expiry', 'course-access-extender-for-learndash' ),
				null === $summary['renewal_rate'] ? '&mdash;' : esc_html( $summary['renewal_rate'] . '%' ),
				sprintf(
					/* translators: 1: renewals, 2: new or re-activations, 3: unknown */
					__( '%1$s renewals, %2$s new or re-activations, %3$s unknown', 'course-access-extender-for-learndash' ),
					number_format_i18n( $summary['renewals'] ),
					number_format_i18n( $summary['reactivations'] ),
					number_format_i18n( $summary['unknown'] )
				)
			);
			?>
		</div>
		<p>
			<a class="button" href="<?php echo esc_url( CAEL_Export::url( CAEL_Export::ACTION_SALES, $export ) ); ?>"><?php esc_html_e( 'Export sales CSV', 'course-access-extender-for-learndash' ); ?></a>
		</p>

		<h3 class="cael-report-heading"><?php esc_html_e( 'Last 12 months', 'course-access-extender-for-learndash' ); ?></h3>
		<?php self::render_trend( $trend ); ?>

		<h3 class="cael-report-heading"><?php esc_html_e( 'By course', 'course-access-extender-for-learndash' ); ?></h3>
		<?php self::render_courses( self::course_rows( $course_id, $access['by_course'], $sales['by_course'] ) ); ?>
		<p>
			<a class="button" href="<?php echo esc_url( CAEL_Export::url( CAEL_Export::ACTION_COURSES, $export ) ); ?>"><?php esc_html_e( 'Export course summary CSV', 'course-access-extender-for-learndash' ); ?></a>
		</p>

		<h3 class="cael-report-heading"><?php esc_html_e( 'Expiring in the next 30 days', 'course-access-extender-for-learndash' ); ?></h3>
		<?php self::render_expiring( $access['expiring'] ); ?>
		<p>
			<a class="button" href="<?php echo esc_url( CAEL_Export::url( CAEL_Export::ACTION_EXPIRING, array( 'course' => $course_id ) ) ); ?>"><?php esc_html_e( 'Export expiring CSV', 'course-access-extender-for-learndash' ); ?></a>
		</p>
		<?php
	}

	/**
	 * Monthly bars: orders and revenue.
	 *
	 * @param array[] $trend Months from CAEL_Reports::get_monthly_trend().
	 */
	private static function render_trend( $trend ) {
		$max = 0.0;
		foreach ( $trend as $month ) {
			$max = max( $max, (float) $month['revenue'] );
		}

		if ( $max <= 0 ) {
			echo '<div class="ldce-empty-state"><p>' . esc_html__( 'No extension sales in the last 12 months.', 'course-access-extender-for-learndash' ) . '</p></div>';
			return;
		}
		?>
		<div class="cael-trend" role="img" aria-label="<?php esc_attr_e( 'Extension revenue per month for the last 12 months', 'course-access-extender-for-learndash' ); ?>">
			<?php foreach ( $trend as $month ) : ?>
				<?php
				$height = (int) round( ( (float) $month['revenue'] / $max ) * 100 );
				$title  = sprintf(
					/* translators: 1: month, 2: orders, 3: revenue */
					__( '%1$s: %2$s orders, %3$s', 'course-access-extender-for-learndash' ),
					$month['label'],
					number_format_i18n( $month['orders'] ),
					wp_strip_all_tags( wc_price( $month['revenue'] ) )
				);
				?>
				<div class="cael-trend__col" title="<?php echo esc_attr( $title ); ?>">
					<div class="cael-trend__value"><?php echo esc_html( wp_strip_all_tags( wc_price( $month['revenue'] ) ) ); ?></div>
					<div class="cael-trend__track"><div class="cael-trend__bar" style="height: <?php echo esc_attr( max( $height, $month['revenue'] > 0 ? 2 : 0 ) ); ?>%;"></div></div>
					<div class="cael-trend__label"><?php echo esc_html( $month['label'] ); ?></div>
					<div class="cael-trend__orders">
						<?php
						/* translators: %s: number of orders */
						echo esc_html( sprintf( _n( '%s order', '%s orders', $month['orders'], 'course-access-extender-for-learndash' ), number_format_i18n( $month['orders'] ) ) );
						?>
					</div>
				</div>
			<?php endforeach; ?>
		</div>
		<?php
	}

	/**
	 * Per-course table.
	 *
	 * @param array $rows From course_rows().
	 */
	private static function render_courses( $rows ) {
		if ( empty( $rows ) ) {
			echo '<div class="ldce-empty-state"><p>' . esc_html__( 'No courses found.', 'course-access-extender-for-learndash' ) . '</p></div>';
			return;
		}
		?>
		<table class="widefat striped cael-report-table">
			<thead>
				<tr>
					<th><?php esc_html_e( 'Course', 'course-access-extender-for-learndash' ); ?></th>
					<th class="num"><?php esc_html_e( 'Enrolled', 'course-access-extender-for-learndash' ); ?></th>
					<th class="num"><?php esc_html_e( 'Active', 'course-access-extender-for-learndash' ); ?></th>
					<th class="num"><?php esc_html_e( 'Expired', 'course-access-extender-for-learndash' ); ?></th>
					<th class="num"><?php esc_html_e( 'Expiring in 30 days', 'course-access-extender-for-learndash' ); ?></th>
					<th class="num"><?php esc_html_e( 'Orders (period)', 'course-access-extender-for-learndash' ); ?></th>
					<th class="num"><?php esc_html_e( 'Revenue (period)', 'course-access-extender-for-learndash' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $rows as $cid => $row ) : ?>
					<tr>
						<td><a href="<?php echo esc_url( admin_url( 'admin.php?page=cael-settings&tab=students&ldce_course=' . absint( $cid ) ) ); ?>"><?php echo esc_html( $row['title'] ); ?></a></td>
						<td class="num"><?php echo esc_html( number_format_i18n( $row['enrolled'] ) ); ?></td>
						<td class="num"><?php echo esc_html( number_format_i18n( $row['active'] ) ); ?></td>
						<td class="num"><?php echo esc_html( number_format_i18n( $row['expired'] ) ); ?></td>
						<td class="num"><?php echo esc_html( number_format_i18n( $row['expiring_30'] ) ); ?></td>
						<td class="num"><?php echo esc_html( number_format_i18n( $row['orders'] ) ); ?></td>
						<td class="num"><?php echo wp_kses_post( wc_price( $row['revenue'] ) ); ?></td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}

	/**
	 * Students expiring soon.
	 *
	 * @param array[] $rows Rows from CAEL_Reports::get_access_report()['expiring'].
	 */
	private static function render_expiring( $rows ) {
		if ( empty( $rows ) ) {
			echo '<div class="ldce-empty-state"><p>' . esc_html__( 'Nobody expires in the next 30 days.', 'course-access-extender-for-learndash' ) . '</p></div>';
			return;
		}

		$shown = array_slice( $rows, 0, self::EXPIRING_LIMIT );
		?>
		<table class="widefat striped cael-report-table">
			<thead>
				<tr>
					<th><?php esc_html_e( 'Student', 'course-access-extender-for-learndash' ); ?></th>
					<th><?php esc_html_e( 'Email', 'course-access-extender-for-learndash' ); ?></th>
					<th><?php esc_html_e( 'Course', 'course-access-extender-for-learndash' ); ?></th>
					<th><?php esc_html_e( 'Access expiry', 'course-access-extender-for-learndash' ); ?></th>
					<th class="num"><?php esc_html_e( 'Days left', 'course-access-extender-for-learndash' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $shown as $row ) : ?>
					<tr>
						<td><a href="<?php echo esc_url( admin_url( 'user-edit.php?user_id=' . absint( $row['user_id'] ) ) ); ?>"><?php echo esc_html( $row['display_name'] ); ?></a></td>
						<td><?php echo esc_html( $row['email'] ); ?></td>
						<td><?php echo esc_html( $row['course_title'] ); ?></td>
						<td><?php echo esc_html( $row['expiry_f'] ); ?></td>
						<td class="num"><span class="<?php echo esc_attr( (int) $row['days_left'] <= 7 ? 'ldce-days-expired' : 'ldce-days-active' ); ?>"><?php echo esc_html( number_format_i18n( (int) $row['days_left'] ) ); ?></span></td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<?php if ( count( $rows ) > self::EXPIRING_LIMIT ) : ?>
			<p class="description">
				<?php
				printf(
					/* translators: 1: rows shown, 2: total rows */
					esc_html__( 'Showing the first %1$s of %2$s. The CSV has all of them.', 'course-access-extender-for-learndash' ),
					esc_html( number_format_i18n( self::EXPIRING_LIMIT ) ),
					esc_html( number_format_i18n( count( $rows ) ) )
				);
				?>
			</p>
		<?php endif; ?>
		<?php
	}
}
